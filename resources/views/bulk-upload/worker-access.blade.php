@if(auth()->user()->isAdmin() && config('filesystems.bank_worker'))
    @can('reprocess-file')
        <section class="mb-6 p-6 bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 shadow-sm sm:rounded-lg">
            <h3 class="text-lg font-semibold mb-2">Pending upload recovery</h3>
            @if(session('worker_access'))
                <p role="status" class="mb-4">{{ session('worker_access') }}</p>
            @endif
            <p class="text-sm mb-4">If uploads are stuck in RECEIVED, restore read access to the verified files already on the server.</p>
            <form method="POST" action="{{ route('bulk-upload.worker-access') }}" class="flex flex-wrap items-center gap-4">
                @csrf
                <x-primary-button>Restore worker access to pending uploads</x-primary-button>
                @unless(request()->routeIs('bulk-upload.index'))
                    @can('bank-files.view')
                        <a class="underline" href="{{ route('bulk-upload.index') }}">Open Bulk Upload Monitor</a>
                    @endcan
                @endunless
            </form>
        </section>
    @endcan
@endif
