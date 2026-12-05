<?php

namespace App\Enums;

/**
 * What a provider event means to us, whatever the provider calls it.
 */
enum NormalizedEventType: string
{
    case DepositReceived = 'deposit_received';
    case CardAuthorized = 'card_authorized';
    case CardCleared = 'card_cleared';
    case CardReversed = 'card_reversed';
    case PaymentCompleted = 'payment_completed';
    case PaymentReturned = 'payment_returned';
    case PaymentFailed = 'payment_failed'; // never sent: rejected or cancelled

    /**
     * The main ledger row this event posts. It names the idempotency key.
     */
    public function effect(): LedgerKind
    {
        return match ($this) {
            self::DepositReceived => LedgerKind::Deposit,
            self::CardAuthorized => LedgerKind::CardHold,
            self::CardCleared => LedgerKind::CardSettlement,
            self::CardReversed => LedgerKind::CardReversal,
            self::PaymentCompleted => LedgerKind::PaymentDebit,
            self::PaymentReturned => LedgerKind::PaymentReturn,
            self::PaymentFailed => LedgerKind::PaymentHoldRelease,
        };
    }
}
