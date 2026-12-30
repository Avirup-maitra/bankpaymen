<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SupplierProfileController
{
    private function guard(): void
    {
        abort_unless(Scope::admin() && config('devInvoice.mode') === 'MOCK', 404);
    }

    public function show(Request $request, int $vendor)
    {
        $this->guard();
        $supplier = DB::table('dev_inv_suppliers')->where('vendor_id', $vendor)->firstOrFail();
        $header = DB::table('dev_inv_ap_suppliers')->where('vendor_id', $vendor)->firstOrFail();
        $registry = $header->party_id ? DB::table('dev_inv_hz_parties')->where('party_id', $header->party_id)->value('party_number') : null;
        $taxLines = DB::table('dev_inv_jai_party_regs as r')
            ->join('dev_inv_jai_party_reg_lines as l', 'l.party_reg_id', '=', 'r.party_reg_id')
            ->join('dev_inv_jai_gst_states as g', 'g.party_reg_line_id', '=', 'l.party_reg_line_id')
            ->where(['r.party_id' => $vendor, 'r.supplier_flag' => 'Y', 'r.party_type_code' => 'THIRD_PARTY_SITE', 'l.line_context' => 'REGISTRATIONS', 'l.registration_type_code' => 'GST'])
            ->select('r.party_reg_id', 'r.party_site_id', 'r.org_id', 'l.party_reg_line_id', 'l.effective_from', 'l.effective_to', 'g.state_code')
            ->orderBy('g.state_code')->orderBy('l.party_reg_line_id')->get();
        $sites = DB::table('dev_inv_ap_supplier_sites_all as a')->join('dev_inv_sites as s', 's.vendor_site_id', '=', 'a.vendor_site_id')
            ->where('a.vendor_id', $vendor)->whereColumn('s.vendor_id', 'a.vendor_id')->whereColumn('s.org_id', 'a.org_id')
            ->leftJoin('dev_inv_hr_locations_all as ship', 'ship.location_id', '=', 'a.ship_to_location_id')
            ->leftJoin('dev_inv_hr_locations_all as bill', 'bill.location_id', '=', 'a.bill_to_location_id')
            ->select('a.*', 'ship.location_code as ship_code', 'bill.location_code as bill_code', 's.active', 's.pay_site')->orderByDesc('s.active')->orderByDesc('s.pay_site')->orderBy('s.vendor_site_code')->get();
        $site = $request->filled('site') ? $sites->firstWhere('vendor_site_id', $request->integer('site')) : $sites->first();
        abort_if($request->filled('site') && ! $site, 404);
        $profile = SupplierProfile::class;
        $msme = $profile::snapshot($vendor, 'MSME');
        $details = $site ? $profile::snapshot($vendor, 'FORM', $site->vendor_site_id) : [];
        $related = isset($details['related_vendor_id']) ? DB::table('dev_inv_suppliers')->where('vendor_id', $details['related_vendor_id'])->value('vendor_name') : null;
        $gst = $profile::snapshot($vendor, 'GST');
        $banks = $header->party_id ? $profile::bankQuery($header->party_id)->orderBy('u.order_of_preference')->get() : collect();
        $owners = DB::table('dev_inv_iby_account_owners')
            ->where('account_owner_party_id', $header->party_id)
            ->whereIn('ext_bank_account_id', $banks->pluck('ext_bank_account_id'))
            ->orderBy('account_owner_id')->get()->groupBy('ext_bank_account_id');
        $comparisons = DB::table('dev_inv_jai_gst_comparisons')->where('vendor_id', $vendor)
            ->whereIn('site_line', $taxLines->whereNotNull('party_site_id')->pluck('party_reg_line_id'))
            ->whereIn('unscoped_line', $taxLines->whereNull('party_site_id')->pluck('party_reg_line_id'))
            ->where('gst_comparison', 'SAME')->get();
        $history = DB::table('dev_inv_supplier_exchange')->where('vendor_id', $vendor)->orderByRaw("case when status in ('PENDING','REVIEWED') then 0 else 1 end")->orderByDesc('created_at')->paginate(20)->withQueryString()->fragment('exchange');
        $decisions = DB::table('dev_inv_supplier_decisions')->whereIn('message_id', $history->pluck('message_id'))->orderBy('id')->get()->groupBy('message_id');
        $versions = [];
        foreach ($profile::ENTITIES as $entity) {
            $scoped = in_array($entity, [$profile::SITE, 'FORM'], true);
            if (($scoped && ! $site) || ($entity === $profile::BANK && ! $header->party_id)) {
                continue;
            }
            $versions[$entity] = $profile::version($vendor, $entity, $scoped ? $site->vendor_site_id : null);
        }

        return view('devInvoice::supplier-profile', compact('owners', 'comparisons', 'registry', 'taxLines', 'vendor', 'supplier', 'header', 'sites', 'site', 'profile', 'msme', 'details', 'related', 'gst', 'banks', 'history', 'decisions', 'versions'));
    }

    public function update(Request $r, int $vendor)
    {
        $this->guard();
        $input = $r->validate(['operation' => 'required|in:stage,import,review,simulate,cancel,reject', 'remarks' => 'nullable|string|max:500', 'site' => 'nullable|integer|min:1']);
        $op = $input['operation'];
        if ($op === 'stage') {
            SupplierProfile::submit($vendor, $r->only('entity', 'fields', 'base_hash', 'site'));
            $message = 'Change saved for review. No data sent to Oracle.';
        } elseif ($op === 'import') {
            $r->validate(['packet' => 'required|file|max:64|extensions:json']);
            $packet = json_decode($r->file('packet')->get(), true, 8);
            Entry::check(is_array($packet) && ($packet['vendor_id'] ?? null) === $vendor && ($packet['direction'] ?? null) === 'IN' && ($packet['mode'] ?? null) === 'MOCK', 'Use a MOCK inbound JSON message for this vendor.');
            SupplierProfile::submit($vendor, SupplierOracleFields::normalize($packet), true);
            $message = 'MOCK profile updated from file.';
        } else {
            $r->validate(['message_id' => 'required|uuid']);
            SupplierProfile::resolve($vendor, $r->input('message_id'), $op, $input['remarks'] ?? null);
            $message = match ($op) {
                'simulate' => 'Final approval simulated in the local profile only.','review' => 'First approval simulated.','cancel' => 'Request cancelled.','reject' => 'Request rejected.'
            };
        }

        return redirect(route('devinv.profile', ['vendor' => $vendor, 'site' => $input['site'] ?? null]).'#exchange')->with('invoice_notice', $message);
    }

    public function packet(Request $r, int $vendor)
    {
        $this->guard();
        $r->validate(['message_id' => 'nullable|uuid', 'entity' => 'required_without:message_id|in:'.implode(',', SupplierProfile::ENTITIES), 'site' => 'nullable|integer|min:1']);
        if ($r->filled('message_id')) {
            $row = DB::table('dev_inv_supplier_exchange')->where(['vendor_id' => $vendor, 'message_id' => $r->input('message_id'), 'direction' => 'OUT', 'status' => 'SIMULATED'])->firstOrFail();
            $entity = $row->entity;
            $site = in_array($entity, [SupplierProfile::SITE, 'FORM'], true) ? (int) $row->record_key : null;
            $packet = ['direction' => 'OUT', 'message_id' => $row->message_id, 'base_hash' => $row->base_hash, 'fields' => json_decode($row->payload, true)];
        } else {
            $entity = $r->input('entity');
            $site = $r->filled('site') ? $r->integer('site') : null;
            Entry::check(in_array($entity, [SupplierProfile::SITE, 'FORM'], true) === ($site !== null), 'Invalid scope.');
            $packet = ['direction' => 'IN', 'message_id' => (string) Str::uuid(), 'base_hash' => SupplierProfile::version($vendor, $entity, $site), 'allowed_fields' => array_keys(SupplierProfile::fieldRules($entity)), 'fields' => (object) []];
        }
        $packet += ['mode' => 'MOCK', 'vendor_id' => $vendor, 'entity' => $entity, 'site' => $site];

        return response()->json(SupplierOracleFields::describe($packet), 200, ['Content-Disposition' => 'attachment; filename="supplier-'.$vendor.'-'.$entity.'.json"'], JSON_PRETTY_PRINT);
    }
}
