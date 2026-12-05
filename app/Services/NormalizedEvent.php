<?php

namespace App\Services;

use App\Enums\NormalizedEventType;

/**
 * A provider event after its adapter has translated it. Plain data, no behaviour.
 */
final readonly class NormalizedEvent
{
    /**
     * @param  string  $eventId  the provider's id for this message
     * @param  string  $payload  the raw body, exactly as received
     * @param  ?NormalizedEventType  $type  null = an event we do not act on
     * @param  ?string  $reference  the provider's id for the money movement itself
     * @param  int  $amountCents  always positive; the type decides the direction
     * @param  ?int  $businessAccountId  needed by deposits, card authorisations and unlinked reversals
     * @param  ?string  $originalReference  for a reversal, the purchase it reverses, if the provider says
     */
    public function __construct(
        public string $provider,
        public string $eventId,
        public string $eventType,
        public string $payload,
        public ?NormalizedEventType $type = null,
        public ?string $reference = null,
        public int $amountCents = 0,
        public ?int $businessAccountId = null,
        public ?string $originalReference = null,
        public ?string $description = null,
    ) {}
}
