<?php

namespace App\Services;

use Illuminate\Support\Collection;

/**
 * Deterministic Auto-BRS rule policy for ICICI corporate bank statements & H2H responses.
 *
 * Implements ICICI-specific statutory channels (GIB/DTAX, GST, EPFO, STAX), GRIPS, BALMER travel,
 * Prepaid Cards, BG Stamp Paper, SBI MOPS Tender Fees, Worldline Labour cess, ICICI NTS Fee+SGST+CGST,
 * LCAMD amendment/SFMS families, and BY CASH deposits on top of AutoBrsRuleEngine.
 */
class IciciReconciliationRules extends AutoBrsRuleEngine
{
    protected function rulePrefix(): string
    {
        return 'icici_';
    }

    protected function modeName(): string
    {
        return 'icici_automatic';
    }

    protected function purposeKey(array $em): ?string
    {
        $v = $em['vendor_upper'];
        $d = $em['desc'];
        $inv = $em['inv'];
        if (str_contains($v, 'COMMISSIONER OF INCOME TAX') || str_contains($inv, 'IT-TDS') || str_contains($inv, 'IT TDS') || str_contains($d, 'TDS')) {
            if (str_contains($v, 'COMMISSIONER OF INCOME TAX') || str_contains($d, 'INCOME TAX') || str_contains($inv, 'IT-TDS') || str_contains($inv, 'IT TDS')) {
                return 'STAT:DTAX';
            }
        }
        if (str_contains($v.' '.$d.' '.$inv, 'GOODS AND SERVICES TAX') || preg_match('/\bGST\b/', $v.' '.$d.' '.$inv)) {
            if (str_contains($v, 'GOODS AND SERVICES TAX') || preg_match('/\bGST\b/', $v.' '.$d)) {
                return 'STAT:GST';
            }
        }
        if (str_contains($v, 'EPFO') || str_contains($v, 'PROVIDENT FUND') || str_contains($d, 'PROVIDENT FUND') || str_contains($inv, 'EPFO')) {
            return 'STAT:EPFO';
        }
        if (str_contains($v.' '.$d.' '.$inv, 'PROFESSIONAL TAX') || str_contains($v.' '.$d.' '.$inv, 'PTAX') || str_contains($v, 'COMMERCIAL TAX') || str_contains($v, 'SALES TAX')) {
            return 'STAT:PTAX';
        }
        if (preg_match('/\/CARD?\/[0-9]{4}\b/', $inv) || str_contains($d, 'PREPAID CARD') || str_contains($d, 'CASH CARD')) {
            return 'PURPOSE:PREPAID_CARD';
        }
        if ($em['dir'] === 'CR' && str_contains($v, 'ICICI') && (str_contains($inv, 'CARD-CANCEL') || str_contains($d, 'CARD CANCEL') || str_contains($d, 'PREPAID'))) {
            return 'PURPOSE:PREPAID_POOL_CANCEL';
        }
        if (str_starts_with($inv, 'BALMER/')) {
            return 'PURPOSE:BALMER_TRAVEL';
        }
        if ($em['dir'] === 'CR' && (str_contains($inv, '/CASH/') || str_contains($d, 'CASH IN HAND') || str_contains($d, 'BY CASH') || str_contains($d, 'CASH DEPOSIT'))) {
            return 'PURPOSE:CASH_DEPOSIT';
        }

        return null;
    }

    protected function bankPurposeKey(array $bm): ?string
    {
        $n = $bm['nar'];
        if (preg_match('/^GIB\/[0-9]+\/\s*(DTAX|GST|EPFO|STAX)\b/', $n, $m)) {
            $tag = strtoupper($m[1]);

            return 'STAT:'.($tag === 'STAX' ? 'PTAX' : $tag);
        }
        if (preg_match('/^(?:GRIPS\/|BIL\/ONL\/[0-9]+\/(?:GRIPS|DIRC\s+OF\s+A))/', $n)) {
            return 'STAT:PTAX';
        }
        if (str_contains($n, 'PREPAID CARD')) {
            return 'PURPOSE:PREPAID_CARD';
        }
        if ($bm['dir'] === 'CR' && str_contains($n, 'ICICI') && str_contains($n, 'PREPAID POOL')) {
            return 'PURPOSE:PREPAID_POOL_CANCEL';
        }
        if (str_contains($n, 'BALMER LAWRIE')) {
            return 'PURPOSE:BALMER_TRAVEL';
        }
        if ($bm['dir'] === 'CR' && preg_match('/^BY\s+CASH\b/', $n)) {
            return 'PURPOSE:CASH_DEPOSIT';
        }

        return null;
    }

    protected function evaluatePairIdentity(array $em, array $bm, array $bridge, int $days, bool $delayed = false): ?array
    {
        $h2h = $em['h2h'] ?? null;

        // Hard fail-closed typed reference conflict guards (ERP ref & H2H response)
        if ($this->hasErpTypedRefConflict($em, $bm)) {
            return null;
        }
        if ($h2h) {
            if ($this->hasTypedReferenceConflict($h2h, $bm, $em)) {
                return null;
            }
            $link = $this->h2hMatchType($em, $bm, $h2h);
            if ($link !== null) {
                return ['rule' => $link, 'detail' => 'H2H response corroborated statement entry'];
            }
        }

        // Statutory, Purpose, Travel & Cash rules require BOTH sides to agree
        $erpPurp = $this->purposeKey($em);
        $bankPurp = $this->bankPurposeKey($bm);
        if ($erpPurp !== null && $erpPurp === $bankPurp) {
            if ($erpPurp === 'PURPOSE:CASH_DEPOSIT' && $days > 0) {
                return null;
            }
            $rule = match ($erpPurp) {
                'STAT:DTAX' => 'statutory_DTAX',
                'STAT:GST' => 'statutory_GST',
                'STAT:EPFO' => 'statutory_EPFO',
                'STAT:STAX' => 'statutory_STAX',
                'STAT:PTAX' => 'professional_tax',
                'PURPOSE:PREPAID_CARD', 'PURPOSE:PREPAID_POOL_CANCEL' => 'prepaid_card',
                'PURPOSE:BALMER_TRAVEL' => 'travel_agent',
                'PURPOSE:CASH_DEPOSIT' => 'cash_deposit',
                default => 'exact_party',
            };

            return ['rule' => $rule, 'detail' => $erpPurp];
        }

        // BG Stamp paper / SBI MOPS Tender fee / Worldline labour
        if (str_contains($bm['nar'], 'BG STAMP PAPER') && (str_contains($em['desc'], 'STAMP') || str_contains($em['vendor_upper'], 'STOCK HOLDING'))) {
            return ['rule' => 'stamp_service', 'detail' => 'BG stamp paper'];
        }
        if (str_contains($bm['nar'], 'SBI MOPS') && str_contains($bm['nar'], 'TENDER') && (str_contains($em['desc'], 'TENDER') || str_contains($em['inv'], 'TENDER'))) {
            return ['rule' => 'tender_fee', 'detail' => 'SBI MOPS tender fee'];
        }
        if (str_contains($bm['nar'], 'WORLDLINE') && preg_match('/\bLABO[U]?R\b/', $em['desc'].' '.$em['inv'])) {
            return ['rule' => 'worldline_labor', 'detail' => 'Worldline labour'];
        }

        // Direct normalized party, legal-name variant, >=14-char prefix, or payroll abbreviation (salary context on bank or ERP)
        $isPayrollContext = $em['is_emp'] && ($em['is_payroll'] || str_contains($bm['nar'], 'SALARY') || str_contains($bm['nar'], 'PAYROLL'));
        $nameMatch = $this->nameEvidence($em['vendor_upper'], $bm, $isPayrollContext, $em['emp_variants']);
        if ($nameMatch !== null) {
            return ['rule' => $nameMatch, 'detail' => $nameMatch];
        }

        return null;
    }

    private function hasTypedReferenceConflict(array $h2h, array $bm, array $em): bool
    {
        $h2hKeys = $this->h2hTypedKeys($h2h);
        if ($h2hKeys['utrs'] && $bm['utrs'] && ! array_intersect($h2hKeys['utrs'], $bm['utrs'])) {
            return true;
        }
        if ($h2hKeys['cms'] && $bm['cms'] && ! array_intersect($h2hKeys['cms'], $bm['cms'])) {
            // Different CMS IDs are not evidence of settlement, even for the same party.
            return true;
        }

        return false;
    }

    private function h2hMatchType(array $em, array $bm, array $h2h): ?string
    {
        $h2hKeys = $this->h2hTypedKeys($h2h);
        $strongIdentity = $this->strictBeneficiaryAgrees($em, $bm, $h2h)
            || $this->nameEvidence($em['vendor_upper'], $bm, $em['is_emp'], $em['emp_variants']) !== null;
        if ($strongIdentity && $bm['utrs'] && array_intersect($bm['utrs'], $h2hKeys['utrs'])) {
            return 'h2h_check_utr';
        }
        if ($strongIdentity && $bm['cms'] && array_intersect($bm['cms'], $h2hKeys['cms'])) {
            return 'h2h_check_utr';
        }
        $benName = (string) ($h2h['beneficiary_name'] ?? '');
        if ($benName !== '') {
            if (str_starts_with($em['inv'], 'BALMER/') && str_contains(strtoupper($benName), 'BALMER LAWRIE') && str_contains($bm['nar'], 'BALMER LAWRIE')) {
                return 'h2h_internal_sequence';
            }
            // Paid H2H employee non-salary payout (encashment/TA advance): allow employeeVariants when backed by Paid H2H beneficiary!
            $allowEmpVariants = $em['is_emp'];
            if ($this->nameEvidence($benName, $bm, $allowEmpVariants, $em['emp_variants']) !== null) {
                return 'h2h_internal_sequence';
            }
            if ($this->nameEvidence($em['vendor_upper'], $bm, $allowEmpVariants, $em['emp_variants']) !== null) {
                return 'h2h_internal_sequence';
            }
        }

        return null;
    }

    protected function isPurposeOrPartySplitEligible(array $em, array $bm): bool
    {
        $ep = array_key_exists('purpose', $em) ? $em['purpose'] : $this->purposeKey($em);
        $bp = array_key_exists('purpose', $bm) ? $bm['purpose'] : $this->bankPurposeKey($bm);
        if ($ep !== null && $ep === $bp) {
            return true;
        }
        $isPayrollContext = $em['is_emp'] && ($em['is_payroll'] || str_contains($bm['nar'], 'SALARY') || str_contains($bm['nar'], 'PAYROLL'));

        return $this->nameEvidence($em['vendor_upper'], $bm, $isPayrollContext, $em['emp_variants']) !== null;
    }

    protected function isVendorHintMatch(array $em, array $bm): bool
    {
        $isPayrollContext = $em['is_emp'] && ($em['is_payroll'] || str_contains($bm['nar'], 'SALARY') || str_contains($bm['nar'], 'PAYROLL'));
        if ($isPayrollContext && $em['emp_variants']) {
            if ($this->nameEvidence($em['vendor_upper'], $bm, true, $em['emp_variants']) !== null) {
                return true;
            }
        }

        return $this->isPurposeOrPartySplitEligible($em, $bm);
    }

    protected function runEqualCountPartyAndPurposeGroups(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array $er, array $br): void
    {
        parent::runEqualCountPartyAndPurposeGroups($erp, $bank, $bridge, $period, $tolerance, $er, $br);

        // Also group unclaimed items sharing an identical deterministic purposeKey (GST/DTAX/Prepaid Card)
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        $unclaimedBank = $bank->filter(fn ($b) => ! isset($this->claimedBank[$b->id]) && ! isset($this->blockedBankReasons[$b->id]));

        $byPurpose = [];
        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            $pk = $this->purposeKey($em);
            if ($pk === null || $em['failed_h2h'] || $em['unpaid_h2h']) {
                continue;
            }
            $byPurpose[$em['date'].'|'.$em['dir'].'|'.$em['paise'].'|'.$pk][] = $em;
        }
        $bankByDirAmt = [];
        foreach ($unclaimedBank as $b) {
            $bm = $this->bankMeta[$b->id];
            $bankByDirAmt[$bm['dir'].'|'.$bm['paise']][] = $bm;
        }
        foreach ($byPurpose as $k => $eList) {
            if (count($eList) < 2) {
                continue;
            }
            [, $dir, $paiseStr, $pk] = explode('|', $k, 4);
            $paise = (int) $paiseStr;
            $day = $eList[0]['day'];
            $extErp = $unclaimedErp->filter(function ($oe) use ($dir, $paise, $day, $pk, $tolerance) {
                $oem = $this->erpMeta[$oe->id];

                return $oem['dir'] === $dir && $oem['paise'] === $paise
                    && ($oem['day'] !== $day || $this->purposeKey($oem) !== $pk)
                    && abs($oem['day'] - $day) <= $tolerance;
            })->count();
            if ($extErp > 0) {
                continue;
            }

            $sameDayBanks = [];
            $extBank = 0;
            foreach ($bankByDirAmt[$dir.'|'.$paise] ?? [] as $bm) {
                if (abs($bm['day'] - $day) <= $tolerance) {
                    if ($bm['day'] === $day && $this->bankPurposeKey($bm) === $pk) {
                        $sameDayBanks[] = $bm;
                    } else {
                        $extBank++;
                    }
                }
            }
            if ($extBank === 0 && count($sameDayBanks) === count($eList)) {
                $this->propose(array_column($eList, 'id'), array_column($sameDayBanks, 'id'), 'icici_equal_count_group', $erp, $bank, $bridge, $er);
            }
        }
    }

    protected function bankSpecificFamilies(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array &$er, array &$br): void
    {
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        $unclaimedBank = $bank->filter(fn ($b) => ! isset($this->claimedBank[$b->id]) && ! isset($this->blockedBankReasons[$b->id]));

        // 1. ICICI Fee / SISO Charge + 9% SGST + 9% CGST (consecutive rows or shared BANK_SERVICE ref)
        $bankByDay = [];
        foreach ($unclaimedBank as $b) {
            $bm = $this->bankMeta[$b->id];
            $bankByDay[$bm['dir'].'|'.$bm['day']][] = $bm;
        }
        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            $isFeeErp = str_contains($em['vendor_upper'], 'ICICI')
                || str_contains($em['desc'], 'SISO')
                || str_contains($em['desc'], 'CHARGE')
                || str_contains($em['desc'], 'FEE');
            if ($em['dir'] !== 'DR' || ! $isFeeErp || $em['failed_h2h'] || $em['unpaid_h2h']) {
                continue;
            }
            for ($dOff = -1; $dOff <= 2; $dOff++) {
                $dayBanks = $bankByDay['DR|'.($em['day'] + $dOff)] ?? [];
                foreach ($dayBanks as $baseBm) {
                    $baseP = $baseBm['paise'];
                    if (intdiv($baseP * 118 + 50, 100) !== $em['paise'] && (int) round($baseP * 1.18) !== $em['paise']) {
                        continue;
                    }
                    $gst9 = (int) round($baseP * 0.09);
                    $sgst = null;
                    $cgst = null;
                    foreach ($dayBanks as $gb) {
                        if ($gb['id'] === $baseBm['id'] || $gb['day'] !== $baseBm['day']) {
                            continue;
                        }
                        if (abs($gb['paise'] - $gst9) <= 2) {
                            if (str_starts_with($gb['nar'], 'SGST')) {
                                $sgst = $gb;
                            } elseif (str_starts_with($gb['nar'], 'CGST')) {
                                $cgst = $gb;
                            }
                        }
                    }
                    if (! $sgst || ! $cgst || ($baseBm['paise'] + $sgst['paise'] + $cgst['paise']) !== $em['paise']) {
                        continue;
                    }
                    $rows = [$baseBm['source_row'], $sgst['source_row'], $cgst['source_row']];
                    sort($rows);
                    $isConsecutive = ($rows[1] === $rows[0] + 1) && ($rows[2] === $rows[1] + 1);
                    $sharedRef = (bool) array_intersect($baseBm['svc_refs'], $sgst['svc_refs'], $cgst['svc_refs']);
                    if ($isConsecutive || ($sharedRef && str_contains($em['vendor_upper'], 'ICICI'))) {
                        $this->propose([$e->id], [$baseBm['id'], $sgst['id'], $cgst['id']], 'icici_fee_plus_gst', $erp, $bank, $bridge, $er);
                        break 2;
                    }
                }
            }
        }

        // 2. LC / BG Amendment Commission + SFMS families (LCAMD/<ref> AND NTS/<lc-ref> + /BCH companion fees)
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        $unclaimedBank = $bank->filter(fn ($b) => ! isset($this->claimedBank[$b->id]) && ! isset($this->blockedBankReasons[$b->id]));

        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            if (! preg_match('/\bLCAMD\/([0-9A-Z]{4,16})\b/', $em['inv'].' '.$em['desc'], $lm)) {
                continue;
            }
            $refTail = $lm[1];
            $matches = [];
            foreach ($unclaimedBank as $b) {
                $bm = $this->bankMeta[$b->id];
                if ($bm['dir'] === $em['dir'] && abs($bm['day'] - $em['day']) <= max($tolerance, 5) && str_contains($bm['full'], $refTail)) {
                    $matches[] = $bm;
                }
            }
            if (count($matches) >= 2 && array_sum(array_column($matches, 'paise')) === $em['paise']) {
                $this->propose([$e->id], array_column($matches, 'id'), 'icici_lc_invoice_fee_family', $erp, $bank, $bridge, $er);
            }
        }

        // NTS/<lcRef> bank groups matched against exact-net Principal LC invoice + /BCH companion fee rows
        $ntsFamilies = [];
        foreach ($unclaimedBank as $b) {
            $bm = $this->bankMeta[$b->id];
            if (preg_match('/^NTS\/([0-9A-Z]{6,24})\b/', $bm['nar'], $nm)) {
                $ntsFamilies[$bm['dir'].'|'.$nm[1]][] = $bm;
            }
        }
        foreach ($ntsFamilies as $ntsKey => $bGroup) {
            if (count($bGroup) < 2) {
                continue;
            }
            $dir = $bGroup[0]['dir'];
            $bDays = array_column($bGroup, 'day');
            if ((max($bDays) - min($bDays)) > max($tolerance, 5)) {
                continue;
            }
            $bSum = array_sum(array_column($bGroup, 'paise'));
            $principals = [];
            foreach ($unclaimedErp as $e) {
                $em = $this->erpMeta[$e->id];
                if ($em['dir'] !== $dir || $em['failed_h2h'] || $em['unpaid_h2h'] || ! str_contains($em['inv'], '/LC/')) {
                    continue;
                }
                if (abs($em['day'] - $bGroup[0]['day']) > max($tolerance, 5)) {
                    continue;
                }
                // Ignore /BCH fee rows as principals when the parent invoice exists
                if (preg_match('/\/(?:BCH|CHG|FEE)$/', $em['inv'])) {
                    continue;
                }
                $partyVerified = false;
                foreach ($bGroup as $bm) {
                    if ($this->nameEvidence($em['vendor_upper'], $bm) !== null) {
                        $partyVerified = true;
                        break;
                    }
                }
                if (! $partyVerified) {
                    continue;
                }
                $eGroup = [$em];
                foreach ($unclaimedErp as $ce) {
                    $cem = $this->erpMeta[$ce->id];
                    if ($cem['id'] !== $em['id'] && $cem['dir'] === $dir && ! $cem['failed_h2h'] && ! $cem['unpaid_h2h']
                        && str_starts_with($cem['inv'], $em['inv'].'/') && abs($cem['day'] - $em['day']) <= 5) {
                        $eGroup[] = $cem;
                    }
                }
                if (array_sum(array_column($eGroup, 'paise')) === $bSum) {
                    $principals[] = array_column($eGroup, 'id');
                }
            }
            if (count($principals) === 1) {
                $this->propose($principals[0], array_column($bGroup, 'id'), 'icici_lc_invoice_fee_family', $erp, $bank, $bridge, $er);
            }
        }

        // 3. Closed same-day STAT:DTAX statutory pool (Commissioner of Income Tax <-> GIB/.../DTAX/...)
        // Fires only when all unclaimed DR DTAX rows on both sides of the exact same date conserve paise to 0.00.
        $dtaxErpByDay = [];
        $dtaxBlockedDay = [];
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id])) {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if ($em['dir'] !== 'DR' || ($em['purpose'] ?? $this->purposeKey($em)) !== 'STAT:DTAX') {
                continue;
            }
            if ($em['failed_h2h'] || $em['unpaid_h2h']) {
                $dtaxBlockedDay[$em['date']] = true;
                continue;
            }
            $dtaxErpByDay[$em['date']][] = $em;
        }
        $dtaxBankByDay = [];
        foreach ($bank as $b) {
            if (isset($this->claimedBank[$b->id])) {
                continue;
            }
            $bm = $this->bankMeta[$b->id];
            if ($bm['dir'] !== 'DR' || ($bm['purpose'] ?? $this->bankPurposeKey($bm)) !== 'STAT:DTAX') {
                continue;
            }
            if (isset($this->blockedBankReasons[$b->id])) {
                $dtaxBlockedDay[$bm['date']] = true;
                continue;
            }
            $dtaxBankByDay[$bm['date']][] = $bm;
        }
        foreach ($dtaxErpByDay as $dt => $eList) {
            if (isset($dtaxBlockedDay[$dt])) {
                continue;
            }
            $bList = $dtaxBankByDay[$dt] ?? [];
            if (count($eList) < 2 || count($bList) < 2) {
                continue;
            }
            $eSum = array_sum(array_column($eList, 'paise'));
            $bSum = array_sum(array_column($bList, 'paise'));
            if ($eSum > 0 && $eSum === $bSum) {
                $this->propose(array_column($eList, 'id'), array_column($bList, 'id'), 'icici_dtax_daily_pool', $erp, $bank, $bridge, $er);
            }
        }
    }
}
