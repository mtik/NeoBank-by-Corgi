<?php

namespace Tests\Feature;

use App\Enums\LedgerKind;
use App\Models\BusinessAccount;
use App\Models\DemoClock;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoClockTest extends TestCase
{
    use RefreshDatabase;

    public function test_now_is_the_real_time_until_the_clock_is_advanced(): void
    {
        $this->travelTo('2026-03-09 12:00:00');

        $this->assertSame('2026-03-09 12:00:00', DemoClock::now()->toDateTimeString());
    }

    public function test_advances_add_up_in_a_single_row(): void
    {
        $this->travelTo('2026-03-09 12:00:00');

        DemoClock::advanceDays(2);
        DemoClock::advanceDays(1);

        $this->assertSame('2026-03-12 12:00:00', DemoClock::now()->toDateTimeString());
        $this->assertDatabaseCount('demo_clock', 1);
    }

    public function test_advancing_two_days_makes_a_pending_deposit_spendable(): void
    {
        $this->travelTo('2026-03-09 12:00:00');
        $account = BusinessAccount::factory()->create();
        $account->ledgerEntries()->create([
            'kind' => LedgerKind::Deposit,
            'amount_cents' => 50000,
            'available_at' => '2026-03-11 12:00:00',
            'idempotency_key' => 'deposit-1',
        ]);
        $ledger = new LedgerService;
        $this->assertSame(0, $ledger->balances($account, DemoClock::now())['available']);

        DemoClock::advanceDays(2);

        $this->assertSame(
            ['posted' => 50000, 'holds' => 0, 'pending_deposits' => 0, 'available' => 50000],
            $ledger->balances($account, DemoClock::now()),
        );
    }
}
