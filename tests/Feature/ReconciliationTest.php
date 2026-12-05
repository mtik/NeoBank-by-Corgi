<?php

namespace Tests\Feature;

use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Enums\EventOutcome;
use App\Enums\LedgerKind;
use App\Enums\NormalizedEventType;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\Discrepancy;
use App\Models\ExternalRecord;
use App\Models\LedgerEntry;
use App\Models\ProviderEvent;
use App\Models\Transaction;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\NormalizedEvent;
use App\Services\ProcessProviderEvent;
use Database\Seeders\DiscrepancyDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private BusinessAccount $account;

    private User $reviewer;

    /** @var array{inbound: list<mixed>, outbound: list<mixed>, card: list<mixed>} */
    private array $atProvider = ['inbound' => [], 'outbound' => [], 'card' => []];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.increase.base_url' => 'https://increase.test',
            'services.lithic.base_url' => 'https://lithic.test/v1',
            'bank.deposit_hold_business_days' => 0,
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'increase.test/inbound_ach_transfers*' => fn () => Http::response(['data' => $this->atProvider['inbound']]),
            'increase.test/ach_transfers*' => fn () => Http::response(['data' => $this->atProvider['outbound']]),
            'lithic.test/v1/transactions*' => fn () => Http::response(['data' => $this->atProvider['card']]),
        ]);

        $this->account = BusinessAccount::factory()->create(['card_token' => 'card_1']);
        $this->reviewer = User::factory()->create(['role' => UserRole::Ops, 'name' => 'Omar Ops']);
    }

    public function test_finds_nothing_when_both_sides_agree(): void
    {
        $this->deliver(NormalizedEventType::DepositReceived, 'dep', 50000, 'increase');
        $this->deliver(NormalizedEventType::CardAuthorized, 'buy', 8000);
        $this->deliver(NormalizedEventType::CardCleared, 'buy', 6500);
        $this->deliver(NormalizedEventType::CardReversed, 'refund', 6500);
        $this->atProvider['inbound'] = [$this->inbound('dep', 50000)];
        $this->atProvider['card'] = [
            $this->cardTransaction('buy', 'SETTLED', [['AUTHORIZATION', 8000], ['CLEARING', 6500]]),
            $this->cardTransaction('refund', 'SETTLED', [['RETURN', 6500]]),
            $this->cardTransaction('no', 'DECLINED', [['AUTHORIZATION', 100]]),
        ];

        $this->runReconciliation()->assertSessionHas('status');

        $this->assertDatabaseCount('discrepancies', 0);
        $this->assertDatabaseCount('external_records', 3);
    }

    public function test_lists_each_kind_of_difference(): void
    {
        $this->deliver(NormalizedEventType::DepositReceived, 'only_ours', 100, 'increase');
        $this->deliver(NormalizedEventType::CardAuthorized, 'amount', 4200);
        $this->deliver(NormalizedEventType::CardAuthorized, 'status', 1000);
        $this->atProvider['inbound'] = [$this->inbound('only_theirs', 2500)];
        $this->atProvider['card'] = [
            $this->cardTransaction('amount', 'PENDING', [['AUTHORIZATION', 4500]]),
            $this->cardTransaction('status', 'SETTLED', [['AUTHORIZATION', 1000], ['CLEARING', 1000]]),
        ];

        $this->runReconciliation();

        $found = Discrepancy::with(['transaction', 'externalRecord'])->get()->mapWithKeys(fn (Discrepancy $discrepancy): array => [
            ($discrepancy->transaction?->provider_reference ?? $discrepancy->externalRecord->provider_reference) => $discrepancy->type,
        ]);
        $this->assertEquals([
            'only_ours' => DiscrepancyType::MissingAtProvider,
            'only_theirs' => DiscrepancyType::MissingHere,
            'amount' => DiscrepancyType::AmountDiffers,
            'status' => DiscrepancyType::StatusDiffers,
        ], $found->all());
    }

    public function test_running_again_adds_nothing_and_clears_what_has_been_fixed(): void
    {
        $this->atProvider['inbound'] = [$this->inbound('late', 2500)];
        $this->runReconciliation();
        $this->runReconciliation();
        $this->assertDatabaseCount('discrepancies', 1);

        $this->deliver(NormalizedEventType::DepositReceived, 'late', 2500, 'increase');
        $this->runReconciliation();

        $this->assertSame(DiscrepancyStatus::Cleared, Discrepancy::sole()->status);
    }

    public function test_changes_nothing_when_a_provider_cannot_be_read(): void
    {
        $this->deliver(NormalizedEventType::DepositReceived, 'dep', 100, 'increase');
        Http::swap(new Factory);
        Http::fake(['*' => Http::response([], 500)]);

        $this->runReconciliation()->assertSessionHasErrors('provider');

        $this->assertDatabaseCount('discrepancies', 0);
    }

    public function test_a_correction_records_the_reviewer_note_and_discrepancy_and_keeps_old_rows(): void
    {
        $this->deliver(NormalizedEventType::DepositReceived, 'dep', 50000, 'increase');
        $this->deliver(NormalizedEventType::CardAuthorized, 'buy', 4200);
        $this->deliver(NormalizedEventType::CardCleared, 'buy', 4200);
        $this->atProvider['inbound'] = [$this->inbound('dep', 50000)];
        $this->atProvider['card'] = [$this->cardTransaction('buy', 'SETTLED', [['AUTHORIZATION', 4200], ['CLEARING', 4500]])];
        $this->runReconciliation();
        $discrepancy = Discrepancy::sole();
        $rowsBefore = LedgerEntry::count();

        $this->actingAs($this->reviewer)->get(route('ops.discrepancies.show', $discrepancy))
            ->assertOk()->assertSee('value="-3.00"', false);
        $response = $this->resolve($discrepancy, '-3.00', '0', 'Shop settled more than we recorded.');

        $response->assertRedirect(route('ops.reconciliation.index'))->assertSessionHas('status');
        $row = LedgerEntry::where('kind', LedgerKind::Correction)->sole();
        $this->assertSame(-300, $row->amount_cents);
        $this->assertSame($this->reviewer->id, $row->created_by);
        $this->assertSame("Discrepancy #{$discrepancy->id}: Shop settled more than we recorded.", $row->note);
        $this->assertSame($discrepancy->transaction_id, $row->transaction_id);
        $this->assertSame($rowsBefore + 1, LedgerEntry::count());
        $this->assertSame(45500, $this->balances()['posted']);
        $discrepancy->refresh();
        $this->assertSame([DiscrepancyStatus::Resolved, $row->id], [$discrepancy->status, $discrepancy->correction_entry_id]);

        $this->runReconciliation();

        $this->assertDatabaseCount('discrepancies', 1);
    }

    public function test_a_discrepancy_can_be_corrected_only_once(): void
    {
        $this->atProvider['inbound'] = [$this->inbound('lost', 2500)];
        $this->runReconciliation();
        $this->resolve(Discrepancy::sole(), '25', '0', 'Webhook lost.');

        $this->resolve(Discrepancy::sole(), '25', '0', 'Again.')->assertSessionHasErrors('note');

        $this->assertSame(2500, $this->balances()['posted']);
    }

    public function test_a_late_event_for_a_corrected_movement_does_not_count_the_money_twice(): void
    {
        $this->atProvider['inbound'] = [$this->inbound('lost', 2500)];
        $this->runReconciliation();
        $this->resolve(Discrepancy::sole(), '25', '0', 'Webhook lost.');

        $event = $this->deliver(NormalizedEventType::DepositReceived, 'lost', 2500, 'increase');

        $this->assertSame(EventOutcome::Error, $event->outcome);
        $this->assertStringContainsString('corrected by ops', $event->error);
        $this->assertSame(2500, $this->balances()['posted']);
    }

    #[TestWith(['-0.50', -50])]
    #[TestWith(['0', 0])]
    #[TestWith(['12.3', 1230])]
    public function test_a_correction_takes_signed_dollar_amounts(string $typed, int $cents): void
    {
        $this->atProvider['inbound'] = [$this->inbound('lost', 2500)];
        $this->runReconciliation();

        $this->resolve(Discrepancy::sole(), $typed, $typed, 'x');

        $row = LedgerEntry::sole();
        $this->assertSame([$cents, $cents], [$row->amount_cents, $row->hold_cents]);
    }

    #[TestWith(['amount', 'abc'])]
    #[TestWith(['hold', '1.234'])]
    #[TestWith(['note', ''])]
    public function test_rejects_a_correction_with_invalid_input(string $field, string $value): void
    {
        $this->atProvider['inbound'] = [$this->inbound('lost', 2500)];
        $this->runReconciliation();

        $response = $this->actingAs($this->reviewer)->post(
            route('ops.discrepancies.resolve', Discrepancy::sole()),
            [$field => $value] + ['amount' => '25', 'hold' => '0', 'note' => 'x'],
        );

        $response->assertSessionHasErrors($field);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_forbids_an_owner(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))
            ->post(route('ops.reconciliation.run'))
            ->assertForbidden();

        $this->assertDatabaseCount('external_records', 0);
    }

    public function test_the_owner_sees_the_correction_with_its_reviewer(): void
    {
        $this->account->owner->forceFill(['role' => UserRole::Owner])->save();
        $this->atProvider['inbound'] = [$this->inbound('lost', 2500)];
        $this->runReconciliation();
        $this->resolve(Discrepancy::sole(), '25', '0', 'Webhook lost.');

        $this->actingAs($this->account->owner)->get(route('owner.dashboard'))
            ->assertSeeTextInOrder(['Corrections', 'Omar Ops', 'Webhook lost.']);
    }

    public function test_the_demo_seeder_gives_one_missing_and_one_mismatched_record(): void
    {
        $this->seed(DiscrepancyDemoSeeder::class);
        $this->seed(DiscrepancyDemoSeeder::class);

        $this->runReconciliation();

        $this->assertEqualsCanonicalizing(
            [DiscrepancyType::MissingHere, DiscrepancyType::AmountDiffers],
            Discrepancy::pluck('type')->all(),
        );
        $this->assertSame(1, Transaction::count());
        $this->assertSame(2, ExternalRecord::count());
        $this->actingAs($this->reviewer)->get(route('ops.reconciliation.index'))
            ->assertOk()->assertSeeText('Missing here')->assertSeeText('Amount differs');
    }

    private function runReconciliation(): TestResponse
    {
        return $this->actingAs($this->reviewer)->post(route('ops.reconciliation.run'));
    }

    private function resolve(Discrepancy $discrepancy, string $amount, string $hold, string $note): TestResponse
    {
        return $this->actingAs($this->reviewer)->post(route('ops.discrepancies.resolve', $discrepancy), compact('amount', 'hold', 'note'));
    }

    private function deliver(NormalizedEventType $type, string $reference, int $amount, string $provider = 'lithic'): ProviderEvent
    {
        return app(ProcessProviderEvent::class)->handle(new NormalizedEvent(
            $provider, "{$reference}-{$type->value}", 'x', '{}', $type, $reference, $amount, $this->account->id,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function inbound(string $id, int $amount): array
    {
        return ['id' => $id, 'amount' => $amount, 'status' => 'accepted', 'direction' => 'credit', 'created_at' => '2026-03-09T12:00:00Z'];
    }

    /**
     * @param  list<array{string, int}>  $items
     * @return array<string, mixed>
     */
    private function cardTransaction(string $token, string $status, array $items): array
    {
        return [
            'token' => $token,
            'status' => $status,
            'created' => '2026-03-09T12:00:00Z',
            'events' => array_map(fn (array $item): array => [
                'type' => $item[0], 'result' => 'APPROVED', 'amounts' => ['cardholder' => ['amount' => $item[1]]],
            ], $items),
        ];
    }

    /**
     * @return array{posted: int, holds: int, pending_deposits: int, available: int}
     */
    private function balances(): array
    {
        return (new LedgerService)->balances($this->account, now());
    }
}
