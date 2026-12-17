<x-guest-layout>
    <div class="auth-card-head">
        <h2>Sign in to your account</h2>
        <p>Enter your official email address or employee number to continue.</p>
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4 auth-status" :status="session('status')" />

    <form method="POST" action="{{ route('login') }}" class="auth-form">
        @csrf

        <div class="auth-field">
            <label for="email" class="auth-label">Email or Employee Number</label>
            <input id="email" class="auth-input" type="text" name="email" value="{{ old('email') }}" required autofocus autocomplete="username" placeholder="e.g. EMP001 or name@bridgeroof.co.in">
            <x-input-error :messages="$errors->get('email')" class="auth-error" />
        </div>

        <div class="auth-field">
            <div class="auth-label-row">
                <label for="password" class="auth-label">Password</label>
                @if (Route::has('password.request'))
                    <a class="auth-link" href="{{ route('password.request') }}">Forgot password?</a>
                @endif
            </div>
            <div class="auth-pw-wrap">
                <input id="password" class="auth-input auth-input-pw" type="password" name="password" required autocomplete="current-password" placeholder="Enter your password">
                <button type="button" id="toggle-pw-btn" class="auth-pw-toggle" aria-label="Show password" aria-pressed="false">Show</button>
            </div>
            <x-input-error :messages="$errors->get('password')" class="auth-error" />
        </div>

        @if(config('auth.login_captcha', true))
            <div class="auth-field">
                <label for="captcha" class="auth-label">Security Captcha</label>
                <div class="auth-captcha-box">
                    <div class="auth-captcha-row">
                        <img id="login-captcha-img" src="{{ route('captcha.image') }}" alt="Security captcha" width="200" height="54" class="auth-captcha-img">
                        <button type="button" id="refresh-captcha-btn" class="auth-captcha-refresh" aria-label="Refresh captcha">
                            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path d="M16.5 10a6.5 6.5 0 11-1.9-4.6M16.5 3.5v3.5H13"/></svg>
                            <span>Refresh</span>
                        </button>
                    </div>
                    <input id="captcha" class="auth-input auth-captcha-input" type="text" name="captcha" maxlength="10" required autocomplete="off" placeholder="Type the 6 characters shown above">
                </div>
                <x-input-error :messages="$errors->get('captcha')" class="auth-error" />
            </div>
            <script>
                (() => {
                    const img = document.getElementById('login-captcha-img');
                    const btn = document.getElementById('refresh-captcha-btn');
                    const input = document.getElementById('captcha');
                    if (img && btn) {
                        const base = @js(route('captcha.image'));
                        btn.addEventListener('click', () => {
                            img.src = base + '?t=' + Date.now();
                            if (input) {
                                input.value = '';
                                input.focus();
                            }
                        });
                    }
                })();
            </script>
        @endif

        <div class="auth-options">
            <label for="remember_me" class="auth-remember">
                <input id="remember_me" type="checkbox" name="remember">
                <span>Keep me signed in on this device</span>
            </label>
        </div>

        <button type="submit" class="auth-submit-btn">
            <span>Sign in</span>
            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 10h12M11 5l5 5-5 5"/></svg>
        </button>
    </form>

    <div class="auth-card-foot">
        Need login access or an employee-ID reset? Contact your Finance / System Administrator.
    </div>

    <script>
        (() => {
            const pw = document.getElementById('password');
            const toggle = document.getElementById('toggle-pw-btn');
            if (!pw || !toggle) return;
            toggle.addEventListener('click', () => {
                const show = pw.type === 'password';
                pw.type = show ? 'text' : 'password';
                toggle.textContent = show ? 'Hide' : 'Show';
                toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
                toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                pw.focus();
            });
        })();
    </script>
</x-guest-layout>
