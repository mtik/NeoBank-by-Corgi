<?php

namespace Tests\Feature;

use App\Enums\LedgerKind;
use App\Enums\TransactionStatus;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\LedgerEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OutboundPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const FORM_KEY = '0b9f7a52-6f55-4f4e-9d0c-111111111111';

    private BusinessAccount $account;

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
        $this->account = BusinessAccount::factory()->for(User::factory()->state(['role' => UserRole::Owner]), 'owner')->create();
        $this->account->ledgerEntries()->create(['kind' => 'DEPOSIT', 'amount_cents' => 50000, 'idempotency_key' => 'd']);
    }

    public function test_submitting_a_payment_holds_the_money_and_sends_the_transfer(): void
    {
        $this->fakeIncrease();

        $response = $this->pay('200.00');

        $response->assertRedirect(route('owner.dashboard'))->assertSessionHas('status');
        $this->assertSame(['posted' => 50000, 'holds' => 20000, 'pending_deposits' => 0, 'available' => 30000], $this->balances());
        $payment = Transaction::sole();
        $this->assertSame(TransactionStatus::Pending, $payment->status);
        $this->assertSame('transfer_out', $payment->provider_reference);
        $this->assertSame('To Bean Supplier (account ending 4321)', $payment->description);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://increase.test/ach_transfers'
            && $request->hasHeader('Idempotency-Key', self::FORM_KEY)
            && $request['account_id'] === 'account_1'
            && $request['amount'] === 20000
            && $request['routing_number'] === '101050001'
            && $request['account_number'] === '987654321');
    }

    public function test_sending_the_same_form_twice_pays_once(): void
    {
        $this->fakeIncrease();
        $this->pay('200');

        $this->pay('200')->assertSessionHas('status');

        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame(30000, $this->balances()['available']);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public function test_declines_a_payment_above_the_available_balance(): void
    {
        $this->fakeIncrease();

        $response = $this->pay('500.01');

        $response->assertSessionHasErrors(['amount' => 'Declined: more than the available balance.']);
        $this->assertDatabaseCount('transactions', 0);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_releases_the_hold_when_the_provider_refuses_the_transfer(): void
    {
        $this->fakeIncrease(Http::response(['title' => 'Invalid routing number'], 400));

        $response = $this->pay('200');

        $response->assertSessionHasErrors('provider');
        $this->assertSame(TransactionStatus::Failed, Transaction::sole()->status);
        $this->assertSame(['posted' => 50000, 'holds' => 0, 'pending_deposits' => 0, 'available' => 50000], $this->balances());
    }

    #[TestWith([500])]
    #[TestWith([null])]
    public function test_keeps_the_hold_when_it_is_unknown_whether_the_transfer_exists(?int $status): void
    {
        $this->fakeIncrease($status === null
            ? fn () => throw new ConnectionException('timed out')
            : Http::response([], $status));

        $response = $this->pay('200');

        $response->assertSessionHasErrors('provider');
        $this->assertSame(TransactionStatus::Pending, Transaction::sole()->status);
        $this->assertSame(30000, $this->balances()['available']);
    }

    #[TestWith(['amount', '0'])]
    #[TestWith(['counterparty_name', ''])]
    #[TestWith(['routing_number', '12345'])]
    #[TestWith(['account_number', 'abc'])]
    #[TestWith(['request_key', 'not-a-uuid'])]
    public function test_rejects_invalid_input(string $field, string $value): void
    {
        $response = $this->pay('1', [$field => $value]);

        $response->assertSessionHasErrors($field);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_forbids_an_ops_user(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Ops]))->get(route('owner.payments.create'))->assertForbidden();
    }

    #[TestWith(['submitted', '2026-03-09T12:00:00Z', TransactionStatus::Completed, 30000, 30000])]
    #[TestWith(['submitted', null, TransactionStatus::Pending, 50000, 30000])]
    #[TestWith(['returned', '2026-03-09T12:00:00Z', TransactionStatus::Returned, 50000, 50000])]
    #[TestWith(['rejected', null, TransactionStatus::Failed, 50000, 50000])]
    #[TestWith(['canceled', null, TransactionStatus::Failed, 50000, 50000])]
    public function test_the_transfer_state_at_the_provider_decides_the_payment_status(
        string $state,
        ?string $settledAt,
        TransactionStatus $expected,
        int $posted,
        int $available,
    ): void {
        $this->fakeIncrease(transfer: ['status' => $state, 'settlement' => $settledAt ? ['settled_at' => $settledAt] : null]);
        $this->pay('200');

        $this->actingAsOps()->post(route('ops.sandbox.fetch'), ['object_id' => 'transfer_out']);

        $this->assertSame($expected, Transaction::sole()->status);
        $this->assertSame($posted, $this->balances()['posted']);
        $this->assertSame($available, $this->balances()['available']);
    }

    public function test_a_returned_payment_shows_a_return_row(): void
    {
        $this->fakeIncrease(transfer: ['status' => 'returned']);
        $this->pay('200');
        $this->actingAsOps()->post(route('ops.sandbox.fetch'), ['object_id' => 'transfer_out']);

        $this->actingAs($this->account->owner)
            ->get(route('owner.transactions.show', Transaction::sole()))
            ->assertSeeTextInOrder(['returned', 'Payment Hold', 'Payment Hold Release', 'Payment Debit', 'Payment Return']);

        $this->assertSame(20000, LedgerEntry::where('kind', LedgerKind::PaymentReturn)->sole()->amount_cents);
    }

    public function test_the_complete_button_settles_the_transfer(): void
    {
        $this->fakeIncrease(transfer: ['status' => 'submitted', 'settlement' => ['settled_at' => '2026-03-09T12:00:00Z']]);
        $this->pay('200');

        $this->actingAsOps()->post(route('ops.payments.complete', Transaction::sole()))->assertSessionHas('status');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://increase.test/simulations/ach_transfers/transfer_out/settle');
        $this->assertSame(TransactionStatus::Completed, Transaction::sole()->status);
    }

    #[TestWith(['pending_submission', 1])]
    #[TestWith(['submitted', 0])]
    public function test_the_return_button_submits_first_when_needed(string $state, int $submits): void
    {
        $this->fakeIncrease(transfer: ['status' => $state]);
        $this->pay('200');

        $this->actingAsOps()->post(route('ops.payments.return', Transaction::sole()))->assertSessionHas('status');

        $this->assertCount($submits, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/transfer_out/submit')));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/transfer_out/return'));
    }

    /**
     * @param  array<string, string>  $overrides
     */
    private function pay(string $amount, array $overrides = []): TestResponse
    {
        return $this->actingAs($this->account->owner)->post(route('owner.payments.store'), $overrides + [
            'amount' => $amount,
            'counterparty_name' => 'Bean Supplier',
            'routing_number' => '101050001',
            'account_number' => '987654321',
            'request_key' => self::FORM_KEY,
        ]);
    }

    private function actingAsOps(): static
    {
        return $this->actingAs(User::factory()->create(['role' => UserRole::Ops]));
    }

    /**
     * @param  array<string, mixed>  $transfer
     */
    private function fakeIncrease(mixed $create = null, array $transfer = []): void
    {
        $transfer += ['id' => 'transfer_out', 'amount' => 20000, 'status' => 'pending_submission', 'settlement' => null];

        Http::fake([
            'increase.test/account_numbers*' => Http::response(['data' => [['id' => 'n', 'account_id' => 'account_1', 'status' => 'active']]]),
            'increase.test/ach_transfers' => $create ?? Http::response($transfer),
            'increase.test/ach_transfers/transfer_out' => Http::response($transfer),
            'increase.test/simulations/ach_transfers/*' => Http::response($transfer),
            'increase.test/events*' => Http::response(['data' => [
                ['id' => 'event_9', 'category' => 'ach_transfer.updated', 'associated_object_id' => 'transfer_out'],
            ]]),
        ]);
    }

    /**
     * @return array{posted: int, holds: int, pending_deposits: int, available: int}
     */
    private function balances(): array
    {
        return (new LedgerService)->balances($this->account, now());
    }
}
