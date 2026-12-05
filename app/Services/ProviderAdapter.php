<?php

namespace App\Services;

/**
 * Translates one provider's events into ours.
 */
interface ProviderAdapter
{
    public function provider(): string;

    public function normalize(string $eventId, string $eventType, string $payload): NormalizedEvent;
}
