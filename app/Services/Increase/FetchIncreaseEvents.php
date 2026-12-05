<?php

namespace App\Services\Increase;

use App\Enums\EventOutcome;
use App\Models\ProviderEvent;
use App\Services\ReceiveProviderEvent;
use Illuminate\Support\Sleep;

/**
 * Asks Increase for the events of one object. Used where webhooks cannot reach us.
 */
class FetchIncreaseEvents
{
    private const ATTEMPTS = 10;

    public function __construct(
        private IncreaseClient $client,
        private IncreaseAdapter $adapter,
        private ReceiveProviderEvent $receive,
    ) {}

    /**
     * @param  bool  $waitForChange  keep looking (about 10 seconds) until an event changes our books or fails.
     *                               Increase can list an event a little after the change itself.
     * @return int how many events were processed
     */
    public function handle(string $objectId, bool $waitForChange = false): int
    {
        $processed = 0;

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $changed = false;

            foreach ($this->client->eventsFor($objectId) as $event) {
                // Looking again is not a new delivery, so handled events are left as they are.
                if (ProviderEvent::wasHandled(IncreaseAdapter::PROVIDER, $event['id'])) {
                    continue;
                }

                $stored = $this->receive->handle($this->adapter, $event['id'], $event['category'], json_encode($event));
                $changed = $changed || in_array($stored->outcome, [EventOutcome::Applied, EventOutcome::Error], true);
                $processed++;
            }

            if ($changed || ! $waitForChange || $attempt === self::ATTEMPTS) {
                break;
            }

            Sleep::for(1)->second();
        }

        return $processed;
    }
}
