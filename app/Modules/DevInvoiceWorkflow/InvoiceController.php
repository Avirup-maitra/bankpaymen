<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InvoiceController
{
    public function missing()
    {
        abort(404);
    }

    public function index(Request $r)
    {
        if ($r->boolean('supplier_lookup')) {
            return $this->lookup($r);
        }
        $query = Scope::invoices();
        if ($r->filled('org')) {
            $r->validate(['org' => 'integer|in:103,104,105']);
            $query->where('org_id', $r->integer('org'));
        }
        if ($r->boolean('mine')) {
            $query->where('maker', Scope::email());
        }
        if ($r->filled('batch_id')) {
            $batch = Scope::batches()->where('id', $r->integer('batch_id'))->firstOrFail();
            $query->whereIn('ref', DB::table('dev_inv_batch_items')->where('batch_id', $batch->id)->select('ref'));
        }
        foreach (['status', 'sbu', 'vendor_id', 'invoice_num'] as $k) {
            if ($r->filled($k)) {
                $query->where($k, $r->string($k)->toString());
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if ($r->filled($k)) {
                $query->where('invoice_date', $op, $r->string($k)->toString());
            }
        }
        if ($r->boolean('monitor')) {
            $query->whereIn('status', ['APPROVED', 'STAGED', 'PUSHED_TO_EBS', 'IMPORTED_IN_EBS', 'EBS_ERROR']);
        }
        $rows = $query->orderByDesc('invoice_date')->orderByDesc('ref')->paginate(15)->withQueryString();

        return view('devInvoice::index', ['rows' => $rows, 'vendors' => SupplierMaster::available('vendors')->limit(101)->get()]);
    }

    private function lookup(Request $request)
    {
        $v = $request->validate(['unit_id' => 'nullable|integer', 'term' => 'nullable|string|max:240', 'supplier' => 'nullable|integer|min:1|max:999999999999999']);
        $org = isset($v['unit_id']) ? Scope::units()->where('id', $v['unit_id'])->firstOrFail()->org_id : null;
        $term = trim($v['term'] ?? '');
        $sites = isset($v['supplier']);
        abort_if($sites && ! $org, 422);
        if ($request->has('erp')) {
            abort_unless($org && $request->input('erp') === (string) $org, 404);

            return response()->json(TestMaster::read($org, ['action' => 'search', 'term' => $term, 'supplier' => $v['supplier'] ?? null])['rows']);
        }
        $query = SupplierMaster::available($sites ? 'vendor_sites' : 'vendors');
        if ($org) {
            $query->where('org_id', $org);
        }
        if ($sites) {
            $query->where('vendor_id', $v['supplier'])->select(['id', 'vendor_id', 'org_id', 'label', 'pan', 'gstin', 'address', 'city', 'state', 'pin']);
        }
        if ($term !== '') {
            $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
            $query->where(function ($q) use ($term, $prefix, $sites) {
                $q->whereRaw("label like ? escape '!'", [$prefix]);
                if (! $sites) {
                    $q->orWhereRaw("vendor_num like ? escape '!'", [$prefix]);
                }
                if (ctype_digit($term) && strlen($term) <= 15) {
                    $q->orWhere('id', $term);
                }
            });
            if (ctype_digit($term) && strlen($term) <= 15) {
                $query->orderByRaw('case when id=? then 0 else 1 end', [$term]);
            }
        }

        return response()->json($query->orderBy('label')->orderBy('id')->limit(40)->get());
    }

    private function invoice($ref)
    {
        return Scope::invoices()->where('ref', $ref)->firstOrFail();
    }

    public function create()
    {
        return $this->form(null);
    }

    public function edit($ref)
    {
        $i = $this->invoice($ref);
        abort_unless($i->maker === Scope::email(), 403);
        abort_unless(in_array($i->status, ['DRAFT', 'RETURNED']) && Ledger::verifyInvoiceChain($ref)['status'] === 'VERIFIED', 409);

        return $this->form($i);
    }

    private function form($i)
    {
        $selected = $i ? (json_decode($i->header)->batch_id ?? null) : request()->integer('batch_id');
        $batches = Scope::batches()->where('maker', Scope::email())->where(function ($q) use ($selected, $i) {
            $q->whereNull('submitted_at');
            if ($i && $selected) {
                $q->orWhere('id', $selected);
            }
        })->get();
        $batch = $selected ? $batches->firstWhere('id', $selected) : null;
        abort_if($selected && ! $batch, 404);

        $units = Scope::units()->get();
        $h = $i ? json_decode($i->header, true) : [];
        $erp = $i ? ($h['erp'] ?? null) : request()->input('erp');
        if ($erp !== null) {
            abort_unless(Scope::admin() && config('devInvoice.mode') === 'MOCK' && is_scalar($erp) && isset(Chart::UNITS[$erp]), 404);
            $org = (int) $erp;
            $id = $h['unit_id'] ?? $batch?->unit_id ?? request()->integer('unit_id');
            $units = $units->where('org_id', $org)->where('id', $id)->values();
            abort_unless($units->count() === 1, 404);
            $batches = $batches->where('unit_id', $id);
            $jobs = TestMaster::jobs($org, $id);
            $date = $h['gl_date'] ?? request()->validate(['gl_date' => 'nullable|date_format:Y-m-d'])['gl_date'] ?? today()->toDateString();
            $data = IntegrationController::read($org, 'read_workbench.py', ['action' => 'options', 'jobs' => $jobs->pluck('code')->all(), 'date' => $date]);
            if (! $data || ! $jobs->count()) {
                return redirect()->route('devinv.accounting', ['org' => $org])->with('invoice_notice', 'Refresh TEST data and check job setup before entry.');
            }
            $gl = TestMaster::accounts($data, $org, $id);
            $h += ['erp' => $org, 'unit_id' => $id, 'gl_date' => $date, 'vendor_id' => request()->integer('vendor_id') ?: ''];

            return view('devInvoice::edit', compact('units', 'org', 'batches', 'batch', 'jobs', 'gl', 'h', 'i') + ['sets' => collect(), 'vendors' => collect(), 'sites' => collect(), 'remote' => true, 'lines' => $i ? Ledger::rows('invoice_lines', $i->ref) : [[]]]);
        }
        $jobs = JobMaster::jobs($units);
        $gl = JobMaster::accounts($units, $jobs);
        $sets = DB::table('dev_inv_distribution_sets')->whereIn('unit_id', $units->pluck('id'))->orderBy('name')->get()->filter(function ($set) use ($gl) {
            $allowed = $gl->where('unit_id', $set->unit_id)->pluck('id');

            return collect(json_decode($set->accounts))->every(fn ($d) => $allowed->contains($d->ccid));
        });

        $vendors = SupplierMaster::available('vendors')->limit(101)->get();
        $sites = SupplierMaster::available('vendor_sites')->limit(101)->get();
        $remote = $vendors->count() > 100 || $sites->count() > 100;
        if ($remote) {
            $vendors = collect();
            $sites = collect();
        }

        return view('devInvoice::edit', ['sets' => $sets, 'jobs' => $jobs, 'batches' => $batches, 'batch' => $batch, 'i' => $i, 'h' => $i ? json_decode($i->header, true) : [], 'lines' => $i ? Ledger::rows('invoice_lines', $i->ref) : [[]],
            'units' => $units, 'vendors' => $vendors, 'sites' => $sites, 'remote' => $remote, 'gl' => $gl]);
    }

    public function save(Request $r, Workflow $workflow, ?string $ref = null)
    {
        return redirect()->route('devinv.show', $workflow->save($r, $ref));
    }

    public function action(Request $r, Workflow $workflow, $ref)
    {
        $workflow->action($r, $ref);

        return redirect()->route('devinv.show', $ref);
    }

    public function verify($ref)
    {
        return response()->json(Ledger::verifyInvoiceChain($ref));
    }

    public function certificate($ref)
    {
        return $this->show($ref, true);
    }

    public function show($ref, $print = false)
    {
        $i = $this->invoice($ref);

        return view('devInvoice::show', compact('i', 'ref', 'print') + ['oracleStatus' => TestStatus::report($i), 'check' => Ledger::verifyInvoiceChain($ref), 'blocks' => Ledger::blocks($ref), 'stage' => DB::table('dev_inv_staging_headers')->where('web_invoice_ref_id', $ref)->first()]);
    }

    public function download($ref, $id)
    {
        $row = DB::table('dev_inv_attachments')->where('ref', $ref)->where('id', $id)->firstOrFail();
        abort_unless(Ledger::verifyInvoiceChain($ref)['status'] === 'VERIFIED', 409);
        $f = json_decode($row->data);

        return response()->download(Ledger::path($f->name), 'invoice-'.$id.'.'.match ($f->mime) {
            'application/pdf' => 'pdf','image/png' => 'png','image/jpeg' => 'jpg'
        }, ['Content-Type' => $f->mime]);
    }
}
