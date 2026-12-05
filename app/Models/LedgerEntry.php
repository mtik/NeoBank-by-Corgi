<?php

namespace App\Models;

use App\Enums\LedgerKind;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Builders\AppendOnlyBuilder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One money effect. Rows are only ever added; a mistake is fixed with a new row.
 */
#[Fillable(['business_account_id', 'transaction_id', 'kind', 'amount_cents', 'hold_cents', 'available_at', 'reverses_entry_id', 'idempotency_key', 'created_by', 'note'])]
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $attributes = [
        'amount_cents' => 0,
        'hold_cents' => 0,
    ];

    protected function casts(): array
    {
        return [
            'kind' => LedgerKind::class,
            'amount_cents' => 'integer',
            'hold_cents' => 'integer',
            'available_at' => 'datetime',
        ];
    }

    /**
     * @return AppendOnlyBuilder<LedgerEntry>
     */
    public function newEloquentBuilder($query): AppendOnlyBuilder
    {
        return new AppendOnlyBuilder($query);
    }

    // Overridden methods rather than model events: events are skipped by the *Quietly() methods.
    protected function performUpdate(Builder $query): never
    {
        throw new LedgerIsAppendOnly;
    }

    protected function performDeleteOnModel(): never
    {
        throw new LedgerIsAppendOnly;
    }

    /**
     * Money that arrived but is not spendable at $at. Must match the SQL in LedgerService::balances().
     */
    public function isPendingDeposit(CarbonInterface $at): bool
    {
        return $this->kind === LedgerKind::Deposit && $this->available_at?->greaterThan($at) === true;
    }

    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'reverses_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
