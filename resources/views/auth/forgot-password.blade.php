<x-guest-layout>
    <div class="auth-card-head">
        <h2>Reset your password</h2>
        <p>Enter your registered official email and we will send you a password reset link valid for 60 minutes.</p>
    </div>

    <div class="auth-info-box">
        Employee-number-only accounts (without an email address) cannot receive reset emails. Please contact your administrator to reset your password.
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4 auth-status" :status="session('status')" />

    <form method="POST" action="{{ route('password.email') }}" class="auth-form">
        @csrf

        <div class="auth-field">
            <label for="email" class="auth-label">Official Email Address</label>
            <input id="email" class="auth-input" type="email" name="email" value="{{ old('email') }}" required autofocus placeholder="name@bridgeroof.co.in">
            <x-input-error :messages="$errors->get('email')" class="auth-error" />
        </div>

        <button type="submit" class="auth-submit-btn">
            <span>Email Password Reset Link</span>
            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 10h12M11 5l5 5-5 5"/></svg>
        </button>
    </form>

    <div class="auth-card-foot">
        <a class="auth-link" href="{{ route('login') }}">← Back to sign in</a>
    </div>
</x-guest-layout>
