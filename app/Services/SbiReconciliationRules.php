<?php

namespace App\Services;

use Illuminate\Support\Collection;

/**
 * Deterministic Auto-BRS rule policy for SBI Corporate statements (YONO/CINB/CMP) & H2H responses.
 *
 * Implements SBI-specific BG/TS guarantee family aggregation, WCDL/Liquidity/CMP/Interest bank-service
 * matching, NRL 40660771133 pooling & MSTC scrap matching, CBDT/OLTAS statutory channels, named CMP/NEFT
 * party/legal/truncated rules, job-grouped CR+DR net batches, and Clearing-GL candidate suggestions.
 */
class SbiReconciliationRules extends AutoBrsRuleEngine
{
    protected function rulePrefix(): string
    {
        return 'sbi_';
    }

    protected function modeName(): string
    {
        return 'sbi_automatic';
    }

    protected function purposeKey(array $em): ?string
    {
        $v = $em['vendor_upper'];
        $d = $em['desc'];
        $inv = $em['inv'];

        if (str_contains($v, 'INCOME TAX') || str_contains($inv, 'ITD/') || str_contains($inv, 'TDS-') || str_contains($d, 'OLTAS') || str_contains($d, 'CBDT')) {
            return 'STAT:CBDT';
        }
        if (str_contains($v, 'GOODS AND SERVICES TAX') || preg_match('/\bGST\b/', $v.' '.$inv)) {
            if (str_contains($v, 'GOODS AND SERVICES TAX')) {
                return 'STAT:GST';
            }
        }
        if (str_contains($v, 'EPFO') || str_contains($v, 'PROVIDENT FUND') || str_contains($inv, 'EPFO')) {
            return 'STAT:EPFO';
        }
        if (str_contains($v, 'STATE BANK OF INDIA')) {
            if (str_contains($d, 'LIQUIDITY') || str_contains($inv, 'LDT')) {
                return 'SBI_SVC:LIQUIDITY';
            }
            if (str_contains($d, 'CMP CHARGES') || str_contains($inv, 'CMPCG')) {
                return 'SBI_SVC:CMP_CHG';
            }
            if (str_contains($d, 'WCDL')) {
                return 'SBI_SVC:WCDL';
            }
            if ($d === 'INTEREST' || preg_match('/\bINTEREST\b/', $d)) {
                return 'SBI_SVC:INTEREST';
            }
            if (str_contains($d, 'MARGIN') || str_contains($d, 'MARGINE') || str_contains($inv, 'MRG') || str_contains($inv, 'CBGC')) {
                return 'SBI_SVC:BG_MARGIN';
            }
            if (str_contains($d, 'COMMISSION') || str_contains($inv, 'BCRG') || str_contains($d, 'BANK TRANSFER CHARGES')) {
                return 'SBI_SVC:FEE';
            }
        }
        if ($em['dir'] === 'CR' && (str_contains($d, 'MSTC') || (str_contains($d, 'SCRAP') && str_contains($inv, 'SRP')))) {
            return 'PURPOSE:MSTC_SCRAP';
        }
        if (str_contains($v, 'NUMALIGARH REFINERY')) {
            return 'PURPOSE:NRL';
        }

        return null;
    }

    protected function bankPurposeKey(array $bm): ?string
    {
        $full = $bm['full'];
        if (preg_match('/\b(?:CBDT|OLTAS)\b/', $full)) {
            return 'STAT:CBDT';
        }
        if (preg_match('/\bEPFO\b/', $full)) {
            return 'STAT:EPFO';
        }
        if (str_contains($full, 'LIQUIDITY CHARGES')) {
            return 'SBI_SVC:LIQUIDITY';
        }
        if (str_contains($full, 'SBICMPNEW CHARGES')) {
            return 'SBI_SVC:CMP_CHG';
        }
        if (str_contains($full, '43014169087') && (str_contains($full, 'INT TRF FRM') || str_contains($full, 'TRANSFER TO 43014169087'))) {
            return 'SBI_SVC:WCDL';
        }
        if (str_contains($full, 'DEBIT INTEREST')) {
            return 'SBI_SVC:INTEREST';
        }
        if (str_contains($full, 'MARGIN AGAINST') || str_contains($full, 'MARGIN RELEASED')) {
            return 'SBI_SVC:BG_MARGIN';
        }
        if (str_contains($full, 'TRANSFER CHARGES') || preg_match('/\bCOMMISSION OF\b/', $full)) {
            return 'SBI_SVC:FEE';
        }
        if ($bm['dir'] === 'CR' && str_contains($full, 'MSTC LIMITED')) {
            return 'PURPOSE:MSTC_SCRAP';
        }
        if ($bm['dir'] === 'CR' && (str_contains($full, '40660771133') || str_contains($full, 'NUMALIGARH REFINERY') || preg_match('/\bNRL\s+NO\./', $full))) {
            return 'PURPOSE:NRL';
        }

        return null;
    }

    protected function evaluatePairIdentity(array $em, array $bm, array $bridge, int $days, bool $delayed = false): ?array
    {
        $h2h = $em['h2h'] ?? null;
        if ($this->hasErpTypedRefConflict($em, $bm)) {
            return null;
        }
        if ($h2h) {
            if ($this->hasTypedReferenceConflict($h2h, $bm)) {
                return null;
            }
            $link = $this->h2hMatchType($em, $bm, $h2h);
            if ($link !== null) {
                return ['rule' => $link, 'detail' => 'H2H response corroborated SBI statement entry'];
            }
        }

        // Exact Cheque / INB / DCR reference corroborated by party OR non-anonymous bank line
        $refMatch = $this->exactBankRefMatch($em, $bm);
        if ($refMatch !== null) {
            return $refMatch;
        }

        $erpPurp = $this->purposeKey($em);
        $bankPurp = $this->bankPurposeKey($bm);
        if ($erpPurp !== null && $erpPurp === $bankPurp) {
            // If BG margin on both sides carries distinct BG IDs, require BG ID agreement
            if ($erpPurp === 'SBI_SVC:BG_MARGIN' && $em['bg_ids'] && $bm['bg_ids'] && ! array_intersect($em['bg_ids'], $bm['bg_ids'])) {
                return null;
            }
            $rule = match ($erpPurp) {
                'STAT:CBDT' => 'statutory_CBDT',
                'STAT:EPFO' => 'statutory_EPFO',
                'PURPOSE:MSTC_SCRAP' => 'mstc_scrap',
                'PURPOSE:NRL' => 'nrl_pool_account',
                'SBI_SVC:LIQUIDITY', 'SBI_SVC:CMP_CHG', 'SBI_SVC:WCDL', 'SBI_SVC:INTEREST', 'SBI_SVC:BG_MARGIN', 'SBI_SVC:FEE' => 'bank_service',
                default => 'exact_party',
            };

            return ['rule' => $rule, 'detail' => $erpPurp];
        }

        $alias = $this->sbiAliasMatch($em, $bm);
        if ($alias !== null) {
            return $alias;
        }

        // Direct normalized party, legal-name variant, >=14-char prefix, or payroll abbreviation (salary context on bank or ERP)
        $isPayrollContext = $em['is_emp'] && ($em['is_payroll'] || str_contains($bm['nar'], 'SALARY') || str_contains($bm['nar'], 'PAYROLL'));
        $nameMatch = $this->nameEvidence($em['vendor_upper'], $bm, $isPayrollContext, $em['emp_variants']);
        if ($nameMatch !== null) {
            return ['rule' => $nameMatch, 'detail' => $nameMatch];
        }

        return null;
    }

    private function hasTypedReferenceConflict(array $h2h, array $bm): bool
    {
        $h2hKeys = $this->h2hTypedKeys($h2h);
        if ($h2hKeys['utrs'] && $bm['utrs'] && ! array_intersect($h2hKeys['utrs'], $bm['utrs'])) {
            return true;
        }

        return (bool) ($h2hKeys['cms'] && $bm['cms'] && ! array_intersect($h2hKeys['cms'], $bm['cms']));
    }

    private function h2hMatchType(array $em, array $bm, array $h2h): ?string
    {
        $h2hKeys = $this->h2hTypedKeys($h2h);
        $strongIdentity = $this->strictBeneficiaryAgrees($em, $bm, $h2h)
            || $this->nameEvidence($em['vendor_upper'], $bm, $em['is_emp'], $em['emp_variants']) !== null;
        if ($strongIdentity && $bm['utrs'] && array_intersect($bm['utrs'], $h2hKeys['utrs'])) {
            return 'h2h_check_utr';
        }
        $ben = (string) ($h2h['beneficiary_name'] ?? '');
        if ($ben !== '' && $this->nameEvidence($ben, $bm, $em['is_emp'], $em['emp_variants']) !== null) {
            return 'h2h_internal_sequence';
        }

        return null;
    }

    private function exactBankRefMatch(array $em, array $bm): ?array
    {
        $erpCheck = strtoupper(trim($em['row']->reference ?? ''));
        $erpInv = $em['inv'];
        foreach ($bm['row']->references ?? [] as $r) {
            $type = $r['type'] ?? '';
            $val = strtoupper((string) ($r['value'] ?? ''));
            if ($val === '' || $type === 'BANK_SERVICE') {
                continue;
            }
            if ($erpCheck !== '' && $erpCheck === $val && in_array($type, ['CHECK', 'INB', 'UTR'], true)) {
                return ['rule' => $type === 'INB' ? 'inb_ref' : ($type === 'CHECK' ? 'cheque_ref' : 'h2h_check_utr'), 'detail' => $type.':'.$val];
            }
            if ($erpInv !== '' && str_contains($erpInv, $val) && in_array($type, ['INB', 'UTR'], true)) {
                return ['rule' => 'inb_ref', 'detail' => $type.':'.$val];
            }
        }
        if ($em['bg_ids'] && $bm['bg_ids'] && array_intersect($em['bg_ids'], $bm['bg_ids'])) {
            $isErpMargin = str_contains($em['inv'], 'MRG') || str_contains($em['inv'], 'CBGC') || str_contains($em['desc'], 'MARGIN') || str_contains($em['desc'], 'MARGINE');
            $isBankMargin = str_contains($bm['full'], 'MARGIN');
            if ($isErpMargin === $isBankMargin) {
                return ['rule' => 'bank_service', 'detail' => 'Exact BG/TS ID'];
            }
        }

        return null;
    }

    private function sbiAliasMatch(array $em, array $bm): ?array
    {
        if (str_contains($bm['nar'], 'CP AC INDIAN OIL') && str_contains($em['party'], 'INDIAN OIL')) {
            return ['rule' => 'truncated_party', 'detail' => 'SBI NEFT CP AC INDIAN OIL'];
        }
        if (preg_match('/\bCMP\s+BHARAT\s+PET\s+[0-9]/', $bm['nar']) && str_contains($em['party'], 'BHARAT PETROLEUM')) {
            return ['rule' => 'truncated_party', 'detail' => 'SBI CMP BHARAT PET'];
        }
        if (str_contains($bm['nar'], 'NATIONAL ALUMINIUM') && str_contains($em['party'], 'NATIONAL ALUMINA')) {
            return ['rule' => 'legal_name', 'detail' => 'SBI CMP NATIONAL ALUMINIUM / NALCO'];
        }

        return null;
    }

    protected function isPurposeOrPartySplitEligible(array $em, array $bm): bool
    {
        $isPayrollContext = $em['is_emp'] && ($em['is_payroll'] || str_contains($bm['nar'], 'SALARY') || str_contains($bm['nar'], 'PAYROLL'));
        if ($this->nameEvidence($em['vendor_upper'], $bm, $isPayrollContext, $em['emp_variants']) !== null) {
            return true;
        }
        if ($this->sbiAliasMatch($em, $bm) !== null) {
            return true;
        }
        $ep = $this->purposeKey($em);
        $bp = $this->bankPurposeKey($bm);
        if ($ep !== null && $ep === $bp) {
            return true;
        }
        // SBI MANGALORE REFINERY <-> BULK POSTING-BY SALARY same-day CR splits (MRPL Hold etc.)? No — keep BULK POSTING explicit only if MRPL name absent? Wait: DO NOT guess un-named BULK POSTING!
        return false;
    }

    protected function isVendorHintMatch(array $em, array $bm): bool
    {
        return $this->isPurposeOrPartySplitEligible($em, $bm);
    }

    protected function bankSpecificFamilies(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array &$er, array &$br): void
    {
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        $unclaimedBank = $bank->filter(fn ($b) => ! isset($this->claimedBank[$b->id]) && ! isset($this->blockedBankReasons[$b->id]));

        // 1. SBI BG/TS Commission 1:N Family (Commission + 18% GST + Rs 295 + Rs 590 SFMS/courier sharing exact BG ID)
        $bankByBg = [];
        foreach ($unclaimedBank as $b) {
            $bm = $this->bankMeta[$b->id];
            if (! $bm['bg_ids'] || str_contains($bm['full'], 'MARGIN')) {
                continue;
            }
            foreach ($bm['bg_ids'] as $bg) {
                $bankByBg[$bm['dir'].'|'.$bg][] = $bm;
            }
        }
        $erpByBg = [];
        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            if (! $em['bg_ids']) {
                continue;
            }
            $isMargin = str_contains($em['inv'], 'MRG') || str_contains($em['inv'], 'CBGC') || str_contains($em['desc'], 'MARGIN') || str_contains($em['desc'], 'MARGINE');
            if ($isMargin) {
                continue;
            }
            foreach ($em['bg_ids'] as $bg) {
                $erpByBg[$em['dir'].'|'.$bg][] = $em;
            }
        }
        foreach ($erpByBg as $k => $eList) {
            if (count($eList) !== 1) {
                continue;
            }
            $em = $eList[0];
            $bList = array_values(array_filter(
                $bankByBg[$k] ?? [],
                fn ($bm) => abs($bm['day'] - $em['day']) <= max($tolerance, 7)
            ));
            if (count($bList) >= 2 && array_sum(array_column($bList, 'paise')) === $em['paise']) {
                $this->propose([$em['id']], array_column($bList, 'id'), 'sbi_bg_commission_family', $erp, $bank, $bridge, $er);
            }
        }
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        // 2. SBI Same-Job CR batches (`40090`, `71155`, `71156` etc.) AND <= 7d Vendor CR-DR Netting (`NRL 31.75M+28.44M+9.65M-₹2 = 69.84M`)
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        $unclaimedBank = $bank->filter(fn ($b) => ! isset($this->claimedBank[$b->id]) && ! isset($this->blockedBankReasons[$b->id]));
        $byBankDirAmt = [];
        foreach ($unclaimedBank as $b) {
            $bm = $this->bankMeta[$b->id];
            $byBankDirAmt[$bm['dir'].'|'.$bm['paise']][] = $bm;
        }

        // Job prefix grouping on same date (e.g. EIL 71155: 12.18M + 2.50M = 14.68M; 71156: 33.95M + 2.90M = 36.85M)
        $jobGroups = [];
        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            if ($em['party'] !== '' && preg_match('/^([0-9]{5})\//', $em['inv'], $jm)) {
                $jobGroups[$em['date'].'|'.$em['party'].'|'.$jm[1]][] = $em;
            }
        }
        $this->allocateNetGroups($jobGroups, $byBankDirAmt, $erp, $bank, $bridge, $er, max($tolerance, 5));
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        // 7-day same-vendor net pool (catches delayed partial advances + ₹2 TDS/adjustment like Oct 10+16 NRL = 69,842,688)
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        $vendorBuckets = [];
        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            if ($em['party'] !== '' && ! $em['is_emp'] && ! str_contains($em['party'], 'BRIDGE ROOF')) {
                $vendorBuckets[$em['party']][] = $em;
            }
        }
        $windowGroups = [];
        foreach ($vendorBuckets as $party => $list) {
            if (count($list) < 2) {
                continue;
            }
            usort($list, fn ($a, $b) => $a['day'] <=> $b['day']);
            $cluster = [$list[0]];
            for ($i = 1; $i < count($list); $i++) {
                if ($list[$i]['day'] - $cluster[0]['day'] <= 7) {
                    $cluster[] = $list[$i];
                } else {
                    if (count($cluster) >= 2 && count($cluster) <= 10) {
                        $windowGroups[$party.'|'.$cluster[0]['date']] = $cluster;
                    }
                    $cluster = [$list[$i]];
                }
            }
            if (count($cluster) >= 2 && count($cluster) <= 10) {
                $windowGroups[$party.'|'.$cluster[0]['date']] = $cluster;
            }
        }
        $this->allocateNetGroups($windowGroups, $byBankDirAmt, $erp, $bank, $bridge, $er, 7);
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        // 3. SBI multi-voucher same-invoice corporate inter-office CR batches settled via single ICICI->SBI RTGS (0-1d)
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        $invBatches = [];
        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            $inv = trim((string) $em['inv']);
            if ($em['dir'] !== 'CR' || $inv === '' || $em['is_emp'] || $em['failed_h2h'] || $em['unpaid_h2h']) {
                continue;
            }
            if (! self::isBridgeAndRoofVendor((string) $em['party'], (string) ($em['vendor_upper'] ?? ''))) {
                continue;
            }
            $desc = $em['desc'];
            if (! (str_contains($desc, 'REMIT') || str_contains($desc, 'TRANSFER') || str_contains($desc, 'ICICI'))) {
                continue;
            }
            $invBatches[$em['date'].'|'.$inv.'|CR'][] = $em;
        }
        $this->allocateInvoiceBatchRtgs($invBatches, $byBankDirAmt, $erp, $bank, $bridge, $er);
        $this->commitTier($erp, $bank, $bridge, $er, $br);
    }

    public static function isBridgeAndRoofVendor(string $party, string $vendorUpper): bool
    {
        if (str_contains($party, 'BRIDGE ROOF')) {
            return true;
        }

        return str_contains($vendorUpper, 'BRIDGE') && str_contains($vendorUpper, 'ROOF');
    }

    /**
     * Proposes exact-paise N:1 corporate inter-office CR invoice batches settled by a single
     * ICICI->SBI anonymous RTGS credit (`BY TRANSFER-RTGS UTR NO: ICICR...`) within 0-1 day.
     *
     * @param  array<string, list<array<string, mixed>>>  $batches
     * @param  array<string, list<array<string, mixed>>>  $byBankDirAmt
     */
    protected function allocateInvoiceBatchRtgs(array $batches, array $byBankDirAmt, Collection $erp, Collection $bank, array $bridge, array $er): void
    {
        foreach ($batches as $list) {
            $unclaimed = array_values(array_filter($list, fn ($em) => ! isset($this->claimedErp[$em['id']])));
            if (count($unclaimed) < 2 || count($unclaimed) > 15) {
                continue;
            }
            $sumPaise = 0;
            foreach ($unclaimed as $em) {
                $sumPaise += $em['paise'];
            }
            if ($sumPaise <= 0) {
                continue;
            }
            $erpDay = $unclaimed[0]['day'];
            $cands = [];
            foreach ($byBankDirAmt['CR|'.$sumPaise] ?? [] as $bm) {
                if (isset($this->claimedBank[$bm['id']]) || isset($this->blockedBankReasons[$bm['id']])) {
                    continue;
                }
                if (! self::isIciciToSbiRtgsCredit($bm['nar'])) {
                    continue;
                }
                $lag = $bm['day'] - $erpDay;
                if ($lag < 0 || $lag > 1) {
                    continue;
                }
                if ($this->hasAnyErpTypedRefConflict($unclaimed, $bm)) {
                    continue;
                }
                $cands[] = $bm;
            }
            if (count($cands) === 1) {
                $this->propose(
                    array_column($unclaimed, 'id'),
                    [$cands[0]['id']],
                    'sbi_invoice_batch_rtgs_cr',
                    $erp,
                    $bank,
                    $bridge,
                    $er
                );
            }
        }
    }

    public static function isIciciToSbiRtgsCredit(string $narrationUpper): bool
    {
        return (bool) preg_match('/\bBY\s+TRANSFER-RTGS\s+UTR\s+NO:\s*ICICR[A-Z0-9]+/', strtoupper($narrationUpper));
    }

    /**
     * Suggest exact unclaimed SBI Clearing-GL 1:N split tranches (e.g., 361.58M / 250M / 175M / 170M INB RTGS)
     * into candidate_bank_line_ids WITHOUT auto-finalizing anonymous lines lacking H2H proof.
     */
    protected function suggestUnclaimedSplit(array $em, Collection $unclaimedBank, int $tolerance): ?array
    {
        $pool = [];
        foreach ($unclaimedBank as $b) {
            if (isset($this->blockedBankReasons[$b->id])) {
                continue;
            }
            $bm = $this->bankMeta[$b->id];
            if ($bm['dir'] !== $em['dir'] || abs($bm['day'] - $em['day']) > $tolerance || $bm['paise'] >= $em['paise']) {
                continue;
            }
            $isClearingGl = str_contains($bm['nar'], 'TO TRANSFER-INB RTGS UTR NO')
                || str_contains($bm['nar'], 'TO TRANSFER-INB NEFT UTR NO')
                || str_contains($bm['nar'], 'BY TRANSFER-RTGS UTR NO')
                || $this->isPurposeOrPartySplitEligible($em, $bm);
            if ($isClearingGl) {
                $pool[] = $bm;
            }
        }
        if (count($pool) < 2 || count($pool) > 20) {
            return null;
        }
        usort($pool, fn ($a, $b) => $b['paise'] <=> $a['paise'] ?: $a['id'] <=> $b['id']);
        $subset = $this->uniqueTwoSum($pool, $em['paise']);
        if (! is_array($subset)) {
            $subset = $this->uniqueSubsetSearch($pool, $em['paise'], 10);
        }
        if (is_array($subset) && count($subset) >= 2) {
            return [
                'bank_ids' => $subset,
                'rule' => 'clearing_gl_suggestion',
                'reason' => 'Unique '.count($subset).'-tranche SBI clearing-GL split sums to exact signed paise; confirm if settlement advice agrees.',
            ];
        }

        return null;
    }
}
