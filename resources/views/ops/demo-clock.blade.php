<x-layout title="Demo clock">
    <div class="card panel form-panel">
        <p>Demo time now: <strong>{{ $now->format('Y-m-d H:i') }} UTC</strong></p>
        <p>This is a demo-only control. It moves "now" forward. It cannot move it back.</p>

        <form method="POST" action="{{ route('ops.demo-clock.advance') }}">
            @csrf
            <label for="days">Days to advance (1 to 30)</label>
            <input id="days" name="days" type="number" min="1" max="30" value="{{ old('days', 2) }}" required>
            <button type="submit">Advance time</button>
            @error('days')
                <p role="alert">{{ $message }}</p>
            @enderror
        </form>
    </div>
</x-layout>
