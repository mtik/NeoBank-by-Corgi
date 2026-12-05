@props(['transaction', 'now'])
<span class="badge">
    @if ($transaction->type === \App\Enums\TransactionType::Deposit)
        @php($pending = $transaction->ledgerEntries->first(fn ($entry) => $entry->isPendingDeposit($now)))
        {{ $pending ? 'pending until '.$pending->available_at->format('Y-m-d H:i').' UTC' : 'available' }}
    @else
        {{ $transaction->status->value }}
    @endif
</span>
