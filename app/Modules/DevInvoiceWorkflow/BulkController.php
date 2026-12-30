<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BulkController
{
    private function guard(): void
    {
        abort_unless(Scope::admin() && config('devInvoice.mode') === 'MOCK', 404);
    }

    public function template()
    {
        $this->guard();

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'wb');
            fputcsv($out, [...BulkInvoices::CORE, ...BulkInvoices::OPTIONAL], ',', '"', '');
            fclose($out);
        }, 'DEV-AP-invoices.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function index(Request $request, Workflow $workflow)
    {
        $this->guard();
        $units = Scope::units()->whereIn('org_id', array_keys(Chart::UNITS))->get()->keyBy('id');
        $batches = Scope::batches()->whereIn('unit_id', $units->keys())->where('maker', Scope::email())->where('currency', 'INR')->whereNull('submitted_at')->whereNotIn('id', DB::table('dev_inv_batch_items')->select('batch_id'))->orderByDesc('id')->get();
        if (! $request->isMethod('post')) {
            return view('devInvoice::bulk', compact('units', 'batches'));
        }
        $input = $request->validate(['batch_id' => 'required|integer', 'operation' => 'required|in:preview,import', 'csv' => 'required|file|max:'.min(2048, Entry::uploadKB()).'|extensions:csv', 'proof' => 'nullable|string|size:64']);
        $batch = $batches->firstWhere('id', $input['batch_id']);
        Entry::check($batch, 'Select your own empty, open INR batch.');
        $unit = $units->get($batch->unit_id);
        $preview = $workflow->bulk($request, $batch, $unit, $input);
        if ($preview !== null) {
            return response()->json($preview);
        }

        return response()->json(['redirect' => route('devinv.index', ['batch_id' => $batch->id], false)]);
    }
}
