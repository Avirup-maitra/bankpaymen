<?php

namespace App\Modules\DevInvoiceWorkflow;

final class TestAccounting
{
    public static function validate(array $data, array $input, array $jobMap): array
    {
        $errors = [];
        if (! ($data['calendar']['open'] ?? false)) {
            $errors[] = 'Select a date with a matching open AP and GL period.';
        }
        $supplier = $data['supplier'] ?? [];
        if (($supplier['active'] ?? '') !== 'Y') {
            $errors[] = 'Select an active TEST supplier.';
        }
        if (($supplier['hold'] ?? null) === 'Y') {
            $errors[] = 'This supplier has a payment hold.';
        }
        $site = collect($data['sites'] ?? [])->firstWhere('site_id', $input['site']);
        if (! $site || $site['active'] !== 'Y' || $site['pay'] !== 'Y' || $site['vendor_id'] !== ($supplier['vendor_id'] ?? null)) {
            $errors[] = 'Select an active pay site in this unit belonging to the supplier.';
        }
        $accounts = collect($data['accounts'] ?? [])->keyBy('ccid');
        $total = '0.00';
        foreach ($input['lines'] as $i => $line) {
            $sum = '0.00';
            $lineNo = $i + 1;
            foreach ($line['splits'] as $j => $split) {
                $ccid = $split['ccid'];
                $account = $accounts->get($ccid);
                $units = $jobMap[$account['job'] ?? ''] ?? [];
                if (! $account || ! $account['valid'] || ! Chart::valid($account['segments']) || count($units) !== 1 || (int) $units[0]['unit_id'] !== (int) $input['unit']) {
                    $errors[] = 'Line '.$lineNo.', distribution '.($j + 1).' · CCID '.$ccid.' is unavailable, invalid or outside this SBU.';
                }
                $sum = bcadd($sum, $split['amount'], 2);
            }
            if (bccomp($sum, $line['amount'], 2) !== 0) {
                $errors[] = "Line $lineNo distributions total $sum. Expected ".$line['amount'].'.';
            }
            $total = bcadd($total, $line['amount'], 2);
        }
        if (bccomp($total, $input['amount'], 2) !== 0) {
            $errors[] = "Invoice lines total $total. Expected ".$input['amount'].'.';
        }

        return $errors;
    }
}
