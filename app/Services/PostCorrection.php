<?php

namespace App\Services;

use App\Enums\DiscrepancyStatus;
use App\Enums\LedgerKind;
use App\Models\BusinessAccount;
use App\Models\Discrepancy;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fixes a discrepancy by adding a row. Nothing already in the ledger changes.
 */
class PostCorrection
{
    public function handle(Discrepancy $discrepancy, User $reviewer, int $amountCents, int $holdCents, string $note): LedgerEntry
    {
        return DB::transaction(function () use ($discrepancy, $reviewer, $amountCents, $holdCents, $note): LedgerEntry {
            $locked = Discrepancy::query()->lockForUpdate()->findOrFail($discrepancy->id);

            if ($locked->status !== DiscrepancyStatus::Open) {
                throw ValidationException::withMessages(['note' => 'This discrepancy is no longer open.']);
            }

            $row = LedgerEntry::query()->create([
                // A5: one business account, so a record with no transaction belongs to it.
                'business_account_id' => $locked->transaction?->business_account_id ?? BusinessAccount::query()->oldest('id')->value('id'),
                'transaction_id' => $locked->transaction_id,
                'kind' => LedgerKind::Correction,
                'amount_cents' => $amountCents,
                'hold_cents' => $holdCents,
                'idempotency_key' => "correction:discrepancy:{$locked->id}",
                'created_by' => $reviewer->id,
                'note' => "Discrepancy #{$locked->id}: {$note}",
            ]);

            $locked->update([
                'status' => DiscrepancyStatus::Resolved,
                'correction_entry_id' => $row->id,
                'resolved_at' => now(),
            ]);

            return $row;
        });
    }
}
