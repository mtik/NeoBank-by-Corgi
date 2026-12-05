<?php

namespace App\Exceptions;

use LogicException;

class LedgerIsAppendOnly extends LogicException
{
    public function __construct()
    {
        parent::__construct('Ledger entries cannot be updated or deleted. Add a new row instead.');
    }
}
