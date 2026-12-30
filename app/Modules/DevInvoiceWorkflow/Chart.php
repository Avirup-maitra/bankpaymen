<?php

namespace App\Modules\DevInvoiceWorkflow;

final class Chart
{
    const UNITS = [103 => 'HOWRAH-OU', 104 => 'CORPORATE-OU', 105 => 'SITES-OU'];

    const LABELS = ['company' => 'Company name', 'project' => 'Project / job code', 'job_sub_code' => 'Job sub code', 'zone' => 'Zone', 'division' => 'Division', 'account_control' => 'Account control', 'account' => 'Account code', 'future' => 'Future'];

    const PATTERNS = ['company' => '[0-9]', 'project' => '[A-Z0-9]{1,6}', 'job_sub_code' => '[0-9]{1,2}', 'zone' => '[0-9]{1,2}', 'division' => '[0-9]{1,2}', 'account_control' => '[0-9]{1,2}', 'account' => '[A-Z0-9]{1,5}', 'future' => '[A-Z0-9]{1,6}'];

    // Only the combinations corroborated by the OU 105 extract.
    public const ITEM_ACCOUNTS = [
        8253705 => ['1-71160-0-3-2-1-10001-00000', 'material', 'MATERIAL'],
        8255979 => ['1-71160-0-3-2-36-35058-00000', 'igst_credit', 'IGST INPUT TAX CREDIT'],
        8255980 => ['1-71160-0-3-2-35-60712-00000', 'igst_tds', 'IGST-TDS SUPPLIER'],
        8251497 => ['1-71160-0-3-2-35-60569-00000', 'purchase_tds', 'TDS On Purchase on Goods'],
    ];

    public static function describe(object $account): void
    {
        $entry = self::ITEM_ACCOUNTS[$account->id] ?? null;
        if ((int) $account->org_id === 105 && $entry && $entry[0] === $account->label) {
            $account->item_role = $entry[1];
            $account->account_description = $entry[2];
        }
    }

    public static function valid(string $label): bool
    {
        return preg_match('/^'.implode('-', self::PATTERNS).'$/D', $label) === 1;
    }

    public static function period(array $h, string $date): string
    {
        $ledger = $h['set_of_books_id'] ?? null;
        $matches = array_values(array_filter(config("devInvoice.periods.$ledger", []), fn ($p) => $p['start'] <= $date && $date <= $p['end'] && $p['adjustment'] === 'N'));
        if (! $matches) {
            return 'Unverified';
        }
        Entry::check(count($matches) === 1 && $matches[0]['AP'] === 'O' && $matches[0]['GL'] === 'O', "No unambiguous open AP and GL period in the supplied extract for $date.");

        return $matches[0]['name'];
    }

    public static function header(array &$h): void
    {
        if (! isset(self::UNITS[$h['org_id']])) {
            return;
        }
        $h += ['operating_unit' => self::UNITS[$h['org_id']], 'set_of_books_id' => 1001, 'chart_of_accounts_id' => 101, 'ledger_currency' => 'INR', 'source' => 'Manual Invoice Entry'];
        if (isset($h['erp'])) {
            return;
        }
        $h['period_snapshot'] = self::period($h, $h['gl_date']);
        if (isset($h['liability_gl'])) {
            $h['liability_account_description'] = 'INVOICE LIABILITY';
            // Only confirmed header liability from the OU 105 extract. Never a distribution grant.
            Entry::check((int) $h['org_id'] === 105 && $h['liability_gl'] === '159914', 'Unverified liability CCID for this operating unit. Leave blank or use a configured liability.');
        }
    }
}
