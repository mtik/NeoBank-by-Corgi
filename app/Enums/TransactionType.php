<?php

namespace App\Enums;

enum TransactionType: string
{
    case Deposit = 'deposit';
    case CardPurchase = 'card_purchase';
    case OutboundPayment = 'outbound_payment';
}
