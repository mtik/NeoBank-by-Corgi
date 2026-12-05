<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\DemoClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DemoClockController extends Controller
{
    public function show(): View
    {
        return view('ops.demo-clock', ['now' => DemoClock::now()]);
    }

    public function advance(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'days' => ['required', 'integer', 'between:1,30'],
        ]);

        DemoClock::advanceDays((int) $validated['days']);

        return to_route('ops.demo-clock.show');
    }
}
