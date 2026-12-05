<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['provider', 'provider_reference', 'type', 'status', 'amount_cents', 'payload', 'occurred_at'])]
class ExternalRecord extends Model
{
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }
}
