<?php

namespace App\Services;

/**
 * Corporate Banking & Treasury GL Taxonomy for Indian Corporate Statements (ICICI / SBI).
 * Separates EOD Standing-Instruction sweeps (REVERSAL OF SI), Zonal Pool Transfers,
 * BG/LC Commissions, Recoverable Input GST ITC, Statutory Tax Challans,
 * Prepaid Imprest Loads, and Genuine Payment Bounces without mutating core matching status.
 */
class StatementTaxonomy
{
    public const CATEGORIES = [
        'vendor_cms' => ['label' => 'CMS Vendor / Payroll', 'gl_bucket' => 'Accounts Payable / Payroll Clearing', 'oracle_trx_type' => 'DEBIT'],
        'prepaid_imprest' => ['label' => 'Prepaid Card / Site Imprest', 'gl_bucket' => 'Staff Imprest / Prepaid Control A/c', 'oracle_trx_type' => 'DEBIT'],
        'vendor_neft_rtgs' => ['label' => 'NEFT / RTGS / INFT / BIL', 'gl_bucket' => 'Accounts Payable / E-Payments', 'oracle_trx_type' => 'DEBIT'],
        'tax_statutory' => ['label' => 'Statutory & Tax (DTAX/GST/EPFO)', 'gl_bucket' => 'Statutory Dues & TDS/GST Payable', 'oracle_trx_type' => 'DEBIT'],
        'bg_lc_charges' => ['label' => 'BG / LC Commission & SFMS', 'gl_bucket' => 'Bank Guarantee & LC Commission Expense', 'oracle_trx_type' => 'MSC'],
        'bank_fee_gst_itc' => ['label' => 'Bank Fees, Input GST ITC & Fee Rev', 'gl_bucket' => 'Bank Charges / Input CGST-SGST ITC', 'oracle_trx_type' => 'MSC'],
        'payment_bounce' => ['label' => 'Bounced / Returned Payments', 'gl_bucket' => 'Unreconciled Return / Cheque Bounce Control', 'oracle_trx_type' => 'NSF'],
        'treasury_sweep' => ['label' => 'EOD Sweep (REVERSAL OF SI)', 'gl_bucket' => 'Cash Pooling / Overnight Sweep Clearing', 'oracle_trx_type' => 'SWEEP'],
        'pool_transfer' => ['label' => 'Zonal Pool Credits (TRANSFER FROM)', 'gl_bucket' => 'Inter-Bank / SBU Cash Pool Clearing', 'oracle_trx_type' => 'CREDIT'],
        'fd_loan_facility' => ['label' => 'FD / RD Sweep & Demand Loan', 'gl_bucket' => 'Term Deposits / Working Capital WCDL', 'oracle_trx_type' => 'MISC'],
        'collection_receipt' => ['label' => 'Receipts & Project Collections', 'gl_bucket' => 'Accounts Receivable / Customer Collection', 'oracle_trx_type' => 'CREDIT'],
        'other_debit' => ['label' => 'Other Operational Debits', 'gl_bucket' => 'Suspense / General Ledger Review', 'oracle_trx_type' => 'DEBIT'],
    ];

    /**
     * Classify one parsed or stored bank statement line deterministically.
     *
     * @return array{key: string, label: string, gl_bucket: string, oracle_trx_type: string, subtype: ?string, facility_ref: ?string, counter_account: ?string, utr: ?string, reason_code: ?string, period: ?string, is_gst_itc: bool}
     */
    public static function classify(string $narration, string $direction): array
    {
        $raw = trim($narration);
        $upper = strtoupper($raw);

        // 1. EOD Corporate Sweep / SBI MOD & Target Auto-Sweep (NOT a bounced supplier payment)
        if (preg_match('/^REVERSAL\s+OF\s+SI\b/i', $upper)) {
            return self::meta('treasury_sweep', 'EOD SI Sweep');
        }
        if (preg_match('/\b(?:AUTO\s+SWEEP|SWEEP\s+(?:TO|FROM)|REV(?:ERSE)?\s+SWEEP|(?:REV-)?SWEEP-TRGT|TRF\s+TO\s+MOD)\b/i', $upper)) {
            return self::meta('treasury_sweep', 'SBI MOD / Target Auto-Sweep');
        }

        // 2. Genuine Payment Bounces / Reversals (e.g. NEFT-RETURN-IN...-AC01, BY TRANSFER-RTGSR UTR NO, 000660010883 Reversal Debit, SBI CHQ/ECS/NACH Return)
        if (preg_match('/^BY\s+TRANSFER-RTGSR\b.*\bUTR\s+NO[:\s]+([A-Z0-9]{10,35})/i', $upper, $m)) {
            return self::meta('payment_bounce', 'SBI RTGS Return', null, null, $m[1]);
        }
        if (preg_match('/\b(NEFT|RTGSR?|IMPS|CMS)[-\s\/]+RETURN[-\s\/]+([A-Z0-9]{10,35})?(?:.*?\b([A-Z]{2}[0-9]{2}|AC[0-9]{2})\b)?/i', $upper, $m)) {
            return self::meta('payment_bounce', ($m[1] ?? 'NEFT').' Return', null, null, $m[2] ?: null, $m[3] ?? null);
        }
        if (preg_match('/\b(CHQ|CHEQUE|ECS|NACH)\s+(?:RETURN|BOUNCE)\b/i', $upper, $m)) {
            return self::meta('payment_bounce', strtoupper($m[1]).' Return');
        }
        if (preg_match('/^GSTREV:([A-Z0-9]+):([0-9]{6})$/i', $upper, $m)) {
            return self::meta('bank_fee_gst_itc', 'GST/Fee Reversal CR', $m[1], null, null, null, $m[2]);
        }
        if (preg_match('/^\*\*REV\s+([A-Z0-9]+)/i', $upper, $m)) {
            return self::meta('bank_fee_gst_itc', 'Fee Reversal CR', $m[1]);
        }
        if (preg_match('/\b(?:RETURN(?:ED)?|REVERSAL\s+DEBIT|BOUNCE)\b/i', $upper) && ! str_starts_with($upper, 'GSTREV:')) {
            return self::meta('payment_bounce', 'Reversal / Return Item');
        }

        // 3. Zonal Cash Pooling Credits & FD/Loan Facilities
        if (preg_match('/^TRANSFER\s+(?:FROM|TO)\s+([0-9]{5,30})\b/i', $upper, $m)) {
            return self::meta('pool_transfer', str_contains($upper, 'TRANSFER TO') ? 'Pool Outflow / Sweep' : 'Pool Inflow', null, $m[1]);
        }
        if (preg_match('/^TRF\s+TO\s+FD\/RD\s+([0-9]{5,30})\b/i', $upper, $m)) {
            return self::meta('fd_loan_facility', 'FD/RD Creation', null, $m[1]);
        }
        if (preg_match('/\bMARGIN\s+(?:RELEASED\s+)?AGAINST\s+(?:BG\s+)?([0-9]{5,7}(?:BG|TS)[A-Z0-9]{6,12})\b/i', $upper, $m)) {
            return self::meta('fd_loan_facility', 'BG Margin Deposit / Release', $m[1]);
        }
        if (preg_match('/\bINT\s+TRF\s+FRM\s+[0-9]+\s+TO\s+43014169087\b/i', $upper)) {
            return self::meta('fd_loan_facility', 'WCDL / Internal Loan Transfer', null, '43014169087');
        }
        if (preg_match('/\bDL\s+DISBT\b|\bLOAN\s+PROCESSING\s+FEES\b/i', $upper)) {
            return self::meta('fd_loan_facility', str_contains($upper, 'DL DISBT') ? 'WCDL / DL Disbursement' : 'Loan Processing Fee');
        }

        // 4. Input GST Tax Credit on Bank Fees (SGST / CGST / IGST) & SISO Charges
        if (preg_match('/^(SGST|CGST|IGST)[0-9]+/i', $upper, $m)) {
            return self::meta('bank_fee_gst_itc', $m[1].' Input Tax Credit', null, null, null, null, null, true);
        }
        if (preg_match('/^SISO\s+CHARGES\s+FOR\s+(.+)$/i', $raw, $m)) {
            return self::meta('bank_fee_gst_itc', 'SISO / Account Charges', null, null, null, null, trim($m[1]));
        }

        // 5. BG / LC Commissions, SFMS Messaging & BG Stamp Paper
        if (preg_match('/^NTS\/(?:DE-)?([0-9A-Z]+)[-:]([^-\/]+)(?:-(.+))?$/i', $raw, $m)) {
            $facility = strtoupper($m[1]);
            $kind = strtoupper(trim($m[2]));
            $period = isset($m[3]) && preg_match('/\d{2}-[A-Za-z]{3}-\d{2}/', $m[3]) ? trim($m[3]) : null;
            $sub = str_contains($kind, 'SFMS') ? 'SFMS Fee' : (str_contains($kind, 'POS') ? 'Pos-Ex Commission' : 'BG/LC Commission');

            return self::meta('bg_lc_charges', $sub, $facility, null, null, null, $period);
        }
        if (preg_match('/^TO\s+TRANSFER-\s*:\s*([0-9]{5,7}(?:BG|TS)[A-Z0-9]{6,12})\b/i', $upper, $m)) {
            return self::meta('bg_lc_charges', 'SBI BG Commission / GST / SFMS', $m[1]);
        }
        if (preg_match('/^TRFR\s+TO\s*:\s*BG\s+STAMP\s+PAPER/i', $upper)) {
            return self::meta('bg_lc_charges', 'BG Stamp Paper');
        }
        if (preg_match('/\b(?:SBICMPNEW\s+CHARGES|LIQUIDITY\s+CHARGES|DEBIT\s+INTEREST|CHARGES?|COMMISSION|SMS\s+CHARGES?|NEFT\s+CHG|RTGS\s+CHG|DD\s+ISSUE\s+CHG|FOLIO\s+CHARGES?|AMC)\b/i', $upper) && $direction === 'DR') {
            return self::meta('bank_fee_gst_itc', 'General Bank Charges');
        }

        // 6. Statutory & Direct/Indirect Tax Challans
        if (preg_match('/^GIB\/[0-9]+\/\s*(DTAX|GST|EPFO|STAX)\b/i', $upper, $m)) {
            $sub = match (strtoupper($m[1])) {
                'DTAX' => 'Direct Tax / TDS (DTAX)',
                'GST' => 'GST Challan (CBIC)',
                'EPFO' => 'EPFO / PF Remittance',
                'STAX' => 'State / Prof. Tax',
                default => strtoupper($m[1]),
            };

            return self::meta('tax_statutory', $sub);
        }
        if (preg_match('/\b(?:CBDT|OLTAS|CINB\s+TAX|ESIC)\b/i', $upper, $m)) {
            $sub = str_contains($upper, 'ESIC') ? 'ESIC Statutory Remittance' : 'Direct Tax / CBDT OLTAS';

            return self::meta('tax_statutory', $sub);
        }
        if (preg_match('/^BIL\/ONL\/[0-9]+\/(GRIPS|DIRC\s+OF\s+A|TAX|EPFO)/i', $upper)) {
            return self::meta('tax_statutory', 'Govt GRIPS / Online Tax');
        }

        // 7. Prepaid Card / Site Imprest Loads
        if (preg_match('/\bPREPAID\s+CARD\b/i', $upper)) {
            return self::meta('prepaid_imprest', 'Corporate Prepaid Card');
        }

        // 8. Operative Credits vs Debits
        if ($direction === 'CR') {
            if (str_starts_with($upper, 'UPI/')) {
                return self::meta('collection_receipt', 'UPI Receipt');
            }
            if (str_starts_with($upper, 'CMS/')) {
                return self::meta('collection_receipt', 'CMS Collection');
            }

            return self::meta('collection_receipt', 'Other Bank Credit');
        }

        if (str_starts_with($upper, 'CMS/')) {
            return self::meta('vendor_cms', 'CMS Vendor / Payroll');
        }
        if (preg_match('/^(?:INF\/(?:NEFT|INFT)|NEFT|RTGS|BIL\/ONL|GIB)\b/i', $upper, $m)) {
            return self::meta('vendor_neft_rtgs', strtoupper($m[0]));
        }

        return self::meta('other_debit', 'Unclassified Debit');
    }

    private static function meta(
        string $key,
        ?string $subtype = null,
        ?string $facilityRef = null,
        ?string $counterAccount = null,
        ?string $utr = null,
        ?string $reasonCode = null,
        ?string $period = null,
        bool $isGstItc = false,
    ): array {
        $def = self::CATEGORIES[$key];

        return [
            'key' => $key,
            'label' => $def['label'],
            'gl_bucket' => $def['gl_bucket'],
            'oracle_trx_type' => $def['oracle_trx_type'],
            'subtype' => $subtype,
            'facility_ref' => $facilityRef,
            'counter_account' => $counterAccount,
            'utr' => $utr,
            'reason_code' => $reasonCode,
            'period' => $period,
            'is_gst_itc' => $isGstItc,
        ];
    }
}
