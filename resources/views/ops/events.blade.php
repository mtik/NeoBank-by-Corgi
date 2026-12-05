<x-layout title="Event inbox">
    <p>
        Every message received from Increase and Lithic, stored before it was acted on.
        "Deliver again" sends the stored message through the same path as a webhook.
        A message already handled becomes <strong>duplicate</strong> and moves no money.
    </p>
    @error('provider')
        <p role="alert">{{ $message }}</p>
    @enderror

    <div class="card table-card">
        <div class="scroll" role="region" aria-label="Event inbox" tabindex="0">
            <table>
                <thead>
                    <tr><th>Received (UTC)</th><th>Provider and type</th><th>Outcome</th><th>Message</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse ($events as $event)
                        <tr>
                            <td>{{ $event->created_at->format('Y-m-d H:i:s') }}</td>
                            <td>{{ $event->provider }}<br>{{ $event->event_type }}</td>
                            <td>
                                <strong class="badge">{{ $event->outcome?->value ?? 'not processed' }}</strong>
                                @if ($event->error)
                                    <br><span class="note">{{ $event->error }}</span>
                                @endif
                            </td>
                            <td>
                                <span class="note">{{ $event->event_id }}</span>
                                <details>
                                    <summary>Raw payload</summary>
                                    <pre class="event-payload">{{ $event->payload }}</pre>
                                </details>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('ops.events.redeliver', $event) }}">
                                    @csrf
                                    <button class="button-secondary" type="submit">Deliver again</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5">No events yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($events->hasPages())
        <p class="pagination">
            @if ($events->previousPageUrl())
                <a href="{{ $events->previousPageUrl() }}">Newer</a>
            @endif
            @if ($events->nextPageUrl())
                <a href="{{ $events->nextPageUrl() }}">Older</a>
            @endif
        </p>
    @endif
</x-layout>
