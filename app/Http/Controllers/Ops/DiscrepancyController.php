<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\Discrepancy;
use App\Services\Money;
use App\Services\PostCorrection;
use App\Services\Reconcile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DiscrepancyController extends Controller
{
    public function show(Discrepancy $discrepancy, Reconcile $reconcile): View
    {
        $discrepancy->load(['transaction.ledgerEntries.creator', 'externalRecord', 'correctionEntry.creator']);

        return view('ops.discrepancy', [
            'discrepancy' => $discrepancy,
            'suggested' => $reconcile->suggestedCorrection($discrepancy),
        ]);
    }

    public function resolve(Request $request, Discrepancy $discrepancy, PostCorrection $correct): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'regex:'.Money::SIGNED_DOLLARS_PATTERN],
            'hold' => ['required', 'regex:'.Money::SIGNED_DOLLARS_PATTERN],
            'note' => ['required', 'string', 'max:500'],
        ]);

        $row = $correct->handle(
            $discrepancy,
            $request->user(),
            Money::toCents($validated['amount']),
            Money::toCents($validated['hold']),
            $validated['note'],
        );

        return to_route('ops.reconciliation.index')->with('status', "Discrepancy #{$discrepancy->id} resolved with ledger row #{$row->id}.");
    }
}
