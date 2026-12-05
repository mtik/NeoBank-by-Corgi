<?php

namespace App\Services;

use App\Enums\LedgerKind;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Exceptions\PaymentNotSent;
use App\Models\BusinessAccount;
use App\Models\DemoClock;
use App\Models\LedgerEntry;
use App\Models\Transaction;
use App\Services\Increase\IncreaseAdapter;
use App\Services\Increase\IncreaseClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A4: reserve the money first, then ask the provider to send it.
 */
class SendPayment
{
    public function __construct(private IncreaseClient $client, private LedgerService $ledger) {}

    /**
     * @param  string  $requestKey  one per filled-in form, so a resent form pays nothing more
     * @return ?Transaction null when this form was already submitted
     */
    public function handle(BusinessAccount $account, int $amountCents, string $name, string $routingNumber, string $accountNumber, string $requestKey): ?Transaction
    {
        try {
            // Looked up before any money is reserved, so a failure here changes nothing.
            $providerAccountId = $this->client->accountId();
        } catch (RequestException|ConnectionException $exception) {
            report($exception);

            throw new PaymentNotSent('The bank partner cannot be reached. Nothing was sent or reserved.');
        }

        $payment = $this->reserve($account, $amountCents, $name, $accountNumber, $requestKey);

        if ($payment === null) {
            return null;
        }

        try {
            $transfer = $this->client->createAchTransfer($providerAccountId, $amountCents, $name, $routingNumber, $accountNumber, $requestKey);
        } catch (RequestException $exception) {
            report($exception);

            if (! $exception->response->clientError()) {
                throw $this->unconfirmed();
            }

            $this->release($payment);

            throw new PaymentNotSent('The bank partner refused the payment. Nothing was sent and the money is free again.');
        } catch (ConnectionException $exception) {
            report($exception);

            throw $this->unconfirmed();
        }

        $payment->update(['provider_reference' => $transfer['id']]);

        return $payment;
    }

    private function reserve(BusinessAccount $account, int $amountCents, string $name, string $accountNumber, string $requestKey): ?Transaction
    {
        $holdKey = "payment:{$requestKey}:hold";

        return DB::transaction(function () use ($account, $amountCents, $name, $accountNumber, $holdKey): ?Transaction {
            // Payments of one account take turns, so two cannot spend the same money.
            BusinessAccount::query()->lockForUpdate()->findOrFail($account->id);

            if (LedgerEntry::query()->where('idempotency_key', $holdKey)->exists()) {
                return null;
            }

            // A6
            if ($amountCents > $this->ledger->balances($account, DemoClock::now())['available']) {
                throw ValidationException::withMessages(['amount' => 'Declined: more than the available balance.']);
            }

            $payment = $account->transactions()->create([
                'type' => TransactionType::OutboundPayment,
                'status' => TransactionStatus::Pending,
                'amount_cents' => $amountCents,
                // The full account number is not kept.
                'description' => "To {$name} (account ending ".substr($accountNumber, -4).')',
                'provider' => IncreaseAdapter::PROVIDER,
            ]);
            $payment->ledgerEntries()->create([
                'business_account_id' => $account->id,
                'kind' => LedgerKind::PaymentHold,
                'hold_cents' => $amountCents,
                'idempotency_key' => $holdKey,
                'created_by' => $account->user_id,
            ]);

            return $payment;
        });
    }

    private function release(Transaction $payment): void
    {
        DB::transaction(function () use ($payment): void {
            $payment->ledgerEntries()->create([
                'business_account_id' => $payment->business_account_id,
                'kind' => LedgerKind::PaymentHoldRelease,
                'hold_cents' => -$payment->amount_cents,
                'idempotency_key' => "payment:{$payment->id}:refused",
                'note' => 'The bank partner refused the payment.',
            ]);
            $payment->update(['status' => TransactionStatus::Failed]);
        });
    }

    // The transfer may or may not exist, so freeing the money could let it be spent twice.
    private function unconfirmed(): PaymentNotSent
    {
        return new PaymentNotSent('We could not confirm the payment. The money stays reserved until it is checked.');
    }
}
