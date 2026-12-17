<?php

namespace App\Services;

use App\Models\BankTransaction;

class StatementReferences
{
    public const VERSION = 2;

    /** Keep exact source digits. Normalised alternatives are separate lookup keys. */
    public static function extract(string $text): array
    {
        $text = strtoupper($text);
        $refs = [];
        foreach (self::extractLegacy($text) as $ref) {
            $refs[self::key($ref)] = $ref;
        }
        foreach ([
            'INFT' => '/\bINFT[\s\/:#-]*([0-9]{8,30})\b/',
            'GIB' => '/\bGIB[\s\/:#-]+([0-9]{8,30})\b/',
            'BIL' => '/\bBIL(?:\/ONL)?[\s\/:#-]+([0-9]{8,30})\b/',
            'INB' => '/\bINB[\*\/:#\s-]+([A-Z0-9]{8,30})\b/',
            'CHECK' => '/\b(?:CHQ|CHEQUE)\s*(?:NO\.?|NUMBER)?\s*[:#\/\*-]?\s*([0-9]{5,12})\b/',
            'BANK_SERVICE' => '/\bNTS\/(?:(?:DE|CAN-RE|AMEND-RE)-)?([A-Z0-9]{6,40})(?=[:\/\s-]|$)/',
        ] as $type => $pattern) {
            preg_match_all($pattern, $text, $matches);
            foreach ($matches[1] as $value) {
                $refs[$type.':'.$value] = ['type' => $type, 'value' => $value];
            }
        }
        preg_match_all('/\b([0-9]{5,7}(?:BG|TS)[A-Z0-9]{6,12})\b/', $text, $bgMatches);
        foreach ($bgMatches[1] as $value) {
            $refs['BANK_SERVICE:'.$value] = ['type' => 'BANK_SERVICE', 'value' => $value];
        }
        // SBI Corporate YONO/CINB asterisk-delimited NEFT/RTGS format: NEFT*IFSC*UTR or RTGS*IFSC*UTR
        preg_match_all('/\b(?:NEFT|RTGS)\*[A-Z]{4}0[A-Z0-9]{6}\*([A-Z0-9]{10,35})\b/', $text, $astMatches);
        foreach ($astMatches[1] as $value) {
            if (preg_match('/\d/', $value) && ! preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D', $value)) {
                $refs['UTR:'.$value] = ['type' => 'UTR', 'value' => $value];
            }
        }
        foreach ([
            '/\bGSTREV:([A-Z0-9]{6,40})(?=[:\/\s-]|$)/',
            '/\*\*REV\s+([A-Z0-9]{6,40})\b/',
        ] as $revPattern) {
            preg_match_all($revPattern, $text, $revMatches);
            foreach ($revMatches[1] as $value) {
                $refs['BANK_SERVICE:'.$value] = ['type' => 'BANK_SERVICE', 'value' => $value];
            }
        }
        // Bank tax reference: retain its own namespace; do not call it a UTR or infer an invoice.
        if (preg_match('/\bGIB\/[0-9]+\/[^\/]+\/\s*([0-9]{14}[A-Z]{4})\b/', $text, $match)) {
            $refs['TAX:'.$match[1]] = ['type' => 'TAX', 'value' => $match[1]];
        }

        return array_values($refs);
    }

    private static function extractLegacy(string $text): array
    {
        $text = strtoupper($text);
        $refs = [];
        preg_match_all('/\bCMS[\s\/:#-]*([0-9]{5,30})\b/', $text, $matches);
        foreach ($matches[1] as $value) {
            $refs['CMS:'.$value] = ['type' => 'CMS', 'value' => $value];
        }
        preg_match_all('/\b(?:NEFT|RTGSR?|UTR)(?:\s*(?:NO\.?|NUMBER))?[\s\/:#-]+([A-Z0-9]{10,35})\b/', $text, $matches);
        foreach ($matches[1] as $value) {
            if (preg_match('/\d/', $value) && ! preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D', $value)) {
                $refs['UTR:'.$value] = ['type' => 'UTR', 'value' => $value];
            }
        }
        preg_match_all('/\b(?:IN[0-9]{14}|[A-Z]{4}R[0-9]{17}|SBIN[1-9][0-9]{11,17})\b/', $text, $matches);
        foreach ($matches[0] as $value) {
            $refs['UTR:'.$value] = ['type' => 'UTR', 'value' => $value];
        }

        return array_values($refs);
    }

    public static function key(array $ref): string
    {
        return $ref['type'].':'.$ref['value'];
    }

    public static function lookupKeys(array $ref): array
    {
        if ($ref['type'] === 'BANK_SERVICE') {
            return [];
        }
        $keys = [self::key($ref) => 'exact'];
        if ($ref['type'] === 'CMS') {
            $digits = ltrim($ref['value'], '0');
            if (strlen($digits) >= 5) {
                $keys['CMS_PAD:'.$digits] = 'cms_padding';
            }
        }
        // Raw references may have no channel information in the response; they are suggestions only.
        $keys['REF:'.$ref['value']] = 'untyped_reference';

        return $keys;
    }

    public static function paymentLookups(BankTransaction $payment): array
    {
        $refs = [];
        foreach (['payment_ref_no', 'customer_ref_no', 'instrument_no', 'utr_bank_remarks', 'transaction_id'] as $field) {
            $value = strtoupper(trim((string) $payment->$field));
            if ($field === 'utr_bank_remarks' && preg_match('/^(UTR[0-9]{6,30})\s*-\s*CREDITED\b/', $value, $m)) {
                $refs['UTR:'.$m[1]] = ['field' => $field, 'value' => $m[1], 'type' => 'UTR'];
                // Also index the stripped digits when >= 10 chars so bank lines parsed by extractLegacy() ("UTR 1234567890") match without colliding on short check numbers.
                $stripped = substr($m[1], 3);
                if (strlen($stripped) >= 10) {
                    $refs['UTR:'.$stripped] = ['field' => $field, 'value' => $stripped, 'type' => 'UTR'];
                }
            }
            foreach (self::extract($value) as $ref) {
                if ($ref['type'] === 'BANK_SERVICE') {
                    continue;
                }
                $refs[self::key($ref)] = ['field' => $field, 'value' => $ref['value'], 'type' => $ref['type']];
                if ($ref['type'] === 'CMS' && strlen(ltrim($ref['value'], '0')) >= 5) {
                    $refs['CMS_PAD:'.ltrim($ref['value'], '0')] = ['field' => $field, 'value' => $ref['value'], 'type' => 'CMS'];
                }
            }
            if (preg_match('/^[A-Z][A-Z0-9]{9,34}$/D', $value) && preg_match('/\d/', $value)
                && ! preg_match('/^(?:CMS|INFT|GIB|BIL|NTS)/', $value) && ! preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D', $value)) {
                $refs['UTR:'.$value] = ['field' => $field, 'value' => $value, 'type' => 'UTR'];
            }
            if (preg_match('/^[A-Z0-9]{8,40}$/D', $value) && preg_match('/\d/', $value) && ! preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D', $value)) {
                $refs['REF:'.$value] = ['field' => $field, 'value' => $value, 'type' => 'untyped'];
                if (preg_match('/^[0-9]{8,30}$/D', $value) && strlen(ltrim($value, '0')) >= 5) {
                    $refs['CMS_PAD:'.ltrim($value, '0')] = ['field' => $field, 'value' => $value, 'type' => 'untyped'];
                }
            }
        }

        return $refs;
    }

    /** Frozen v1 identity inputs: new extraction rules must not change existing allocation keys. */
    public static function payment(BankTransaction $payment): array
    {
        $refs = [];
        foreach (['payment_ref_no', 'customer_ref_no', 'instrument_no', 'utr_bank_remarks', 'transaction_id'] as $field) {
            $value = strtoupper(trim((string) $payment->$field));
            foreach (self::extractLegacy($value) as $ref) {
                $refs[self::key($ref)] = $field;
            }
            if (in_array($field, ['payment_ref_no', 'instrument_no'], true) && preg_match('/^[0-9]{5,30}$/D', $value)) {
                $refs['CMS:'.$value] = $field;
            }
            if (preg_match('/^[A-Z0-9]{10,35}$/D', $value) && preg_match('/[A-Z]/', $value) && preg_match('/\d/', $value)
                && ! str_starts_with($value, 'CMS') && ! preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D', $value)) {
                $refs['UTR:'.$value] = $field;
            }
        }

        return $refs;
    }

    public static function category(string $narration, string $direction, array $refs): string
    {
        if (preg_match('/\b(?:REVERSAL|REVERSED|RETURNED|RETURN|REV)\b|\bGSTREV:/i', $narration)) {
            return 'return_review';
        }
        if ($direction === 'CR') {
            return 'credit';
        }
        if (preg_match('/\b(?:CHARGES?|COMMISSION|SGST\d*|CGST\d*|IGST\d*)\b/i', $narration)) {
            return 'charges';
        }
        if (preg_match('/\bNTS\/|\bSFMS\b/i', $narration)) {
            return 'bank_service';
        }

        return $refs ? 'ready' : 'no_reference';
    }
}
