<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Ops\Concerns\CallsProvider;
use App\Models\ProviderEvent;
use App\Services\Increase\IncreaseAdapter;
use App\Services\Lithic\LithicAdapter;
use App\Services\ReceiveProviderEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class EventController extends Controller
{
    use CallsProvider;

    public function index(): View
    {
        return view('ops.events', ['events' => ProviderEvent::query()->latest('id')->simplePaginate(50)]);
    }

    // The stored raw event goes down the same road as a webhook, so the same duplicate rules apply.
    public function redeliver(ProviderEvent $event, ReceiveProviderEvent $receive): RedirectResponse
    {
        $adapter = app(match ($event->provider) {
            IncreaseAdapter::PROVIDER => IncreaseAdapter::class,
            LithicAdapter::PROVIDER => LithicAdapter::class,
        });

        return $this->callProvider(function () use ($event, $receive, $adapter): string {
            $result = $receive->handle($adapter, $event->event_id, $event->event_type, $event->payload);

            return "Event {$event->event_id} delivered again: {$result->outcome->value}.";
        }, 'ops.events.index');
    }
}
