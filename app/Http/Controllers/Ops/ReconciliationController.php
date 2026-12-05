<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\BusinessAccount;
use App\Models\Discrepancy;
use App\Services\PullExternalRecords;
use App\Services\Reconcile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ReconciliationController extends Controller
{
    public function index(): View
    {
        return view('ops.reconciliation', [
            // Open ones first, then the newest.
            'discrepancies' => Discrepancy::query()
                ->with(['transaction', 'externalRecord', 'correctionEntry.creator'])
                ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
                ->latest('id')
                ->get(),
        ]);
    }

    public function run(PullExternalRecords $pull, Reconcile $reconcile): RedirectResponse
    {
        try {
            $read = $pull->handle(BusinessAccount::query()->oldest('id')->firstOrFail());
        } catch (RequestException|ConnectionException $exception) {
            report($exception);

            return to_route('ops.reconciliation.index')
                ->withErrors(['provider' => 'A provider could not be read, so nothing was compared: '.$exception->getMessage()]);
        }

        $open = $reconcile->handle();

        return to_route('ops.reconciliation.index')->with('status', "Read {$read} provider records. Open differences: {$open}.");
    }
}
