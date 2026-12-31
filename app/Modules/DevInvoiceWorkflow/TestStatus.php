<?php

namespace App\Modules\DevInvoiceWorkflow;

final class TestStatus
{
    public static function label(string $status, string $mode): string
    {
        if ($mode === 'MOCK') {
            return match ($status) {
                'STAGED' => 'Staged locally',
                'PUSHED_TO_EBS' => 'Simulated submission',
                'IMPORTED_IN_EBS' => 'Simulated import',
                'EBS_ERROR' => 'Simulation error',
                default => ucwords(strtolower(str_replace('_', ' ', $status))),
            };
        }

        return str_replace('Ebs', 'EBS', ucwords(strtolower(str_replace('_', ' ', $status))));
    }

    public static function report(object $i): ?array
    {
        $h = json_decode($i->header);
        $org = (int) $i->org_id;
        if (! Scope::admin() || config('devInvoice.mode') !== 'MOCK' || ! isset(Chart::UNITS[$org]) || (int) ($h->erp ?? 0) !== $org || ! preg_match('/^INVREQ-[0-9]{8}-[A-F0-9]{16}$/D', $i->ref)) {
            return null;
        }
        $path = config('devInvoice.storage').'/erp-test/'.($org === 105 ? '' : $org.'/').$i->ref.'.json';
        $record = is_readable($path) ? json_decode(file_get_contents($path), true) : null;
        $message = 'No TEST check recorded';
        if (is_array($record) && ($record['mapping'] ?? null) !== 'REFERENCE_KEY5') {
            $message = 'Previous reference mapping retired. Refresh after TEST mapping verification.';
        } elseif (is_array($record) && ($record['ref'] ?? null) === $i->ref && ($record['org'] ?? null) === $org && is_array($record['rows'] ?? null)) {
            $message = self::compare($h, $i->ref, $record['rows']);
        }

        return ['checked' => $record['checked'] ?? null, 'message' => $message];
    }

    public static function compare(object $h, string $ref, array $rows): string
    {
        if (! $rows) {
            return 'No Oracle TEST record found';
        }
        $seen = [];
        foreach ($rows as $row) {
            $origin = $row['origin'] ?? '';
            if (! in_array($origin, ['AP', 'INTERFACE'], true) || isset($seen[$origin]) || empty($row['id'])) {
                return 'Ambiguous Oracle records';
            }
            foreach (['org' => 'org_id', 'vendor' => 'vendor_id', 'site' => 'vendor_site_id', 'currency' => 'currency', 'number' => 'invoice_num', 'date' => 'invoice_date', 'liability' => 'liability_gl'] as $key => $field) {
                if (! isset($row[$key], $h->$field) || (string) $row[$key] !== (string) $h->$field) {
                    return 'Mismatch in '.$field;
                }
            }
            if (($row['ref'] ?? null) !== $ref || ! preg_match('/^-?(?:[0-9]+(?:[.][0-9]+)?|[.][0-9]+)$/D', $row['amount'] ?? '') || bccomp($row['amount'], $h->amount, 40) !== 0) {
                return 'Reference or amount mismatch';
            }
            $seen[$origin] = $row;
        }
        if (isset($seen['AP'])) {
            if ($seen['AP']['state'] === 'CANCELLED') {
                return 'Cancelled in Oracle TEST';
            }
            if ($seen['AP']['state'] !== 'FOUND' || ($seen['INTERFACE']['state'] ?? 'FOUND') !== 'FOUND') {
                return 'Conflicting AP and interface evidence';
            }

            return 'TEST AP header matched · invoice ID '.$seen['AP']['id'];
        }

        return $seen['INTERFACE']['state'] === 'REJECTED' ? 'Rejected in TEST interface' : 'Interface record only · import unconfirmed';
    }
}
