<x-layout title="How is this calculated?">
    <div class="card panel">
        <p>
            Available to spend <strong><x-money :cents="$balances['available']" /></strong>
            = posted balance <x-money :cents="$balances['posted']" />
            - holds <x-money :cents="$balances['holds']" />
            - pending deposits <x-money :cents="$balances['pending_deposits']" />
        </p>
        <p class="note">
            As of {{ $now->format('Y-m-d H:i') }} UTC (demo clock). Every number is a sum of ledger rows.
            Rows are only ever added, never edited.
        </p>
    </div>

    <section class="card panel">
        <h2>Posted balance: <x-money :cents="$balances['posted']" /></h2>
        <p>The sum of "money moved".</p>
        <x-ledger-table :rows="$rows['posted']" />
    </section>

    <section class="card panel">
        <h2>Holds: <x-money :cents="$balances['holds']" /></h2>
        <p>The sum of "held / released".</p>
        <x-ledger-table :rows="$rows['holds']" />
    </section>

    <section class="card panel">
        <h2>Pending deposits: <x-money :cents="$balances['pending_deposits']" /></h2>
        <p>Deposits that are not spendable yet.</p>
        <x-ledger-table :rows="$rows['pending_deposits']" />
    </section>
</x-layout>
