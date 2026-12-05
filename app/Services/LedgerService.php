<?php

namespace App\Services;

use App\Enums\LedgerKind;
use App\Models\BusinessAccount;
use App\Models\LedgerEntry;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Every balance is a sum over the ledger. Nothing is stored as a balance.
 */
class LedgerService
{
    /**
     * Amounts are integer cents. $at is "now" in UTC and only decides which deposits
     * are still pending; it does not leave any row out of posted or holds.
     *
     * @return array{posted: int, holds: int, pending_deposits: int, available: int}
     */
    public function balances(BusinessAccount $account, CarbonInterface $at): array
    {
        // One query, so all the sums see the same rows.
        $sums = $account->ledgerEntries()
            ->toBase()
            ->selectRaw('COALESCE(SUM(amount_cents), 0) AS posted')
            ->selectRaw('COALESCE(SUM(hold_cents), 0) AS holds')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN kind = ? AND available_at > ? THEN amount_cents ELSE 0 END), 0) AS pending_deposits',
                [LedgerKind::Deposit->value, $at],
            )
            ->first();

        $posted = (int) $sums->posted;
        $holds = (int) $sums->holds;
        $pendingDeposits = (int) $sums->pending_deposits;

        return [
            'posted' => $posted,
            'holds' => $holds,
            'pending_deposits' => $pendingDeposits,
            'available' => $posted - $holds - $pendingDeposits,
        ];
    }

    /**
     * The rows that add up to each number of balances(), for "how is this calculated".
     *
     * @return array{posted: Collection<int, LedgerEntry>, holds: Collection<int, LedgerEntry>, pending_deposits: Collection<int, LedgerEntry>}
     */
    public function rowsBehind(BusinessAccount $account, CarbonInterface $at): array
    {
        $entries = $account->ledgerEntries()->with('creator')->orderBy('id')->get();

        return [
            'posted' => $entries->filter(fn (LedgerEntry $entry): bool => $entry->amount_cents !== 0)->values(),
            'holds' => $entries->filter(fn (LedgerEntry $entry): bool => $entry->hold_cents !== 0)->values(),
            'pending_deposits' => $entries->filter(fn (LedgerEntry $entry): bool => $entry->isPendingDeposit($at))->values(),
        ];
    }
}
