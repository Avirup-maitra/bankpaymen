<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DistributionController
{
    public function save(Request $r)
    {
        abort_unless(Scope::admin(), 404);
        $v = $r->validate(['unit_id' => 'required|integer', 'name' => 'required|string|max:60', 'kind' => 'required|in:FULL,SKELETON', 'accounts' => 'required|array|list|min:1|max:100', 'accounts.*' => 'array:'.implode(',', [...config('devInvoice.segments'), ...Distributions::FIELDS, 'gl_date', 'percentage', 'amount']), 'accounts.*.description' => 'nullable|string|max:100']);
        $unit = Scope::units()->where('id', $v['unit_id'])->firstOrFail();
        $accounts = Distributions::accounts($unit->org_id, $unit->id);
        $rows = [];
        $sum = '0';
        foreach ($v['accounts'] as $j => $row) {
            $where = 'Set row '.($j + 1);
            $data = Distributions::account($row, $accounts, $where);
            $data['description'] = $row['description'] ?? null;
            if ($v['kind'] === 'FULL') {
                $data['percentage'] = Distributions::percentage($row['percentage'] ?? null, $where);
                $sum = bcadd($sum, $data['percentage'], 4);
            }
            $rows[] = $data;
        }
        Entry::check($v['kind'] === 'SKELETON' || $sum === '100.0000', 'Full distribution sets must total 100%.');
        $data = ['unit_id' => $unit->id, 'name' => trim($v['name']), 'kind' => $v['kind'], 'accounts' => Ledger::json($rows)];
        try {
            $data['id'] = DB::table('dev_inv_distribution_sets')->insertGetId($data + ['created_by' => Scope::email(), 'created_at' => now('UTC')]);
        } catch (UniqueConstraintViolationException) {
            Entry::check(false, 'Set name already exists in this SBU.');
        }

        return response()->json($data);
    }

    public function validateEntry(Request $r)
    {
        [$h,$lines] = Entry::validate($r);
        $q = DB::table('dev_inv_invoices')->where(['vendor_id' => $h['vendor_id'], 'org_id' => $h['org_id'], 'invoice_num' => $h['invoice_num'], 'fy' => (int) substr($h['invoice_date'], 0, 4) - ((int) substr($h['invoice_date'], 5, 2) < 4 ? 1 : 0)]);
        if ($r->filled('editing')) {
            $invoice = Scope::invoices()->where('ref', $r->string('editing')->toString())->where('maker', Scope::email())->firstOrFail();
            $q->where('ref', '<>', $invoice->ref);
        }
        Entry::check(! $q->exists(), 'Duplicate supplier invoice in this operating unit and fiscal year.');

        $periods = collect($lines)->pluck('distributions')->flatten(1)->pluck('period_snapshot')->push($h['period_snapshot'] ?? null)->filter()->unique()->implode(', ');

        return response()->json(['item_postings' => array_intersect_key($h, array_flip(['item_material', 'item_igst_credit', 'item_igst_tds', 'item_purchase_tds'])), 'periods' => $periods, 'count' => count($lines), 'distributions' => array_sum(array_map(fn ($line) => count($line['distributions']), $lines)), 'net' => $h['net_payable']]);
    }
}
