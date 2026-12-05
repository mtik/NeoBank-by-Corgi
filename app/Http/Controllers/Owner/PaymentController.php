<?php

namespace App\Http\Controllers\Owner;

use App\Exceptions\PaymentNotSent;
use App\Http\Controllers\Controller;
use App\Http\Requests\SendPaymentRequest;
use App\Models\DemoClock;
use App\Services\LedgerService;
use App\Services\Money;
use App\Services\SendPayment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PaymentController extends Controller
{
    public function create(Request $request, LedgerService $ledger): View
    {
        $account = $request->user()->businessAccount()->firstOrFail();

        return view('owner.payment', [
            'available' => $ledger->balances($account, DemoClock::now())['available'],
            'requestKey' => old('request_key', (string) Str::uuid()),
        ]);
    }

    public function store(SendPaymentRequest $request, SendPayment $send): RedirectResponse
    {
        $account = $request->user()->businessAccount()->firstOrFail();

        try {
            $payment = $send->handle(
                $account,
                Money::toCents($request->validated('amount')),
                $request->validated('counterparty_name'),
                $request->validated('routing_number'),
                $request->validated('account_number'),
                $request->validated('request_key'),
            );
        } catch (PaymentNotSent $exception) {
            return to_route('owner.dashboard')->withErrors(['provider' => $exception->getMessage()]);
        }

        return to_route('owner.dashboard')->with('status', $payment === null
            ? 'This payment was already submitted. It was not sent again.'
            : "Payment {$payment->id} is pending.");
    }
}
