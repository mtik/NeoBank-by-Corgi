<?php

return [

    // Assumption A1: an inbound ACH deposit is spendable this many business days (Monday to Friday) after it arrives.
    'deposit_hold_business_days' => (int) env('BANK_DEPOSIT_HOLD_BUSINESS_DAYS', 2),

];
