<?php

namespace Tests\Feature;

use App\Enums\EventOutcome;
use App\Enums\LedgerKind;
use App\Enums\NormalizedEventType;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\BusinessAccount;
use App\Models\LedgerEntry;
use App\Models\ProviderEvent;
use App\Models\Transaction;
use App\Services\LedgerService;
use App\Services\NormalizedEvent;
use App\Services\ProcessProviderEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ProcessProviderEventTest extends TestCase
{
    use RefreshDatabase;

    private BusinessAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        // A Friday, so the deposit hold has a weekend to skip.
        $this->travelTo('2026-03-06 12:00:00');
        config(['bank.deposit_hold_business_days' => 2]);
    }

    public function test_the_same_settlement_event_delivered_twice_posts_once_and_is_marked_duplicate(): void
    {
        $this->authorizeAndClear();
        $before = $this->balances();

        $second = $this->deliver('evt_clear', NormalizedEventType::CardCleared, 'card_tx', 6500);

        $this->assertSame(EventOutcome::Duplicate, $second->outcome);
        $this->assertSame(1, $this->entries(LedgerKind::CardSettlement));
        $this->assertSame(1, ProviderEvent::where('outcome', EventOutcome::Duplicate)->count());
        $this->assertSame($before, $this->balances());
    }

    public function test_the_same_settlement_under_a_new_event_id_posts_once_and_is_marked_duplicate(): void
    {
        $this->authorizeAndClear();

        $second = $this->deliver('evt_clear_again', NormalizedEventType::CardCleared, 'card_tx', 6500);

        $this->assertSame(EventOutcome::Duplicate, $second->outcome);
        $this->assertSame(1, $this->entries(LedgerKind::CardSettlement));
        $this->assertSame(1, $this->entries(LedgerKind::CardHoldRelease));
        $this->assertDatabaseCount('provider_events', 3);
    }

    public function test_the_same_effect_with_a_different_amount_is_an_error_and_not_a_duplicate(): void
    {
        $this->authorizeAndClear();

        $second = $this->deliver('evt_other', NormalizedEventType::CardCleared, 'card_tx', 1000);

        $this->assertSame(EventOutcome::Error, $second->outcome);
        $this->assertStringContainsString('different amount', $second->error);
        $this->assertSame(1, $this->entries(LedgerKind::CardSettlement));
    }

    public function test_the_raw_payload_is_stored_exactly_as_received(): void
    {
        $payload = '{"b": 1,   "a": "é"}';

        $stored = $this->deliver('evt_1', null, null, 0, payload: $payload);

        $this->assertSame($payload, $stored->fresh()->payload);
        $this->assertSame(EventOutcome::Ignored, $stored->outcome);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_card_events_follow_the_scenario_rows_and_balances(): void
    {
        $this->deposit();
        $this->travelTo('2026-03-11 12:00:00');

        $this->deliver('evt_auth', NormalizedEventType::CardAuthorized, 'card_tx', 8000);
        $this->assertSame(['posted' => 50000, 'holds' => 8000, 'pending_deposits' => 0, 'available' => 42000], $this->balances());

        $this->deliver('evt_clear', NormalizedEventType::CardCleared, 'card_tx', 6500);
        $this->assertSame(['posted' => 43500, 'holds' => 0, 'pending_deposits' => 0, 'available' => 43500], $this->balances());

        // The provider gives the refund its own reference and no link to the purchase (A3).
        $reversal = $this->deliver('evt_return', NormalizedEventType::CardReversed, 'return_tx', 6500);

        $this->assertSame(EventOutcome::Applied, $reversal->outcome);
        $this->assertSame(['posted' => 50000, 'holds' => 0, 'pending_deposits' => 0, 'available' => 50000], $this->balances());
        $purchase = Transaction::where('type', TransactionType::CardPurchase)->sole();
        $this->assertSame(TransactionStatus::Reversed, $purchase->status);
        $this->assertSame(
            [LedgerKind::CardHold, LedgerKind::CardHoldRelease, LedgerKind::CardSettlement, LedgerKind::CardReversal],
            $purchase->ledgerEntries()->orderBy('id')->get()->pluck('kind')->all(),
        );
        $this->assertSame(
            LedgerEntry::where('kind', LedgerKind::CardSettlement)->sole()->id,
            LedgerEntry::where('kind', LedgerKind::CardReversal)->sole()->reverses_entry_id,
        );
    }

    public function test_a_deposit_becomes_spendable_two_business_days_later(): void
    {
        $this->deposit();

        $row = LedgerEntry::sole();
        $this->assertSame('2026-03-10 12:00:00', $row->available_at->toDateTimeString());
        $this->assertSame(['posted' => 50000, 'holds' => 0, 'pending_deposits' => 50000, 'available' => 0], $this->balances());
        $this->assertSame(TransactionStatus::Received, $row->transaction->status);
    }

    public function test_an_event_that_arrived_too_early_is_an_error_and_applies_when_delivered_again(): void
    {
        $early = $this->deliver('evt_clear', NormalizedEventType::CardCleared, 'card_tx', 6500);
        $this->assertSame(EventOutcome::Error, $early->outcome);
        $this->assertDatabaseCount('ledger_entries', 0);

        $this->deliver('evt_auth', NormalizedEventType::CardAuthorized, 'card_tx', 8000);
        $again = $this->deliver('evt_clear', NormalizedEventType::CardCleared, 'card_tx', 6500);

        $this->assertSame(EventOutcome::Applied, $again->outcome);
        $this->assertNull($again->error);
        $this->assertSame(1, $this->entries(LedgerKind::CardSettlement));
    }

    public function test_a_reversal_that_matches_two_purchases_is_left_for_ops(): void
    {
        $this->authorizeAndClear('card_tx_1', 'a');
        $this->authorizeAndClear('card_tx_2', 'b');

        $reversal = $this->deliver('evt_return', NormalizedEventType::CardReversed, 'return_tx', 6500);

        $this->assertSame(EventOutcome::Error, $reversal->outcome);
        $this->assertStringContainsString('2 settled purchases', $reversal->error);
        $this->assertSame(0, $this->entries(LedgerKind::CardReversal));
    }

    public function test_a_reversal_that_names_the_original_is_matched_to_it(): void
    {
        $this->authorizeAndClear('card_tx_1', 'a');
        $this->authorizeAndClear('card_tx_2', 'b');

        $this->deliver('evt_return', NormalizedEventType::CardReversed, 'return_tx', 6500, original: 'card_tx_2');

        $this->assertSame(TransactionStatus::Settled, Transaction::where('provider_reference', 'card_tx_1')->sole()->status);
        $this->assertSame(TransactionStatus::Reversed, Transaction::where('provider_reference', 'card_tx_2')->sole()->status);
    }

    #[TestWith([1000, null])]
    #[TestWith([1000, 'card_tx'])]
    #[TestWith([6500, 'unknown_tx'])]
    public function test_a_reversal_without_a_full_amount_match_is_an_error(int $amount, ?string $original): void
    {
        $this->authorizeAndClear();

        $reversal = $this->deliver('evt_return', NormalizedEventType::CardReversed, 'return_tx', $amount, original: $original);

        $this->assertSame(EventOutcome::Error, $reversal->outcome);
        $this->assertSame(0, $this->entries(LedgerKind::CardReversal));
    }

    public function test_a_purchase_cannot_be_reversed_twice(): void
    {
        $this->authorizeAndClear();
        $this->deliver('evt_return', NormalizedEventType::CardReversed, 'return_tx', 6500);

        $second = $this->deliver('evt_return_2', NormalizedEventType::CardReversed, 'return_tx_2', 6500, original: 'card_tx');

        $this->assertSame(EventOutcome::Error, $second->outcome);
        $this->assertSame(1, $this->entries(LedgerKind::CardReversal));
    }

    public function test_a_completed_payment_releases_the_hold_and_posts_the_debit(): void
    {
        $this->pendingPayment(20000);

        $this->deliver('evt_done', NormalizedEventType::PaymentCompleted, 'ach_out', 20000);

        $this->assertSame(['posted' => -20000, 'holds' => 0, 'pending_deposits' => 0, 'available' => -20000], $this->balances());
        $this->assertSame(TransactionStatus::Completed, Transaction::sole()->status);
    }

    public function test_a_payment_returned_after_completion_gives_the_money_back(): void
    {
        $this->pendingPayment(20000);
        $this->deliver('evt_done', NormalizedEventType::PaymentCompleted, 'ach_out', 20000);

        $this->deliver('evt_returned', NormalizedEventType::PaymentReturned, 'ach_out', 20000);

        $this->assertSame(['posted' => 0, 'holds' => 0, 'pending_deposits' => 0, 'available' => 0], $this->balances());
        $this->assertSame(1, $this->entries(LedgerKind::PaymentReturn));
        $this->assertSame(TransactionStatus::Returned, Transaction::sole()->status);
    }

    public function test_a_payment_returned_before_completion_shows_the_debit_and_the_return(): void
    {
        $this->pendingPayment(20000);

        $this->deliver('evt_returned', NormalizedEventType::PaymentReturned, 'ach_out', 20000);
        $late = $this->deliver('evt_done', NormalizedEventType::PaymentCompleted, 'ach_out', 20000);

        $this->assertSame(EventOutcome::Duplicate, $late->outcome);
        $this->assertSame(['posted' => 0, 'holds' => 0, 'pending_deposits' => 0, 'available' => 0], $this->balances());
        $this->assertSame(1, $this->entries(LedgerKind::PaymentDebit));
        $this->assertSame(1, $this->entries(LedgerKind::PaymentReturn));
        $this->assertSame(TransactionStatus::Returned, Transaction::sole()->status);
    }

    public function test_a_payment_event_with_the_wrong_amount_is_an_error(): void
    {
        $this->pendingPayment(20000);

        $event = $this->deliver('evt_done', NormalizedEventType::PaymentCompleted, 'ach_out', 100);

        $this->assertSame(EventOutcome::Error, $event->outcome);
        $this->assertSame(0, $this->entries(LedgerKind::PaymentDebit));
    }

    #[TestWith([null, 100])]
    #[TestWith(['dep', 0])]
    #[TestWith(['dep', -100])]
    public function test_a_money_event_without_a_reference_or_a_positive_amount_is_an_error(?string $reference, int $amount): void
    {
        $event = $this->deliver('evt_1', NormalizedEventType::DepositReceived, $reference, $amount);

        $this->assertSame(EventOutcome::Error, $event->outcome);
        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    private function deliver(
        string $eventId,
        ?NormalizedEventType $type,
        ?string $reference,
        int $amount,
        ?string $original = null,
        string $payload = '{}',
    ): ProviderEvent {
        return app(ProcessProviderEvent::class)->handle(new NormalizedEvent(
            provider: 'sandbox',
            eventId: $eventId,
            eventType: 'raw.type',
            payload: $payload,
            type: $type,
            reference: $reference,
            amountCents: $amount,
            businessAccountId: $this->account()->id,
            originalReference: $original,
        ));
    }

    private function account(): BusinessAccount
    {
        return $this->account ??= BusinessAccount::factory()->create();
    }

    private function deposit(): void
    {
        $this->deliver('evt_dep', NormalizedEventType::DepositReceived, 'ach_in', 50000);
    }

    private function authorizeAndClear(string $reference = 'card_tx', string $suffix = ''): void
    {
        $this->deliver('evt_auth'.$suffix, NormalizedEventType::CardAuthorized, $reference, 8000);
        $this->deliver('evt_clear'.$suffix, NormalizedEventType::CardCleared, $reference, 6500);
    }

    // What the payment form (T09) will leave behind before the provider reports back.
    private function pendingPayment(int $amount): void
    {
        $transaction = $this->account()->transactions()->create([
            'type' => TransactionType::OutboundPayment,
            'status' => TransactionStatus::Pending,
            'amount_cents' => $amount,
            'provider' => 'sandbox',
            'provider_reference' => 'ach_out',
        ]);
        $this->account()->ledgerEntries()->create([
            'transaction_id' => $transaction->id,
            'kind' => LedgerKind::PaymentHold,
            'hold_cents' => $amount,
            'idempotency_key' => 'payment-hold-1',
        ]);
    }

    /**
     * @return array{posted: int, holds: int, pending_deposits: int, available: int}
     */
    private function balances(): array
    {
        return (new LedgerService)->balances($this->account(), now());
    }

    private function entries(LedgerKind $kind): int
    {
        return LedgerEntry::where('kind', $kind)->count();
    }
}
