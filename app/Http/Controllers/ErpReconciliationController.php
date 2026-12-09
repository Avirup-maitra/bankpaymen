<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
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

    public function upload(Request $request, ErpWorkbook $reader, string $kind)
    {
        Gate::authorize('operate-payments');
        abort_unless(in_array($kind, ['mapping', 'cashbook']), 404);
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
                        $count += $importer->importCashBook($owner, $rows, $batch, $file->getClientOriginalName(), $request->input('amount_column', 'debit'), false, $fileHash, 'MANUAL', true);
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
}
