<?php

namespace App\Http\Controllers\Ops;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Ops\Concerns\CallsProvider;
use App\Models\BusinessAccount;
use App\Services\Increase\FetchIncreaseEvents;
use App\Services\Increase\IncreaseClient;
use App\Services\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Demo-only buttons that make the provider sandboxes act like the outside world.
 */
class SandboxController extends Controller
{
    use CallsProvider;

    public function show(): View
    {
        $account = BusinessAccount::query()->oldest('id')->first();

        $payments = $account?->transactions()
            ->where('type', TransactionType::OutboundPayment)
            ->whereIn('status', [TransactionStatus::Pending, TransactionStatus::Completed])
            ->whereNotNull('provider_reference')
            ->latest('id')
            ->get() ?? collect();

        return view('ops.sandbox', [
            'payments' => $payments,
            'webhookConfigured' => filled(config('services.increase.webhook_secret')),
            'cardWebhookConfigured' => filled(config('services.lithic.webhook_secret')),
            'account' => $account,
            'authorized' => $account?->transactions()
                ->where('type', TransactionType::CardPurchase)
                ->where('status', TransactionStatus::Authorized)
                ->latest('id')
                ->get() ?? collect(),
        ]);
    }

    public function deposit(Request $request, IncreaseClient $client, FetchIncreaseEvents $fetch): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'regex:'.Money::DOLLARS_PATTERN, 'numeric', 'gt:0'],
        ]);

        return $this->callProvider(function () use ($validated, $client, $fetch): string {
            $transfer = $client->simulateInboundAch(Money::toCents($validated['amount']));

            if (filled(config('services.increase.webhook_secret'))) {
                return "Increase accepted transfer {$transfer['id']}. Its webhook will deliver the events.";
            }

            $count = $fetch->handle($transfer['id'], waitForChange: true);

            return "Increase accepted transfer {$transfer['id']}. Fetched and processed {$count} events.";
        });
    }

    public function fetch(Request $request, FetchIncreaseEvents $fetch): RedirectResponse
    {
        $validated = $request->validate(['object_id' => ['required', 'string', 'max:100']]);

        return $this->callProvider(
            fn (): string => "Processed {$fetch->handle($validated['object_id'])} new events.",
        );
    }
}
