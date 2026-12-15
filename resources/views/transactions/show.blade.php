<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Transaction Details') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 overflow-hidden shadow-sm sm:rounded-lg p-6">

                <div class="mb-6 flex justify-between items-center flex-wrap gap-3">
                     <h3 class="text-lg font-bold">Transaction Information</h3>
@can('transactions.history')
<a class="text-blue-600 dark:text-blue-400 hover:underline" href="{{ route('transactions.history',$bankTransaction) }}">Response history & investigation notes ↗</a>
@endcan

                     <div>
                         <span class="px-2 py-1 rounded text-white {{ $bankTransaction->import_status === 'OK' ? 'bg-green-600' : 'bg-red-600' }}">
                             {{ $bankTransaction->import_status }}
                         </span>
                     </div>
                </div>

                @if($bankTransaction->reject_reason)
                <div class="mb-6 bg-red-100 dark:bg-red-900/50 border border-red-400 dark:border-red-700 text-red-700 dark:text-red-200 px-4 py-3 rounded relative">
                    <strong>Reject Reason:</strong> {{ $bankTransaction->reject_reason }}
                </div>
                @endif

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <!-- Standard Fields -->
                    <div class="border p-4 rounded dark:border-gray-600">
                        <h4 class="font-bold mb-2 border-b pb-1 dark:border-gray-600">Core Data</h4>
                        <div class="grid grid-cols-2 gap-2 text-sm">
                            <div class="font-semibold">Amount:</div>
                            <div>{{ number_format($bankTransaction->amount, 2) }}</div>

                            <div class="font-semibold">Transaction Date:</div>
                            <div>{{ $bankTransaction->transaction_date ? $bankTransaction->transaction_date->format('Y-m-d') : '-' }}</div>

                            <div class="font-semibold">Liquidation Date:</div>
                            <div>{{ $bankTransaction->liquidation_date ? $bankTransaction->liquidation_date->format('Y-m-d') : '-' }}</div>

                            <div class="font-semibold">Payment Ref:</div>
                            <div>{{ $bankTransaction->payment_ref_no }}</div>

                            <div class="font-semibold">Customer Ref:</div>
                            <div>{{ $bankTransaction->customer_ref_no }}</div>

                            <div class="font-semibold">Bank Status:</div>
                            <div>{{ $bankTransaction->bank_status }}</div>
                        </div>
                    </div>

                    <div class="border p-4 rounded dark:border-gray-600">
                        <h4 class="font-bold mb-2 border-b pb-1 dark:border-gray-600">Beneficiary</h4>
                        <div class="grid grid-cols-2 gap-2 text-sm">
                            <div class="font-semibold">Name:</div>
                            <div>{{ $bankTransaction->beneficiary_name }}</div>

                            <div class="font-semibold">Account:</div>
                            <div>{{ $bankTransaction->beneficiary_account_no }}</div>

                            <div class="font-semibold">IFSC:</div>
                            <div>{{ $bankTransaction->ifsc }}</div>

                            <div class="font-semibold">Debit Account:</div>
                            <div>{{ $bankTransaction->debit_account_no }}</div>
                        </div>
                    </div>
                </div>

                @if(auth()->user()->hasAccess('cash-flow.view') || auth()->user()->hasAccess('reconciliation.view') || auth()->user()->hasAccess('reconciliation.review'))
                <div class="mt-6 border p-4 rounded dark:border-gray-600">
                    <div class="flex justify-between items-center flex-wrap gap-3 mb-3 border-b pb-2 dark:border-gray-600">
                        <div>
                            <h4 class="font-bold">Interconnected Modules · Job Cash Flow, ERP Register &amp; Auto-BRS</h4>
                            <p class="text-xs text-gray-600 dark:text-gray-300">Shows how this bank payment connects to Job profitability and Bank Statement reconciliation.</p>
                        </div>
                        @if($bankTransaction->job_code)
                            @can('cash-flow.view')
                                <a href="{{ route('cash-flow.job', $bankTransaction->job_code) }}" class="text-sm font-semibold text-teal-700 dark:text-teal-300 hover:underline">Open Job {{ $bankTransaction->job_code }} Cash Flow ↗</a>
                            @endcan
                        @endif
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-sm">
                        <div class="p-3 rounded bg-gray-50 dark:bg-gray-900/70 border dark:border-gray-700">
                            <div class="font-semibold mb-1">Job Attribution &amp; Cash Flow</div>
                            <div class="mb-2">Current Job Code: <strong>{{ $bankTransaction->job_code ?: 'Not tagged' }}</strong></div>
                            @if($bankTransaction->cashFlowLines->isNotEmpty())
                                @foreach($bankTransaction->cashFlowLines as $cfLine)
                                    <div class="text-xs mb-1">
                                        Inv {{ $cfLine->invoice_number }} ({{ $cfLine->party_name }}) · ₹{{ \App\Support\Money::format($cfLine->amount) }}
                                        @if($cfLine->report)
                                            · @can('cash-flow.view')<a class="text-blue-600 dark:text-blue-400 hover:underline" href="{{ route('cash-flow.show', $cfLine->report) }}">Report #{{ $cfLine->report->id }}</a>@endcan
                                        @endif
                                    </div>
                                @endforeach
                            @else
                                <div class="text-xs text-gray-500 dark:text-gray-400">No cash flow entry linked yet.</div>
                            @endif
                            @can('reconciliation.review')
                                <form method="POST" action="{{ route('transactions.job', $bankTransaction) }}" class="mt-3 flex gap-2 items-center flex-wrap">
                                    @csrf
                                    <input type="text" name="job_code" list="tx-job-codes" value="{{ old('job_code', $bankTransaction->job_code) }}" placeholder="e.g. 71001" maxlength="60" class="text-xs rounded border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 px-2 py-1">
                                    <datalist id="tx-job-codes">
                                        @foreach(($availableJobs ?? collect()) as $aj)
                                            <option value="{{ $aj->job_code }}">{{ $aj->job_code }} · {{ $aj->job_name }}</option>
                                        @endforeach
                                    </datalist>
                                    <button type="submit" class="px-2 py-1 text-xs rounded bg-indigo-600 text-white hover:bg-indigo-700">Save job tag</button>
                                </form>
                            @endcan
                        </div>

                        <div class="p-3 rounded bg-gray-50 dark:bg-gray-900/70 border dark:border-gray-700">
                            <div class="font-semibold mb-1">ERP Expected Payment Register</div>
                            @if($bankTransaction->expectedPayments->isNotEmpty())
                                @foreach($bankTransaction->expectedPayments as $ep)
                                    <div class="text-xs mb-1">
                                        Ref <strong>{{ $ep->reference }}</strong> · {{ ucwords(str_replace('_', ' ', $ep->status)) }}<br>
                                        Expected {{ $ep->expected_date?->format('d M Y') }} · ₹{{ \App\Support\Money::format($ep->amount) }}
                                    </div>
                                @endforeach
                                @can('reconciliation.view')<a class="text-xs text-blue-600 dark:text-blue-400 hover:underline" href="{{ route('reconciliation.index') }}">Open ERP reconciliation ↗</a>@endcan
                            @else
                                <div class="text-xs text-gray-500 dark:text-gray-400">Not matched against an ERP cash-book register row.</div>
                            @endif
                        </div>

                        <div class="p-3 rounded bg-gray-50 dark:bg-gray-900/70 border dark:border-gray-700">
                            <div class="font-semibold mb-1">Auto-BRS Bank Statement</div>
                            @if($bankTransaction->statementLines->isNotEmpty())
                                @foreach($bankTransaction->statementLines as $sl)
                                    <div class="text-xs mb-2">
                                        <strong>{{ $sl->statement?->original_filename ?? 'Statement #'.$sl->bank_statement_id }}</strong>
                                        ({{ $sl->statement?->status === 'superseded' ? 'Superseded' : \App\Models\BankStatementLine::STATUSES[$sl->status] ?? $sl->status }})<br>
                                        Row {{ $sl->source_row }} · Value Date {{ $sl->value_date?->format('d M Y') }} · ₹{{ \App\Support\Money::format($sl->amount) }}
                                        @can('reconciliation.view')<br><a class="text-blue-600 dark:text-blue-400 hover:underline" href="{{ route('statements.show', $sl->bank_statement_id) }}">Inspect statement ↗</a>@endcan
                                    </div>
                                @endforeach
                            @else
                                <div class="text-xs text-gray-500 dark:text-gray-400">Not yet cleared against an imported bank statement.</div>
                            @endif
                        </div>
                    </div>
                </div>
                @endif

                <div class="mt-6 border p-4 rounded dark:border-gray-600">
                    <h4 class="font-bold mb-2 border-b pb-1 dark:border-gray-600">Full Raw Data (JSON Payload)</h4>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                                @if($bankTransaction->payload_json)
                                    @foreach($bankTransaction->payload_json as $key => $value)
                                    <tr>
                                        <td class="px-4 py-2 font-medium bg-gray-50 dark:bg-gray-900 w-1/3">{{ $key }}</td>
                                        <td class="px-4 py-2">{{ is_array($value) ? json_encode($value) : $value }}</td>
                                    </tr>
                                    @endforeach
                                @else
                                    <tr><td colspan="2" class="p-4">No JSON payload available.</td></tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="mt-6">

@can('bank-files.view')
<a href="{{ route('bank-files.show', $bankTransaction->bank_file_id) }}" class="text-blue-600 hover:text-blue-800 dark:text-blue-400">
                        &larr; Back to File
                    </a>
@endcan

                </div>

            </div>
        </div>
    </div>
</x-app-layout>
