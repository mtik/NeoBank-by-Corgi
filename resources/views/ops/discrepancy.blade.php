<x-layout title="Discrepancy #{{ $discrepancy->id }}">
    <p><strong>{{ $discrepancy->type->label() }}</strong>, <span class="badge">{{ $discrepancy->status->value }}</span></p>

    <section class="card panel">
        <h2>The provider says</h2>
        @if ($record = $discrepancy->externalRecord)
            <p>
                {{ $record->provider }} {{ str_replace('_', ' ', $record->type) }}, <x-money :cents="$record->amount_cents" />, {{ $record->status }}
                <span class="note">{{ $record->provider_reference }}</span>
            </p>
            <details>
                <summary>Raw record</summary>
                <pre class="scroll">{{ $record->payload }}</pre>
            </details>
        @else
            <p>Nothing. The provider has no record of it.</p>
        @endif
    </section>

    <section class="card panel">
        <h2>Our books say</h2>
        @if ($transaction = $discrepancy->transaction)
            <p>
                Transaction {{ $transaction->id }}, <x-money :cents="$transaction->amount_cents" />, {{ $transaction->status->value }}
                <span class="note">{{ $transaction->description }}</span>
            </p>
            <div class="scroll" role="region" aria-label="Ledger entries" tabindex="0">
                <table>
                    <thead><tr><th>Row</th><th>What</th><th class="money">Money moved</th><th class="money">Held</th><th>Note</th></tr></thead>
                    <tbody>
                        @foreach ($transaction->ledgerEntries as $row)
                            <tr>
                                <td>#{{ $row->id }}</td>
                                <td>{{ str($row->kind->name)->headline() }}</td>
                                <td class="money"><x-money :cents="$row->amount_cents" /></td>
                                <td class="money"><x-money :cents="$row->hold_cents" /></td>
                                <td>{{ $row->note }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p>Nothing. We have no transaction for it.</p>
        @endif
    </section>

    @if ($discrepancy->status === \App\Enums\DiscrepancyStatus::Open)
        <section class="card panel form-panel">
            <h2>Post a correction</h2>
            <p class="note">This adds one ledger row with your name and note. No existing row changes. Check the suggested amounts.</p>
            <form method="POST" action="{{ route('ops.discrepancies.resolve', $discrepancy) }}">
                @csrf
                <p>
                    <label for="amount">Change to money moved (negative takes money away)</label>
                    <input id="amount" name="amount" value="{{ old('amount', \App\Services\Money::toDollars($suggested['amount'])) }}" required>
                </p>
                <p>
                    <label for="hold">Change to holds (negative releases)</label>
                    <input id="hold" name="hold" value="{{ old('hold', \App\Services\Money::toDollars($suggested['hold'])) }}" required>
                </p>
                <p>
                    <label for="note">Why</label>
                    <input id="note" name="note" size="60" maxlength="500" value="{{ old('note') }}" required>
                </p>
                @foreach (['amount', 'hold', 'note'] as $field)
                    @error($field)
                        <p role="alert">{{ $message }}</p>
                    @enderror
                @endforeach
                <button type="submit">Post correction</button>
            </form>
        </section>
    @elseif ($discrepancy->correctionEntry)
        <h2>Correction</h2>
        <p>
            Ledger row #{{ $discrepancy->correctionEntry->id }} by {{ $discrepancy->correctionEntry->creator->name }}:
            money <x-money :cents="$discrepancy->correctionEntry->amount_cents" />,
            holds <x-money :cents="$discrepancy->correctionEntry->hold_cents" />.
            {{ $discrepancy->correctionEntry->note }}
        </p>
    @endif

    <p><a href="{{ route('ops.reconciliation.index') }}">Back to reconciliation</a></p>
</x-layout>
