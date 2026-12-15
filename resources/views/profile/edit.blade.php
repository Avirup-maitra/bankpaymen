<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Profile') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('operations.messages')
            @if(auth()->user()->must_change_password)
                <div class="p-4 rounded-lg border border-amber-400 bg-amber-50 text-amber-900 dark:bg-amber-900/30 dark:border-amber-600 dark:text-amber-100 text-sm" role="alert">
                    <strong>Password change required:</strong> Please update your default/temporary password below (choose a new password different from your current one) to access the workspace.
                </div>
            @endif
            @if(in_array(auth()->user()->role, ['ADMIN', 'SUPERUSER'], true) && ! auth()->user()->mfa_enabled)
                <div class="p-4 rounded-lg border border-sky-400 bg-sky-50 text-sky-900 dark:bg-sky-900/30 dark:border-sky-600 dark:text-sky-100 text-sm" role="status">
                    <strong>Security recommendation:</strong> Enable Two-Factor Authentication (2FA) below to protect your {{ auth()->user()->role }} account.
                </div>
            @endif

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-password-form')
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg" id="two-factor-auth">
                <div class="max-w-2xl space-y-4">
                    <header>
                        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">
                            Two-Factor Authentication (Offline TOTP)
                        </h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                            Protect your account with time-based 6-digit codes from any offline authenticator app (Microsoft Authenticator, Google Authenticator, Aegis, etc.).
                        </p>
                    </header>

                    @if(session('mfa_recovery_codes_once'))
                        <div class="p-4 rounded-lg border border-emerald-400 bg-emerald-50 text-emerald-950 dark:bg-emerald-900/30 dark:border-emerald-600 dark:text-emerald-100 text-sm">
                            <p class="font-semibold mb-2">Save your one-time recovery codes now (shown once only):</p>
                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 font-mono text-xs">
                                @foreach(session('mfa_recovery_codes_once') as $recoveryCode)
                                    <span class="px-2 py-1 rounded bg-white dark:bg-gray-900 border border-emerald-300 dark:border-emerald-700 text-center">{{ $recoveryCode }}</span>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if(auth()->user()->mfa_enabled)
                        <p class="text-sm text-emerald-700 dark:text-emerald-400 font-medium">
                            Status: Enabled{{ auth()->user()->mfa_confirmed_at ? ' since '.auth()->user()->mfa_confirmed_at->format('d M Y H:i') : '' }}
                            · {{ count(auth()->user()->mfa_recovery_codes ?? []) }} recovery code(s) remaining
                        </p>

                        <details class="pt-2">
                            <summary class="cursor-pointer text-sm font-medium text-gray-700 dark:text-gray-300">Regenerate recovery codes</summary>
                            <form method="POST" action="{{ route('mfa.recovery.regenerate') }}" class="mt-3 space-y-3">
                                @csrf
                                <div>
                                    <x-input-label for="mfa_regen_password" :value="__('Current Password')" />
                                    <x-text-input id="mfa_regen_password" name="password" type="password" class="mt-1 block w-full" required autocomplete="current-password" />
                                    <x-input-error :messages="$errors->mfaRecovery->get('password')" class="mt-2" />
                                </div>
                                <x-secondary-button type="submit">Generate new recovery codes</x-secondary-button>
                            </form>
                        </details>

                        <details class="pt-2">
                            <summary class="cursor-pointer text-sm font-medium text-red-700 dark:text-red-400">Disable two-factor authentication</summary>
                            <form method="POST" action="{{ route('mfa.disable') }}" class="mt-3 space-y-3">
                                @csrf
                                @method('DELETE')
                                <div>
                                    <x-input-label for="mfa_disable_password" :value="__('Current Password')" />
                                    <x-text-input id="mfa_disable_password" name="password" type="password" class="mt-1 block w-full" required autocomplete="current-password" />
                                    <x-input-error :messages="$errors->mfaDisable->get('password')" class="mt-2" />
                                </div>
                                <div>
                                    <x-input-label for="mfa_disable_code" :value="__('6-digit Authenticator Code or Recovery Code')" />
                                    <x-text-input id="mfa_disable_code" name="code" type="text" class="mt-1 block w-full" required autocomplete="one-time-code" />
                                    <x-input-error :messages="$errors->mfaDisable->get('code')" class="mt-2" />
                                </div>
                                <x-danger-button type="submit">Disable 2FA</x-danger-button>
                            </form>
                        </details>
                    @else
                        @php($pendingSecret = session('mfa.pending_secret'))
                        @if($pendingSecret)
                            <div class="p-4 rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-900 space-y-3 text-sm">
                                <p>Add a new time-based account in your authenticator app using this setup key (SHA1, 6 digits, 30 seconds):</p>
                                <div class="font-mono text-base font-semibold tracking-wider select-all break-all p-2 rounded bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700">{{ $pendingSecret }}</div>
                                <p class="text-xs text-gray-500 break-all">URI: <code>{{ \App\Services\TotpService::provisioningUri(auth()->user(), $pendingSecret) }}</code></p>
                                <form method="POST" action="{{ route('mfa.confirm') }}" class="space-y-3 pt-2">
                                    @csrf
                                    <div>
                                        <x-input-label for="mfa_confirm_code" :value="__('Enter 6-digit code from app to confirm')" />
                                        <x-text-input id="mfa_confirm_code" name="code" type="text" class="mt-1 block w-full" required autocomplete="one-time-code" placeholder="123456" />
                                        <x-input-error :messages="$errors->mfaSetup->get('code')" class="mt-2" />
                                    </div>
                                    <x-primary-button type="submit">Verify &amp; Enable 2FA</x-primary-button>
                                </form>
                            </div>
                        @else
                            <p class="text-sm text-gray-600 dark:text-gray-400">Status: <strong>Not enabled</strong></p>
                            <form method="POST" action="{{ route('mfa.setup') }}">
                                @csrf
                                <x-primary-button type="submit">Set up 2FA</x-primary-button>
                            </form>
                        @endif
                    @endif
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg" id="active-sessions">
                <div class="max-w-3xl space-y-4">
                    <header>
                        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">
                            Active Sessions &amp; Sign-Out Controls
                        </h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                            Sign out every other browser or device signed into your account immediately.
                        </p>
                    </header>

                    @if($supportsSessionListing && ! empty($activeSessions))
                        <div class="overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead>
                                    <tr class="text-left border-b border-gray-200 dark:border-gray-700 text-gray-500">
                                        <th class="py-2 pr-4">Device / Browser</th>
                                        <th class="py-2 pr-4">IP Address</th>
                                        <th class="py-2 pr-4">Last Activity</th>
                                        <th class="py-2">Session</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($activeSessions as $sess)
                                        <tr class="border-b border-gray-100 dark:border-gray-700/50">
                                            <td class="py-2 pr-4">{{ $sess['user_agent'] }}</td>
                                            <td class="py-2 pr-4 font-mono text-xs">{{ $sess['ip_address'] }}</td>
                                            <td class="py-2 pr-4">{{ $sess['last_activity']->format('d M Y H:i') }}</td>
                                            <td class="py-2">{{ $sess['is_current'] ? 'This device' : 'Other' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @elseif(! $supportsSessionListing)
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            Per-device listing becomes visible once the server switches to <code>SESSION_DRIVER=database</code>. Revoking other sessions below still works immediately on the current driver via session versioning.
                        </p>
                    @endif

                    <form method="POST" action="{{ route('profile.sessions.revoke') }}" class="space-y-3 max-w-md">
                        @csrf
                        <div>
                            <x-input-label for="revoke_sessions_password" :value="__('Confirm Password to Sign Out Other Sessions')" />
                            <x-text-input id="revoke_sessions_password" name="password" type="password" class="mt-1 block w-full" required autocomplete="current-password" />
                            <x-input-error :messages="$errors->revokeSessions->get('password')" class="mt-2" />
                        </div>
                        <x-secondary-button type="submit">Sign out all other devices</x-secondary-button>
                    </form>
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.delete-user-form')
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
