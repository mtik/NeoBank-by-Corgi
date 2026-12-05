<x-layout title="Ops home">
    <ul class="grid gap-4 sm:grid-cols-2">
        <li><a class="card quick-link" href="{{ route('ops.events.index') }}">Event inbox</a></li>
        <li><a class="card quick-link" href="{{ route('ops.reconciliation.index') }}">Reconciliation</a></li>
        <li><a class="card quick-link" href="{{ route('ops.sandbox.show') }}">Sandbox console</a></li>
        <li><a class="card quick-link" href="{{ route('ops.demo-clock.show') }}">Demo clock</a></li>
    </ul>
</x-layout>
