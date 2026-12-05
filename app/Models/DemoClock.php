<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The demo's "now": real time plus a stored offset that only moves forward.
 * Anything that depends on the passing of days must ask this class, not now().
 */
#[Fillable(['offset_seconds'])]
class DemoClock extends Model
{
    private const ROW_ID = 1;

    protected $table = 'demo_clock';

    public static function now(): CarbonImmutable
    {
        $offsetSeconds = (int) static::query()->whereKey(self::ROW_ID)->value('offset_seconds');

        return CarbonImmutable::now()->addSeconds($offsetSeconds);
    }

    public static function advanceDays(int $days): void
    {
        // The fixed id keeps the table at one row, even if two requests arrive together.
        $clock = static::unguarded(
            fn (): self => static::query()->createOrFirst(['id' => self::ROW_ID], ['offset_seconds' => 0]),
        );

        $clock->increment('offset_seconds', $days * 86400);
    }

    protected function casts(): array
    {
        return [
            'offset_seconds' => 'integer',
        ];
    }
}
