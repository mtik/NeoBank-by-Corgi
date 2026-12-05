<?php

namespace App\Services\Increase;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The few Increase sandbox calls we need. Every failed response throws.
 */
class IncreaseClient
{
    /**
     * @return array<string, mixed>
     */
    public function inboundAchTransfer(string $id): array
    {
        return $this->http()->get('inbound_ach_transfers/'.rawurlencode($id))->json();
    }

    /**
     * @return list<array<string, mixed>> up to 100 inbound transfers created since then
     */
    public function inboundAchTransfersSince(CarbonInterface $since): array
    {
        return $this->http()->get('inbound_ach_transfers', ['created_at.on_or_after' => $since->toIso8601ZuluString(), 'limit' => 100])->json('data');
    }

    /**
     * @return list<array<string, mixed>> up to 100 outbound transfers created since then
     */
    public function achTransfersSince(CarbonInterface $since): array
    {
        return $this->http()->get('ach_transfers', ['created_at.on_or_after' => $since->toIso8601ZuluString(), 'limit' => 100])->json('data');
    }

    /**
     * @return array<string, mixed>
     */
    public function achTransfer(string $id): array
    {
        return $this->http()->get('ach_transfers/'.rawurlencode($id))->json();
    }

    /**
     * The Increase account our money sits in.
     */
    public function accountId(): string
    {
        return $this->activeAccountNumber()['account_id'];
    }

    /**
     * Sends money out. The same idempotency key never creates a second transfer.
     *
     * @return array<string, mixed> the new transfer
     */
    public function createAchTransfer(string $accountId, int $amountCents, string $name, string $routingNumber, string $accountNumber, string $idempotencyKey): array
    {
        return $this->http()->withHeaders(['Idempotency-Key' => $idempotencyKey])->post('ach_transfers', [
            'account_id' => $accountId,
            'amount' => $amountCents,
            'company_name' => 'DEMO BUSINESS',
            'individual_name' => mb_substr($name, 0, 22),
            'routing_number' => $routingNumber,
            'account_number' => $accountNumber,
        ])->json();
    }

    /**
     * Sandbox only: the transfer is sent and settles.
     */
    public function simulateSettlement(string $transferId): void
    {
        $this->simulate($transferId, 'settle');
    }

    /**
     * Sandbox only: the receiving bank sends the money back. A transfer must have been sent first.
     */
    public function simulateReturn(string $transferId): void
    {
        if ($this->achTransfer($transferId)['status'] === 'pending_submission') {
            $this->simulate($transferId, 'submit');
        }

        $this->simulate($transferId, 'return');
    }

    /**
     * @return list<array<string, mixed>> oldest first
     */
    public function eventsFor(string $objectId): array
    {
        return $this->http()->get('events', ['associated_object_id' => $objectId])->collect('data')->sortBy('id')->values()->all();
    }

    /**
     * Sandbox only: pretends that someone sent us money.
     *
     * @return array<string, mixed> the new transfer
     */
    public function simulateInboundAch(int $amountCents): array
    {
        return $this->http()->post('simulations/inbound_ach_transfers', [
            'account_number_id' => config('services.increase.account_number_id') ?: $this->activeAccountNumber()['id'],
            'amount' => $amountCents,
            'company_name' => 'DEMO CUSTOMER',
        ])->json();
    }

    private function simulate(string $transferId, string $action): void
    {
        // An empty JSON object: Increase refuses an empty list.
        $this->http()->withBody('{}', 'application/json')->post('simulations/ach_transfers/'.rawurlencode($transferId)."/{$action}");
    }

    /**
     * The configured account number, or else the first active one.
     *
     * @return array<string, mixed>
     */
    private function activeAccountNumber(): array
    {
        $configured = config('services.increase.account_number_id');
        $numbers = $this->http()->get('account_numbers')->collect('data');

        return ($configured ? $numbers->firstWhere('id', $configured) : $numbers->firstWhere('status', 'active'))
            ?? throw new RuntimeException('Increase has no usable account number.');
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(config('services.increase.base_url'))
            ->withToken((string) config('services.increase.key'))
            ->acceptJson()
            ->timeout(10)
            ->throw();
    }
}
