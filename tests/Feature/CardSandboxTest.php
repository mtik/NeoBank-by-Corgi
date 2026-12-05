<?php

namespace Tests\Feature;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class CardSandboxTest extends TestCase
{
    use RefreshDatabase;

    private BusinessAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.lithic.key' => 'test-key',
            'services.lithic.base_url' => 'https://lithic.test/v1',
            'services.lithic.webhook_secret' => null,
        ]);
        Http::preventStrayRequests();
        Sleep::fake();
        $this->account = BusinessAccount::factory()->create(['card_token' => 'card_1', 'card_last_four' => '1111']);
        $this->account->ledgerEntries()->create(['kind' => 'DEPOSIT', 'amount_cents' => 50000, 'idempotency_key' => 'd']);
    }

    public function test_creates_the_virtual_card_and_keeps_only_its_token_and_last_four(): void
    {
        $this->account->update(['card_token' => null, 'card_last_four' => null]);
        Http::fake(['lithic.test/v1/cards' => Http::response(['token' => 'card_new', 'last_four' => '4242', 'pan' => '4111111111114242'])]);

        $this->actingAsOps()->post(route('ops.card.store'))->assertSessionHas('status');

        $this->assertSame(['card_new', '4242'], [$this->account->fresh()->card_token, $this->account->fresh()->card_last_four]);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'test-key') && $request['type'] === 'VIRTUAL');
    }

    public function test_does_not_create_a_second_card(): void
    {
        $this->actingAsOps()->post(route('ops.card.store'))->assertSessionHasErrors('provider');

        Http::assertNothingSent();
    }

    public function test_authorises_on_the_card_and_waits_for_the_event(): void
    {
        $event = $this->event('msg_1', 'purchase', 'AUTHORIZATION', 8000);
        Http::fake([
            'lithic.test/v1/cards/card_1' => Http::response(['pan' => '4111111111111111']),
            'lithic.test/v1/simulate/authorize' => Http::response(['token' => 'purchase'], 201),
            // The events list lags behind the simulation.
            'lithic.test/v1/events*' => Http::sequence()->push(['data' => []])->push(['data' => [$event]]),
        ]);

        $this->actingAsOps()->post(route('ops.card.authorize'), ['amount' => '80'])->assertSessionHas('status');

        $this->assertDatabaseHas('ledger_entries', ['kind' => 'CARD_HOLD', 'hold_cents' => 8000]);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://lithic.test/v1/simulate/authorize'
            && $request['amount'] === 8000 && $request['pan'] === '4111111111111111');
        Sleep::assertSleptTimes(1);
    }

    public function test_declines_an_authorisation_above_the_available_balance(): void
    {
        $response = $this->actingAsOps()->post(route('ops.card.authorize'), ['amount' => '500.01']);

        $response->assertSessionHasErrors('amount');
        Http::assertNothingSent();
    }

    public function test_clears_an_authorised_purchase_for_the_given_amount(): void
    {
        $purchase = $this->purchase(TransactionStatus::Authorized);
        Http::fake([
            'lithic.test/v1/simulate/clearing' => Http::response([], 201),
            'lithic.test/v1/events*' => Http::response(['data' => []]),
        ]);

        $response = $this->actingAsOps()->post(route('ops.card.clear'), ['transaction_id' => $purchase->id, 'amount' => '65']);

        $response->assertSessionHas('status', fn (string $status) => str_contains($status, 'No event yet'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://lithic.test/v1/simulate/clearing'
            && $request['token'] === 'purchase' && $request['amount'] === 6500);
    }

    public function test_cannot_clear_a_purchase_that_is_not_authorised(): void
    {
        $purchase = $this->purchase(TransactionStatus::Settled);

        $response = $this->actingAsOps()->post(route('ops.card.clear'), ['transaction_id' => $purchase->id, 'amount' => '65']);

        $response->assertSessionHasErrors('transaction_id');
        Http::assertNothingSent();
    }

    public function test_simulates_a_refund_to_the_card(): void
    {
        config(['services.lithic.webhook_secret' => 'whsec_eA==']);
        Http::fake([
            'lithic.test/v1/cards/card_1' => Http::response(['pan' => '4111111111111111']),
            'lithic.test/v1/simulate/return' => Http::response(['token' => 'refund'], 201),
        ]);

        $this->actingAsOps()->post(route('ops.card.refund'), ['amount' => '65'])->assertSessionHas('status');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://lithic.test/v1/simulate/return' && $request['amount'] === 6500);
        Http::assertSentCount(2);
    }

    public function test_forbids_an_owner(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))
            ->post(route('ops.card.authorize'), ['amount' => '1'])
            ->assertForbidden();
    }

    private function actingAsOps(): static
    {
        return $this->actingAs(User::factory()->create(['role' => UserRole::Ops]));
    }

    private function purchase(TransactionStatus $status): Transaction
    {
        return $this->account->transactions()->create([
            'type' => TransactionType::CardPurchase,
            'status' => $status,
            'amount_cents' => 8000,
            'provider' => 'lithic',
            'provider_reference' => 'purchase',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function event(string $id, string $token, string $type, int $amount): array
    {
        return [
            'token' => $id,
            'event_type' => 'card_transaction.updated',
            'created' => '2026-03-09T12:00:00Z',
            'payload' => [
                'event_type' => 'card_transaction.updated',
                'token' => $token,
                'card_token' => 'card_1',
                'events' => [['type' => $type, 'result' => 'APPROVED', 'amounts' => ['cardholder' => ['amount' => $amount]]]],
            ],
        ];
    }
}
