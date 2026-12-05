<?php

namespace Tests\Feature;

use App\Enums\LedgerKind;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\LedgerEntry;
use App\Models\ProviderEvent;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_creates_one_business_one_owner_and_one_ops_user(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(1, BusinessAccount::count());
        $this->assertSame(1, User::where('role', UserRole::Owner)->count());
        $this->assertSame(1, User::where('role', UserRole::Ops)->count());
        $this->assertSame(UserRole::Owner, BusinessAccount::sole()->owner->role);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_a_ledger_idempotency_key_can_be_used_only_once(): void
    {
        $account = BusinessAccount::factory()->create();
        $row = [
            'business_account_id' => $account->id,
            'kind' => LedgerKind::Deposit,
            'amount_cents' => 100,
            'idempotency_key' => 'same-key',
        ];
        LedgerEntry::create($row);

        $this->expectException(UniqueConstraintViolationException::class);
        LedgerEntry::create($row);
    }

    public function test_a_provider_event_id_is_unique_per_provider(): void
    {
        $event = ['provider' => 'lithic', 'event_id' => 'evt_1', 'event_type' => 't', 'payload' => '{}'];
        ProviderEvent::create($event);
        ProviderEvent::create(['provider' => 'increase'] + $event);

        $this->expectException(UniqueConstraintViolationException::class);
        ProviderEvent::create($event);
    }

    public function test_an_account_with_ledger_rows_cannot_be_deleted(): void
    {
        $account = BusinessAccount::factory()->create();
        LedgerEntry::create([
            'business_account_id' => $account->id,
            'kind' => LedgerKind::Deposit,
            'amount_cents' => 100,
            'idempotency_key' => 'k',
        ]);

        $this->expectException(QueryException::class);
        $account->delete();
    }
}
