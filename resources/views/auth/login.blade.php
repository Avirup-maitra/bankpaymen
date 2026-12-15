<x-guest-layout>
    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ route('login') }}">
        @csrf

        <!-- Email Address or Employee Number -->
        <div>
            <x-input-label for="email" :value="__('Email or Employee Number')" />
            <x-text-input id="email" class="block mt-1 w-full" type="text" name="email" :value="old('email')" required autofocus autocomplete="username" placeholder="e.g. EMP001 or name@company.com" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('Password')" />

            <x-text-input id="password" class="block mt-1 w-full"
                            type="password"
                            name="password"
                            required autocomplete="current-password" />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Captcha -->
        @if(config('auth.login_captcha', true))
            <div class="mt-4">
                <x-input-label for="captcha" :value="__('Security Captcha')" />
                <div class="mt-1 flex items-center gap-2">
                    <img id="login-captcha-img" src="{{ route('captcha.image') }}" alt="Security captcha" width="200" height="54" class="rounded border border-gray-300 dark:border-gray-600 bg-slate-100" style="height:54px;width:200px;flex-shrink:0;">
                    <button type="button" id="refresh-captcha-btn" class="px-3 py-2 text-xs font-semibold rounded-md border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="Refresh captcha">↻ Refresh</button>
                </div>
                <x-text-input id="captcha" class="block mt-2 w-full uppercase tracking-widest"
                                type="text"
                                name="captcha"
                                maxlength="10"
                                required autocomplete="off"
                                placeholder="Enter the 6 characters above" />
                <x-input-error :messages="$errors->get('captcha')" class="mt-2" />
            </div>
            <script>
                (() => {
                    const img = document.getElementById('login-captcha-img');
                    const btn = document.getElementById('refresh-captcha-btn');
                    const input = document.getElementById('captcha');
                    if (!img || !btn) return;
                    const base = @js(route('captcha.image'));
                    btn.addEventListener('click', () => {
                        img.src = base + '?t=' + Date.now();
                        if (input) {
                            input.value = '';
                            input.focus();
                        }
                    });
                })();
            </script>
        @endif

        <!-- Remember Me -->
        <div class="block mt-4">
            <label for="remember_me" class="inline-flex items-center">
                <input id="remember_me" type="checkbox" class="rounded dark:bg-gray-900 border-gray-300 dark:border-gray-700 text-indigo-600 shadow-sm focus:ring-indigo-500 dark:focus:ring-indigo-600 dark:focus:ring-offset-gray-800" name="remember">
                <span class="ms-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Remember me') }}</span>
            </label>
        </div>

        <div class="flex items-center justify-end mt-4">
            @if (Route::has('password.request'))
                <a class="underline text-sm text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-100 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 dark:focus:ring-offset-gray-800" href="{{ route('password.request') }}">
                    {{ __('Forgot your password?') }}
                </a>
            @endif

            <x-primary-button class="ms-3">
                {{ __('Log in') }}
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
