<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SupplierController
{
    public function index(Request $r)
    {
        abort_unless(Scope::admin(), 404);
        $filters = $r->validate(['gst_state' => 'nullable|digits:2', 'search' => 'nullable|string|max:240', 'status' => 'nullable|in:active,inactive', 'supplier' => 'nullable|integer|min:1', 'page' => 'nullable|integer|min:1']);
        $term = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? '';
        $q = DB::table('dev_inv_suppliers');
        if ($term !== '') {
            $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
            $q->where(function ($b) use ($term, $prefix) {
                $b->whereRaw("vendor_name like ? escape '!'", [$prefix])->orWhere('vendor_num', $term);
                if (ctype_digit($term) && strlen($term) <= 15) {
                    $b->orWhere('vendor_id', $term);
                }
                if (strlen($term) === 10) {
                    $b->orWhere('pan', strtoupper($term));
                }
                if (strlen($term) === 15) {
                    $b->orWhereIn('vendor_id', DB::table('dev_inv_supplier_gst')->where('gstin', strtoupper($term))->select('vendor_id'))->orWhereIn('vendor_id', DB::table('dev_inv_sites')->where('gstin', strtoupper($term))->select('vendor_id'));
                }
            });
        }
        if ($status !== '') {
            $q->where('active', $status === 'active' ? 1 : 0);
        }
        $state = $filters['gst_state'] ?? '';
        if ($state !== '') {
            $q->whereIn('vendor_id', DB::table('dev_inv_supplier_gst')->where('state_code', $state)->select('vendor_id'));
        }
        $params = array_filter(['gst_state' => $state, 'search' => $term, 'status' => $status], fn ($value) => $value !== '');
        $suppliers = $q->orderByDesc('active')->orderBy('vendor_name')->orderBy('vendor_id')->paginate(10)->appends($params);
        $selected = $suppliers->getCollection()->firstWhere('vendor_id', $filters['supplier'] ?? null) ?? $suppliers->first();
        $orgs = Scope::units()->distinct()->pluck('org_id');
        $allSites = DB::table('dev_inv_sites')->whereIn('org_id', $orgs)->whereIn('vendor_id', $suppliers->pluck('vendor_id'));
        $counts = (clone $allSites)->select('vendor_id')->selectRaw('count(*) as total')->groupBy('vendor_id')->pluck('total', 'vendor_id');
        $sites = $selected ? $allSites->where('vendor_id', $selected->vendor_id)->orderByDesc('active')->orderByDesc('pay_site')->orderByRaw('vendor_site_id is null')->orderBy('vendor_site_code')->get() : collect();

        $ids = $suppliers->pluck('vendor_id');
        $registrations = DB::table('dev_inv_supplier_gst')->whereIn('vendor_id', $ids)->groupBy('vendor_id')->select('vendor_id')->selectRaw('count(*) as n')->pluck('n', 'vendor_id');
        $classes = DB::table('dev_inv_supplier_msme')->whereIn('vendor_id', $ids)->pluck('classification', 'vendor_id');
        $bankCounts = DB::table('dev_inv_ap_suppliers as a')->join('dev_inv_iby_external_payees_all as p', 'p.payee_party_id', '=', 'a.party_id')->join('dev_inv_iby_pmt_instr_uses_all as u', 'u.ext_pmt_party_id', '=', 'p.ext_payee_id')->whereIn('a.vendor_id', $ids)->where('u.instrument_type', 'BANKACCOUNT')->where('u.payment_flow', 'DISBURSEMENTS')->groupBy('a.vendor_id')->select('a.vendor_id')->selectRaw('count(distinct u.instrument_id) as n')->pluck('n', 'vendor_id');

        return view('devInvoice::suppliers', compact('registrations', 'classes', 'bankCounts', 'state', 'orgs', 'suppliers', 'sites', 'counts', 'selected', 'params', 'term', 'status'));
    }

    public function template(Request $request)
    {
        abort_unless(Scope::admin(), 404);

        $sites = $request->boolean('sites');
        $columns = $sites ? SupplierMaster::SITE_COLUMNS : SupplierMaster::COLUMNS;

        return response(strtoupper(implode(',', $columns))."\r\n", 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => $sites ? 'attachment; filename="erp-sites.csv"' : 'attachment; filename="erp-suppliers.csv"']);
    }

    public function store(Request $r)
    {
        abort_unless(Scope::admin(), 404);
        if (in_array($r->input('operation'), ['part', 'finish_preview', 'finish_import'], true)) {
            return SupplierUpload::handle($r);
        }
        if ($r->input('operation') === 'site') {
            $stats = SupplierMaster::apply([$r->only(SupplierMaster::COLUMNS)], true);
        } else {
            $r->validate(['operation' => 'sometimes|required|in:preview,import', 'master' => 'required|file|extensions:csv|max:'.Entry::uploadKB()]);
            if ($r->input('operation') === 'preview') {
                return response()->json(SupplierMaster::import($r->file('master'), true));
            }
            $stats = SupplierMaster::import($r->file('master'));
        }

        return back()->with('invoice_notice', "Added {$stats['suppliers_added']} suppliers and {$stats['sites_added']} sites. Updated {$stats['updated']}. Unchanged {$stats['unchanged']}.");
    }
}
