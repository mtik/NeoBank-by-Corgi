<?php

namespace App\Services\Lithic;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * The few Lithic sandbox calls we need. Every failed response throws.
 */
class LithicClient
{
    private const MERCHANT = 'CORNER CAFE';

    /**
     * @return array{token: string, last_four: string}
     */
    public function createVirtualCard(): array
    {
        return $this->http()->post('cards', ['type' => 'VIRTUAL', 'memo' => 'Demo business card'])->json();
    }

    /**
     * Sandbox only: a shop asks for money. Returns the new transaction token.
     */
    public function simulateAuthorize(string $cardToken, int $amountCents): string
    {
        return $this->http()->post('simulate/authorize', [
            'pan' => $this->cardNumber($cardToken),
            'amount' => $amountCents,
            'descriptor' => self::MERCHANT,
        ])->json('token');
    }

    public function simulateClearing(string $transactionToken, int $amountCents): void
    {
        $this->http()->post('simulate/clearing', ['token' => $transactionToken, 'amount' => $amountCents]);
    }

    /**
     * Sandbox only: the shop sends money back. Lithic makes a new transaction, not linked to the purchase.
     */
    public function simulateReturn(string $cardToken, int $amountCents): string
    {
        return $this->http()->post('simulate/return', [
            'pan' => $this->cardNumber($cardToken),
            'amount' => $amountCents,
            'descriptor' => self::MERCHANT,
        ])->json('token');
    }

    /**
     * @return list<array<string, mixed>> up to 100 transactions of the card since then
     */
    public function transactionsSince(string $cardToken, CarbonInterface $since): array
    {
        return $this->http()
            ->get('transactions', ['card_token' => $cardToken, 'begin' => $since->toIso8601ZuluString(), 'page_size' => 100])
            ->json('data');
    }

    /**
     * @return list<array<string, mixed>> the recent card transaction events, oldest first
     */
    public function cardEvents(): array
    {
        return $this->http()
            ->get('events', ['event_types' => 'card_transaction.updated', 'page_size' => 100])
            ->collect('data')
            ->sortBy('created')
            ->values()
            ->all();
    }

    // Read only to pass to a simulation. Never stored or logged.
    private function cardNumber(string $cardToken): string
    {
        return $this->http()->get('cards/'.rawurlencode($cardToken))->json('pan');
    }

    private function http(): PendingRequest
    {
        // Lithic takes the key as it is, without "Bearer".
        return Http::baseUrl(config('services.lithic.base_url'))
            ->withHeaders(['Authorization' => (string) config('services.lithic.key')])
            ->acceptJson()
            ->timeout(10)
            ->throw();
    }
}
