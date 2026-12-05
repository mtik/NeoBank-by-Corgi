<?php

namespace App\Enums;

enum EventOutcome: string
{
    case Applied = 'applied';
    case Duplicate = 'duplicate';
    case Ignored = 'ignored';
    case Error = 'error';
}
