<?php

namespace App\Enums;

enum DiscrepancyStatus: string
{
    case Open = 'open';
    case Resolved = 'resolved'; // ops posted a correction
    case Cleared = 'cleared'; // the difference went away by itself
}
