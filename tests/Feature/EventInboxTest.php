<?php

namespace Tests\Feature;

use App\Enums\EventOutcome;
use App\Enums\LedgerKind;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\LedgerEntry;
use App\Models\ProviderEvent;
use App\Models\User;
use App\Services\Lithic\LithicAdapter;
use App\Services\ReceiveProviderEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EventInboxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        BusinessAccount::factory()->create(['card_token' => 'card_1']);
    }

    public function test_lists_events_with_outcome_error_and_raw_payload(): void
    {
        $this->receive('msg_clear', 'CLEARING', 6500);

        $response = $this->actingAsOps()->get(route('ops.events.index'));

        $response->assertOk()
            ->assertSeeText('msg_clear')
            ->assertSeeText('card_transaction.updated')
            ->assertSeeText('error')
            ->assertSeeText('No card_purchase with reference purchase.')
            ->assertSeeText('"card_token":"card_1"');
    }

    public function test_delivering_a_settled_event_again_is_a_duplicate_and_moves_no_money(): void
    {
        $this->receive('msg_auth', 'AUTHORIZATION', 8000);
        $settlement = $this->receive('msg_clear', 'CLEARING', 6500);
        $rows = LedgerEntry::orderBy('id')->get()->toArray();

        $response = $this->actingAsOps()->post(route('ops.events.redeliver', $settlement));

        $response->assertRedirect(route('ops.events.index'))->assertSessionHas('status', 'Event msg_clear delivered again: duplicate.');
        $this->assertSame(EventOutcome::Duplicate, $settlement->fresh()->outcome);
        $this->assertSame($rows, LedgerEntry::orderBy('id')->get()->toArray());
        $this->assertSame(1, LedgerEntry::where('kind', LedgerKind::CardSettlement)->count());
        $this->assertDatabaseCount('provider_events', 2);
    }

    public function test_delivering_a_failed_event_again_applies_it_once_its_cause_is_gone(): void
    {
        $early = $this->receive('msg_clear', 'CLEARING', 6500);
        $this->receive('msg_auth', 'AUTHORIZATION', 8000);

        $this->actingAsOps()->post(route('ops.events.redeliver', $early));

        $this->assertSame(EventOutcome::Applied, $early->fresh()->outcome);
    }

    public function test_shows_a_message_when_the_provider_cannot_be_read(): void
    {
        config(['services.increase.base_url' => 'https://increase.test']);
        Http::fake(['increase.test/*' => Http::response([], 500)]);
        $event = ProviderEvent::create([
            'provider' => 'increase',
            'event_id' => 'event_1',
            'event_type' => 'ach_transfer.updated',
            'payload' => '{"associated_object_id":"transfer_1"}',
        ]);

        $this->actingAsOps()->post(route('ops.events.redeliver', $event))->assertSessionHasErrors('provider');

        $this->assertSame(EventOutcome::Error, $event->fresh()->outcome);
    }

    public function test_forbids_an_owner(): void
    {
        $event = $this->receive('msg_auth', 'AUTHORIZATION', 8000);

        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))
            ->post(route('ops.events.redeliver', $event))
            ->assertForbidden();

        $this->assertSame(EventOutcome::Applied, $event->fresh()->outcome);
    }

    private function receive(string $eventId, string $type, int $amount): ProviderEvent
    {
        return app(ReceiveProviderEvent::class)->handle(app(LithicAdapter::class), $eventId, 'card_transaction.updated', json_encode([
            'token' => 'purchase',
            'card_token' => 'card_1',
            'events' => [['type' => $type, 'result' => 'APPROVED', 'amounts' => ['cardholder' => ['amount' => $amount]]]],
        ]));
    }

    private function actingAsOps(): static
    {
        return $this->actingAs(User::factory()->create(['role' => UserRole::Ops]));
    }
}
