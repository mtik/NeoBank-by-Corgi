<?php

namespace App\Services;

class Money
{
    /**
     * Validation rule for typed dollars: "500", "500.5" or "500.00". Up to $999,999.99.
     */
    public const DOLLARS_PATTERN = '/^\d{1,6}(\.\d{1,2})?$/';

    /**
     * For corrections, which can take money away: "-3.00".
     */
    public const SIGNED_DOLLARS_PATTERN = '/^-?\d{1,6}(\.\d{1,2})?$/';

    /**
     * Worked out on the text, so no floating point rounding. Input must match one of the patterns.
     */
    public static function toCents(string $dollars): int
    {
        $sign = str_starts_with($dollars, '-') ? -1 : 1;
        [$whole, $fraction] = explode('.', ltrim($dollars, '-').'.');

        return $sign * ((int) $whole * 100 + (int) str_pad($fraction, 2, '0'));
    }

    public static function toDollars(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }
}
