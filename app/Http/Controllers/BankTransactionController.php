<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BankFile;
use App\Models\BankTransaction;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Services\JobModuleLinkService;
use App\Services\PaymentReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class BankTransactionController extends Controller
{
    public function index(Request $request)
    {
        $query = BankTransaction::query()
            ->with([
                'file:id,bank_type,original_filename,created_by',
                'statementLines:id,bank_statement_id,bank_transaction_id,source_row,status,approved_at',
                'statementLines.statement:id,original_filename,status',
                'cashFlowLines:id,report_id,bank_transaction_id,invoice_number,cheque_number',
                'expectedPayments:id,bank_transaction_id,reference,status',
            ]);

        $this->scopeVisibleToUser($query);
        $this->applyFilters($query, $request);

        $query->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as reported_outcome');
        $transactions = $query
            ->orderBy($this->sortColumn($request), $request->input('direction','desc') === 'asc' ? 'asc' : 'desc')
            ->orderByDesc('id')
            ->paginate(50)->withQueryString();

        $files = auth()->user()->hasAccess('bank-files.view')
            ? BankFile::select('id', 'original_filename')
                ->when(! auth()->user()->canViewAllData(), fn ($query) => $query->where('created_by', auth()->id()))
                ->latest()
                ->take(100)
                ->get()
            : collect();

        $jobs = (auth()->user()->hasAccess('cash-flow.view') || auth()->user()->hasAccess('reconciliation.review'))
            ? CashFlowReport::currentJobs(auth()->user())
                ->orderBy('job_code')
                ->get(['job_code', 'job_name'])
            : collect();

        return view('transactions.index', compact('transactions', 'files', 'jobs'));
    }

    public function show(BankTransaction $bankTransaction)
    {
        if (! auth()->user()->canViewAllData() && $bankTransaction->file->created_by !== auth()->id()) {
            abort(403);
        }

        $bankTransaction->load([
            'file:id,bank_type,original_filename,created_by',
            'statementLines.statement:id,original_filename,bank_type,account_number,status',
            'expectedPayments',
            'cashFlowLines.report:id,job_code,job_name,sbu,period_from,period_to',
        ]);

        $availableJobs = auth()->user()->hasAccess('reconciliation.review')
            ? CashFlowReport::currentJobs(auth()->user())
                ->orderBy('job_code')
                ->get(['job_code', 'job_name'])
            : collect();

        return view('transactions.show', compact('bankTransaction', 'availableJobs'));
    }

    public function assignJob(Request $request, BankTransaction $bankTransaction, JobModuleLinkService $linker)
    {
        Gate::authorize('operate-payments');
        if (! auth()->user()->canViewAllData() && $bankTransaction->file->created_by !== auth()->id()) {
            abort(403);
        }
        $data = $request->validate([
            'job_code' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9_-]*$/'],
        ]);
        $jobCode = isset($data['job_code']) && trim($data['job_code']) !== '' ? trim($data['job_code']) : null;
        $previous = $bankTransaction->job_code;
        $bankTransaction->update(['job_code' => $jobCode]);

        AuditLog::create([
            'user_id' => auth()->id(),
            'action' => 'transaction_job_assigned',
            'entity_type' => 'BankTransaction',
            'entity_id' => $bankTransaction->id,
            'metadata' => ['previous_job_code' => $previous, 'job_code' => $jobCode],
        ]);

        $ownerId = (int) ($bankTransaction->file->created_by ?? auth()->id());
        $linker->syncOwner($ownerId);

        return back()->with('success', $jobCode ? 'Assigned to job '.$jobCode.' and refreshed module links.' : 'Cleared job tag and refreshed module links.');
    }

    public function export(Request $request)
    {
        $query = BankTransaction::query()
            ->with('file:id,bank_type,original_filename,created_by');

        $this->scopeVisibleToUser($query);
        $this->applyFilters($query, $request);

        $query->orderBy($this->sortColumn($request), $request->input('direction','desc') === 'asc' ? 'asc' : 'desc')->orderByDesc('id');
        $query->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as reported_outcome');

        $filename = 'Export_Transactions_'.date('Ymd_His').'.csv';
        $headers = [
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Content-type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename='.$filename,
            'Expires' => '0',
            'Pragma' => 'public',
        ];

        $callback = function () use ($query) {
            $handle = fopen('php://output', 'w');
            \App\Support\SafeCsv::write($handle, [
                'ID', 'Job Code', 'Bank Type', 'Transaction Date', 'Amount', 'Transaction Type',
                'Debit Account', 'Beneficiary Account', 'Beneficiary Name',
                'IFSC', 'Payment Ref No', 'Customer Ref No', 'Transaction ID', 'Invoice ID', 'UTR/Bank Remarks', 'Status', 'File Source',
                'Payment Date (Transaction Fallback)', 'Record Import Date', 'Reported Outcome', 'Import Status',
            ]);

            $query->chunk(1000, function ($rows) use ($handle) {
                foreach ($rows as $t) {
                    \App\Support\SafeCsv::write($handle, [
                        $t->id,
                        $t->job_code ?? '',
                        $t->file->bank_type ?? 'Unknown',
                        $t->transaction_date ? $t->transaction_date->format('Y-m-d') : '',
                        $t->amount,
                        $t->transaction_type,
                        $t->debit_account_no,
                        $t->beneficiary_account_no,
                        $t->beneficiary_name,
                        $t->ifsc,
                        $t->payment_ref_no,
                        $t->customer_ref_no,
                        $t->transaction_id,
                        $t->invoice_id,
                        $t->utr_bank_remarks,
                        $t->bank_status,
                        $t->file->original_filename ?? '',
                        ($t->liquidation_date ?? $t->transaction_date)?->format('Y-m-d') ?? '',
                        $t->created_at?->format('Y-m-d H:i:s') ?? '',
                        PaymentReport::LABELS[$t->reported_outcome] ?? 'Unknown status',
                        $t->import_status,
                    ]);
                }
            });

            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function destroy(BankTransaction $bankTransaction)
    {
        if (! auth()->user()->can('delete-transactions')) {
            abort(403);
        }

        abort_unless(auth()->user()->canViewAllData() || $bankTransaction->file->created_by === auth()->id(),403);
        $bankTransaction->delete();

        return redirect()->route('transactions.index')->with('success', 'Transaction deleted successfully.');
    }

    private function sortColumn(Request $request): string
    {
        $request->validate(['sort'=>'nullable|in:transaction_date,amount,beneficiary_name,bank_status','direction'=>'nullable|in:asc,desc']);
        return $request->input('sort','transaction_date');
    }

    private function scopeVisibleToUser(Builder $query): void
    {
        if (! auth()->user()->canViewAllData()) {
            $query->whereHas('file', function ($fileQuery) {
                $fileQuery->where('created_by', auth()->id());
            });
        }
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        $request->validate(['file_id'=>'nullable|integer|min:1','bank_status'=>'nullable|string|max:100','import_status'=>'nullable|in:OK,REJECTED','transaction_id'=>'nullable|string|max:100','account_no'=>'nullable|string|max:50','search'=>'nullable|string|max:255','amount_min'=>'nullable|numeric','amount_max'=>'nullable|numeric'.($request->filled('amount_min')?'|gte:amount_min':'')]);
        PaymentReport::apply($query, PaymentReport::validate($request));

        if ($request->filled('file_id')) {
            $query->where('bank_file_id', $request->file_id);
        }

        if ($request->filled('bank_status')) {
            $query->where('bank_status', $request->bank_status);
        }

        if ($request->filled('import_status')) {
            $query->where('import_status', $request->import_status);
        }

        if ($request->filled('transaction_id')) {
            $query->where('transaction_id', 'like', '%'.$request->transaction_id.'%');
        }

        if ($request->filled('account_no')) {
            $account = $request->account_no;
            $query->where(function ($accountQuery) use ($account) {
                $accountQuery->where('beneficiary_account_no', 'like', "%{$account}%")
                    ->orWhere('debit_account_no', 'like', "%{$account}%");
            });
        }

        if ($request->filled('amount_min')) {
            $query->where('amount', '>=', $request->amount_min);
        }

        if ($request->filled('amount_max')) {
            $query->where('amount', '<=', $request->amount_max);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('payment_ref_no', 'like', "%{$search}%")
                    ->orWhere('customer_ref_no', 'like', "%{$search}%")
                    ->orWhere('transaction_id', 'like', "%{$search}%")
                    ->orWhere('beneficiary_name', 'like', "%{$search}%")
                    ->orWhere('beneficiary_account_no', 'like', "%{$search}%")
                    ->orWhere('debit_account_no', 'like', "%{$search}%")
                    ->orWhere('ifsc', 'like', "%{$search}%")
                    ->orWhere('invoice_id', 'like', "%{$search}%")
                    ->orWhere('token_id', 'like', "%{$search}%")
                    ->orWhere('email_id', 'like', "%{$search}%")
                    ->orWhere('utr_bank_remarks', 'like', "%{$search}%")
                    ->orWhere('remarks_for_client', 'like', "%{$search}%")
                    ->orWhere('remarks_for_beneficiary', 'like', "%{$search}%");
            });
        }
    }
}
