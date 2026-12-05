<?php

namespace App\Services;

use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Enums\LedgerKind;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\Discrepancy;
use App\Models\ExternalRecord;
use App\Models\LedgerEntry;
use App\Models\Transaction;
use App\Services\Increase\IncreaseAdapter;
use App\Services\Lithic\LithicAdapter;
use Illuminate\Support\Facades\DB;

/**
 * Compares our books with external_records, matching on the provider's reference.
 */
class Reconcile
{
    /**
     * @return int how many differences are open afterwards
     */
    public function handle(): int
    {
        return DB::transaction(function (): int {
            $found = [];

            foreach (ExternalRecord::query()->get() as $record) {
                $difference = $this->compare($record);

                if ($difference !== null) {
                    $found[] = $this->keep($difference[0], $difference[1], $record);
                }
            }

            $unknownThere = Transaction::query()
                ->whereIn('provider', [IncreaseAdapter::PROVIDER, LithicAdapter::PROVIDER])
                // A failed payment was never sent, so the provider need not know it.
                ->where('status', '!=', TransactionStatus::Failed)
                ->whereNotExists(fn ($query) => $query->from('external_records')
                    ->whereColumn('external_records.provider', 'transactions.provider')
                    ->whereColumn('external_records.provider_reference', 'transactions.provider_reference'))
                ->get();

            foreach ($unknownThere as $transaction) {
                $found[] = $this->keep(DiscrepancyType::MissingAtProvider, $transaction, null);
            }

            Discrepancy::query()
                ->where('status', DiscrepancyStatus::Open)
                ->whereNotIn('id', array_filter($found))
                ->update(['status' => DiscrepancyStatus::Cleared, 'resolved_at' => now()]);

            return Discrepancy::query()->where('status', DiscrepancyStatus::Open)->count();
        });
    }

    /**
     * What a correction would have to post to make our rows say what the provider says.
     *
     * @return array{amount: int, hold: int}
     */
    public function suggestedCorrection(Discrepancy $discrepancy): array
    {
        $record = $discrepancy->externalRecord;
        $theirs = ['amount' => 0, 'hold' => 0];

        if ($record !== null) {
            $theirs = match (true) {
                $record->type === TransactionType::Deposit->value && $record->status === TransactionStatus::Received->value,
                $record->type === PullExternalRecords::CARD_REFUND => ['amount' => $record->amount_cents, 'hold' => 0],
                in_array($record->status, [TransactionStatus::Settled->value, TransactionStatus::Completed->value], true) => ['amount' => -$record->amount_cents, 'hold' => 0],
                in_array($record->status, [TransactionStatus::Authorized->value, TransactionStatus::Pending->value], true) => ['amount' => 0, 'hold' => $record->amount_cents],
                default => $theirs,
            };
        }

        // A refund is its own movement, so it is left out when comparing the purchase.
        $ours = $discrepancy->transaction?->ledgerEntries()->where('kind', '!=', LedgerKind::CardReversal)->get() ?? collect();

        return [
            'amount' => $theirs['amount'] - $ours->sum('amount_cents'),
            'hold' => $theirs['hold'] - $ours->sum('hold_cents'),
        ];
    }

    /**
     * @return array{DiscrepancyType, ?Transaction}|null null when both sides agree
     */
    private function compare(ExternalRecord $record): ?array
    {
        if ($record->type === PullExternalRecords::CARD_REFUND) {
            $row = LedgerEntry::query()
                ->where('idempotency_key', "{$record->provider}:{$record->provider_reference}:".LedgerKind::CardReversal->value)
                ->first();

            return match (true) {
                $row === null => [DiscrepancyType::MissingHere, null],
                $row->amount_cents !== $record->amount_cents => [DiscrepancyType::AmountDiffers, $row->transaction],
                default => null,
            };
        }

        $transaction = Transaction::query()
            ->where('provider', $record->provider)
            ->where('provider_reference', $record->provider_reference)
            ->first();

        if ($transaction === null) {
            // Something that moved no money and holds none is not missing from our books.
            $movesNothing = in_array($record->status, [TransactionStatus::Failed->value, TransactionStatus::Returned->value, 'voided'], true);

            return $movesNothing ? null : [DiscrepancyType::MissingHere, null];
        }

        // "reversed" is our word for a settled purchase that was later refunded.
        $ourStatus = $transaction->status === TransactionStatus::Reversed ? TransactionStatus::Settled : $transaction->status;

        return match (true) {
            $transaction->amount_cents !== $record->amount_cents => [DiscrepancyType::AmountDiffers, $transaction],
            $ourStatus->value !== $record->status => [DiscrepancyType::StatusDiffers, $transaction],
            default => null,
        };
    }

    /**
     * Opens the discrepancy unless it is already known.
     *
     * @return ?int the id of the open discrepancy, or null if ops already dealt with it
     */
    private function keep(DiscrepancyType $type, ?Transaction $transaction, ?ExternalRecord $record): ?int
    {
        $known = Discrepancy::query()
            ->where('type', $type)
            ->where('transaction_id', $transaction?->id)
            ->where('external_record_id', $record?->id);

        $open = (clone $known)->where('status', DiscrepancyStatus::Open)->first();

        if ($open !== null) {
            return $open->id;
        }

        // Corrected before, and the provider has not changed its story since.
        $corrected = (clone $known)->where('status', DiscrepancyStatus::Resolved)->latest('id')->first();

        if ($corrected !== null && ($record === null || $record->updated_at <= $corrected->resolved_at)) {
            return null;
        }

        return Discrepancy::query()->create([
            'type' => $type,
            'transaction_id' => $transaction?->id,
            'external_record_id' => $record?->id,
        ])->id;
    }
}
