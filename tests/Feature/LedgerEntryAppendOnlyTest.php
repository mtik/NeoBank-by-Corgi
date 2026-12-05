<?php

namespace Tests\Feature;

use App\Enums\LedgerKind;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\BusinessAccount;
use App\Models\LedgerEntry;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LedgerEntryAppendOnlyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every way Eloquent offers to change or remove a row.
     *
     * @return array<string, array{Closure(LedgerEntry): mixed}>
     */
    public static function forbiddenWrites(): array
    {
        return [
            'model update' => [fn (LedgerEntry $e) => $e->update(['amount_cents' => 1])],
            'model save' => [fn (LedgerEntry $e) => $e->forceFill(['note' => 'edited'])->save()],
            'quiet update' => [fn (LedgerEntry $e) => $e->updateQuietly(['amount_cents' => 1])],
            'model increment' => [fn (LedgerEntry $e) => $e->increment('amount_cents')],
            'model delete' => [fn (LedgerEntry $e) => $e->delete()],
            'quiet delete' => [fn (LedgerEntry $e) => $e->deleteQuietly()],
            'destroy by id' => [fn (LedgerEntry $e) => LedgerEntry::destroy($e->id)],
            'query update' => [fn () => LedgerEntry::query()->update(['amount_cents' => 1])],
            'query delete' => [fn () => LedgerEntry::query()->delete()],
            'query force delete' => [fn () => LedgerEntry::query()->forceDelete()],
            'query increment' => [fn () => LedgerEntry::query()->increment('amount_cents')],
            'query decrement' => [fn () => LedgerEntry::query()->decrement('amount_cents')],
            'query upsert' => [fn (LedgerEntry $e) => LedgerEntry::query()->upsert(
                [['idempotency_key' => $e->idempotency_key, 'amount_cents' => 1]],
                ['idempotency_key'],
                ['amount_cents'],
            )],
            'query update or insert' => [fn (LedgerEntry $e) => LedgerEntry::query()->updateOrInsert(
                ['id' => $e->id],
                ['amount_cents' => 1],
            )],
            'query truncate' => [fn () => LedgerEntry::query()->truncate()],
        ];
    }

    /**
     * @param  Closure(LedgerEntry): mixed  $write
     */
    #[DataProvider('forbiddenWrites')]
    public function test_a_ledger_row_cannot_be_changed_or_removed(Closure $write): void
    {
        $entry = $this->makeEntry();
        $before = (array) $this->app['db']->table('ledger_entries')->find($entry->id);

        try {
            $write($entry);
            $this->fail('The write was allowed.');
        } catch (LedgerIsAppendOnly) {
            // expected
        }

        $this->assertDatabaseCount('ledger_entries', 1);
        $this->assertSame($before, (array) $this->app['db']->table('ledger_entries')->find($entry->id));
    }

    public function test_new_rows_can_still_be_added(): void
    {
        $this->makeEntry();
        $this->makeEntry('second');

        $this->assertDatabaseCount('ledger_entries', 2);
    }

    private function makeEntry(string $key = 'first'): LedgerEntry
    {
        $account = BusinessAccount::query()->first() ?? BusinessAccount::factory()->create();

        return LedgerEntry::create([
            'business_account_id' => $account->id,
            'kind' => LedgerKind::Deposit,
            'amount_cents' => 50000,
            'idempotency_key' => $key,
        ]);
    }
}
