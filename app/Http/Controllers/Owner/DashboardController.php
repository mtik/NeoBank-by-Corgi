<?php

namespace App\Http\Controllers\Owner;

use App\Enums\LedgerKind;
use App\Http\Controllers\Controller;
use App\Models\DemoClock;
use App\Services\LedgerService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, LedgerService $ledger): View
    {
        // A5: one business account per owner.
        $account = $request->user()->businessAccount()->firstOrFail();
        $now = DemoClock::now();

        return view('owner.dashboard', [
            'account' => $account,
            'now' => $now,
            'balances' => $ledger->balances($account, $now),
            'corrections' => $account->ledgerEntries()->with('creator')->where('kind', LedgerKind::Correction)->latest('id')->get(),
            'transactions' => $account->transactions()->with('ledgerEntries')->latest('id')->get(),
        ]);
    }
}
