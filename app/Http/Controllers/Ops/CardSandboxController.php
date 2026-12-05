<?php

namespace App\Http\Controllers\Ops;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Ops\Concerns\CallsProvider;
use App\Models\BusinessAccount;
use App\Models\DemoClock;
use App\Models\ProviderEvent;
use App\Services\LedgerService;
use App\Services\Lithic\FetchLithicEvents;
use App\Services\Lithic\LithicClient;
use App\Services\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Demo-only buttons that play the card network and the shop.
 */
class CardSandboxController extends Controller
{
    use CallsProvider;

    public function __construct(private LithicClient $client, private FetchLithicEvents $fetch) {}

    public function store(): RedirectResponse
    {
        $account = $this->account();

        if ($account->card_token !== null) {
            return to_route('ops.sandbox.show')->withErrors(['provider' => 'The business already has its card.']);
        }

        return $this->callProvider(function () use ($account): string {
            $card = $this->client->createVirtualCard();
            $account->update(['card_token' => $card['token'], 'card_last_four' => $card['last_four']]);

            return "Created the virtual card ending {$card['last_four']}.";
        });
    }

    // Not named "authorize", which means something else on a Laravel controller.
    public function authorizePurchase(Request $request, LedgerService $ledger): RedirectResponse
    {
        $amount = $this->amount($request);
        $account = $this->cardAccount();

        // A6: refused here, before the shop is told yes.
        if ($amount > $ledger->balances($account, DemoClock::now())['available']) {
            throw ValidationException::withMessages(['amount' => 'Declined: more than the available balance.']);
        }

        return $this->callProvider(function () use ($account, $amount): string {
            $token = $this->client->simulateAuthorize($account->card_token, $amount);

            return $this->report($token, 'AUTHORIZATION');
        });
    }

    public function clear(Request $request): RedirectResponse
    {
        $amount = $this->amount($request);
        $purchase = $this->cardAccount()->transactions()
            ->where('type', TransactionType::CardPurchase)
            ->where('status', TransactionStatus::Authorized)
            ->find($request->integer('transaction_id'))
            ?? throw ValidationException::withMessages(['transaction_id' => 'Choose a purchase that is still authorised.']);

        return $this->callProvider(function () use ($purchase, $amount): string {
            $this->client->simulateClearing($purchase->provider_reference, $amount);

            return $this->report($purchase->provider_reference, 'CLEARING');
        });
    }

    public function refund(Request $request): RedirectResponse
    {
        $amount = $this->amount($request);
        $account = $this->cardAccount();

        return $this->callProvider(function () use ($account, $amount): string {
            $token = $this->client->simulateReturn($account->card_token, $amount);

            return $this->report($token, 'RETURN');
        });
    }

    public function fetch(Request $request): RedirectResponse
    {
        $validated = $request->validate(['token' => ['required', 'string', 'max:100']]);

        return $this->callProvider(
            fn (): string => 'Processed '.count($this->fetch->handle($validated['token'])).' new events.',
        );
    }

    private function report(string $token, string $waitFor): string
    {
        if (filled(config('services.lithic.webhook_secret'))) {
            return "Lithic accepted it (transaction {$token}). Its webhook will deliver the event.";
        }

        $events = $this->fetch->handle($token, $waitFor);

        if ($events === []) {
            return "Lithic accepted it. No event yet: use \"Fetch card events again\" with token {$token}.";
        }

        $outcomes = implode(', ', array_map(fn (ProviderEvent $event): string => $event->outcome->value, $events));

        return "Lithic accepted it (transaction {$token}). Event outcomes: {$outcomes}.";
    }

    private function amount(Request $request): int
    {
        $validated = $request->validate([
            'amount' => ['required', 'regex:'.Money::DOLLARS_PATTERN, 'numeric', 'gt:0'],
        ]);

        return Money::toCents($validated['amount']);
    }

    private function account(): BusinessAccount
    {
        return BusinessAccount::query()->oldest('id')->firstOrFail();
    }

    private function cardAccount(): BusinessAccount
    {
        $account = $this->account();

        if ($account->card_token === null) {
            throw ValidationException::withMessages(['amount' => 'Create the virtual card first.']);
        }

        return $account;
    }
}
