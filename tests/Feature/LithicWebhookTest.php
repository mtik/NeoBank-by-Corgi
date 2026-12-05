<?php

namespace Tests\Feature;

use App\Enums\EventOutcome;
use App\Enums\LedgerKind;
use App\Enums\NormalizedEventType;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\LedgerEntry;
use App\Models\ProviderEvent;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\NormalizedEvent;
use App\Services\ProcessProviderEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LithicWebhookTest extends TestCase
{
    use RefreshDatabase;

    // A made-up test key, in the provider's "whsec_<base64>" form.
    private const SECRET = 'whsec_dGVzdC1saXRoaWMtc2lnbmluZy1rZXk=';

    private BusinessAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.lithic.webhook_secret' => self::SECRET]);
        $this->account = BusinessAccount::factory()
            ->for(User::factory()->state(['role' => UserRole::Owner]), 'owner')
            ->create(['card_token' => 'card_1']);
    }

    public function test_authorisation_clearing_and_return_follow_the_scenario(): void
    {
        $this->deposit(50000);

        $this->deliver('msg_1', 'purchase', [['AUTHORIZATION', 8000]])->assertOk();
        $this->assertSame(['posted' => 50000, 'holds' => 8000, 'pending_deposits' => 0, 'available' => 42000], $this->balances());

        // The body is a snapshot of the whole transaction. Only the newest item is new.
        $this->deliver('msg_2', 'purchase', [['AUTHORIZATION', 8000], ['CLEARING', 6500]])->assertOk();
        $this->assertSame(['posted' => 43500, 'holds' => 0, 'pending_deposits' => 0, 'available' => 43500], $this->balances());

        // The refund is a separate transaction with no link to the purchase (A3).
        $this->deliver('msg_3', 'refund', [['RETURN', -6500]])->assertOk();
        $this->assertSame(['posted' => 50000, 'holds' => 0, 'pending_deposits' => 0, 'available' => 50000], $this->balances());
        $this->assertSame('lithic:refund:CARD_REVERSAL', LedgerEntry::where('kind', LedgerKind::CardReversal)->sole()->idempotency_key);
    }

    public function test_the_same_settlement_webhook_twice_charges_once(): void
    {
        $this->deliver('msg_1', 'purchase', [['AUTHORIZATION', 8000]]);
        $this->deliver('msg_2', 'purchase', [['AUTHORIZATION', 8000], ['CLEARING', 6500]]);

        $this->deliver('msg_2', 'purchase', [['AUTHORIZATION', 8000], ['CLEARING', 6500]])->assertOk();

        $this->assertSame(1, LedgerEntry::where('kind', LedgerKind::CardSettlement)->count());
        $this->assertSame(EventOutcome::Duplicate, ProviderEvent::where('event_id', 'msg_2')->sole()->outcome);
    }

    public function test_a_refund_on_the_purchase_itself_is_linked_to_it(): void
    {
        $this->deliver('msg_1', 'purchase', [['AUTHORIZATION', 8000]]);
        $this->deliver('msg_2', 'purchase', [['AUTHORIZATION', 8000], ['CLEARING', 6500]]);

        $this->deliver('msg_3', 'purchase', [['AUTHORIZATION', 8000], ['CLEARING', 6500], ['RETURN', -6500]])->assertOk();

        $this->assertSame(1, LedgerEntry::where('kind', LedgerKind::CardReversal)->count());
    }

    #[TestWith(['card_1', 'AUTHORIZATION', 'DECLINED'])]
    #[TestWith(['card_1', 'AUTHORIZATION_REVERSAL', 'APPROVED'])]
    #[TestWith(['someone_elses_card', 'AUTHORIZATION', 'APPROVED'])]
    public function test_ignores_declined_unsupported_and_unknown_card_events(string $card, string $type, string $result): void
    {
        $this->deliver('msg_1', 'purchase', [[$type, 8000, $result]], $card)->assertOk();

        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertSame(EventOutcome::Ignored, ProviderEvent::sole()->outcome);
    }

    public function test_returns_422_when_a_clearing_arrives_before_its_authorisation(): void
    {
        $this->deliver('msg_2', 'purchase', [['AUTHORIZATION', 8000], ['CLEARING', 6500]])->assertUnprocessable();

        $this->assertSame(EventOutcome::Error, ProviderEvent::sole()->outcome);
    }

    #[TestWith(['whsec_d3Jvbmcta2V5'])]
    #[TestWith([''])]
    public function test_returns_401_for_a_signature_that_does_not_match(string $signedWith): void
    {
        $this->deliver('msg_1', 'purchase', [['AUTHORIZATION', 8000]], signedWith: $signedWith)->assertUnauthorized();

        $this->assertDatabaseCount('provider_events', 0);
    }

    /**
     * @param  list<array{0: string, 1: int, 2?: string}>  $items  type, amount, result
     */
    private function deliver(string $id, string $token, array $items, string $card = 'card_1', string $signedWith = self::SECRET): TestResponse
    {
        $body = json_encode([
            'event_type' => 'card_transaction.updated',
            'token' => $token,
            'card_token' => $card,
            'merchant' => ['descriptor' => 'CORNER CAFE'],
            'events' => array_map(fn (array $item): array => [
                'type' => $item[0],
                'amount' => $item[1],
                'amounts' => ['cardholder' => ['amount' => abs($item[1])]],
                'result' => $item[2] ?? 'APPROVED',
            ], $items),
        ]);
        $timestamp = now()->getTimestamp();
        $key = base64_decode(substr($signedWith, strlen('whsec_')));
        $signature = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));

        return $this->call('POST', route('webhooks.lithic'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_WEBHOOK_ID' => $id,
            'HTTP_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => "v1,{$signature}",
        ], content: $body);
    }

    private function deposit(int $amount): void
    {
        config(['bank.deposit_hold_business_days' => 0]);
        app(ProcessProviderEvent::class)->handle(new NormalizedEvent(
            'increase', 'event_dep', 'x', '{}', NormalizedEventType::DepositReceived, 'dep', $amount, $this->account->id,
        ));
    }

    /**
     * @return array{posted: int, holds: int, pending_deposits: int, available: int}
     */
    private function balances(): array
    {
        return (new LedgerService)->balances($this->account, now());
    }
}
