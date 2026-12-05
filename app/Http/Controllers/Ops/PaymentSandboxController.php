<?php

namespace App\Http\Controllers\Ops;

use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Ops\Concerns\CallsProvider;
use App\Models\Transaction;
use App\Services\Increase\FetchIncreaseEvents;
use App\Services\Increase\IncreaseClient;
use Closure;
use Illuminate\Http\RedirectResponse;

/**
 * Demo-only buttons that play the bank that receives our payment.
 */
class PaymentSandboxController extends Controller
{
    use CallsProvider;

    public function __construct(private IncreaseClient $client, private FetchIncreaseEvents $fetch) {}

    public function complete(Transaction $transaction): RedirectResponse
    {
        return $this->simulate($transaction, $this->client->simulateSettlement(...));
    }

    public function return(Transaction $transaction): RedirectResponse
    {
        return $this->simulate($transaction, $this->client->simulateReturn(...));
    }

    /**
     * @param  Closure(string): void  $simulation
     */
    private function simulate(Transaction $transaction, Closure $simulation): RedirectResponse
    {
        abort_unless($transaction->type === TransactionType::OutboundPayment && $transaction->provider_reference !== null, 404);

        return $this->callProvider(function () use ($transaction, $simulation): string {
            $simulation($transaction->provider_reference);

            if (filled(config('services.increase.webhook_secret'))) {
                return 'Increase accepted it. Its webhook will deliver the events.';
            }

            $count = $this->fetch->handle($transaction->provider_reference, waitForChange: true);

            return "Increase accepted it. Fetched and processed {$count} events.";
        });
    }
}
