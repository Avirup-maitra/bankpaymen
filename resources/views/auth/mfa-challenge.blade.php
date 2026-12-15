<x-guest-layout>
    <div class="mb-4 text-sm text-gray-600 dark:text-gray-400">
        Enter the 6-digit code from your authenticator app, or one of your single-use recovery codes (<code>XXXX-XXXX</code>).
    </div>

    <form method="POST" action="{{ route('mfa.verify') }}">
        @csrf

        <div>
            <x-input-label for="code" :value="__('Authentication / Recovery Code')" />
            <x-text-input id="code" class="block mt-1 w-full tracking-widest"
                          type="text"
                          name="code"
                          required
                          autofocus
                          autocomplete="one-time-code"
                          placeholder="123456 or XXXX-XXXX" />
            <x-input-error :messages="$errors->get('code')" class="mt-2" />
        </div>

        <div class="flex items-center justify-between mt-4">
            <button type="submit" form="mfa-logout-form" class="underline text-sm text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-100">
                Sign out
            </button>
            <x-primary-button>
                Verify &amp; Continue
            </x-primary-button>
        </div>
    </form>

    <form id="mfa-logout-form" method="POST" action="{{ route('logout') }}" class="hidden">
        @csrf
    </form>
</x-guest-layout>
