<x-layout title="Reconciliation">
    <p>Reads what Increase and Lithic say happened and compares it with our books. It changes no money.</p>
    <form method="POST" action="{{ route('ops.reconciliation.run') }}">
        @csrf
        <button type="submit">Run reconciliation</button>
    </form>
    @error('provider')
        <p role="alert">{{ $message }}</p>
    @enderror

    <section class="card panel">
        <h2>Discrepancies</h2>
        <div class="scroll" role="region" aria-label="Discrepancies" tabindex="0">
            <table>
                <thead>
                    <tr><th>#</th><th>Difference</th><th>Ours</th><th>Provider's</th><th>State</th></tr>
                </thead>
                <tbody>
                    @forelse ($discrepancies as $discrepancy)
                        <tr>
                            <td><a href="{{ route('ops.discrepancies.show', $discrepancy) }}">#{{ $discrepancy->id }}</a></td>
                            <td>{{ $discrepancy->type->label() }}</td>
                            <td>
                                @if ($discrepancy->transaction)
                                    Transaction {{ $discrepancy->transaction->id }}:
                                    <x-money :cents="$discrepancy->transaction->amount_cents" />, {{ $discrepancy->transaction->status->value }}
                                @else
                                    nothing
                                @endif
                            </td>
                            <td>
                                @if ($discrepancy->externalRecord)
                                    {{ $discrepancy->externalRecord->provider }} {{ str_replace('_', ' ', $discrepancy->externalRecord->type) }}:
                                    <x-money :cents="$discrepancy->externalRecord->amount_cents" />, {{ $discrepancy->externalRecord->status }}
                                @else
                                    nothing
                                @endif
                            </td>
                            <td>
                                <span class="badge">{{ $discrepancy->status->value }}</span>
                                @if ($discrepancy->correctionEntry)
                                    <span class="note">row #{{ $discrepancy->correctionEntry->id }} by {{ $discrepancy->correctionEntry->creator->name }}: {{ $discrepancy->correctionEntry->note }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5">None found yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</x-layout>
