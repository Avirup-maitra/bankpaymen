<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BankAccountMapping;
use App\Models\ErpCashBook;
use App\Models\ExpectedPayment;
use App\Services\ErpCashBookImportService;
use App\Services\ErpWorkbook;
use App\Services\StreamingXlsx;
use App\Support\SafeCsv;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ErpReconciliationController extends Controller
{
    public function template(Request $request, string $kind)
    {
        abort_unless(in_array($kind, ['mapping', 'cashbook']), 404);
        $request->validate(['format' => 'nullable|in:csv,xlsx']);
        $headers = $kind === 'mapping' ? ['erp_bank_name', 'bank_type', 'account_number'] : ['erp_bank_name', 'reference', 'expected_date', 'amount', 'beneficiary_name', 'beneficiary_account_no'];
        $sample = $kind === 'mapping' ? ['EXAMPLE SBI BANK', 'SBI', '000123456789'] : ['EXAMPLE SBI BANK', 'EXAMPLE-REF-001', '2026-11-05', '1250.00', 'Example Supplier', '000987654321'];
        if ($request->input('format') === 'xlsx') {
            $path = tempnam(storage_path('app'), 'template-');
            try {
                app(StreamingXlsx::class)->write($path, $headers, [$sample]);
            } catch (\Throwable $e) {
                @unlink($path);
                throw $e;
            }

            return response()->download($path, $kind.'_sample.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
        }

        return response()->streamDownload(function () use ($headers, $sample) {
            $out = fopen('php://output', 'w');
            SafeCsv::write($out, $headers);
            SafeCsv::write($out, $sample);
            fclose($out);
        }, $kind.'_sample.csv', ['Content-Type' => 'text/csv']);
    }

    private function ensureCanManageBankMappings(?\App\Models\User $owner): void
    {
        abort_unless(
            $owner && $owner->canManageBankMappings(),
            403,
            'Only ADMIN and SUPERUSER accounts can add, import, or delete bank account mappings.'
        );
    }

    public function upload(Request $request, ErpWorkbook $reader, string $kind)
    {
        Gate::authorize('operate-payments');
        abort_unless(in_array($kind, ['mapping', 'cashbook']), 404);
        if ($kind === 'mapping') {
            $this->ensureCanManageBankMappings($request->user());
        }
        $request->validate(['files' => 'required|array|min:1|max:5', 'files.*' => 'required|file|extensions:csv,xlsx,xls,doc,rtf|mimes:csv,txt,xlsx,xls,html,doc,rtf|max:10240', 'amount_column' => 'nullable|in:debit,credit']);
        $batch = (string) Str::uuid();
        $count = 0;
        try {
            DB::transaction(function () use ($request, $reader, $kind, $batch, &$count) {
                $importer = app(ErpCashBookImportService::class);
                $owner = $request->user();
                foreach ($request->file('files') as $file) {
                    $rows = $reader->rows($file);
                    if ($kind === 'mapping') {
                        $count += $importer->importMappings($owner, $rows);
                    } else {
                        $fileHash = hash_file('sha256', $file->getRealPath());
                        $count += $importer->importCashBook($owner, $rows, $batch, $file->getClientOriginalName(), $request->input('amount_column') ?: 'debit', false, $fileHash, 'MANUAL', true);
                    }
                }
                if (! $count) {
                    throw new \RuntimeException('No data rows found.');
                }
                AuditLog::create(['user_id' => auth()->id(), 'action' => 'erp_'.$kind.'_imported', 'metadata' => ['batch_id' => $batch, 'rows' => $count, 'files' => count($request->file('files'))]]);
            });
        } catch (\Throwable $e) {
            $message = $e instanceof QueryException ? 'Duplicate or conflicting data. Existing mappings and instructions were preserved.' : $e->getMessage();
            throw ValidationException::withMessages(['files' => $message.' No files in this upload were committed.']);
        }
        if ($kind === 'cashbook') {
            app(\App\Services\JobModuleLinkService::class)->syncOwner(auth()->id());
        }

        return back()->with('status', "Imported $count $kind rows. Run reconciliation to refresh mapping and matching results.");
    }

    public function storeMapping(Request $request, ErpCashBookImportService $importer)
    {
        $owner = $request->user();
        $this->ensureCanManageBankMappings($owner);

        $data = $request->validate([
            'erp_bank_name' => 'required|string|max:190',
            'bank_type' => 'required|in:ICICI,SBI',
            'account_number' => 'required|string|max:60',
        ]);

        try {
            $name = ErpWorkbook::name($data['erp_bank_name']);
            $account = ErpWorkbook::account($data['account_number']);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['account_number' => $e->getMessage()]);
        }

        if (! $name || mb_strlen($name) > 190) {
            throw ValidationException::withMessages(['erp_bank_name' => 'Enter a valid ERP bank ledger name (exact name shown in your ERP Cash Book header).']);
        }

        $bank = strtoupper(trim($data['bank_type']));
        $existing = BankAccountMapping::findForUser($owner, $name);
        if ($existing) {
            if ($existing->bank_type === $bank && $existing->account_number === $account) {
                return back()->with('status', "Mapping for '{$existing->erp_bank_name}' ({$bank} · {$account}) already exists in the shared bank master.");
            }
            throw ValidationException::withMessages([
                'erp_bank_name' => "Mapping already exists for '{$existing->erp_bank_name}' ({$existing->bank_type} · {$existing->account_number}). Existing mappings cannot be overwritten silently — delete it first only if unused.",
            ]);
        }

        DB::transaction(function () use ($owner, $name, $bank, $account, $importer, $request) {
            $mapping = BankAccountMapping::create([
                'user_id' => $owner->id,
                'erp_bank_name' => $name,
                'bank_type' => $bank,
                'account_number' => $account,
            ]);
            $importer->backfillMappingToExistingRecords($owner->id, $name, $bank, $account, $owner->canViewAllData());
            AuditLog::create([
                'user_id' => $owner->id,
                'action' => 'erp_mapping_created',
                'entity_type' => 'bank_account_mapping',
                'entity_id' => $mapping->id,
                'metadata' => ['erp_bank_name' => $name, 'bank_type' => $bank, 'account_number' => $account],
                'ip_address' => $request->ip(),
            ]);
        });

        return back()->with('success', "Bank mapping saved: '{$name}' → {$bank} {$account}. Existing unmapped ERP records were updated.");
    }

    public function destroyMapping(Request $request, BankAccountMapping $mapping)
    {
        $owner = $request->user();
        $this->ensureCanManageBankMappings($owner);
        abort_unless($owner->canViewAllData() || $mapping->user_id === $owner->id, 403);

        $targetKey = BankAccountMapping::normalizeLedgerKey($mapping->erp_bank_name);
        $cashBooksCount = ErpCashBook::when(! $owner->canViewAllData(), fn ($q) => $q->where('user_id', $mapping->user_id))
            ->pluck('erp_bank_name')
            ->filter(fn ($n) => BankAccountMapping::normalizeLedgerKey($n) === $targetKey)
            ->count();
        $expectedCount = ExpectedPayment::when(! $owner->canViewAllData(), fn ($q) => $q->where('user_id', $mapping->user_id))
            ->pluck('erp_bank_name')
            ->filter(fn ($n) => BankAccountMapping::normalizeLedgerKey($n) === $targetKey)
            ->count();

        if ($cashBooksCount > 0 || $expectedCount > 0) {
            throw ValidationException::withMessages([
                'mapping' => "Cannot delete '{$mapping->erp_bank_name}': referenced by {$cashBooksCount} cash book(s) and {$expectedCount} expected payment(s).",
            ]);
        }

        DB::transaction(function () use ($mapping, $owner, $request) {
            AuditLog::create([
                'user_id' => $owner->id,
                'action' => 'erp_mapping_deleted',
                'entity_type' => 'bank_account_mapping',
                'entity_id' => $mapping->id,
                'metadata' => ['erp_bank_name' => $mapping->erp_bank_name, 'bank_type' => $mapping->bank_type, 'account_number' => $mapping->account_number],
                'ip_address' => $request->ip(),
            ]);
            $mapping->delete();
        });

        return back()->with('success', "Unused mapping '{$mapping->erp_bank_name}' deleted.");
    }
}
