<x-guest-layout>
    <div class="auth-card-head">
        <h2>Choose a new password</h2>
        <p>Use at least 10 characters with uppercase, lowercase, a number, and a symbol.</p>
    </div>

    <form method="POST" action="{{ route('password.store') }}" class="auth-form">
        @csrf

        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        <div class="auth-field">
            <label for="email" class="auth-label">Official Email Address</label>
            <input id="email" class="auth-input" type="email" name="email" value="{{ old('email', $request->email) }}" required autofocus autocomplete="username">
            <x-input-error :messages="$errors->get('email')" class="auth-error" />
        </div>

        <div class="auth-field">
            <label for="password" class="auth-label">New Password</label>
            <input id="password" class="auth-input" type="password" name="password" required autocomplete="new-password" placeholder="Create a strong password">
            <x-input-error :messages="$errors->get('password')" class="auth-error" />
        </div>

        <div class="auth-field">
            <label for="password_confirmation" class="auth-label">Confirm New Password</label>
            <input id="password_confirmation" class="auth-input" type="password" name="password_confirmation" required autocomplete="new-password" placeholder="Re-enter your new password">
            <x-input-error :messages="$errors->get('password_confirmation')" class="auth-error" />
        </div>

        <button type="submit" class="auth-submit-btn">
            <span>Update Password</span>
            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 10h12M11 5l5 5-5 5"/></svg>
        </button>
    </form>

    <div class="auth-card-foot">
        <a class="auth-link" href="{{ route('login') }}">← Back to sign in</a>
    </div>
</x-guest-layout>
