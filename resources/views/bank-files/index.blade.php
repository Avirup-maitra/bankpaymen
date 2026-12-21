<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Bank Files') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            @include('bulk-upload.worker-access')

            @if(session('success'))
                <div class="bg-green-100 dark:bg-green-900/50 border border-green-400 dark:border-green-700 text-green-700 dark:text-green-200 px-4 py-3 rounded relative mb-4" role="alert">
                    <span class="block sm:inline">{{ session('success') }}</span>
                </div>
            @endif

            <div class="mb-6 flex justify-end">
                @can('bulk-upload-bank-files')

@can('uploads.view')
<a href="{{ route('bulk-upload.create') }}" class="inline-flex items-center px-4 py-2 bg-blue-600 border border-transparent rounded-md font-semibold text-sm text-white hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2">
                        Bulk Upload Files
                    </a>
@endcan

                @endcan
            </div>

            @can('bulk-upload-bank-files')
                @if(isset($bulkSessions) && $bulkSessions->count())
                <div class="bg-white dark:bg-gray-800 overflow-hidden shadow-sm sm:rounded-lg mb-6">
                    <div class="p-6 text-gray-900 dark:text-gray-100">
                        <h3 class="text-lg font-semibold mb-4">Bulk Upload Sessions</h3>
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                                <thead>
                                    <tr>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase">Session</th>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase">Bank</th>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase">Status</th>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase">Files</th>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase">Rows OK/Rej</th>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase">Amount</th>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase">Action</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                                    @foreach($bulkSessions as $session)
                                        <tr>
                                            <td class="px-4 py-2 text-sm">{{ $session->created_at->format('Y-m-d H:i') }}</td>
                                            <td class="px-4 py-2 text-sm">{{ $session->bank_type }}</td>
                                            <td class="px-4 py-2 text-sm">{{ $session->status }}</td>
                                            <td class="px-4 py-2 text-sm">{{ $session->files_processed + $session->files_failed }}/{{ $session->total_files_uploaded }}</td>
                                            <td class="px-4 py-2 text-sm"><span class="text-green-600 dark:text-green-400">{{ $session->total_rows_success }}</span> / <span class="text-red-600 dark:text-red-400">{{ $session->total_rows_rejected }}</span></td>
                                            <td class="px-4 py-2 text-sm">{{ number_format($session->total_amount_processed, 2) }}</td>
                                            <td class="px-4 py-2 text-sm"><a class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400" href="{{ route('bank-files.summary', ['session_id' => $session->session_id]) }}">Summary</a></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                @endif
            @endcan


            <div class="bg-white dark:bg-gray-800 overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6 text-gray-900 dark:text-gray-100">

                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                            <thead>
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">File Name</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">Received At</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">Source</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">Status</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">Rows (OK/Rej)</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">Total Amount</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                                @forelse($files as $file)
                                    <tr>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">{{ $file->original_filename }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">{{ $file->received_at->format('Y-m-d H:i') }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">{{ $file->source_type }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full
                                                @if($file->status === 'PROCESSED') bg-green-100 text-green-800 dark:bg-green-900/60 dark:text-green-200
                                                @elseif($file->status === 'REJECTED') bg-red-100 text-red-800 dark:bg-red-900/60 dark:text-red-200
                                                @elseif($file->status === 'PARTIAL') bg-yellow-100 text-yellow-800 dark:bg-yellow-900/60 dark:text-yellow-200
                                                @else bg-blue-100 text-blue-800 dark:bg-blue-900/60 dark:text-blue-200 @endif">
                                                {{ $file->status }}
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            {{ $file->total_rows }}
                                            <span class="text-green-600 dark:text-green-400">({{ $file->success_rows }})</span> /
                                            <span class="text-red-600 dark:text-red-400">({{ $file->rejected_rows }})</span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">{{ number_format($file->total_amount, 2) }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">

@can('bank-files.view')
<a href="{{ route('bank-files.show', $file) }}" class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400 dark:hover:text-indigo-600 mr-2">View</a>
@endcan


                                            @if($file->rejected_rows > 0)

@can('bank-files.download')
<a href="{{ route('bank-files.download-rejects', $file) }}" class="text-red-600 hover:text-red-900 dark:text-red-400 dark:hover:text-red-600">Rejects CSV</a>
@endcan

                                            @endif

                                            @if($file->error_summary)

@can('bank-files.download')
<a href="{{ route('bank-files.download-error-summary', $file) }}" class="text-orange-600 hover:text-orange-900 ml-2">Error Log</a>
@endcan

                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="px-6 py-4 text-center text-sm text-gray-500">No files found.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-4">
                        {{ $files->links() }}
                    </div>

                </div>
            </div>
        </div>
    </div>
</x-app-layout>
