<x-layout title="Transaction {{ $transaction->id }}">
    <div class="card panel">
        <p>
            {{ str($transaction->type->name)->headline()->lower()->ucfirst() }},
            <x-money :cents="$transaction->amount_cents" />,
            status: <strong><x-transaction-status :transaction="$transaction" :now="$now" /></strong>
        </p>
        @if ($transaction->provider_reference)
            <p class="note">{{ $transaction->provider }} reference: {{ $transaction->provider_reference }}</p>
        @endif
    </div>

    <section class="card panel">
        <h2>Ledger rows</h2>
        <x-ledger-table :rows="$transaction->ledgerEntries" />
    </section>

    <p><a href="{{ route('owner.dashboard') }}">Back to dashboard</a></p>
</x-layout>
