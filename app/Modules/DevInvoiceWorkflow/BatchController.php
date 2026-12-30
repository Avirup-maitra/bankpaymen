<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BatchController
{
    public function index()
    {
        $units = Scope::units()->get()->keyBy('id');
        $batches = Scope::batches()->orderByDesc('id')->paginate(25);
        $items = Scope::invoices()->join('dev_inv_batch_items as bi', 'bi.ref', '=', 'dev_inv_invoices.ref')->whereIn('bi.batch_id', $batches->pluck('id'))->select('dev_inv_invoices.*', 'bi.batch_id')->orderBy('invoice_num')->get()->groupBy('batch_id');

        return view('devInvoice::batches', compact('batches', 'units', 'items'));
    }

    public function create(Request $request)
    {
        $data = $request->validate(['unit_id' => 'required|integer', 'name' => 'required|string|max:60', 'batch_date' => 'required|date_format:Y-m-d', 'currency' => 'required|regex:/^[A-Z]{3}$/D', 'control_count' => 'required|integer|between:1,200', 'control_total' => 'required|regex:/^-?\d{1,18}(\.\d{1,2})?$/D']);
        Scope::units()->where('id', $data['unit_id'])->firstOrFail();
        $data['name'] = mb_strtoupper(trim($data['name']));
        Entry::check($data['name'] !== '' && strlen($data['name']) <= 50, 'Oracle batch names must fit in 50 UTF-8 bytes after conversion to uppercase.', 'name');
        try {
            $id = DB::table('dev_inv_batches')->insertGetId($data + ['maker' => Scope::email()]);
        } catch (UniqueConstraintViolationException) {
            Entry::check(false, 'Batch name already exists in this SBU.');
        }

        return redirect()->route('devinv.create', ['batch_id' => $id]);
    }

    public function submit(Request $request, Workflow $workflow, $id)
    {
        DB::transaction(function () use ($id, $request, $workflow) {
            $batch = Scope::batches()->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($batch->maker === Scope::email() && ! $batch->submitted_at, 403);
            $items = Scope::invoices()->whereIn('ref', DB::table('dev_inv_batch_items')->where('batch_id', $id)->select('ref'))->orderBy('ref')->lockForUpdate()->get();
            Entry::check($items->count() === $batch->control_count, 'Batch count differs from control count.');
            $total = '0.00';
            foreach ($items as $i) {
                $h = json_decode($i->header);
                Entry::check($i->maker === $batch->maker && $i->status === 'DRAFT' && $h->batch_id == $batch->id && $h->unit_id == $batch->unit_id && $h->currency === $batch->currency, 'Batch contains an ineligible invoice.');
                $total = bcadd($total, $i->amount, 2);
            }
            Entry::check(bccomp($total, $batch->control_total, 2) === 0, 'Batch total differs from control total.');
            foreach ($items as $i) {
                $copy = clone $request;
                $copy->replace(['version' => $i->version, 'event' => 'SUBMIT']);
                $workflow->action($copy, $i->ref, true);
            }
            DB::table('dev_inv_batches')->where('id', $id)->update(['submitted_at' => now('UTC')]);
        });

        return redirect()->route('devinv.batches')->with('invoice_notice', 'Batch submitted for approval.');
    }
}
