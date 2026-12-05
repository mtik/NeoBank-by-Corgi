<?php

namespace App\Enums;

enum TransactionStatus: string
{
    case Received = 'received'; // deposit; "pending" or "available" comes from the ledger row's available_at
    case Authorized = 'authorized'; // card
    case Settled = 'settled'; // card
    case Reversed = 'reversed'; // card
    case Pending = 'pending'; // outbound payment
    case Completed = 'completed'; // outbound payment
    case Returned = 'returned'; // outbound payment
    case Failed = 'failed'; // outbound payment that was never sent
}
