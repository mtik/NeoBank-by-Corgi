<x-layout title="Send a payment">
    <div class="card panel form-panel">
        <p>Available to spend: <strong><x-money :cents="$available" /></strong></p>
        <p class="note">Sent by ACH (US bank transfer). The amount is reserved as soon as you submit.</p>

        <form method="POST" action="{{ route('owner.payments.store') }}">
            @csrf
            <input type="hidden" name="request_key" value="{{ $requestKey }}">
            @foreach ([
                'amount' => ['Amount in dollars', ''],
                'counterparty_name' => ['Who you are paying (up to 22 characters)', ''],
                'routing_number' => ['Their routing number (9 digits)', '101050001'],
                'account_number' => ['Their account number', '987654321'],
            ] as $field => [$label, $default])
                <p>
                    <label for="{{ $field }}">{{ $label }}</label>
                    <input id="{{ $field }}" name="{{ $field }}" value="{{ old($field, $default) }}" required>
                </p>
                @error($field)
                    <p role="alert">{{ $message }}</p>
                @enderror
            @endforeach
            @error('request_key')
                <p role="alert">{{ $message }}</p>
            @enderror
            <button type="submit">Send payment</button>
        </form>
    </div>
</x-layout>
