<x-layout title="Sandbox console">
    <p>These buttons ask the provider sandboxes to act like the outside world. No real money.</p>
    @error('provider')
        <p role="alert">{{ $message }}</p>
    @enderror

    <section class="card panel">
        <h2>Simulate a deposit (Increase, inbound ACH)</h2>
        <p class="note">
            @if ($webhookConfigured)
                A webhook secret is set, so the events arrive by webhook.
            @else
                No webhook secret is set, so the app fetches the events from Increase right away.
            @endif
        </p>
        <form method="POST" action="{{ route('ops.sandbox.deposit') }}">
            @csrf
            <label for="amount">Amount in dollars</label>
            <input id="amount" name="amount" inputmode="decimal" value="{{ old('amount', '500.00') }}" required>
            <button type="submit">Simulate deposit</button>
            @error('amount')
                <p role="alert">{{ $message }}</p>
            @enderror
        </form>
    </section>

    <section class="card panel">
        <h2>Fetch deposit events again</h2>
        <p class="note">Use this if a webhook did not arrive. Events already handled are not processed twice.</p>
        <form method="POST" action="{{ route('ops.sandbox.fetch') }}">
            @csrf
            <label for="object_id">Increase object id</label>
            <input id="object_id" name="object_id" required>
            <button type="submit">Fetch events</button>
            @error('object_id')
                <p role="alert">{{ $message }}</p>
            @enderror
        </form>
    </section>

    <section class="card panel">
        <h2>Outbound payments (Increase, ACH)</h2>
        @forelse ($payments as $payment)
            <p>
                #{{ $payment->id }} {{ $payment->description }}, <x-money :cents="$payment->amount_cents" />, <span class="badge">{{ $payment->status->value }}</span>
                <span class="note">{{ $payment->provider_reference }}</span>
            </p>
            @if ($payment->status === \App\Enums\TransactionStatus::Pending)
                <form method="POST" action="{{ route('ops.payments.complete', $payment) }}">
                    @csrf
                    <button type="submit">Complete payment #{{ $payment->id }}</button>
                </form>
            @endif
            <form method="POST" action="{{ route('ops.payments.return', $payment) }}">
                @csrf
                <button type="submit">Return payment #{{ $payment->id }}</button>
            </form>
        @empty
            <p class="note">No payment is waiting. The owner sends one from their dashboard.</p>
        @endforelse
    </section>

    <section class="card panel">
        <h2>Virtual card (Lithic)</h2>
        @if (! $account?->card_token)
            <form method="POST" action="{{ route('ops.card.store') }}">
                @csrf
                <button type="submit">Create the virtual card</button>
            </form>
        @else
            <p>Card ending {{ $account->card_last_four }}.</p>
            <p class="note">
                @if ($cardWebhookConfigured)
                    A webhook secret is set, so the events arrive by webhook.
                @else
                    No webhook secret is set, so the app waits for the event and fetches it. This can take a few seconds.
                @endif
            </p>

            <h3>1. Authorise a purchase</h3>
            <form method="POST" action="{{ route('ops.card.authorize') }}">
                @csrf
                <label>Amount in dollars <input name="amount" inputmode="decimal" value="80.00" required></label>
                <button type="submit">Authorise</button>
            </form>

            <h3>2. Clear (settle) a purchase</h3>
            @if ($authorized->isEmpty())
                <p class="note">No authorised purchase is waiting.</p>
            @else
                <form method="POST" action="{{ route('ops.card.clear') }}">
                    @csrf
                    <label>Purchase
                        <select name="transaction_id">
                            @foreach ($authorized as $purchase)
                                <option value="{{ $purchase->id }}">#{{ $purchase->id }} {{ $purchase->description }} <x-money :cents="$purchase->amount_cents" /></option>
                            @endforeach
                        </select>
                    </label>
                    <label>Settled amount <input name="amount" inputmode="decimal" value="65.00" required></label>
                    <button type="submit">Clear</button>
                </form>
            @endif

            <h3>3. Refund (merchant reverses a settled charge)</h3>
            <form method="POST" action="{{ route('ops.card.refund') }}">
                @csrf
                <label>Amount in dollars <input name="amount" inputmode="decimal" value="65.00" required></label>
                <button type="submit">Refund</button>
            </form>

            <h3>Fetch card events again</h3>
            <form method="POST" action="{{ route('ops.card.fetch') }}">
                @csrf
                <label>Lithic transaction token <input name="token" required></label>
                <button type="submit">Fetch events</button>
            </form>
        @endif
    </section>

    @foreach (['amount', 'transaction_id', 'token'] as $field)
        @error($field)
            <p role="alert">{{ $message }}</p>
        @enderror
    @endforeach
</x-layout>
