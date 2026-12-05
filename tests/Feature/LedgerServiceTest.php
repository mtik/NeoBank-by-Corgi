<?php

namespace Tests\Feature;

use App\Enums\LedgerKind;
use App\Models\BusinessAccount;
use App\Models\LedgerEntry;
use App\Services\LedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-03-10 12:00:00';

    /**
     * The table in docs/PLAN.md section 4, one step after another. The duplicate delivery
     * adds no rows, so it is tested where events are processed.
     */
    public function test_balances_follow_the_scenario_table(): void
    {
        $account = BusinessAccount::factory()->create();
        $start = CarbonImmutable::parse(self::NOW);
        $twoDaysLater = $start->addDays(2);

        $this->addEntry($account, LedgerKind::Deposit, amount: 50000, availableAt: $start->subDay());
        $this->assertBalances($account, $start, posted: 50000, holds: 0, available: 50000);

        $this->addEntry($account, LedgerKind::CardHold, hold: 8000);
        $this->assertBalances($account, $start, posted: 50000, holds: 8000, available: 42000);

        $this->addEntry($account, LedgerKind::CardHoldRelease, hold: -8000);
        $settlement = $this->addEntry($account, LedgerKind::CardSettlement, amount: -6500);
        $this->assertBalances($account, $twoDaysLater, posted: 43500, holds: 0, available: 43500);

        $this->addEntry($account, LedgerKind::CardReversal, amount: 6500, reverses: $settlement);
        $this->assertBalances($account, $twoDaysLater, posted: 50000, holds: 0, available: 50000);
    }

    /**
     * @return array<string, array{?string, int}>
     */
    public static function depositAvailability(): array
    {
        return [
            'one second before it clears' => ['2026-03-10 12:00:01', 50000],
            'at the moment it clears' => ['2026-03-10 12:00:00', 0],
            'after it cleared' => ['2026-03-10 11:59:59', 0],
            'no availability date' => [null, 0],
        ];
    }

    #[DataProvider('depositAvailability')]
    public function test_a_deposit_is_not_spendable_until_its_available_time(?string $availableAt, int $pending): void
    {
        $account = BusinessAccount::factory()->create();
        $this->addEntry($account, LedgerKind::Deposit, amount: 50000, availableAt: $availableAt === null ? null : CarbonImmutable::parse($availableAt));

        $balances = (new LedgerService)->balances($account, CarbonImmutable::parse(self::NOW));

        $this->assertSame([
            'posted' => 50000,
            'holds' => 0,
            'pending_deposits' => $pending,
            'available' => 50000 - $pending,
        ], $balances);
    }

    public function test_balances_count_only_the_given_account(): void
    {
        $account = BusinessAccount::factory()->create();
        $other = BusinessAccount::factory()->create();
        $this->addEntry($other, LedgerKind::Deposit, amount: 50000, availableAt: CarbonImmutable::parse(self::NOW)->addDay());
        $this->addEntry($other, LedgerKind::CardHold, hold: 8000);

        $balances = (new LedgerService)->balances($account, CarbonImmutable::parse(self::NOW));

        $this->assertSame(['posted' => 0, 'holds' => 0, 'pending_deposits' => 0, 'available' => 0], $balances);
    }

    private function assertBalances(BusinessAccount $account, CarbonImmutable $at, int $posted, int $holds, int $available): void
    {
        $this->assertSame(
            ['posted' => $posted, 'holds' => $holds, 'pending_deposits' => 0, 'available' => $available],
            (new LedgerService)->balances($account, $at),
        );
    }

    private function addEntry(
        BusinessAccount $account,
        LedgerKind $kind,
        int $amount = 0,
        int $hold = 0,
        ?CarbonImmutable $availableAt = null,
        ?LedgerEntry $reverses = null,
    ): LedgerEntry {
        return $account->ledgerEntries()->create([
            'kind' => $kind,
            'amount_cents' => $amount,
            'hold_cents' => $hold,
            'available_at' => $availableAt,
            'reverses_entry_id' => $reverses?->id,
            'idempotency_key' => fake()->unique()->uuid(),
        ]);
    }
}
