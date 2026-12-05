<?php

namespace App\Services\Lithic;

use App\Models\ProviderEvent;
use App\Services\ReceiveProviderEvent;
use Illuminate\Support\Sleep;

/**
 * Asks Lithic for the events of one transaction. Used where webhooks cannot reach us.
 */
class FetchLithicEvents
{
    private const ATTEMPTS = 10;

    public function __construct(
        private LithicClient $client,
        private LithicAdapter $adapter,
        private ReceiveProviderEvent $receive,
    ) {}

    /**
     * @param  ?string  $waitFor  keep looking (about 10 seconds) until an event with this newest item appears
     * @return list<ProviderEvent> the events processed now
     */
    public function handle(string $transactionToken, ?string $waitFor = null): array
    {
        $processed = [];

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $found = false;

            foreach ($this->client->cardEvents() as $event) {
                if (($event['payload']['token'] ?? null) !== $transactionToken) {
                    continue;
                }

                $items = $event['payload']['events'] ?? [];
                $found = $found || ($items !== [] && end($items)['type'] === $waitFor);

                // Looking again is not a new delivery, so handled events are left as they are.
                if (! ProviderEvent::wasHandled(LithicAdapter::PROVIDER, $event['token'])) {
                    $processed[] = $this->receive->handle($this->adapter, $event['token'], $event['event_type'], json_encode($event['payload']));
                }
            }

            if ($found || $waitFor === null || $attempt === self::ATTEMPTS) {
                break;
            }

            Sleep::for(1)->second();
        }

        return $processed;
    }
}
