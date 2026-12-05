<?php

namespace App\Services\Lithic;

use App\Enums\NormalizedEventType;
use App\Models\BusinessAccount;
use App\Services\NormalizedEvent;
use App\Services\ProviderAdapter;

/**
 * A Lithic card event is a snapshot of the whole transaction. Its newest item in "events" is what happened.
 */
class LithicAdapter implements ProviderAdapter
{
    public const PROVIDER = 'lithic';

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function normalize(string $eventId, string $eventType, string $payload): NormalizedEvent
    {
        $transaction = json_decode($payload, true);
        $items = $transaction['events'] ?? [];
        $latest = $items === [] ? null : end($items);
        $accountId = isset($transaction['card_token'])
            ? BusinessAccount::query()->where('card_token', $transaction['card_token'])->value('id')
            : null;

        $type = match ($latest['type'] ?? null) {
            'AUTHORIZATION' => NormalizedEventType::CardAuthorized,
            'CLEARING' => NormalizedEventType::CardCleared,
            'RETURN' => NormalizedEventType::CardReversed,
            default => null,
        };

        // Not a card event, not our card, declined, or a kind we do not handle.
        if ($eventType !== 'card_transaction.updated' || $type === null || $accountId === null || ($latest['result'] ?? null) !== 'APPROVED') {
            return new NormalizedEvent(self::PROVIDER, $eventId, $eventType, $payload);
        }

        // A refund usually is its own transaction. If it sits on the purchase itself, that is the original.
        $linked = $type === NormalizedEventType::CardReversed && in_array('CLEARING', array_column($items, 'type'), true);

        return new NormalizedEvent(
            provider: self::PROVIDER,
            eventId: $eventId,
            eventType: $eventType,
            payload: $payload,
            type: $type,
            reference: $transaction['token'] ?? null,
            amountCents: abs((int) ($latest['amounts']['cardholder']['amount'] ?? 0)),
            businessAccountId: $accountId,
            originalReference: $linked ? $transaction['token'] : null,
            description: $transaction['merchant']['descriptor'] ?? null,
        );
    }
}
