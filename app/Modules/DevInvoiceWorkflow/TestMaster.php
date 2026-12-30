<?php

namespace App\Modules\DevInvoiceWorkflow;

final class TestMaster
{
    public static function read(int $org, array $input): array
    {
        $data = IntegrationController::read($org, 'read_workbench.py', $input);
        Entry::check($data !== null, 'Refresh supplier and accounting data for this TEST operating unit.');

        return $data;
    }

    public static function jobs($org, $unit)
    {
        $units = Scope::units()->where('org_id', $org)->get();

        return JobMaster::jobs($units)->groupBy('code')->filter(fn ($rows) => $rows->count() === 1 && $rows->first()['unit_id'] == $unit)->flatten(1)->values();
    }

    public static function accounts($data, $org, $unit)
    {
        return collect($data['accounts'])->map(function ($row) use ($org, $unit) {
            $a = (object) ['id' => $row[0], 'label' => $row[1], 'account_description' => $row[2], 'org_id' => $org, 'unit_id' => $unit];
            Chart::describe($a);

            return $a;
        })->filter(fn ($a) => Chart::valid($a->label))->values();
    }

    public static function resolve(array &$h, array $lines, bool $recheck = false)
    {
        $org = (int) $h['org_id'];
        $unit = $h['unit_id'];
        Entry::check((int) $h['erp'] === $org && isset(Chart::UNITS[$org]) && Scope::units()->where(['id' => $unit, 'org_id' => $org, 'label' => $h['sbu']])->exists(), 'TEST operating unit or SBU mismatch.');
        $checks = [];
        $dates = [];
        $count = 0;
        foreach ($lines as $line) {
            foreach ($line['distributions'] ?? [$line] as $row) {
                Entry::check(++$count <= 1000 && is_array($row), 'Invalid TEST distribution count or format.');
                $date = $row['gl_date'] ?? $h['gl_date'];
                Entry::check(is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date), 'Invalid distribution GL date.');
                $parts = [];
                foreach (config('devInvoice.segments') as $key) {
                    Entry::check(is_string($row[$key] ?? null), 'Complete all eight GL segments.');
                    $parts[] = $row[$key];
                }
                $label = implode('-', $parts);
                Entry::check(Chart::valid($label), 'Invalid TEST account segments.');
                $checks[$label][] = $date;
                $dates[$date] = true;
            }
        }
        $data = self::read($org, ['action' => 'validate', 'invoice_date' => $h['invoice_date'], 'date' => $h['gl_date'], 'dates' => array_keys($dates), 'checks' => $checks,
            'supplier' => $h['vendor_id'], 'term' => (string) $h['vendor_site_id'], 'jobs' => self::jobs($org, $unit)->pluck('code')->all()]);
        $site = $data['rows'][0] ?? null;
        Entry::check($site && $site['id'] == $h['vendor_site_id'], 'Choose an active TEST supplier and pay site without a payment hold.');
        Entry::check($site['terms'] > 0 && ($data['terms_ok'] ?? true) && $data['liability_ok'], 'Missing or inactive terms, or invalid TEST site liability account.');
        foreach ([$h['gl_date'], ...array_keys($dates)] as $day) {
            Entry::check(isset($data['periods'][$day]), "TEST AP and GL must both be open for $day.");
        }
        $defaults = ['vendors' => $site['vendor'], 'vendor_sites' => $site['label'], 'vendor_num' => $site['vendor_num'], 'terms_id' => (string) $site['terms'], 'terms_name' => (string) ($site['terms_name'] ?? ''), 'liability_gl' => (string) $site['liability'], 'period_snapshot' => $data['periods'][$h['gl_date']]];
        foreach (['address', 'city', 'state', 'pin'] as $k) {
            $defaults[$k] = $site[$k];
        }
        foreach ($defaults as $k => $value) {
            if (($recheck && ($k !== 'terms_name' || array_key_exists('terms_name', $h))) || (in_array($k, ['terms_id', 'liability_gl']) && filled($h[$k] ?? null))) {
                Entry::check((string) ($h[$k] ?? '') === (string) $value, 'TEST supplier, defaults or period changed. Review the draft.');
            }
            $h[$k] = $value;
        }
        $h['terms_name'] = $site['terms_name'] ?? null;
        $h['terms_date'] ??= $h['invoice_date'];
        $h['test_master_at'] = $data['master'];
        $h['test_chart_at'] = $data['chart'];

        return [self::accounts($data, $org, $unit)->groupBy('label'), $data['periods']];
    }
}
