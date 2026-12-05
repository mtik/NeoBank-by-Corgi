<?php

namespace App\Console\Commands;

use App\Enums\EventOutcome;
use App\Enums\LedgerKind;
use App\Models\BusinessAccount;
use App\Models\DemoClock;
use App\Models\LedgerEntry;
use App\Models\ProviderEvent;
use App\Services\Increase\FetchIncreaseEvents;
use App\Services\Increase\IncreaseAdapter;
use App\Services\Increase\IncreaseClient;
use App\Services\LedgerService;
use App\Services\Lithic\FetchLithicEvents;
use App\Services\Lithic\LithicAdapter;
use App\Services\Lithic\LithicClient;
use App\Services\Money;
use App\Services\ReceiveProviderEvent;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use RuntimeException;

#[Signature('demo:scenario')]
#[Description('Run the brief scenario against the provider sandboxes and check every step')]
class DemoScenario extends Command
{
    private const WAIT_SECONDS = 60;

    private const DEPOSIT = 50000;

    private const AUTHORISED = 8000;

    private const SETTLED = 6500;

    private BusinessAccount $account;

    /** @var list<array{string, string, string, string, string}> */
    private array $table = [];

    private int $lastRowId = 0;

    private bool $allAsExpected = true;

    public function __construct(
        private LedgerService $ledger,
        private IncreaseClient $increase,
        private LithicClient $lithic,
    ) {
        parent::__construct();
    }

    public function handle(FetchIncreaseEvents $fetchIncrease, FetchLithicEvents $fetchLithic, ReceiveProviderEvent $receive, LithicAdapter $adapter): int
    {
        $this->account = BusinessAccount::query()->oldest('id')->firstOrFail();

        try {
            $this->createCardIfMissing();
            $this->fundTheAccount($fetchIncrease);

            $start = $this->balances();
            $this->lastRowId = (int) LedgerEntry::query()->max('id');
            $this->addStep('Start', $start);

            $this->info('Card authorisation...');
            $purchase = $this->lithic->simulateAuthorize($this->account->card_token, self::AUTHORISED);
            $this->waitForRow(LithicAdapter::PROVIDER, $purchase, LedgerKind::CardHold, fn () => $fetchLithic->handle($purchase));
            $this->addStep('Card authorisation $80', [
                'posted' => $start['posted'], 'holds' => $start['holds'] + self::AUTHORISED, 'available' => $start['available'] - self::AUTHORISED,
            ]);

            $this->info('Two days later, settlement...');
            DemoClock::advanceDays(2);
            $this->lithic->simulateClearing($purchase, self::SETTLED);
            $this->waitForRow(LithicAdapter::PROVIDER, $purchase, LedgerKind::CardSettlement, fn () => $fetchLithic->handle($purchase));
            $this->addStep('Settles for $65 (two days later)', [
                'posted' => $start['posted'] - self::SETTLED, 'holds' => $start['holds'], 'available' => $start['available'] - self::SETTLED,
            ]);

            $this->info('Reversal...');
            $refund = $this->lithic->simulateReturn($this->account->card_token, self::SETTLED);
            $this->waitForRow(LithicAdapter::PROVIDER, $refund, LedgerKind::CardReversal, fn () => $fetchLithic->handle($refund));
            $this->addStep('Merchant reverses the charge', $start);

            $this->info('Delivering the settlement event again...');
            $again = $this->redeliverSettlement($purchase, $receive, $adapter);
            $this->addStep('Same settlement event again', $start, "none (event marked {$again->value})");
            $this->allAsExpected = $this->allAsExpected && $again === EventOutcome::Duplicate;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['Step', 'New ledger rows', 'Posted', 'Holds', 'Available'], $this->table);

        if (! $this->allAsExpected) {
            $this->error('Some numbers differ from the scenario table.');

            return self::FAILURE;
        }

        $this->info('Every step matches the scenario table.');

        return self::SUCCESS;
    }

    private function createCardIfMissing(): void
    {
        if ($this->account->card_token === null) {
            $card = $this->lithic->createVirtualCard();
            $this->account->update(['card_token' => $card['token'], 'card_last_four' => $card['last_four']]);
        }
    }

    // The scenario starts with $500 available. A second run already has it.
    private function fundTheAccount(FetchIncreaseEvents $fetch): void
    {
        if ($this->balances()['available'] >= self::DEPOSIT) {
            return;
        }

        $this->info('Depositing $500...');
        $transfer = $this->increase->simulateInboundAch(self::DEPOSIT)['id'];
        $this->waitForRow(IncreaseAdapter::PROVIDER, $transfer, LedgerKind::Deposit, fn () => $fetch->handle($transfer));

        for ($day = 0; $day < 10 && $this->balances()['pending_deposits'] > 0; $day++) {
            DemoClock::advanceDays(1);
        }
    }

    /**
     * @param  Closure(): mixed  $fetch  used only where the provider has no webhook to call
     */
    private function waitForRow(string $provider, string $reference, LedgerKind $kind, Closure $fetch): void
    {
        $webhooks = filled(config("services.{$provider}.webhook_secret"));
        $key = "{$provider}:{$reference}:{$kind->value}";

        for ($second = 0; $second < self::WAIT_SECONDS; $second++) {
            if (! $webhooks) {
                $fetch();
            }

            if (LedgerEntry::query()->where('idempotency_key', $key)->exists()) {
                return;
            }

            Sleep::for(1)->second();
        }

        throw new RuntimeException("No ledger row appeared for {$key}. Look at the event inbox for an error.");
    }

    private function redeliverSettlement(string $purchase, ReceiveProviderEvent $receive, LithicAdapter $adapter): EventOutcome
    {
        $settlement = ProviderEvent::query()
            ->where('provider', LithicAdapter::PROVIDER)
            ->where('payload', 'like', "%{$purchase}%")
            ->latest('id')
            ->get()
            ->first(fn (ProviderEvent $event): bool => collect(json_decode($event->payload, true)['events'] ?? [])->last()['type'] === 'CLEARING')
            ?? throw new RuntimeException('The settlement event is not in the inbox.');

        return $receive->handle($adapter, $settlement->event_id, $settlement->event_type, $settlement->payload)->outcome;
    }

    /**
     * @return array{posted: int, holds: int, pending_deposits: int, available: int}
     */
    private function balances(): array
    {
        return $this->ledger->balances($this->account, DemoClock::now());
    }

    /**
     * Adds one line of the table and notes whether the numbers are the expected ones.
     *
     * @param  array{posted: int, holds: int, available: int}  $expected
     */
    private function addStep(string $step, array $expected, ?string $rowsText = null): void
    {
        $rows = $this->account->ledgerEntries()->where('id', '>', $this->lastRowId)->orderBy('id')->get();
        $this->lastRowId = $rows->last()->id ?? $this->lastRowId;
        $actual = $this->balances();

        foreach (['posted', 'holds', 'available'] as $number) {
            $this->allAsExpected = $this->allAsExpected && $actual[$number] === $expected[$number];
        }

        $described = $rows->map(fn (LedgerEntry $row): string => $row->kind->value.($row->hold_cents !== 0
            ? ' hold '.$this->signed($row->hold_cents)
            : ' amount '.$this->signed($row->amount_cents)))->implode(', ');

        $this->table[] = [
            $step,
            $rowsText ?? ($described ?: '-'),
            '$'.Money::toDollars($actual['posted']),
            '$'.Money::toDollars($actual['holds']),
            '$'.Money::toDollars($actual['available']),
        ];
    }

    private function signed(int $cents): string
    {
        return ($cents > 0 ? '+' : '').Money::toDollars($cents);
    }
}
