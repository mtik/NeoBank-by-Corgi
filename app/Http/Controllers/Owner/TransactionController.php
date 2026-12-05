<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\DemoClock;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TransactionController extends Controller
{
    public function show(Request $request, int $transaction): View
    {
        // Searched inside the owner's account, so another business's transaction is a 404.
        $account = $request->user()->businessAccount()->firstOrFail();

        return view('owner.transaction', [
            'now' => DemoClock::now(),
            'transaction' => $account->transactions()
                ->with(['ledgerEntries' => fn ($query) => $query->with('creator')->orderBy('id')])
                ->findOrFail($transaction),
        ]);
    }
}
