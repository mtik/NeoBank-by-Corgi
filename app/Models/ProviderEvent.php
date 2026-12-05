<?php

namespace App\Models;

use App\Enums\EventOutcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['provider', 'event_id', 'event_type', 'payload', 'outcome', 'error'])]
class ProviderEvent extends Model
{
    /**
     * True once an event reached a final outcome. An "error" can still be tried again.
     */
    public static function wasHandled(string $provider, string $eventId): bool
    {
        return static::query()
            ->where('provider', $provider)
            ->where('event_id', $eventId)
            ->whereNotNull('outcome')
            ->where('outcome', '!=', EventOutcome::Error)
            ->exists();
    }

    protected function casts(): array
    {
        return [
            'outcome' => EventOutcome::class,
        ];
    }
}
