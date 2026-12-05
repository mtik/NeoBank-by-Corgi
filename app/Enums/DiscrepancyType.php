<?php

namespace App\Enums;

enum DiscrepancyType: string
{
    case MissingHere = 'missing_here';
    case MissingAtProvider = 'missing_at_provider';
    case AmountDiffers = 'amount_differs';
    case StatusDiffers = 'status_differs';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
