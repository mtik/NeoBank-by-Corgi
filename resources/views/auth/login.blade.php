<x-layout title="Log in">
    <form class="auth-form" method="POST" action="{{ route('login') }}">
        @csrf
        <p>
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
        </p>
        <p>
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
        </p>
        @error('email')
            <p role="alert">{{ $message }}</p>
        @enderror
        <button type="submit">Log in</button>
    </form>
</x-layout>
