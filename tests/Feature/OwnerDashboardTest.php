<?php

namespace Tests\Feature;

use App\Enums\LedgerKind;
use App\Enums\NormalizedEventType;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\DemoClock;
use App\Models\Transaction;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\NormalizedEvent;
use App\Services\ProcessProviderEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OwnerDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-03-09 12:00:00'); // a Monday
        config(['bank.deposit_hold_business_days' => 2]);
    }

    public function test_shows_the_balances_of_the_ledger_service(): void
    {
        $account = $this->account();
        $this->deliver($account, NormalizedEventType::DepositReceived, 'dep_old', 50000);
        DemoClock::advanceDays(2);
        $this->deliver($account, NormalizedEventType::DepositReceived, 'dep_new', 12345);
        $this->deliver($account, NormalizedEventType::CardAuthorized, 'card_tx', 8000);

        $response = $this->actingAs($account->owner)->get(route('owner.dashboard'));

        $balances = ['posted' => 62345, 'holds' => 8000, 'pending_deposits' => 12345, 'available' => 42000];
        $this->assertSame($balances, (new LedgerService)->balances($account, DemoClock::now()));
        $response->assertOk()
            ->assertViewHas('balances', $balances)
            ->assertSeeTextInOrder(['Available to spend', '$420.00', '$623.45', '$80.00', '$123.45']);
    }

    public function test_lists_each_transaction_with_its_status_and_a_link_to_its_rows(): void
    {
        $account = $this->account();
        $this->deliver($account, NormalizedEventType::DepositReceived, 'dep', 50000);
        $this->deliver($account, NormalizedEventType::CardAuthorized, 'card_tx', 8000);

        $response = $this->actingAs($account->owner)->get(route('owner.dashboard'));

        $response->assertSeeTextInOrder(['Card purchase', 'authorized', '$80.00', 'Deposit', 'pending until 2026-03-11 12:00 UTC', '$500.00']);
        foreach (Transaction::all() as $transaction) {
            $response->assertSee(route('owner.transactions.show', $transaction));
        }
    }

    public function test_a_deposit_shows_as_available_after_its_hold_passes(): void
    {
        $account = $this->account();
        $this->deliver($account, NormalizedEventType::DepositReceived, 'dep', 50000);
        DemoClock::advanceDays(2);

        $response = $this->actingAs($account->owner)->get(route('owner.dashboard'));

        $response->assertSeeText('available')->assertDontSeeText('pending until');
    }

    public function test_does_not_show_another_business(): void
    {
        $account = $this->account();
        $this->deliver($this->account(), NormalizedEventType::DepositReceived, 'dep', 99900);

        $response = $this->actingAs($account->owner)->get(route('owner.dashboard'));

        $response->assertDontSeeText('$999.00')->assertSeeText('No transactions yet.');
    }

    public function test_a_transaction_page_lists_all_its_ledger_rows(): void
    {
        $account = $this->account();
        $this->scenario($account);

        $response = $this->actingAs($account->owner)
            ->get(route('owner.transactions.show', Transaction::where('provider_reference', 'card_tx')->sole()));

        $response->assertOk()
            ->assertSeeText('reversed')
            ->assertSeeTextInOrder(['Card Hold', 'Card Hold Release', 'Card Settlement', 'Card Reversal']);
    }

    public function test_returns_404_for_a_transaction_of_another_business(): void
    {
        $account = $this->account();
        $this->deliver($this->account(), NormalizedEventType::DepositReceived, 'dep', 100);

        $this->actingAs($account->owner)->get(route('owner.transactions.show', Transaction::sole()))->assertNotFound();
    }

    public function test_the_calculation_page_lists_the_rows_that_add_up_to_each_number(): void
    {
        $account = $this->account();
        $this->scenario($account);
        $this->deliver($account, NormalizedEventType::CardAuthorized, 'card_open', 2500);
        $this->deliver($account, NormalizedEventType::DepositReceived, 'dep_new', 700);

        $response = $this->actingAs($account->owner)->get(route('owner.calculation'));

        $response->assertOk()->assertSeeText('How is this calculated?');
        $rows = $response->viewData('rows');
        $this->assertSame(50700, $rows['posted']->sum('amount_cents'));
        $this->assertSame(2500, $rows['holds']->sum('hold_cents'));
        $this->assertSame(700, $rows['pending_deposits']->sum('amount_cents'));
        $this->assertSame([LedgerKind::Deposit], $this->kinds($rows['pending_deposits']));
        $this->assertSame([LedgerKind::CardHold, LedgerKind::CardHoldRelease, LedgerKind::CardHold], $this->kinds($rows['holds']));
    }

    #[TestWith(['owner.calculation'])]
    #[TestWith(['owner.dashboard'])]
    public function test_forbids_an_ops_user(string $page): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Ops]))->get(route($page))->assertForbidden();
    }

    private function account(): BusinessAccount
    {
        return BusinessAccount::factory()->for(User::factory()->state(['role' => UserRole::Owner]), 'owner')->create();
    }

    // PLAN section 4: $500 in, $80 authorised, $65 settled, then reversed.
    private function scenario(BusinessAccount $account): void
    {
        $this->deliver($account, NormalizedEventType::DepositReceived, 'dep', 50000);
        DemoClock::advanceDays(2);
        $this->deliver($account, NormalizedEventType::CardAuthorized, 'card_tx', 8000);
        $this->deliver($account, NormalizedEventType::CardCleared, 'card_tx', 6500);
        $this->deliver($account, NormalizedEventType::CardReversed, 'return_tx', 6500);
    }

    private function deliver(BusinessAccount $account, NormalizedEventType $type, string $reference, int $amount): void
    {
        app(ProcessProviderEvent::class)->handle(new NormalizedEvent(
            provider: 'sandbox',
            eventId: "{$reference}-{$type->value}",
            eventType: 'raw.type',
            payload: '{}',
            type: $type,
            reference: $reference,
            amountCents: $amount,
            businessAccountId: $account->id,
        ));
    }

    /**
     * @return list<LedgerKind>
     */
    private function kinds(Collection $rows): array
    {
        return $rows->pluck('kind')->values()->all();
    }
}
