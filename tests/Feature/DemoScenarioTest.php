<?php

namespace Tests\Feature;

use App\Enums\EventOutcome;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\BusinessAccount;
use App\Models\LedgerEntry;
use App\Models\ProviderEvent;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * The whole brief scenario (docs/PLAN.md section 4), with both providers faked.
 */
class DemoScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE_HEAD = ['Step', 'New ledger rows', 'Posted', 'Holds', 'Available'];

    /** @var list<array<string, mixed>> */
    private array $cardEvents = [];

    private int $purchases = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-03-06 12:00:00'); // a Friday
        config([
            'services.increase.base_url' => 'https://increase.test',
            'services.increase.webhook_secret' => null,
            'services.increase.account_number_id' => null,
            'services.lithic.base_url' => 'https://lithic.test/v1',
            'services.lithic.webhook_secret' => null,
            'bank.deposit_hold_business_days' => 2,
        ]);
        Sleep::fake();
        $this->fakeProviders();
        BusinessAccount::factory()->create();
    }

    public function test_runs_every_row_of_the_scenario_table(): void
    {
        $this->artisan('demo:scenario')
            ->expectsTable(self::TABLE_HEAD, $this->expectedTable())
            ->assertSuccessful();

        $this->assertSame(
            [
                ['DEPOSIT', 50000, 0],
                ['CARD_HOLD', 0, 8000],
                ['CARD_HOLD_RELEASE', 0, -8000],
                ['CARD_SETTLEMENT', -6500, 0],
                ['CARD_REVERSAL', 6500, 0],
            ],
            LedgerEntry::orderBy('id')->get()->map(fn (LedgerEntry $row): array => [$row->kind->value, $row->amount_cents, $row->hold_cents])->all(),
        );
        $this->assertSame(1, ProviderEvent::where('outcome', EventOutcome::Duplicate)->count());
        $this->assertSame(TransactionStatus::Reversed, Transaction::where('type', TransactionType::CardPurchase)->sole()->status);
    }

    public function test_a_second_run_gives_the_same_table_without_a_new_deposit(): void
    {
        $this->artisan('demo:scenario')->assertSuccessful();

        $this->artisan('demo:scenario')
            ->expectsTable(self::TABLE_HEAD, $this->expectedTable())
            ->assertSuccessful();

        $this->assertSame(1, LedgerEntry::where('kind', 'DEPOSIT')->count());
        $this->assertSame(2, LedgerEntry::where('kind', 'CARD_REVERSAL')->count());
    }

    public function test_fails_when_an_event_never_arrives(): void
    {
        config(['services.lithic.webhook_secret' => 'whsec_eA==']); // so it waits for a webhook that will not come

        $this->artisan('demo:scenario')
            ->expectsOutputToContain('No ledger row appeared')
            ->assertFailed();
    }

    /**
     * @return list<list<string>>
     */
    private function expectedTable(): array
    {
        return [
            ['Start', '-', '$500.00', '$0.00', '$500.00'],
            ['Card authorisation $80', 'CARD_HOLD hold +80.00', '$500.00', '$80.00', '$420.00'],
            ['Settles for $65 (two days later)', 'CARD_HOLD_RELEASE hold -80.00, CARD_SETTLEMENT amount -65.00', '$435.00', '$0.00', '$435.00'],
            ['Merchant reverses the charge', 'CARD_REVERSAL amount +65.00', '$500.00', '$0.00', '$500.00'],
            ['Same settlement event again', 'none (event marked duplicate)', '$500.00', '$0.00', '$500.00'],
        ];
    }

    private function fakeProviders(): void
    {
        $deposit = ['id' => 'transfer_1', 'amount' => 50000, 'status' => 'accepted', 'direction' => 'credit'];

        Http::preventStrayRequests();
        Http::fake([
            'increase.test/account_numbers*' => Http::response(['data' => [['id' => 'n', 'account_id' => 'a', 'status' => 'active']]]),
            'increase.test/simulations/inbound_ach_transfers' => Http::response($deposit),
            'increase.test/events*' => Http::response(['data' => [
                ['id' => 'event_1', 'category' => 'inbound_ach_transfer.updated', 'associated_object_id' => 'transfer_1'],
            ]]),
            'increase.test/inbound_ach_transfers/transfer_1' => Http::response($deposit),
            'lithic.test/v1/cards' => Http::response(['token' => 'card_1', 'last_four' => '1111']),
            'lithic.test/v1/cards/card_1' => Http::response(['pan' => '4111111111111111']),
            'lithic.test/v1/simulate/authorize' => function () {
                $token = 'purchase_'.++$this->purchases;
                $this->cardEvent($token, [['AUTHORIZATION', 8000]]);

                return Http::response(['token' => $token], 201);
            },
            'lithic.test/v1/simulate/clearing' => function () {
                $this->cardEvent('purchase_'.$this->purchases, [['AUTHORIZATION', 8000], ['CLEARING', 6500]]);

                return Http::response([], 201);
            },
            'lithic.test/v1/simulate/return' => function () {
                $token = 'refund_'.$this->purchases;
                $this->cardEvent($token, [['RETURN', 6500]]);

                return Http::response(['token' => $token], 201);
            },
            'lithic.test/v1/events*' => fn () => Http::response(['data' => $this->cardEvents]),
        ]);
    }

    /**
     * @param  list<array{string, int}>  $items
     */
    private function cardEvent(string $token, array $items): void
    {
        $number = count($this->cardEvents) + 1;
        $this->cardEvents[] = [
            'token' => "msg_{$number}",
            'event_type' => 'card_transaction.updated',
            'created' => sprintf('2026-03-06T12:00:%02dZ', $number),
            'payload' => [
                'token' => $token,
                'card_token' => 'card_1',
                'events' => array_map(fn (array $item): array => [
                    'type' => $item[0], 'result' => 'APPROVED', 'amounts' => ['cardholder' => ['amount' => $item[1]]],
                ], $items),
            ],
        ];
    }
}
