<?php

namespace App\Services\Increase;

use App\Enums\NormalizedEventType;
use App\Models\BusinessAccount;
use App\Services\NormalizedEvent;
use App\Services\ProviderAdapter;

/**
 * Increase events only name the object that changed, so its current state is read from the API.
 */
class IncreaseAdapter implements ProviderAdapter
{
    public const PROVIDER = 'increase';

    public function __construct(private IncreaseClient $client) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function normalize(string $eventId, string $eventType, string $payload): NormalizedEvent
    {
        $objectId = json_decode($payload, true)['associated_object_id'] ?? null;
        $raw = [self::PROVIDER, $eventId, $eventType, $payload];

        // Acceptance, settlement and return are changes of status, so they arrive as "updated".
        return match (is_string($objectId) ? $eventType : null) {
            'inbound_ach_transfer.updated' => $this->deposit($this->client->inboundAchTransfer($objectId), $raw),
            'ach_transfer.updated' => $this->payment($this->client->achTransfer($objectId), $raw),
            default => new NormalizedEvent(...$raw),
        };
    }

    /**
     * @param  array<string, mixed>  $transfer
     * @param  array{string, string, string, string}  $raw  provider, event id, event type, payload
     */
    private function deposit(array $transfer, array $raw): NormalizedEvent
    {
        if ($transfer['status'] !== 'accepted' || $transfer['direction'] !== 'credit') {
            return new NormalizedEvent(...$raw);
        }

        return new NormalizedEvent(
            ...$raw,
            type: NormalizedEventType::DepositReceived,
            reference: $transfer['id'],
            amountCents: (int) $transfer['amount'],
            // A5: the sandbox account belongs to the one demo business.
            businessAccountId: BusinessAccount::query()->oldest('id')->value('id'),
            description: $transfer['originator_company_name'] ?? null,
        );
    }

    /**
     * Increase has no "completed" status: a settled transfer stays "submitted" and gets a settlement time.
     *
     * @param  array<string, mixed>  $transfer
     * @param  array{string, string, string, string}  $raw
     */
    private function payment(array $transfer, array $raw): NormalizedEvent
    {
        $type = match (true) {
            $transfer['status'] === 'returned' => NormalizedEventType::PaymentReturned,
            in_array($transfer['status'], ['rejected', 'canceled'], true) => NormalizedEventType::PaymentFailed,
            filled($transfer['settlement']['settled_at'] ?? null) => NormalizedEventType::PaymentCompleted,
            default => null,
        };

        if ($type === null) {
            return new NormalizedEvent(...$raw);
        }

        return new NormalizedEvent(...$raw, type: $type, reference: $transfer['id'], amountCents: (int) $transfer['amount']);
    }
}
