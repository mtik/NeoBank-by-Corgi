@props(['rows'])
<div class="scroll" role="region" aria-label="Ledger rows" tabindex="0">
    <table>
        <thead>
            <tr>
                <th>Row</th>
                <th>When (UTC)</th>
                <th>What</th>
                <th class="money">Money moved</th>
                <th class="money">Held (+) / released (-)</th>
                <th>Details</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td>#{{ $row->id }}</td>
                    <td>{{ $row->created_at?->format('Y-m-d H:i') }}</td>
                    <td>{{ str($row->kind->name)->headline() }}</td>
                    <td class="money"><x-money :cents="$row->amount_cents" /></td>
                    <td class="money"><x-money :cents="$row->hold_cents" /></td>
                    <td>
                        @if ($row->available_at)
                            Spendable from {{ $row->available_at->format('Y-m-d H:i') }}.
                        @endif
                        @if ($row->reverses_entry_id)
                            Reverses row #{{ $row->reverses_entry_id }}.
                        @endif
                        @if ($row->created_by && $row->kind === \App\Enums\LedgerKind::Correction)
                            Corrected by {{ $row->creator->name }}.
                        @endif
                        {{ $row->note }}
                        @if ($row->transaction_id)
                            <a href="{{ route('owner.transactions.show', $row->transaction_id) }}">Transaction {{ $row->transaction_id }}</a>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">No rows.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
