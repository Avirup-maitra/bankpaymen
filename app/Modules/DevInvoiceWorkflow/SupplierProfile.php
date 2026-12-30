<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class SupplierProfile
{
    public const STATES = ['01' => 'Jammu & Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand', '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim', '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat', '25' => 'Daman & Diu (legacy)', '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '28' => 'Andhra Pradesh (legacy)', '29' => 'Karnataka', '30' => 'Goa', '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman & Nicobar', '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh', '97' => 'Other territory', '99' => 'Other country'];

    public const HEADER = 'AP_SUPPLIERS';

    public const SITE = 'AP_SUPPLIER_SITES_ALL';

    public const BANK = 'IBY_PMT_INSTR_USES_ALL';

    public const ENTITIES = [self::HEADER, self::SITE, 'FORM', 'MSME', 'GST', self::BANK];

    public const DETAILS = ['trade_name' => 'Trade name', 'authorized_person' => 'Authorized person', 'mobile' => 'Mobile', 'email' => 'Email', 'area_of_work' => 'Area of work', 'vendor_type' => 'Vendor type', 'epf_no' => 'EPF number', 'esic_no' => 'ESIC number', 'bnr_supplier_no' => 'BNR supplier no.', 'remarks' => 'Remarks'];

    public const RELATED = ['related_vendor_id' => 'Related vendor ID', 'related_site_id' => 'Related site ID', 'relationship_from' => 'From date', 'relationship_to' => 'To date', 'primary_flag' => 'Primary', 'additional_info' => 'Additional info'];

    public const CLASSIFICATION = ['context' => 'Context', 'udyam_number' => 'MSME registration no.', 'vendor_category' => 'Vendor category', 'msme_sub_category' => 'MSME sub-category', 'msme_category' => 'MSME category', 'women_flag' => 'Women Y/N', 'effective_from' => 'Effective from', 'effective_to' => 'Effective to'];

    public const BANK_FIELDS = ['ext_bank_account_id' => 'Oracle bank account ID', 'ext_payee_id' => 'External payee ID', 'instrument_payment_use_id' => 'Assignment ID', 'masked_bank_account_num' => 'Masked account (****1234)', 'bank_name' => 'Bank name', 'branch_name' => 'Branch name', 'ifsc' => 'IFSC', 'micr' => 'MICR', 'account_type' => 'Account type', 'currency_code' => 'Currency', 'order_of_preference' => 'Preference', 'start_date' => 'From date', 'end_date' => 'To date'];

    public const COMPANY = ['vendor_name' => 'Supplier name', 'vendor_name_alt' => 'Alternate supplier name', 'vendor_type_lookup_code' => 'Supplier type', 'organization_type_lookup_code' => 'Organization type', 'end_date_active' => 'Inactive date'];

    public const HOLDS = ['hold_flag' => 'Purchase order hold', 'hold_all_payments_flag' => 'All invoice payments', 'hold_unmatched_invoices_flag' => 'Unmatched invoices', 'hold_future_payments_flag' => 'Future payments', 'hold_reason' => 'Hold reason'];

    public const BUY = ['ship_to_location_id' => 'Ship-to location ID', 'bill_to_location_id' => 'Bill-to location ID', 'ship_via_lookup_code' => 'Ship via', 'pay_on_code' => 'Pay on', 'default_pay_site_id' => 'Alternate pay site ID', 'purchasing_site_flag' => 'Purchasing site', 'email_address' => 'Contact email'];

    public const PAY = ['terms_id' => 'Terms ID', 'pay_group_lookup_code' => 'Pay group', 'payment_method_lookup_code' => 'Payment method', 'payment_priority' => 'Payment priority', 'invoice_currency_code' => 'Invoice currency', 'payment_currency_code' => 'Payment currency', 'accts_pay_code_combination_id' => 'Liability CCID', 'prepay_code_combination_id' => 'Prepayment CCID'];

    public static function bankQuery(int $party)
    {
        return DB::table('dev_inv_iby_external_payees_all as p')
            ->join('dev_inv_iby_pmt_instr_uses_all as u', 'u.ext_pmt_party_id', '=', 'p.ext_payee_id')
            ->join('dev_inv_iby_ext_bank_accounts as b', 'b.ext_bank_account_id', '=', 'u.instrument_id')
            ->leftJoin('dev_inv_iby_assignment_evidence as ev', fn ($j) => $j
                ->on('ev.instrument_payment_use_id', '=', 'u.instrument_payment_use_id')
                ->on('ev.ext_bank_account_id', '=', 'b.ext_bank_account_id')
                ->on('ev.party_id', '=', 'p.payee_party_id')
                ->on('ev.payment_function', '=', 'p.payment_function'))
            ->where('p.payment_function', 'PAYABLES_DISB')
            ->leftJoin('dev_inv_supplier_bank_details as e', 'e.ext_bank_account_id', '=', 'b.ext_bank_account_id')->where('p.payee_party_id', $party)->where('u.instrument_type', 'BANKACCOUNT')->where('u.payment_flow', 'DISBURSEMENTS')
            ->select('b.*', 'ev.matching_owner_rows', 'ev.account_start', 'ev.account_end', 'e.micr', 'e.account_type', 'p.ext_payee_id', 'p.org_id', 'p.supplier_site_id', 'u.instrument_payment_use_id', 'u.order_of_preference', 'u.start_date as assignment_from', 'u.end_date as assignment_to');
    }

    public static function snapshot(int $vendor, string $entity, ?int $site = null): array
    {
        $h = DB::table('dev_inv_ap_suppliers')->where('vendor_id', $vendor)->first();
        Entry::check($h, 'Load the Oracle supplier header before editing the profile.');
        if ($entity === self::HEADER) {
            return array_intersect_key((array) $h, self::COMPANY + self::HOLDS + self::PAY + ['vendor_id' => 1, 'party_id' => 1, 'last_update_date' => 1]);
        }
        if ($entity === self::SITE) {
            $row = DB::table('dev_inv_ap_supplier_sites_all')->where(['vendor_id' => $vendor, 'vendor_site_id' => $site])->first();
            Entry::check($row, 'Select a site belonging to this vendor.');

            return array_intersect_key((array) $row, self::BUY + self::PAY + ['vendor_id' => 1, 'vendor_site_id' => 1, 'org_id' => 1, 'party_site_id' => 1, 'last_update_date' => 1]);
        }
        if ($entity === 'FORM') {
            self::snapshot($vendor, self::SITE, $site);

            return (array) DB::table('dev_inv_supplier_form')->where(['vendor_id' => $vendor, 'vendor_site_id' => $site])->first();
        }
        if ($entity === 'MSME') {
            return (array) DB::table('dev_inv_supplier_msme')->where('vendor_id', $vendor)->first() + (array) DB::table('dev_inv_supplier_classifications')->where('vendor_id', $vendor)->first();
        }
        if ($entity === 'GST') {
            return DB::table('dev_inv_supplier_gst')->where('vendor_id', $vendor)->orderBy('gstin')->get()->toArray();
        }
        Entry::check($entity === self::BANK && $h->party_id, 'Bank references require an Oracle PARTY_ID.');

        return self::bankQuery($h->party_id)->orderBy('u.instrument_payment_use_id')->get()->toArray();
    }

    public static function version(int $vendor, string $entity, ?int $site = null): string
    {
        return hash('sha256', json_encode([$vendor, $entity, $site, self::snapshot($vendor, $entity, $site)], JSON_THROW_ON_ERROR));
    }

    public static function fieldRules(string $entity): array
    {
        $id = 'integer|min:1|max:999999999999999';
        $rules = match ($entity) {
            self::HEADER => array_fill_keys(array_keys(self::COMPANY + self::HOLDS + self::PAY), 'string|max:25'),
            self::SITE => array_fill_keys(array_keys(self::BUY + self::PAY), 'string|max:25'),
            'FORM' => ['related_vendor_id' => $id, 'related_site_id' => $id, 'primary_flag' => 'in:Y,N', 'relationship_from' => 'date_format:Y-m-d', 'relationship_to' => 'date_format:Y-m-d', 'email' => 'email|max:240', 'mobile' => 'regex:/^[+0-9() -]{7,25}$/D'] + array_fill_keys(array_keys(self::DETAILS + self::RELATED), 'string|max:240'),
            'MSME' => ['women_flag' => 'in:Y,N', 'classification' => 'required|in:MICRO,SMALL,MEDIUM,NON_MSME,UNKNOWN', 'udyam_number' => 'string|max:30', 'effective_from' => 'date_format:Y-m-d', 'effective_to' => 'date_format:Y-m-d'] + array_fill_keys(array_keys(self::CLASSIFICATION), 'string|max:120'),
            'GST' => ['gstin' => 'required|regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][A-Z0-9]{3}$/D'],
            self::BANK => ['account_type' => 'string|max:30', 'micr' => 'regex:/^[0-9]{9}$/D', 'ext_bank_account_id' => 'required|'.$id, 'ext_payee_id' => 'required|'.$id, 'instrument_payment_use_id' => 'required|'.$id, 'supplier_site_id' => $id, 'bank_id' => $id, 'branch_id' => $id, 'bank_name' => 'required|string|max:120', 'branch_name' => 'string|max:120', 'ifsc' => 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/D', 'currency_code' => 'required|regex:/^[A-Z]{3}$/D', 'masked_bank_account_num' => 'required|regex:/^\*{4}[0-9]{4}$/D', 'order_of_preference' => 'integer|min:1|max:9999', 'start_date' => 'date_format:Y-m-d', 'end_date' => 'date_format:Y-m-d']
        };
        if (in_array($entity, [self::HEADER, self::SITE], true)) {
            foreach ($rules as $k => $rule) {
                $rules[$k] = match (true) {
                    str_ends_with($k, '_id') => $id,
                    str_ends_with($k, '_flag') => 'in:Y,N',
                    str_ends_with($k, 'currency_code') => 'regex:/^[A-Z]{3}$/D',
                    $k === 'end_date_active' => 'date_format:Y-m-d',
                    $k === 'payment_priority' => 'integer|between:1,99',
                    $k === 'vendor_name' || $k === 'hold_reason' => 'string|max:240',
                    $k === 'vendor_name_alt' => 'string|max:320',
                    $k === 'vendor_type_lookup_code' => 'string|max:30',
                    $k === 'email_address' => 'email|max:254',
                    default => $rule
                };
            }
        }

        return $rules;
    }

    private static function validateFields(int $vendor, string $entity, array $fields, ?int $site): array
    {
        $rules = self::fieldRules($entity);
        Entry::check(! array_diff_key($fields, $rules), 'Unsupported profile field. Only masked bank references are accepted.');
        $fields = array_filter($fields, fn ($v) => $v !== null && $v !== '');
        $v = Validator::make($fields, $rules)->validate();
        if ($entity === self::HEADER || $entity === self::SITE) {
            $current = self::snapshot($vendor, $entity, $site);
            foreach ($v as $key => $value) {
                $old = $current[$key] ?? null;
                if ($key === 'end_date_active') {
                    $old = substr((string) $old, 0, 10);
                }
                if ($key === 'payment_priority' && $old !== null) {
                    $old = (int) $old;
                }
                if ((string) $old === (string) $value) {
                    unset($v[$key]);
                }
            }
            if (isset($v['default_pay_site_id'])) {
                Entry::check($site !== (int) $v['default_pay_site_id'] && DB::table('dev_inv_sites')->where(['vendor_id' => $vendor, 'vendor_site_id' => $v['default_pay_site_id'], 'org_id' => $current['org_id'], 'active' => 1, 'pay_site' => 1])->exists(), 'Invalid alternate pay site.');
            }
        }
        Entry::check(count($v) > 0, 'Enter a change before saving.');
        if ($entity === 'FORM') {
            $related = $v['related_vendor_id'] ?? null;
            if ($related) {
                Entry::check((int) $related !== $vendor && DB::table('dev_inv_suppliers')->where('vendor_id', $related)->exists(), 'Select an existing related supplier.');
            }
            if (isset($v['related_site_id'])) {
                Entry::check($related && DB::table('dev_inv_sites')->where(['vendor_id' => $related, 'vendor_site_id' => $v['related_site_id']])->exists(), 'Related site must belong to the related supplier.');
            }
            Entry::check(($v['relationship_from'] ?? '') <= ($v['relationship_to'] ?? '9999-12-31'), 'Check relationship dates.');
        }
        if ($entity === 'GST') {
            $gst = $v['gstin'];
            $pan = DB::table('dev_inv_suppliers')->where('vendor_id', $vendor)->value('pan');
            Entry::check(isset(self::STATES[substr($gst, 0, 2)]) && (! $pan || substr($gst, 2, 10) === $pan), 'Check GST state and supplier PAN.');
            Entry::check(! DB::table('dev_inv_supplier_gst')->where('gstin', $gst)->exists(), 'This GSTIN is already recorded.');
        }
        if ($entity === 'MSME') {
            Entry::check(empty($v['udyam_number']) || in_array($v['classification'], ['MICRO', 'SMALL', 'MEDIUM'], true), 'Udyam requires an MSME classification.');
            Entry::check(($v['effective_from'] ?? '') <= ($v['effective_to'] ?? '9999-12-31'), 'Invalid MSME validity period.');
        }
        if ($entity === self::BANK) {
            Entry::check(($v['start_date'] ?? '') <= ($v['end_date'] ?? '9999-12-31'), 'Invalid bank assignment dates.');
            if (isset($v['supplier_site_id'])) {
                Entry::check(DB::table('dev_inv_ap_supplier_sites_all')->where(['vendor_id' => $vendor, 'vendor_site_id' => $v['supplier_site_id']])->exists(), 'Bank site belongs to a different supplier.');
            }
            $party = DB::table('dev_inv_ap_suppliers')->where('vendor_id', $vendor)->value('party_id');
            $payee = DB::table('dev_inv_iby_external_payees_all')->where('ext_payee_id', $v['ext_payee_id'])->first();
            Entry::check(! $payee || ($payee->payee_party_id == $party && (string) $payee->supplier_site_id === (string) ($v['supplier_site_id'] ?? '')), 'The payee belongs to another supplier or site.');
            Entry::check(! DB::table('dev_inv_iby_pmt_instr_uses_all')->where('instrument_payment_use_id', $v['instrument_payment_use_id'])->orWhere(fn ($q) => $q->where(['instrument_id' => $v['ext_bank_account_id'], 'ext_pmt_party_id' => $v['ext_payee_id']]))->exists(), 'Bank assignment already exists.');
            if (DB::table('dev_inv_iby_ext_bank_accounts')->where('ext_bank_account_id', $v['ext_bank_account_id'])->exists()) {
                $account = self::bankQuery($party)->where('b.ext_bank_account_id', $v['ext_bank_account_id'])->first();
                Entry::check($account, 'Bank account belongs to a different supplier.');
                foreach (['masked_bank_account_num', 'bank_name', 'branch_name', 'bank_id', 'branch_id', 'currency_code', 'ifsc', 'micr', 'account_type'] as $field) {
                    Entry::check(! isset($v[$field]) || (string) $account->$field === (string) $v[$field], 'Conflicting bank reference.');
                }
            }
        }

        return $v;
    }

    public static function submit(int $vendor, array $input, bool $inbound = false): string
    {
        return DB::transaction(function () use ($vendor, $input, $inbound) {
            DB::table('dev_inv_suppliers')->where('vendor_id', $vendor)->lockForUpdate()->firstOrFail();
            $v = Validator::make($input, ['entity' => 'required|in:'.implode(',', self::ENTITIES), 'site' => 'nullable|integer|min:1', 'base_hash' => 'required|regex:/^[a-f0-9]{64}$/D', 'fields' => 'required|array', 'message_id' => $inbound ? 'required|uuid' : 'prohibited'])->validate();
            $entity = $v['entity'];
            $site = isset($v['site']) ? (int) $v['site'] : null;
            Entry::check(in_array($entity, [self::SITE, 'FORM'], true) === ($site !== null), 'Invalid site scope.');
            $id = $inbound ? $v['message_id'] : (string) Str::uuid();
            Entry::check(! DB::table('dev_inv_supplier_exchange')->where('message_id', $id)->exists(), 'Message already recorded.');
            $hash = self::version($vendor, $entity, $site);
            Entry::check(hash_equals($hash, $v['base_hash']), 'Supplier data changed. Reload and compare before resubmitting.');
            $key = (string) ($site ?? $vendor);
            if ($inbound && in_array($entity, ['FORM', 'MSME'], true)) {
                // ERP extracts may contain only a subset of local fields.
                $existing = array_intersect_key(self::snapshot($vendor, $entity, $site), self::fieldRules($entity));
                Entry::check(! array_diff_key($v['fields'], self::fieldRules($entity)), 'Unknown column.');
                Entry::check($entity !== 'MSME' || ! empty($v['fields']['classification']), 'Supply an explicit MSME classification.');
                Entry::check(! array_filter($v['fields'], 'is_array'), 'Expected scalar fields.');
                $v['fields'] = array_filter($v['fields'], fn ($value) => $value !== null && $value !== '') + $existing;
                Entry::check(array_diff_assoc($v['fields'], $existing), 'No profile changes supplied.');
            }
            $fields = self::validateFields($vendor, $entity, $v['fields'], $site);
            if (! $inbound) {
                Entry::check(! DB::table('dev_inv_supplier_exchange')->where(['vendor_id' => $vendor, 'entity' => $entity, 'record_key' => $key])->whereIn('status', ['PENDING', 'REVIEWED'])->exists(), 'Resolve the pending request for this record before adding another.');
            }
            if ($inbound) {
                self::apply($vendor, $entity, $site, $fields, 'MOCK_FILE');
            }
            DB::table('dev_inv_supplier_exchange')->insert(['message_id' => $id, 'vendor_id' => $vendor, 'entity' => $entity, 'record_key' => $key, 'direction' => $inbound ? 'IN' : 'OUT', 'status' => $inbound ? 'IMPORTED' : 'PENDING', 'base_hash' => $hash, 'payload' => json_encode($fields, JSON_THROW_ON_ERROR), 'actor' => Scope::email(), 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);

            return $id;
        });
    }

    public static function resolve(int $vendor, string $id, string $action, ?string $remarks): void
    {
        DB::transaction(function () use ($vendor, $id, $action, $remarks) {
            DB::table('dev_inv_suppliers')->where('vendor_id', $vendor)->lockForUpdate()->firstOrFail();
            $q = DB::table('dev_inv_supplier_exchange')->where(['vendor_id' => $vendor, 'message_id' => $id, 'direction' => 'OUT'])->whereIn('status', ['PENDING', 'REVIEWED']);
            $row = $q->lockForUpdate()->firstOrFail();
            Entry::check(in_array($action, ['review', 'simulate', 'reject', 'cancel'], true), 'Invalid decision.');
            Entry::check($action !== 'reject' || filled($remarks), 'Enter rejection remarks.');
            if (in_array($action, ['review', 'simulate'], true)) {
                Entry::check(config('devInvoice.mode') === 'MOCK' && config('devInvoice.sandbox') && $row->status === ($action === 'review' ? 'PENDING' : 'REVIEWED'), 'Complete the first simulated approval before final approval.');
                $site = in_array($row->entity, [self::SITE, 'FORM'], true) ? (int) $row->record_key : null;
                Entry::check(hash_equals($row->base_hash, self::version($vendor, $row->entity, $site)), 'Conflict with a newer import. Cancel and prepare a new request.');
                $fields = self::validateFields($vendor, $row->entity, json_decode($row->payload, true), $site);
                if ($action === 'simulate') {
                    self::apply($vendor, $row->entity, $site, $fields, 'MOCK');
                }
            }
            DB::table('dev_inv_supplier_decisions')->insert(['message_id' => $id, 'action' => $action, 'actor' => Scope::email(), 'remarks' => $remarks, 'created_at' => now('UTC')]);
            $q->update(['status' => match ($action) {
                'review' => 'REVIEWED','reject' => 'REJECTED','cancel' => 'CANCELLED','simulate' => 'SIMULATED'
            }, 'updated_at' => now('UTC')]);
        });
    }

    private static function apply(int $vendor, string $entity, ?int $site, array $fields, string $source): void
    {
        if ($entity === self::HEADER) {
            DB::table('dev_inv_ap_suppliers')->where('vendor_id', $vendor)->update($fields);
        } elseif ($entity === self::SITE) {
            DB::table('dev_inv_ap_supplier_sites_all')->where(['vendor_id' => $vendor, 'vendor_site_id' => $site])->update($fields);
        } elseif ($entity === 'FORM') {
            DB::table('dev_inv_supplier_form')->updateOrInsert(['vendor_id' => $vendor, 'vendor_site_id' => $site], $fields + array_fill_keys(array_keys(self::DETAILS + self::RELATED), null));
        } elseif ($entity === 'MSME') {
            $msme = array_intersect_key($fields, array_flip(['classification', 'udyam_number', 'effective_from', 'effective_to']));
            DB::table('dev_inv_supplier_msme')->updateOrInsert(['vendor_id' => $vendor], $msme + ['source' => $source, 'udyam_number' => null, 'effective_from' => null, 'effective_to' => null]);
            $keys = array_flip(['context', 'vendor_category', 'msme_sub_category', 'msme_category', 'women_flag']);
            DB::table('dev_inv_supplier_classifications')->updateOrInsert(['vendor_id' => $vendor], array_intersect_key($fields, $keys) + array_fill_keys(array_keys($keys), null));
        } elseif ($entity === 'GST') {
            DB::table('dev_inv_supplier_gst')->insert(['vendor_id' => $vendor, 'gstin' => $fields['gstin'], 'state_code' => substr($fields['gstin'], 0, 2), 'source' => $source]);
        } else {
            $party = DB::table('dev_inv_ap_suppliers')->where('vendor_id', $vendor)->value('party_id');
            $siteId = $fields['supplier_site_id'] ?? null;
            $org = $siteId ? DB::table('dev_inv_ap_supplier_sites_all')->where(['vendor_id' => $vendor, 'vendor_site_id' => $siteId])->value('org_id') : null;
            if (! DB::table('dev_inv_iby_ext_bank_accounts')->where('ext_bank_account_id', $fields['ext_bank_account_id'])->exists()) {
                DB::table('dev_inv_supplier_bank_details')->insert(array_intersect_key($fields, array_flip(['ext_bank_account_id', 'account_type', 'micr'])));
                DB::table('dev_inv_iby_ext_bank_accounts')->insert(array_intersect_key($fields, array_flip(['ext_bank_account_id', 'bank_id', 'branch_id', 'bank_name', 'branch_name', 'ifsc', 'currency_code', 'masked_bank_account_num'])));
            }
            if (! DB::table('dev_inv_iby_external_payees_all')->where('ext_payee_id', $fields['ext_payee_id'])->exists()) {
                DB::table('dev_inv_iby_external_payees_all')->insert(['ext_payee_id' => $fields['ext_payee_id'], 'payee_party_id' => $party, 'supplier_site_id' => $siteId, 'org_id' => $org, 'payment_function' => 'PAYABLES_DISB']);
            }
            DB::table('dev_inv_iby_pmt_instr_uses_all')->insert(['instrument_payment_use_id' => $fields['instrument_payment_use_id'], 'ext_pmt_party_id' => $fields['ext_payee_id'], 'instrument_id' => $fields['ext_bank_account_id'], 'instrument_type' => 'BANKACCOUNT', 'payment_flow' => 'DISBURSEMENTS', 'order_of_preference' => $fields['order_of_preference'] ?? null, 'start_date' => $fields['start_date'] ?? null, 'end_date' => $fields['end_date'] ?? null]);
        }
    }
}
