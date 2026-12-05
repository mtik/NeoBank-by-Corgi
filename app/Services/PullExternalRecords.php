<?php

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\BusinessAccount;
use App\Models\ExternalRecord;
use App\Services\Increase\IncreaseAdapter;
use App\Services\Increase\IncreaseClient;
use App\Services\Lithic\LithicAdapter;
use App\Services\Lithic\LithicClient;
use Illuminate\Support\Carbon;

/**
 * Copies what the providers say happened into external_records, in our own words.
 */
class PullExternalRecords
{
    /**
     * A card refund has no transaction of its own on our side.
     */
    public const CARD_REFUND = 'card_refund';

    public function __construct(private IncreaseClient $increase, private LithicClient $lithic) {}

    /**
     * Everything is read before anything is saved, so a failed call changes nothing.
     * Only records since the business was opened here: the sandboxes also hold older test traffic.
     *
     * @return int how many records were read
     */
    public function handle(BusinessAccount $account): int
    {
        $records = [
            ...$this->deposits($this->increase->inboundAchTransfersSince($account->created_at)),
            ...$this->payments($this->increase->achTransfersSince($account->created_at)),
            ...($account->card_token ? $this->cards($this->lithic->transactionsSince($account->card_token, $account->created_at)) : []),
        ];

        foreach ($records as $record) {
            ExternalRecord::query()->updateOrCreate(
                ['provider' => $record['provider'], 'provider_reference' => $record['provider_reference']],
                $record,
            );
        }

        return count($records);
    }

    /**
     * @param  list<array<string, mixed>>  $transfers
     * @return list<array<string, mixed>>
     */
    private function deposits(array $transfers): array
    {
        $records = [];

        foreach ($transfers as $transfer) {
            // Declined or still pending transfers are not money yet.
            if ($transfer['direction'] === 'credit' && in_array($transfer['status'], ['accepted', 'returned'], true)) {
                $records[] = $this->record(
                    IncreaseAdapter::PROVIDER,
                    $transfer['id'],
                    TransactionType::Deposit->value,
                    $transfer['status'] === 'accepted' ? TransactionStatus::Received : TransactionStatus::Returned,
                    $transfer['amount'],
                    $transfer,
                    $transfer['created_at'] ?? null,
                );
            }
        }

        return $records;
    }

    /**
     * @param  list<array<string, mixed>>  $transfers
     * @return list<array<string, mixed>>
     */
    private function payments(array $transfers): array
    {
        return array_map(fn (array $transfer): array => $this->record(
            IncreaseAdapter::PROVIDER,
            $transfer['id'],
            TransactionType::OutboundPayment->value,
            match (true) {
                $transfer['status'] === 'returned' => TransactionStatus::Returned,
                in_array($transfer['status'], ['rejected', 'canceled'], true) => TransactionStatus::Failed,
                filled($transfer['settlement']['settled_at'] ?? null) => TransactionStatus::Completed,
                default => TransactionStatus::Pending,
            },
            $transfer['amount'],
            $transfer,
            $transfer['created_at'] ?? null,
        ), $transfers);
    }

    /**
     * @param  list<array<string, mixed>>  $transactions
     * @return list<array<string, mixed>>
     */
    private function cards(array $transactions): array
    {
        $records = [];

        foreach ($transactions as $transaction) {
            $items = collect($transaction['events'] ?? [])->where('result', 'APPROVED');

            if ($transaction['status'] === 'DECLINED' || $items->isEmpty()) {
                continue;
            }

            $sum = fn (string $type): int => (int) $items->where('type', $type)->sum(fn (array $item): int => abs((int) $item['amounts']['cardholder']['amount']));
            $isRefund = $items->first()['type'] === 'RETURN';
            $cleared = $sum('CLEARING');
            $status = match (true) {
                in_array($transaction['status'], ['VOIDED', 'EXPIRED'], true) => 'voided',
                $isRefund || $cleared > 0 => TransactionStatus::Settled->value,
                default => TransactionStatus::Authorized->value,
            };

            $records[] = $this->record(
                LithicAdapter::PROVIDER,
                $transaction['token'],
                $isRefund ? self::CARD_REFUND : TransactionType::CardPurchase->value,
                $status,
                $isRefund ? $sum('RETURN') : ($cleared ?: $sum('AUTHORIZATION')),
                $transaction,
                $transaction['created'] ?? null,
            );
        }

        return $records;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function record(string $provider, string $reference, string $type, TransactionStatus|string $status, int $amountCents, array $payload, ?string $occurredAt): array
    {
        return [
            'provider' => $provider,
            'provider_reference' => $reference,
            'type' => $type,
            'status' => $status instanceof TransactionStatus ? $status->value : $status,
            'amount_cents' => abs($amountCents),
            'payload' => json_encode($payload),
            'occurred_at' => $occurredAt ? Carbon::parse($occurredAt)->utc() : null,
        ];
    }
}
