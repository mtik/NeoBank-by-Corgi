<?php

namespace App\Services;

/**
 * The "Standard Webhooks" signature: HMAC-SHA256 of "id.timestamp.body", base64, prefixed "v1,".
 */
class WebhookSignature
{
    private const TOLERANCE_SECONDS = 300;

    /**
     * @param  string  $key  the signing key, already decoded if the provider encodes it
     * @param  string  $signatures  the header, which may hold several signatures separated by spaces
     */
    public function isValid(string $key, ?string $id, ?string $timestamp, ?string $signatures, string $body): bool
    {
        if ($key === '' || ! $id || ! $signatures || ! ctype_digit((string) $timestamp)) {
            return false;
        }

        // Real time, never the demo clock. An old message replayed by someone else is refused.
        if (abs(now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));

        foreach (explode(' ', $signatures) as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
