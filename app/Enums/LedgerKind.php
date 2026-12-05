<?php

namespace App\Enums;

enum LedgerKind: string
{
    case Deposit = 'DEPOSIT';
    case CardHold = 'CARD_HOLD';
    case CardHoldRelease = 'CARD_HOLD_RELEASE';
    case CardSettlement = 'CARD_SETTLEMENT';
    case CardReversal = 'CARD_REVERSAL';
    case PaymentHold = 'PAYMENT_HOLD';
    case PaymentHoldRelease = 'PAYMENT_HOLD_RELEASE';
    case PaymentDebit = 'PAYMENT_DEBIT';
    case PaymentReturn = 'PAYMENT_RETURN';
    case Correction = 'CORRECTION';
}
