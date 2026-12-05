<?php

namespace App\Models;

use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['transaction_id', 'external_record_id', 'type', 'status', 'correction_entry_id', 'resolved_at'])]
class Discrepancy extends Model
{
    protected $attributes = [
        'status' => 'open',
    ];

    protected function casts(): array
    {
        return [
            'type' => DiscrepancyType::class,
            'status' => DiscrepancyStatus::class,
            'resolved_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function externalRecord(): BelongsTo
    {
        return $this->belongsTo(ExternalRecord::class);
    }

    public function correctionEntry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'correction_entry_id');
    }
}
