<x-layout title="Dashboard">
    <div class="account-bar">
        <div class="account-details">
            <p class="account-name">{{ $account->name }}</p>
            @if ($account->card_last_four)
                <span class="badge">Virtual card ending {{ $account->card_last_four }}</span>
            @endif
        </div>
        <a class="button" href="{{ route('owner.payments.create') }}">Send a payment</a>
    </div>
    @error('provider')
        <p role="alert">{{ $message }}</p>
    @enderror

    <section class="card balance-card">
        <div class="balance-summary">
            <h2>Available to spend</h2>
            <p class="balance-amount"><strong><x-money :cents="$balances['available']" /></strong></p>
            <p class="note">As of {{ $now->format('Y-m-d H:i') }} UTC (demo clock).</p>
        </div>
        <div class="balance-breakdown">
            <table>
                <tr><th scope="row">Posted balance (money that has really moved)</th><td class="money"><x-money :cents="$balances['posted']" /></td></tr>
                <tr><th scope="row">Minus holds (reserved, not yet moved)</th><td class="money"><x-money :cents="$balances['holds']" /></td></tr>
                <tr><th scope="row">Minus pending deposits (arrived, not spendable yet)</th><td class="money"><x-money :cents="$balances['pending_deposits']" /></td></tr>
            </table>
            <p><a href="{{ route('owner.calculation') }}">How is this calculated?</a></p>
        </div>
    </section>

    <section class="card panel">
        <h2>Transactions</h2>
        <div class="scroll" role="region" aria-label="Transactions" tabindex="0">
            <table>
                <thead>
                    <tr><th>Date (UTC)</th><th>Type</th><th>Status</th><th class="money">Amount</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse ($transactions as $transaction)
                        <tr>
                            <td>{{ $transaction->created_at->format('Y-m-d H:i') }}</td>
                            <td>
                                {{ str($transaction->type->name)->headline()->lower()->ucfirst() }}
                                <span class="note">{{ $transaction->description }}</span>
                            </td>
                            <td><x-transaction-status :transaction="$transaction" :now="$now" /></td>
                            <td class="money"><x-money :cents="$transaction->amount_cents" /></td>
                            <td><a href="{{ route('owner.transactions.show', $transaction) }}">Ledger rows</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="5">No transactions yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($corrections->isNotEmpty())
        <section class="card panel">
            <h2>Corrections</h2>
            <p class="note">Changes made by our operations team after checking against the bank and card partners.</p>
            <x-ledger-table :rows="$corrections" />
        </section>
    @endif
</x-layout>
