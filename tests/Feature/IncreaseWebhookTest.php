<?php

namespace Tests\Feature;

use App\Enums\EventOutcome;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\DemoClock;
use App\Models\LedgerEntry;
use App\Models\ProviderEvent;
use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class IncreaseWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';

    private BusinessAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-03-09 12:00:00'); // a Monday
        config([
            'services.increase.key' => 'test-key',
            'services.increase.base_url' => 'https://increase.test',
            'services.increase.webhook_secret' => self::SECRET,
            'bank.deposit_hold_business_days' => 2,
        ]);
        Http::preventStrayRequests();

        $this->account = BusinessAccount::factory()->for(User::factory()->state(['role' => UserRole::Owner]), 'owner')->create();
    }

    public function test_a_signed_inbound_transfer_event_shows_as_pending_then_available(): void
    {
        $this->fakeTransfer();

        $response = $this->deliver('event_1', 'inbound_ach_transfer.updated');

        $response->assertOk();
        $this->assertSame(['posted' => 50000, 'holds' => 0, 'pending_deposits' => 50000, 'available' => 0], $this->balances());
        $this->assertSame('increase:transfer_1:DEPOSIT', LedgerEntry::sole()->idempotency_key);
        DemoClock::advanceDays(2);
        $this->assertSame(['posted' => 50000, 'holds' => 0, 'pending_deposits' => 0, 'available' => 50000], $this->balances());
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function test_the_same_webhook_twice_posts_one_deposit(): void
    {
        $this->fakeTransfer();

        $this->deliver('event_1', 'inbound_ach_transfer.updated');
        $this->deliver('event_1', 'inbound_ach_transfer.updated')->assertOk();

        $this->assertDatabaseCount('ledger_entries', 1);
        $this->assertSame(EventOutcome::Duplicate, ProviderEvent::sole()->outcome);
    }

    #[TestWith(['inbound_ach_transfer.created', 'accepted', 'credit'])]
    #[TestWith(['inbound_ach_transfer.updated', 'pending', 'credit'])]
    #[TestWith(['inbound_ach_transfer.updated', 'declined', 'credit'])]
    #[TestWith(['inbound_ach_transfer.updated', 'accepted', 'debit'])]
    public function test_ignores_a_transfer_that_is_not_an_accepted_credit_update(string $category, string $status, string $direction): void
    {
        $this->fakeTransfer(['status' => $status, 'direction' => $direction]);

        $this->deliver('event_1', $category)->assertOk();

        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertSame(EventOutcome::Ignored, ProviderEvent::sole()->outcome);
    }

    public function test_ignores_an_unknown_category_without_calling_the_api(): void
    {
        Http::fake();

        $this->deliver('event_1', 'group.heartbeat')->assertOk();

        $this->assertSame(EventOutcome::Ignored, ProviderEvent::sole()->outcome);
        Http::assertNothingSent();
    }

    public function test_returns_500_and_keeps_the_raw_event_when_the_transfer_cannot_be_read(): void
    {
        Http::fake(['increase.test/inbound_ach_transfers/transfer_1' => Http::response([], 503)]);

        $this->deliver('event_1', 'inbound_ach_transfer.updated')->assertServerError();

        $stored = ProviderEvent::sole();
        $this->assertSame(EventOutcome::Error, $stored->outcome);
        $this->assertStringContainsString('inbound_ach_transfer.updated', $stored->payload);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    #[TestWith(['wrong-secret', 0])]
    #[TestWith([self::SECRET, -301])]
    #[TestWith([self::SECRET, 301])]
    public function test_returns_401_and_stores_nothing_for_a_bad_signature(string $secret, int $clockSkew): void
    {
        $this->deliver('event_1', 'inbound_ach_transfer.updated', $secret, $clockSkew)->assertUnauthorized();

        $this->assertDatabaseCount('provider_events', 0);
    }

    public function test_returns_401_when_no_webhook_secret_is_configured(): void
    {
        config(['services.increase.webhook_secret' => '']);

        $this->deliver('event_1', 'inbound_ach_transfer.updated', '')->assertUnauthorized();

        $this->assertDatabaseCount('provider_events', 0);
    }

    public function test_returns_400_for_a_signed_body_that_is_not_an_event(): void
    {
        $this->postSigned('{"hello":"world"}', self::SECRET, 0)->assertBadRequest();

        $this->assertDatabaseCount('provider_events', 0);
    }

    private function deliver(string $eventId, string $category, string $secret = self::SECRET, int $clockSkew = 0): TestResponse
    {
        return $this->postSigned(json_encode([
            'id' => $eventId,
            'type' => 'event',
            'category' => $category,
            'associated_object_type' => str($category)->before('.')->toString(),
            'associated_object_id' => 'transfer_1',
        ]), $secret, $clockSkew, $eventId);
    }

    private function postSigned(string $body, string $secret, int $clockSkew, string $id = 'event_1'): TestResponse
    {
        $timestamp = now()->timestamp + $clockSkew;
        $signature = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $secret, true));

        return $this->call('POST', route('webhooks.increase'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_WEBHOOK_ID' => $id,
            'HTTP_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => "v1,not-this-one v1,{$signature}",
        ], content: $body);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function fakeTransfer(array $overrides = []): void
    {
        Http::fake(['increase.test/inbound_ach_transfers/transfer_1' => Http::response($overrides + [
            'id' => 'transfer_1',
            'amount' => 50000,
            'status' => 'accepted',
            'direction' => 'credit',
            'originator_company_name' => 'ACME CUSTOMER',
        ])]);
    }

    /**
     * @return array{posted: int, holds: int, pending_deposits: int, available: int}
     */
    private function balances(): array
    {
        return (new LedgerService)->balances($this->account, DemoClock::now());
    }
}
