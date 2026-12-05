<?php

namespace App\Services;

use App\Models\ProviderEvent;
use Throwable;

/**
 * The one road for an incoming event: store it raw, translate it, apply it.
 */
class ReceiveProviderEvent
{
    public function __construct(private ProcessProviderEvent $processor) {}

    public function handle(ProviderAdapter $adapter, string $eventId, string $eventType, string $payload): ProviderEvent
    {
        // Stored first: translating may need a call to the provider, which can fail.
        $stored = $this->processor->store($adapter->provider(), $eventId, $eventType, $payload);

        try {
            $event = $adapter->normalize($eventId, $eventType, $payload);
        } catch (Throwable $exception) {
            $this->processor->markFailed($stored, $exception->getMessage());

            throw $exception;
        }

        return $this->processor->handle($event);
    }
}
