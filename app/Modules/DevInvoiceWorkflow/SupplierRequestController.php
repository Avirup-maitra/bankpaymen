<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SupplierRequestController
{
    public const LABELS = ['vendor_name' => 'Supplier name', 'vendor_type' => 'Vendor type', 'trade_name' => 'Trade name', 'authorized_person' => 'Authorized person', 'pan' => 'PAN', 'gstin' => 'GSTIN', 'mobile' => 'Mobile', 'email' => 'Email', 'vendor_site_code' => 'Site code', 'address' => 'Address', 'city' => 'City', 'state' => 'State', 'pin' => 'PIN', 'area_of_work' => 'Area of work', 'epf_no' => 'EPF number', 'esic_no' => 'ESIC number', 'remarks' => 'Remarks'];

    private function requests()
    {
        abort_unless(Scope::admin() && config('devInvoice.mode') === 'MOCK', 404);

        return DB::table('dev_inv_supplier_exchange')->where('entity', 'CREATE_SUPPLIER')->where('direction', 'OUT');
    }

    public function index(Request $request)
    {
        $q = $this->requests();
        if ($request->filled('download')) {
            $request->validate(['download' => 'uuid']);
            $row = $q->where('message_id', $request->input('download'))->where('status', 'AWAITING_ERP')->firstOrFail();

            return response()->json(['mode' => 'MOCK', 'direction' => 'OUT', 'entity' => $row->entity, 'message_id' => $row->message_id, 'fields' => json_decode($row->payload, true)], 200, ['Content-Disposition' => 'attachment; filename="new-supplier-'.$row->message_id.'.json"'], JSON_PRETTY_PRINT);
        }
        $requests = $q->orderByDesc('created_at')->paginate(10)->fragment('requests');
        $orgs = Scope::units()->distinct()->pluck('org_id');
        $decisions = DB::table('dev_inv_supplier_decisions')->whereIn('message_id', $requests->pluck('message_id'))->orderBy('id')->get()->groupBy('message_id');

        return view('devInvoice::supplier-requests', compact('requests', 'orgs', 'decisions'));
    }

    public function store(Request $request)
    {
        $q = $this->requests();
        $input = $request->validate(['operation' => 'required|in:create,review,final,reject,match', 'message_id' => 'required_unless:operation,create|uuid', 'decision' => 'nullable|required_if:operation,reject|string|max:500']);
        DB::transaction(function () use ($request, $q, $input) {
            $op = $input['operation'];
            if ($op === 'create') {
                $rules = ['org_id' => 'required|integer|min:1', 'vendor_name' => 'required|string|max:240', 'vendor_type' => 'required|string|max:40', 'pan' => 'required|regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/D', 'gstin' => 'nullable|regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][A-Z0-9]{3}$/D', 'vendor_site_code' => 'required|string|max:15', 'address' => 'required|string|max:240', 'state' => 'required|string|max:60', 'city' => 'required|string|max:60', 'pin' => 'required|string|max:20', 'authorized_person' => 'required|string|max:120', 'email' => 'nullable|email|max:240', 'mobile' => 'required|regex:/^[+0-9() -]{7,25}$/D', 'classification' => 'required|in:MICRO,SMALL,MEDIUM,NON_MSME,UNKNOWN', 'udyam_number' => 'nullable|required_if:classification,MICRO,SMALL,MEDIUM|string|max:30', 'women_flag' => 'nullable|in:Y,N', 'effective_from' => 'nullable|date_format:Y-m-d', 'effective_to' => 'nullable|date_format:Y-m-d', 'masked_bank_account_num' => 'nullable|regex:/^\*{4}[0-9]{4}$/D', 'micr' => 'nullable|regex:/^[0-9]{9}$/D', 'ifsc' => 'nullable|regex:/^[A-Z]{4}0[A-Z0-9]{6}$/D'];
                $rules += array_fill_keys(array_keys(self::LABELS + SupplierProfile::CLASSIFICATION + ['bank_name' => 1, 'branch_name' => 1, 'account_type' => 1]), 'nullable|string|max:120');
                $fields = $request->input('fields');
                Entry::check(is_array($fields) && ! array_diff_key($fields, $rules), 'Check supplier fields. Only masked bank references are supported.');
                $v = validator($fields, $rules)->validate();
                Entry::check(Scope::units()->where('org_id', $v['org_id'])->lockForUpdate()->first(), 'Unknown operating unit.');
                Entry::check(empty($v['gstin']) || (isset(SupplierProfile::STATES[substr($v['gstin'], 0, 2)]) && substr($v['gstin'], 2, 10) === $v['pan']), 'Check GST state and PAN.');
                Entry::check(($v['effective_from'] ?? '') <= ($v['effective_to'] ?? '9999-12-31'), 'Invalid classification dates.');
                Entry::check(empty($v['udyam_number']) || in_array($v['classification'], ['MICRO', 'SMALL', 'MEDIUM'], true), 'Check MSME registration and classification.');
                $key = hash('sha256', $v['pan']);
                Entry::check(! DB::table('dev_inv_suppliers')->where('pan', $v['pan'])->exists() && ! $q->where('record_key', $key)->whereIn('status', ['PENDING', 'REVIEWED', 'AWAITING_ERP'])->lockForUpdate()->first(), 'Existing supplier or open request for this PAN.');
                if (! empty($v['gstin'])) {
                    Entry::check(! DB::table('dev_inv_supplier_gst')->where('gstin', $v['gstin'])->exists() && ! DB::table('dev_inv_sites')->where('gstin', $v['gstin'])->exists(), 'GSTIN already registered.');
                }
                $payload = json_encode($v, JSON_THROW_ON_ERROR);
                DB::table('dev_inv_supplier_exchange')->insert(['message_id' => (string) Str::uuid(), 'vendor_id' => null, 'entity' => 'CREATE_SUPPLIER', 'direction' => 'OUT', 'status' => 'PENDING', 'record_key' => $key, 'payload' => $payload, 'base_hash' => hash('sha256', $payload), 'actor' => Scope::email(), 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);

                return;
            }
            $row = $q->where('message_id', $input['message_id'])->lockForUpdate()->firstOrFail();
            $fields = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
            Entry::check(hash_equals($row->base_hash, hash('sha256', $row->payload)), 'Supplier request changed.');
            $change = [];
            if ($op === 'match') {
                Entry::check($row->status === 'AWAITING_ERP', 'Complete both review steps first.');
                $r = $request->validate(['vendor_id' => 'required|integer|min:1', 'vendor_site_id' => 'required|integer|min:1']);
                $vendor = DB::table('dev_inv_suppliers')->where(['vendor_id' => $r['vendor_id'], 'pan' => $fields['pan']])->first();
                Entry::check($vendor && mb_strtoupper($vendor->vendor_name) === mb_strtoupper($fields['vendor_name']) && DB::table('dev_inv_sites')->where($r + ['org_id' => $fields['org_id'], 'vendor_site_code' => mb_strtoupper($fields['vendor_site_code'])])->exists(), 'Returned Oracle IDs must match the imported supplier name, PAN, operating unit and site code.');
                $change['vendor_id'] = $r['vendor_id'];
                $input['decision'] = 'Imported VENDOR_ID '.$r['vendor_id'].' / VENDOR_SITE_ID '.$r['vendor_site_id'];
            } else {
                Entry::check(in_array($row->status, ['PENDING', 'REVIEWED'], true), 'Request is closed.');
                if ($op !== 'reject') {
                    Entry::check(config('devInvoice.sandbox') && $row->status === ($op === 'review' ? 'PENDING' : 'REVIEWED'), 'Check the approval sequence.');
                    Entry::check(! DB::table('dev_inv_suppliers')->where('pan', $fields['pan'])->exists(), 'Supplier has already been imported.');
                }
            }
            DB::table('dev_inv_supplier_decisions')->insert(['message_id' => $row->message_id, 'action' => $op, 'actor' => Scope::email(), 'remarks' => $input['decision'] ?? null, 'created_at' => now('UTC')]);
            $q->update($change + ['status' => match ($op) {
                'review' => 'REVIEWED','final' => 'AWAITING_ERP','match' => 'LINKED','reject' => 'REJECTED'
            }, 'updated_at' => now('UTC')]);
        });

        return redirect(route('devinv.requests').'#requests')->with('invoice_notice','MOCK request updated. No Oracle changes.');
    }
}
