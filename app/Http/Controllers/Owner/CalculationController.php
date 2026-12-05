<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\DemoClock;
use App\Services\LedgerService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CalculationController extends Controller
{
    public function __invoke(Request $request, LedgerService $ledger): View
    {
        $account = $request->user()->businessAccount()->firstOrFail();
        $now = DemoClock::now();

        return view('owner.calculation', [
            'now' => $now,
            'balances' => $ledger->balances($account, $now),
            'rows' => $ledger->rowsBehind($account, $now),
        ]);
    }
}
