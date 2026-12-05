<?php

namespace Tests\Feature;

use App\Enums\EventOutcome;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\ProviderEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SandboxConsoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.increase.key' => 'test-key',
            'services.increase.base_url' => 'https://increase.test',
            'services.increase.webhook_secret' => null,
            'services.increase.account_number_id' => null,
        ]);
        Http::preventStrayRequests();
        Sleep::fake();
        BusinessAccount::factory()->create();
    }

    public function test_simulates_a_deposit_and_fetches_its_events_when_no_webhook_is_set_up(): void
    {
        $this->fakeIncrease();

        $response = $this->actingAsOps()->post(route('ops.sandbox.deposit'), ['amount' => '500.00']);

        $response->assertRedirect(route('ops.sandbox.show'))->assertSessionHas('status');
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://increase.test/simulations/inbound_ach_transfers'
            && $request['account_number_id'] === 'number_active'
            && $request['amount'] === 50000);
        $this->assertDatabaseHas('ledger_entries', ['kind' => 'DEPOSIT', 'amount_cents' => 50000]);
        $this->assertDatabaseCount('provider_events', 2);
    }

    public function test_waits_for_events_that_are_not_listed_yet(): void
    {
        $transfer = ['id' => 'transfer_1', 'amount' => 50000, 'status' => 'accepted', 'direction' => 'credit'];
        Http::fake([
            'increase.test/account_numbers*' => Http::response(['data' => [['id' => 'number_active', 'status' => 'active']]]),
            'increase.test/simulations/inbound_ach_transfers' => Http::response($transfer),
            'increase.test/events*' => Http::sequence()
                ->push(['data' => []])
                ->push(['data' => [['id' => 'event_2', 'category' => 'inbound_ach_transfer.updated', 'associated_object_id' => 'transfer_1']]]),
            'increase.test/inbound_ach_transfers/transfer_1' => Http::response($transfer),
        ]);

        $this->actingAsOps()->post(route('ops.sandbox.deposit'), ['amount' => '500']);

        $this->assertDatabaseHas('ledger_entries', ['kind' => 'DEPOSIT']);
        Sleep::assertSleptTimes(1);
    }

    public function test_leaves_the_events_to_the_webhook_when_one_is_set_up(): void
    {
        config(['services.increase.webhook_secret' => 'secret', 'services.increase.account_number_id' => 'number_configured']);
        $this->fakeIncrease();

        $this->actingAsOps()->post(route('ops.sandbox.deposit'), ['amount' => '12.34']);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['account_number_id'] === 'number_configured' && $request['amount'] === 1234);
        $this->assertDatabaseCount('provider_events', 0);
    }

    public function test_fetching_again_does_not_redeliver_handled_events(): void
    {
        $this->fakeIncrease();
        $this->actingAsOps()->post(route('ops.sandbox.deposit'), ['amount' => '500']);

        $this->actingAsOps()->post(route('ops.sandbox.fetch'), ['object_id' => 'transfer_1']);

        $this->assertDatabaseCount('ledger_entries', 1);
        $this->assertSame(0, ProviderEvent::where('outcome', EventOutcome::Duplicate)->count());
    }

    #[TestWith([''])]
    #[TestWith(['0'])]
    #[TestWith(['-5'])]
    #[TestWith(['1.234'])]
    #[TestWith(['1,000'])]
    public function test_rejects_an_amount_that_is_not_positive_dollars_and_cents(string $amount): void
    {
        $response = $this->actingAsOps()->post(route('ops.sandbox.deposit'), ['amount' => $amount]);

        $response->assertSessionHasErrors('amount');
        Http::assertNothingSent();
    }

    public function test_shows_a_message_when_the_provider_refuses(): void
    {
        Http::fake(['increase.test/*' => Http::response(['title' => 'nope'], 401)]);

        $response = $this->actingAsOps()->post(route('ops.sandbox.deposit'), ['amount' => '5']);

        $response->assertSessionHasErrors('provider');
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_forbids_an_owner(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner]);

        $this->actingAs($owner)->post(route('ops.sandbox.deposit'), ['amount' => '5'])->assertForbidden();

        Http::assertNothingSent();
    }

    private function actingAsOps(): static
    {
        return $this->actingAs(User::factory()->create(['role' => UserRole::Ops]));
    }

    private function fakeIncrease(): void
    {
        $transfer = ['id' => 'transfer_1', 'amount' => 50000, 'status' => 'accepted', 'direction' => 'credit'];

        Http::fake([
            'increase.test/account_numbers*' => Http::response(['data' => [
                ['id' => 'number_closed', 'status' => 'canceled'],
                ['id' => 'number_active', 'status' => 'active'],
            ]]),
            'increase.test/simulations/inbound_ach_transfers' => Http::response($transfer),
            'increase.test/events*' => Http::response(['data' => [
                ['id' => 'event_2', 'category' => 'inbound_ach_transfer.updated', 'associated_object_id' => 'transfer_1'],
                ['id' => 'event_1', 'category' => 'inbound_ach_transfer.created', 'associated_object_id' => 'transfer_1'],
            ]]),
            'increase.test/inbound_ach_transfers/transfer_1' => Http::response($transfer),
        ]);
    }
}
