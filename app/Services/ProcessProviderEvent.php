<?php

namespace App\Services;

use App\Enums\EventOutcome;
use App\Enums\LedgerKind;
use App\Enums\NormalizedEventType;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Exceptions\ProviderEventRejected;
use App\Models\BusinessAccount;
use App\Models\DemoClock;
use App\Models\Discrepancy;
use App\Models\LedgerEntry;
use App\Models\ProviderEvent;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns one provider event into ledger rows, at most once.
 *
 * Two keys stop duplicates:
 *  1. provider_events (provider, event_id): the same message delivered again.
 *  2. ledger_entries idempotency_key: the same money movement told by a different message.
 */
class ProcessProviderEvent
{
    /**
     * Keeps the raw event. A second delivery finds the first row and changes nothing.
     */
    public function store(string $provider, string $eventId, string $eventType, string $payload): ProviderEvent
    {
        return ProviderEvent::query()->createOrFirst(
            ['provider' => $provider, 'event_id' => $eventId],
            ['event_type' => $eventType, 'payload' => $payload],
        );
    }

    /**
     * For a failure before the event could be applied. An outcome already reached stays.
     */
    public function markFailed(ProviderEvent $stored, string $error): void
    {
        if (in_array($stored->outcome, [null, EventOutcome::Error], true)) {
            $this->record($stored, EventOutcome::Error, $error);
        }
    }

    public function handle(NormalizedEvent $event): ProviderEvent
    {
        // Stored and committed before we act, so a failure below still leaves the evidence.
        $stored = $this->store($event->provider, $event->eventId, $event->eventType, $event->payload);

        try {
            return DB::transaction(function () use ($event, $stored): ProviderEvent {
                // The lock makes two deliveries of one event take turns.
                $locked = ProviderEvent::query()->lockForUpdate()->findOrFail($stored->id);

                // An event that failed, or never finished, is tried again.
                $alreadyHandled = ! in_array($locked->outcome, [null, EventOutcome::Error], true);

                return $this->record($locked, $alreadyHandled ? EventOutcome::Duplicate : $this->apply($event));
            });
        } catch (ProviderEventRejected $exception) {
            return $this->record($stored->refresh(), EventOutcome::Error, $exception->getMessage());
        } catch (UniqueConstraintViolationException) {
            // Another request posted the same movement between our check and our insert.
            return $this->record($stored->refresh(), EventOutcome::Duplicate);
        } catch (Throwable $exception) {
            $this->record($stored->refresh(), EventOutcome::Error, $exception->getMessage());

            throw $exception;
        }
    }

    private function record(ProviderEvent $stored, EventOutcome $outcome, ?string $error = null): ProviderEvent
    {
        $stored->update(['outcome' => $outcome, 'error' => $error]);

        return $stored;
    }

    private function apply(NormalizedEvent $event): EventOutcome
    {
        if ($event->type === null) {
            return EventOutcome::Ignored;
        }

        if ($event->reference === null || $event->amountCents <= 0) {
            throw new ProviderEventRejected('The event has no reference or no positive amount.');
        }

        $posted = LedgerEntry::query()->where('idempotency_key', $this->key($event, $event->type->effect()))->first();

        if ($posted !== null) {
            if (abs($posted->amount_cents ?: $posted->hold_cents) !== $event->amountCents) {
                throw new ProviderEventRejected("This movement is already posted with a different amount (ledger row {$posted->id}).");
            }

            return EventOutcome::Duplicate;
        }

        $this->refuseIfCorrected($event);

        match ($event->type) {
            NormalizedEventType::DepositReceived => $this->deposit($event),
            NormalizedEventType::CardAuthorized => $this->authorizeCard($event),
            NormalizedEventType::CardCleared => $this->clearCard($event),
            NormalizedEventType::CardReversed => $this->reverseCard($event),
            NormalizedEventType::PaymentCompleted => $this->completePayment($event),
            NormalizedEventType::PaymentReturned => $this->returnPayment($event),
            NormalizedEventType::PaymentFailed => $this->failPayment($event),
        };

        return EventOutcome::Applied;
    }

    // Ops already moved this money by hand, so posting the late event would count it twice.
    private function refuseIfCorrected(NormalizedEvent $event): void
    {
        $sameMovement = fn (Builder $query) => $query->where('provider', $event->provider)->where('provider_reference', $event->reference);

        $correction = Discrepancy::query()
            ->whereNotNull('correction_entry_id')
            ->where(fn (Builder $query) => $query->whereHas('transaction', $sameMovement)->orWhereHas('externalRecord', $sameMovement))
            ->first();

        if ($correction !== null) {
            throw new ProviderEventRejected("This movement was already corrected by ops (discrepancy {$correction->id}).");
        }
    }

    private function deposit(NormalizedEvent $event): void
    {
        $transaction = $this->openTransaction($event, TransactionType::Deposit, TransactionStatus::Received);

        $this->post($event, $transaction, LedgerKind::Deposit, amount: $event->amountCents, attributes: [
            'available_at' => DemoClock::now()->addWeekdays(config('bank.deposit_hold_business_days')),
        ]);
    }

    private function authorizeCard(NormalizedEvent $event): void
    {
        $transaction = $this->openTransaction($event, TransactionType::CardPurchase, TransactionStatus::Authorized);

        $this->post($event, $transaction, LedgerKind::CardHold, hold: $event->amountCents);
    }

    // A2: one clearing releases the whole hold and posts the settled amount.
    private function clearCard(NormalizedEvent $event): void
    {
        $transaction = $this->findTransaction($event, $event->reference, TransactionType::CardPurchase, [TransactionStatus::Authorized]);
        $hold = $this->entry($transaction, LedgerKind::CardHold);

        $this->post($event, $transaction, LedgerKind::CardHoldRelease, hold: -$hold->hold_cents);
        $this->post($event, $transaction, LedgerKind::CardSettlement, amount: -$event->amountCents);

        $transaction->update(['status' => TransactionStatus::Settled, 'amount_cents' => $event->amountCents]);
    }

    // A3: full reversals only.
    private function reverseCard(NormalizedEvent $event): void
    {
        $transaction = $event->originalReference !== null
            ? $this->findTransaction($event, $event->originalReference, TransactionType::CardPurchase, [TransactionStatus::Settled])
            : $this->matchPurchaseByAmount($event);
        $settlement = $this->entry($transaction, LedgerKind::CardSettlement);

        if (-$settlement->amount_cents !== $event->amountCents) {
            throw new ProviderEventRejected('The reversal amount is not the full settled amount.');
        }

        $this->post($event, $transaction, LedgerKind::CardReversal, amount: $event->amountCents, attributes: [
            'reverses_entry_id' => $settlement->id,
        ]);

        $transaction->update(['status' => TransactionStatus::Reversed]);
    }

    private function completePayment(NormalizedEvent $event): void
    {
        $transaction = $this->findPayment($event, [TransactionStatus::Pending]);

        $this->debitPayment($event, $transaction);

        $transaction->update(['status' => TransactionStatus::Completed]);
    }

    private function returnPayment(NormalizedEvent $event): void
    {
        $transaction = $this->findPayment($event, [TransactionStatus::Pending, TransactionStatus::Completed]);

        // A return can overtake the completion. The debit is posted first, so the history shows money out and back.
        $debit = $transaction->status === TransactionStatus::Pending
            ? $this->debitPayment($event, $transaction)
            : $this->entry($transaction, LedgerKind::PaymentDebit);

        $this->post($event, $transaction, LedgerKind::PaymentReturn, amount: $event->amountCents, attributes: [
            'reverses_entry_id' => $debit->id,
        ]);

        $transaction->update(['status' => TransactionStatus::Returned]);
    }

    // Nothing was sent, so only the reservation is undone.
    private function failPayment(NormalizedEvent $event): void
    {
        $transaction = $this->findPayment($event, [TransactionStatus::Pending]);

        $this->post($event, $transaction, LedgerKind::PaymentHoldRelease, hold: -$this->entry($transaction, LedgerKind::PaymentHold)->hold_cents);

        $transaction->update(['status' => TransactionStatus::Failed]);
    }

    private function debitPayment(NormalizedEvent $event, Transaction $transaction): LedgerEntry
    {
        $hold = $this->entry($transaction, LedgerKind::PaymentHold);

        $this->post($event, $transaction, LedgerKind::PaymentHoldRelease, hold: -$hold->hold_cents);

        return $this->post($event, $transaction, LedgerKind::PaymentDebit, amount: -$event->amountCents);
    }

    private function openTransaction(NormalizedEvent $event, TransactionType $type, TransactionStatus $status): Transaction
    {
        $account = $this->account($event);

        if (Transaction::query()->where('provider', $event->provider)->where('provider_reference', $event->reference)->exists()) {
            throw new ProviderEventRejected("A transaction with reference {$event->reference} already exists.");
        }

        return $account->transactions()->create([
            'type' => $type,
            'status' => $status,
            'amount_cents' => $event->amountCents,
            'description' => $event->description,
            'provider' => $event->provider,
            'provider_reference' => $event->reference,
        ]);
    }

    /**
     * @param  list<TransactionStatus>  $statuses
     */
    private function findTransaction(NormalizedEvent $event, string $reference, TransactionType $type, array $statuses): Transaction
    {
        $transaction = Transaction::query()
            ->where('provider', $event->provider)
            ->where('provider_reference', $reference)
            ->where('type', $type)
            ->lockForUpdate()
            ->first();

        if ($transaction === null) {
            throw new ProviderEventRejected("No {$type->value} with reference {$reference}.");
        }

        if (! in_array($transaction->status, $statuses, true)) {
            throw new ProviderEventRejected("Transaction {$transaction->id} is {$transaction->status->value}, so this event cannot apply.");
        }

        return $transaction;
    }

    /**
     * @param  list<TransactionStatus>  $statuses
     */
    private function findPayment(NormalizedEvent $event, array $statuses): Transaction
    {
        $transaction = $this->findTransaction($event, $event->reference, TransactionType::OutboundPayment, $statuses);

        if ($transaction->amount_cents !== $event->amountCents) {
            throw new ProviderEventRejected("The amount differs from payment {$transaction->id}.");
        }

        return $transaction;
    }

    // A3: the provider does not link a return to its purchase. Anything but exactly one match goes to ops.
    private function matchPurchaseByAmount(NormalizedEvent $event): Transaction
    {
        $matches = $this->account($event)->transactions()
            ->where('provider', $event->provider)
            ->where('type', TransactionType::CardPurchase)
            ->where('status', TransactionStatus::Settled)
            ->where('amount_cents', $event->amountCents)
            ->lockForUpdate()
            ->get();

        if ($matches->count() !== 1) {
            throw new ProviderEventRejected("Cannot match the reversal: {$matches->count()} settled purchases have this amount.");
        }

        return $matches->first();
    }

    private function account(NormalizedEvent $event): BusinessAccount
    {
        return BusinessAccount::query()->find($event->businessAccountId)
            ?? throw new ProviderEventRejected('The event does not belong to a known business account.');
    }

    private function entry(Transaction $transaction, LedgerKind $kind): LedgerEntry
    {
        return $transaction->ledgerEntries()->where('kind', $kind)->first()
            ?? throw new ProviderEventRejected("Transaction {$transaction->id} has no {$kind->value} row.");
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function post(NormalizedEvent $event, Transaction $transaction, LedgerKind $kind, int $amount = 0, int $hold = 0, array $attributes = []): LedgerEntry
    {
        return $transaction->ledgerEntries()->create($attributes + [
            'business_account_id' => $transaction->business_account_id,
            'kind' => $kind,
            'amount_cents' => $amount,
            'hold_cents' => $hold,
            'idempotency_key' => $this->key($event, $kind),
        ]);
    }

    private function key(NormalizedEvent $event, LedgerKind $kind): string
    {
        return "{$event->provider}:{$event->reference}:{$kind->value}";
    }
}
