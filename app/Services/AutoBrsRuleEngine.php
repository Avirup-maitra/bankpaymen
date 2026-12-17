<?php

namespace App\Services;

use App\Models\BankStatementLine;
use App\Models\ErpCashBookEntry;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Shared deterministic Auto-BRS policy engine for corporate two-book/three-way reconciliation.
 *
 * Enforces strict three-tier monotonic execution (Tier 1: Exact 1:1 & Balanced Equal-Count Groups;
 * Tier 2: Exact Facility/Service Families, Net-of-TDS Vendor/Employee Batches & Unique Splits;
 * Tier 3: Bounded Authorized Rounding Tolerance Fallback) with global reciprocal uniqueness,
 * signed integer paise conservation, and audit-safe fail-closed exception classification.
 */
abstract class AutoBrsRuleEngine
{
    protected int $amountTolerance = 0;

    protected string $toleranceText = '0.00';

    /** @var array<int, array<string, mixed>> */
    protected array $erpMeta = [];

    /** @var array<int, array<string, mixed>> */
    protected array $bankMeta = [];

    /** @var array<int, string> */
    protected array $blockedBankReasons = [];

    /** @var array<int, bool> */
    protected array $claimedErp = [];

    /** @var array<int, bool> */
    protected array $claimedBank = [];

    /** @var array<int, bool> */
    protected array $claimedPay = [];

    /** @var array<int, array<string, mixed>> */
    protected array $proposals = [];

    /** @var array<int, string> */
    protected array $holds = [];

    /** @var array<int, string> */
    protected array $holdReasons = [];

    /** @var array<string, int> */
    protected array $ruleCounts = [];

    public function __construct()
    {
        $this->amountTolerance = BrsAmountTolerance::limit();
        $this->toleranceText = BankStatementParser::decimal($this->amountTolerance);
    }

    abstract protected function rulePrefix(): string;

    abstract protected function modeName(): string;

    abstract protected function evaluatePairIdentity(array $em, array $bm, array $bridge, int $days, bool $delayed = false): ?array;

    abstract protected function bankSpecificFamilies(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array &$er, array &$br): void;

    abstract protected function isPurposeOrPartySplitEligible(array $em, array $bm): bool;

    abstract protected function isVendorHintMatch(array $em, array $bm): bool;

    public static function party(?string $raw, bool $keepInitials = false): string
    {
        $s = strtoupper(trim((string) $raw));
        if ($s === '') {
            return '';
        }
        $s = preg_replace('/\([^)]*PAN\s+NO[^)]*(?:\)|$)/i', '', $s);
        $s = preg_replace('/\([^)]*\)/', ' ', $s);
        if (! $keepInitials) {
            $s = preg_replace('/^\d{4,8}[-\s]+/', '', $s);
            // Strip "M/S" honorific BEFORE splitting on "/" so "M/S ARJUN PRASAD" never becomes "S ARJUN PRASAD".
            $s = preg_replace('/^M\s*\/\s*S\.?\s+/', '', $s);
            // Preserve corporate names starting with "MR"/"MRS"/"MS" (e.g. "MR CONSTRUCTION COMPANY").
            $s = preg_replace('/^(?:MR|MRS|MS|SH|SHRI|SMT)(?:\.|\s+)\s*(?!(?:CONSTRUCTION|CONSTRUCTIONS|COMPANY|CO|LTD|LIMITED|PVT|PRIVATE|LLP|ENTERPRISE|ENTERPRISES|TRADING|TRADERS|ENGINEERING|ENGINEERS|INDUSTRY|INDUSTRIES|INFRA|ASSOCIATES|BUILDERS|SYSTEMS|SOLUTIONS|SERVICES)\b)/', '', $s);
        }
        $s = preg_replace('/^(?:TRANSFER|TRF)\s+TO\s+FD\/RD\s+[0-9]+\s+/', '', $s);
        if (str_contains($s, '/')) {
            $parts = array_values(array_filter(array_map('trim', explode('/', $s)), fn ($p) => $p !== ''));
            $s = end($parts) ?: $s;
        }
        $s = preg_replace('/\bAND\b/', ' ', $s);
        $s = preg_replace('/[^A-Z0-9\s]/', ' ', $s);
        if ($keepInitials) {
            return preg_replace('/\s+/', ' ', trim($s));
        }
        $tokens = preg_split('/\s+/', trim($s)) ?: [];
        $normTokens = [];
        $legalKeywords = ['LTD', 'LIMITED', 'PVT', 'PRIVATE', 'LLP', 'CO', 'COMPANY', 'CORP', 'CORPORATION', 'INC'];
        foreach ($tokens as $idx => $tok) {
            $next = $tokens[$idx + 1] ?? '';
            $mapped = match ($tok) {
                'LIMITED' => 'LTD',
                'PRIVATE' => 'PVT',
                'COMPANY' => 'CO',
                'CORPORATION' => 'CORP',
                // Normalize "P.LTD" / "P LTD" strictly when immediately followed by LTD/LIMITED.
                'P' => in_array($next, ['LTD', 'LIMITED'], true) ? 'PVT' : 'P',
                default => $tok,
            };
            // Drop trailing standalone slot suffix after corporate legal suffix (e.g. "ENGINEERS INDIA LTD 1")
            if (strlen($mapped) === 1 && ctype_digit($mapped) && $normTokens && in_array(end($normTokens), $legalKeywords, true)) {
                continue;
            }
            $normTokens[] = $mapped;
        }

        return implode(' ', $normTokens);
    }

    protected static function alnumUpper(?string $value): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $value));
    }

    public static function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'h2h_check_utr', 'icici_h2h_check_utr', 'sbi_h2h_check_utr' => 'Paid H2H response payment linked ERP check/invoice to statement UTR/reference.',
            'h2h_internal_sequence', 'icici_h2h_internal_sequence', 'sbi_h2h_internal_sequence' => 'Paid H2H response linked ERP internal voucher to statement reference and beneficiary.',
            'exact_party', 'icici_exact_party', 'sbi_exact_party' => 'Exact normalized party identity, amount, direction, and date tolerance matched.',
            'legal_name', 'icici_legal_name', 'sbi_legal_name' => 'Legal-name expansion/punctuation permutation matched on both ledgers.',
            'truncated_party', 'icici_truncated_party', 'sbi_truncated_party' => 'Bank statement party name matches the ERP party prefix (>=14 chars).',
            'payroll_abbreviation', 'icici_payroll_abbreviation' => 'Verified employee salary abbreviation matched within settlement window.',
            'delayed_identity', 'icici_delayed_identity', 'sbi_delayed_identity' => 'Uniquely verified clearing settled in the extended 4-15 day window with zero competing primary candidates.',
            'equal_count_group', 'icici_equal_count_group', 'sbi_equal_count_group' => 'Equal-count balanced same-amount group for identical party/purpose within tolerance.',
            'net_vendor_batch', 'icici_net_payroll_batch', 'sbi_net_vendor_batch' => 'Consolidated net DR/CR batch for the same verified party conserved exact integer paise.',
            'unique_split', 'icici_unique_split', 'sbi_unique_split' => 'Unique subset of bank tranches conserved exact signed paise.',
            'daily_transfer_group', 'icici_daily_transfer_group', 'sbi_daily_transfer_group' => 'Balanced same-day internal/company transfer pool.',
            'fee_plus_gst', 'icici_fee_plus_gst' => 'Bank fee plus matching 9% CGST and 9% SGST debits matched consolidated ERP fee.',
            'lc_invoice_fee_family', 'icici_lc_invoice_fee_family' => 'LC/BG amendment & fee family conserved exact signed paise.',
            'bank_service_reclass', 'icici_bank_service_reclass', 'sbi_bank_service_reclass' => 'Bank-service reclassification family (DR/CR net) matched statement line on shared service reference.',
            'sbi_bg_commission_family' => 'SBI BG/TS guarantee charge family (commission, GST, SFMS/postage) matched ERP charge by exact guarantee ID.',
            'sbi_invoice_batch_rtgs_cr' => 'SBI multi-voucher same-invoice inter-office CR batch conserved exact paise against unique ICICI-to-SBI RTGS credit (0-1d).',
            'sbi_nrl_pool_account' => 'SBI statement NRL reference and pooling account 40660771133 matched Numaligarh Refinery.',
            'sbi_mstc_scrap' => 'SBI MSTC scrap receipt matched ERP scrap disposal voucher.',
            'sbi_bank_service' => 'SBI internal WCDL, liquidity charge, CMP fee, margin or interest matched bank ledger.',
            'cash_deposit', 'icici_cash_deposit', 'sbi_cash_deposit' => 'Same-day cash deposit (CR) matched BY CASH statement credit.',
            'reference_amount_tolerance', 'icici_reference_amount_tolerance', 'sbi_reference_amount_tolerance' => 'Authorized paise rounding tolerance applied against unique counterpart.',
            'sbi_clearing_gl_suggestion' => 'SBI clearing-GL transfer omits beneficiary/sender name; exact counterpart suggested for manual confirmation.',
            'source_balance_break' => 'Bank statement row borders a running-balance break and is blocked from auto-finalization.',
            'h2h_rejection_conflict' => 'Latest H2H response is rejected/unpaid or conflicts with statement settlement evidence.',
            'ambiguous_candidates' => 'Multiple eligible bank or ERP counterparts matched within tolerance.',
            'ambiguous_split' => 'Multiple valid bank tranche subsets conserve the ERP paise total.',
            'insufficient_identity' => 'Amount and date overlap exist, but party/reference identity proof is insufficient for auto-finalization.',
            'no_bank_counterpart' => 'No active bank statement line matched exact direction and amount within tolerance.',
            default => str_replace('_', ' ', ucfirst($reason)),
        };
    }

    public function apply(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array &$er, array &$br): array
    {
        $this->resetState($erp, $bank, $bridge, $period, $er, $br);

        // Pre-isolate intra-bank returned bounces (e.g., SBI BY TRANSFER-RTGSR / ICICI NEFT-RETURN) so failed attempts do not block settled payouts
        $this->isolateIntraBankReturnPairs($bank, $br);

        // Collect all review hints emitted by legacy Phase-2 suggestions before resetting review-only states cleanly
        $legacyReviews = $this->harvestLegacyReviews($erp, $er);

        // ============================================================
        // TIER 1: Exact Paise (delta === 0) 1:1 & Balanced Groups
        // ============================================================
        $this->runExactOneToOneTier($erp, $bank, $bridge, $tolerance, $er, false);
        $this->runBalancedComponentDisambiguation($erp, $bank, $bridge, $tolerance, $er);
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        $this->runEqualCountPartyAndPurposeGroups($erp, $bank, $bridge, $period, $tolerance, $er, $br);
        $this->commitTier($erp, $bank, $bridge, $er, $br);
        $this->runDailyTransferGroups($erp, $bank, $bridge, $period, $tolerance, $er, $br);
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        // Tier 1C: Delayed clearing (4..15d) only on items with zero Tier 1A/1B candidates
        $this->runExactOneToOneTier($erp, $bank, $bridge, $tolerance, $er, true);
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        // ============================================================
        // TIER 2: Facility Families, Service Reclass, Net Batches & Unique 1:N Splits
        // ============================================================
        $this->bankSpecificFamilies($erp, $bank, $bridge, $period, $tolerance, $er, $br);
        $this->runBankServiceNetReclass($erp, $bank, $bridge, $period, $tolerance, $er, $br);
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        $this->runOrderedNetVendorBatches($erp, $bank, $bridge, $period, max($tolerance, 15), $er, $br);

        $this->promoteVerifiedLegacyReviews($erp, $bank, $bridge, $period, $legacyReviews, $er, $br);
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        $this->runExactUniqueSplits($erp, $bank, $bridge, $period, max($tolerance, 5), $er, $br);
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        // ============================================================
        // TIER 3: Authorized Rounding Tolerance Fallback (0 < |delta| <= limit)
        // ============================================================
        if ($this->amountTolerance > 0) {
            $this->runToleranceFallback($erp, $bank, $bridge, $period, $tolerance, $er, $br);
        }

        // ============================================================
        // POST-TIER: Fail-closed classification + Actionable Suggestion Linking
        // ============================================================
        return $this->finalizeUnresolvedStates($erp, $bank, $bridge, $period, $tolerance, $er, $br);
    }

    private function resetState(Collection $erp, Collection $bank, array $bridge, array $period, array &$er, array &$br): void
    {
        $this->erpMeta = [];
        $this->bankMeta = [];
        $this->blockedBankReasons = [];
        $this->claimedErp = [];
        $this->claimedBank = [];
        $this->claimedPay = [];
        $this->proposals = [];
        $this->holds = [];
        $this->holdReasons = [];
        $this->ruleCounts = [];

        foreach ($erp as $e) {
            $st = $er[$e->id]['brs_status'] ?? null;
            if (in_array($st, ['matched', 'batch_matched', 'out_of_period', 'duplicate'], true)) {
                $this->claimedErp[$e->id] = true;
            }
            if ($st === 'matched' || $st === 'batch_matched') {
                $pid = $bridge['entries'][$e->id]['payment_id'] ?? null;
                if ($pid) {
                    $this->claimedPay[(int) $pid] = true;
                }
            }
            $this->erpMeta[$e->id] = $this->buildErpMeta($e, $bridge);
        }

        $reviewRows = $period['review_rows'] ?? [];
        foreach ($bank as $b) {
            $st = $br[$b->id]['brs_status'] ?? null;
            if (in_array($st, ['matched', 'batch_matched', 'out_of_period', 'duplicate', 'unbooked_sweep', 'unbooked_bounce'], true)) {
                $this->claimedBank[$b->id] = true;
            }
            if (isset($reviewRows[$b->source_row])) {
                $this->blockedBankReasons[$b->id] = 'source_balance_break';
            }
            $this->bankMeta[$b->id] = $this->buildBankMeta($b);
        }
    }

    protected function buildErpMeta(ErpCashBookEntry $e, array $bridge): array
    {
        $vendorRaw = (string) ($e->vendor_name ?? '');
        $descUpper = strtoupper((string) ($e->description ?? ''));
        $invUpper = strtoupper((string) ($e->invoice_num ?? ''));
        $refUpper = strtoupper((string) ($e->reference ?? ''));
        $party = static::party($vendorRaw);
        $isEmp = preg_match('/^\d{4,8}[-\s]/', trim($vendorRaw)) === 1;
        $isPayroll = str_contains($descUpper, 'SALARY') || str_contains($descUpper, 'PAYROLL');

        $bgIds = [];
        if (preg_match_all('/\b([0-9]{5,7}(?:BG|TS)[A-Z0-9]{6,12})\b/', $descUpper.' '.$invUpper.' '.$refUpper, $m)) {
            $bgIds = array_values(array_unique($m[1]));
        }
        $svcRefs = [];
        foreach (StatementReferences::extract($refUpper.' '.$invUpper.' '.$descUpper) as $r) {
            if (($r['type'] ?? '') === 'BANK_SERVICE') {
                $svcRefs[] = $r['value'];
            }
        }

        $failedH2h = false;
        if (! empty($bridge['failed_by_ref'])) {
            foreach (StatementReferences::extract($refUpper.' '.$invUpper.' '.$descUpper) as $typedRef) {
                $rType = strtoupper((string) ($typedRef['type'] ?? ''));
                $rVal = strtoupper((string) ($typedRef['value'] ?? ''));
                if ($rVal !== '' && in_array($rType, ['UTR', 'CMS', 'INB'], true) && isset($bridge['failed_by_ref'][$rType.':'.$rVal])) {
                    $failedH2h = true;
                    break;
                }
            }
        }

        return [
            'row' => $e,
            'id' => $e->id,
            'paise' => BankStatementParser::paise((string) $e->amount),
            'dir' => $e->bank_direction,
            'day' => $this->utcDay($e->entry_date),
            'date' => $e->entry_date->toDateString(),
            'vendor_upper' => strtoupper($vendorRaw),
            'party' => $party,
            'party_alnum' => str_replace(' ', '', $party),
            'desc' => $descUpper,
            'inv' => $invUpper,
            'ref' => $refUpper,
            'is_emp' => $isEmp,
            'is_payroll' => $isPayroll,
            'emp_variants' => $isEmp ? $this->employeeVariants($vendorRaw) : [],
            'h2h' => $bridge['entries'][$e->id] ?? null,
            'unpaid_h2h' => ! empty($bridge['unpaid_entries'][$e->id]),
            'failed_h2h' => $failedH2h,
            'bg_ids' => $bgIds,
            'svc_refs' => array_values(array_unique($svcRefs)),
        ];
    }

    protected function buildBankMeta(BankStatementLine $b): array
    {
        $narUpper = strtoupper((string) $b->narration);
        $txIdUpper = strtoupper((string) ($b->statement_transaction_id ?? ''));
        $refs = is_array($b->references) ? $b->references : [];
        $utrs = [];
        $cms = [];
        $svcRefs = [];
        $refTexts = [];
        foreach ($refs as $r) {
            $type = $r['type'] ?? '';
            $val = strtoupper((string) ($r['value'] ?? ''));
            if ($val === '') {
                continue;
            }
            $refTexts[] = $val;
            if ($type === 'UTR') {
                $utrs[] = $val;
            } elseif ($type === 'CMS') {
                $cms[] = ltrim($val, '0') ?: $val;
            } elseif ($type === 'BANK_SERVICE') {
                $svcRefs[] = $val;
            }
        }
        $fullText = trim($narUpper.' '.$txIdUpper.' '.implode(' ', $refTexts));
        $bgIds = [];
        if (preg_match_all('/\b([0-9]{5,7}(?:BG|TS)[A-Z0-9]{6,12})\b/', $fullText, $bm)) {
            $bgIds = array_values(array_unique(array_merge($bgIds, $bm[1])));
        }
        $counterAccts = [];
        if (preg_match_all('/\bTRANSFER\s+(?:TO|FROM)\s+([0-9]{5,30})\b/', $fullText, $am)) {
            $counterAccts = array_values(array_unique($am[1]));
        }
        $tax = StatementTaxonomy::classify((string) $b->narration, $b->direction);

        return [
            'row' => $b,
            'id' => $b->id,
            'source_row' => $b->source_row,
            'paise' => BankStatementParser::paise((string) $b->amount),
            'dir' => $b->direction,
            'day' => $this->utcDay($b->value_date),
            'date' => $b->value_date->toDateString(),
            'nar' => $narUpper,
            'tx_id' => $txIdUpper,
            'full' => $fullText,
            'raw_alnum' => static::alnumUpper(preg_replace('/\bAND\b/', ' ', $narUpper).' '.preg_replace('/\bAND\b/', ' ', $txIdUpper)),
            'nar_party' => static::party($narUpper),
            'tx_party' => $txIdUpper !== '' ? static::party($txIdUpper) : '',
            'utrs' => array_values(array_unique($utrs)),
            'cms' => array_values(array_unique($cms)),
            'svc_refs' => array_values(array_unique(array_merge($svcRefs, $bgIds))),
            'bg_ids' => $bgIds,
            'counter_accounts' => $counterAccts,
            'tax_key' => $tax['key'],
            'is_bounce' => $tax['key'] === 'payment_bounce',
        ];
    }

    protected function utcDay(Carbon $date): int
    {
        return intdiv((int) gmmktime(0, 0, 0, (int) $date->month, (int) $date->day, (int) $date->year), 86400);
    }

    protected function isolateIntraBankReturnPairs(Collection $bank, array &$br): void
    {
        $bounces = [];
        $debitsByUtr = [];
        foreach ($bank as $b) {
            if (isset($this->claimedBank[$b->id]) && ! $this->bankMeta[$b->id]['is_bounce']) {
                continue;
            }
            $bm = $this->bankMeta[$b->id];
            if ($bm['is_bounce'] && $bm['dir'] === 'CR' && $bm['utrs']) {
                $bounces[] = $bm;
            } elseif ($bm['dir'] === 'DR' && ! isset($this->claimedBank[$b->id]) && $bm['utrs']) {
                foreach ($bm['utrs'] as $u) {
                    $debitsByUtr[$u][] = $bm;
                }
            }
        }
        foreach ($bounces as $ret) {
            $matchedDr = [];
            foreach ($ret['utrs'] as $u) {
                foreach ($debitsByUtr[$u] ?? [] as $dr) {
                    if ($dr['paise'] === $ret['paise'] && abs($dr['day'] - $ret['day']) <= 5) {
                        $matchedDr[$dr['id']] = $dr;
                    }
                }
            }
            if (count($matchedDr) === 1) {
                $dr = reset($matchedDr);
                $this->claimedBank[$dr['id']] = true;
                $this->claimedBank[$ret['id']] = true;
                $note = 'Returned intra-bank transaction cancelled by '.$ret['nar'].' on same UTR ('.implode(',', $ret['utrs']).'); excluded from operational matching.';
                $br[$dr['id']] = ['brs_status' => 'unbooked_bounce', 'erp_cash_book_entry_id' => null, 'erp_entry_ids' => null,
                    'variance_amount' => '0.00', 'match_rule' => null, 'discrepancy_note' => $note,
                    'resolution_status' => 'open', 'review_note' => null, 'evidence' => json_encode(['bounce_return_line_id' => $ret['id']], JSON_THROW_ON_ERROR)];
                if (($br[$ret['id']]['brs_status'] ?? '') !== 'unbooked_bounce') {
                    $br[$ret['id']] = ['brs_status' => 'unbooked_bounce', 'erp_cash_book_entry_id' => null, 'erp_entry_ids' => null,
                        'variance_amount' => '0.00', 'match_rule' => null, 'discrepancy_note' => $note,
                        'resolution_status' => 'open', 'review_note' => null, 'evidence' => json_encode(['bounce_original_line_id' => $dr['id']], JSON_THROW_ON_ERROR)];
                }
            }
        }
    }

    private function harvestLegacyReviews(Collection $erp, array $er): array
    {
        $saved = [];
        foreach ($erp as $e) {
            if (($er[$e->id]['brs_status'] ?? '') === 'review') {
                $saved[$e->id] = $er[$e->id];
            }
        }

        return $saved;
    }

    protected function runExactOneToOneTier(Collection $erp, Collection $bank, array $bridge, int $tolerance, array $er, bool $delayedPass): void
    {
        $byAmt = [];
        foreach ($bank as $b) {
            if (isset($this->claimedBank[$b->id])) {
                continue;
            }
            $bm = $this->bankMeta[$b->id];
            $byAmt[$bm['dir']][$bm['paise']][] = $bm;
        }

        $maxWindow = $delayedPass ? max($tolerance, 15) : $tolerance;
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id])) {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if ($em['failed_h2h'] || $em['unpaid_h2h']) {
                $this->setHold($e->id, 'h2h_rejection_conflict', 'Latest H2H response is rejected/unpaid or conflicts with settlement.');
                continue;
            }
            $candidates = $byAmt[$em['dir']][$em['paise']] ?? [];
            if (! $candidates) {
                continue;
            }
            $verified = [];
            $blockedHits = [];
            $primaryExists = false;

            foreach ($candidates as $bm) {
                $signedDays = $bm['day'] - $em['day'];
                $absDays = abs($signedDays);
                $inWindow = $delayedPass
                    ? ($signedDays > $tolerance && $signedDays <= 15)
                    : ($absDays <= $tolerance);
                if (! $delayedPass && $absDays <= $tolerance) {
                    $primaryExists = true;
                }
                if (! $inWindow) {
                    continue;
                }
                $ev = $this->evaluatePairIdentity($em, $bm, $bridge, $absDays, $signedDays > $tolerance);
                if ($ev !== null) {
                    if (isset($this->blockedBankReasons[$bm['id']])) {
                        $blockedHits[$bm['id']] = true;
                        continue;
                    }
                    $verified[] = ['bm' => $bm, 'days' => $absDays, 'ev' => $ev];
                }
            }

            if ($delayedPass && $primaryExists) {
                continue;
            }

            // Filter by primary window ahead of delayed if evaluatePairIdentity spanned
            $primaryVerified = array_values(array_filter($verified, fn ($v) => $v['days'] <= $tolerance));
            if ($primaryVerified) {
                $verified = $primaryVerified;
            }

            if (count($verified) === 1) {
                $win = $verified[0];
                $rule = $win['days'] > $tolerance ? $this->prefixRule('delayed_identity') : $this->prefixRule($win['ev']['rule']);
                $this->propose([$e->id], [$win['bm']['id']], $rule, $erp, $bank, $bridge, $er, [
                    'candidate_bank_line_id' => $win['bm']['id'],
                    'reason_detail' => $win['ev']['detail'] ?? '',
                ]);
            } elseif (! $verified && $blockedHits) {
                $this->setHold($e->id, 'source_balance_break', 'Candidate bank statement line borders a running-balance break.');
            } elseif (count($verified) > 1 && ! $delayedPass) {
                // Defer to balanced same-day disambiguation or ambiguous hold
                $this->holdReasons[$e->id] = $this->holdReasons[$e->id] ?? 'ambiguous_candidates';
            }
        }
    }

    /**
     * If all ERP and Bank candidates in a connected (dir, paise, verified_party) component within ±tolerance
     * independently balance per date (`count(erp on day) === count(bank on day)` on every day, and 1:1 on day
     * or same exact count across every day in component), commit exact same-day pairs deterministically.
     */
    protected function runBalancedComponentDisambiguation(Collection $erp, Collection $bank, array $bridge, int $tolerance, array $er): void
    {
        if ($tolerance <= 0) {
            return;
        }
        $proposedErp = [];
        $proposedBank = [];
        foreach ($this->proposals as $p) {
            foreach ($p['erp_ids'] as $eid) {
                $proposedErp[$eid] = true;
            }
            foreach ($p['bank_ids'] as $bid) {
                $proposedBank[$bid] = true;
            }
        }

        $erpPools = [];
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id]) || isset($proposedErp[$e->id])) {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if ($em['failed_h2h'] || $em['unpaid_h2h'] || $em['party'] === '') {
                continue;
            }
            $erpPools[$em['dir'].'|'.$em['paise'].'|'.$em['party']][] = $em;
        }

        $bankByDirAmt = [];
        foreach ($bank as $b) {
            if (isset($this->claimedBank[$b->id]) || isset($proposedBank[$b->id]) || isset($this->blockedBankReasons[$b->id])) {
                continue;
            }
            $bm = $this->bankMeta[$b->id];
            $bankByDirAmt[$bm['dir'].'|'.$bm['paise']][] = $bm;
        }

        foreach ($erpPools as $key => $eList) {
            [$dir, $paise] = explode('|', $key);
            $candBanks = array_values(array_filter(
                $bankByDirAmt[$dir.'|'.$paise] ?? [],
                fn ($bm) => $this->evaluatePairIdentity($eList[0], $bm, $bridge, 0, false) !== null
            ));
            if (count($eList) < 2 || count($eList) !== count($candBanks)) {
                continue;
            }
            // Group into connected date components (gap <= $tolerance)
            usort($eList, fn ($a, $b) => $a['day'] <=> $b['day'] ?: $a['id'] <=> $b['id']);
            usort($candBanks, fn ($a, $b) => $a['day'] <=> $b['day'] ?: $a['id'] <=> $b['id']);

            // Partition connected components by date distance
            $allDates = array_values(array_unique(array_merge(array_column($eList, 'day'), array_column($candBanks, 'day'))));
            sort($allDates);
            $compDates = [];
            $cur = [$allDates[0]];
            for ($i = 1; $i < count($allDates); $i++) {
                if ($allDates[$i] - $cur[count($cur) - 1] <= $tolerance) {
                    $cur[] = $allDates[$i];
                } else {
                    $compDates[] = $cur;
                    $cur = [$allDates[$i]];
                }
            }
            $compDates[] = $cur;

            foreach ($compDates as $daysSet) {
                $dMap = array_flip($daysSet);
                $eComp = array_values(array_filter($eList, fn ($em) => isset($dMap[$em['day']])));
                $bComp = array_values(array_filter($candBanks, fn ($bm) => isset($dMap[$bm['day']])));
                if (count($eComp) < 2 || count($eComp) !== count($bComp)) {
                    continue;
                }
                // Check every date inside component independently has equal ERP vs Bank count
                $byDateE = [];
                $byDateB = [];
                foreach ($eComp as $em) {
                    $byDateE[$em['day']][] = $em;
                }
                foreach ($bComp as $bm) {
                    $byDateB[$bm['day']][] = $bm;
                }
                $allBalancedPerDay = true;
                foreach ($daysSet as $d) {
                    if (count($byDateE[$d] ?? []) !== count($byDateB[$d] ?? [])) {
                        $allBalancedPerDay = false;
                        break;
                    }
                }
                if (! $allBalancedPerDay) {
                    continue;
                }
                foreach ($byDateE as $d => $dErps) {
                    $dBanks = $byDateB[$d];
                    if (count($dErps) === 1) {
                        $em = $dErps[0];
                        $bm = $dBanks[0];
                        $ev = $this->evaluatePairIdentity($em, $bm, $bridge, 0, false);
                        if ($ev === null) {
                            continue;
                        }
                        $this->propose([$em['id']], [$bm['id']], $this->prefixRule($ev['rule']), $erp, $bank, $bridge, $er, [
                            'candidate_bank_line_id' => $bm['id'],
                            'disambiguated_component_size' => count($eComp),
                        ]);
                    } else {
                        $allVerified = true;
                        foreach ($dErps as $em) {
                            foreach ($dBanks as $bm) {
                                if ($this->evaluatePairIdentity($em, $bm, $bridge, 0, false) === null) {
                                    $allVerified = false;
                                    break 2;
                                }
                            }
                        }
                        if ($allVerified) {
                            $this->propose(array_column($dErps, 'id'), array_column($dBanks, 'id'), $this->prefixRule('equal_count_group'), $erp, $bank, $bridge, $er, [
                                'disambiguated_component_size' => count($eComp),
                            ]);
                        }
                    }
                }
            }
        }
    }

    protected function runEqualCountPartyAndPurposeGroups(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array $er, array $br): void
    {
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        $unclaimedBank = $bank->filter(fn ($b) => ! isset($this->claimedBank[$b->id]) && ! isset($this->blockedBankReasons[$b->id]));

        // Group same (date, dir, paise, verified_party) when count >= 2 and ZERO external competing ERP/Bank rows in +-tolerance
        $groups = [];
        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            if ($em['failed_h2h'] || $em['unpaid_h2h'] || $em['party'] === '') {
                continue;
            }
            $groups[$em['date'].'|'.$em['dir'].'|'.$em['paise'].'|'.$em['party']][] = $em;
        }
        $bankByDirAmt = [];
        foreach ($unclaimedBank as $b) {
            $bm = $this->bankMeta[$b->id];
            $bankByDirAmt[$bm['dir'].'|'.$bm['paise']][] = $bm;
        }

        foreach ($groups as $k => $eList) {
            if (count($eList) < 2) {
                continue;
            }
            [$dt, $dir, $paiseStr] = explode('|', $k, 4);
            $paise = (int) $paiseStr;
            $day = $eList[0]['day'];
            // Any competing ERP outside this exact day/party inside ±tolerance?
            $extErp = $unclaimedErp->filter(function ($oe) use ($eList, $dir, $paise, $day, $tolerance) {
                $oem = $this->erpMeta[$oe->id];

                return $oem['dir'] === $dir && $oem['paise'] === $paise
                    && ($oem['day'] !== $day || $oem['party'] !== $eList[0]['party'])
                    && abs($oem['day'] - $day) <= $tolerance;
            })->count();
            if ($extErp > 0) {
                continue;
            }

            $sameDayBanks = [];
            $extBank = 0;
            foreach ($bankByDirAmt[$dir.'|'.$paise] ?? [] as $bm) {
                if (abs($bm['day'] - $day) <= $tolerance) {
                    if ($bm['day'] === $day && $this->evaluatePairIdentity($eList[0], $bm, $bridge, 0, false) !== null) {
                        $sameDayBanks[] = $bm;
                    } else {
                        $extBank++;
                    }
                }
            }
            if ($extBank === 0 && count($sameDayBanks) === count($eList)) {
                $eIds = array_column($eList, 'id');
                $bIds = array_column($sameDayBanks, 'id');
                $this->propose($eIds, $bIds, $this->prefixRule('equal_count_group'), $erp, $bank, $bridge, $er);
            }
        }
    }

    protected function runDailyTransferGroups(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array $er, array $br): void
    {
        // Balanced same-day multi-row internal/fund transfer pools per verified party
        $eByDayParty = [];
        $nonTransferDayParty = [];
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id])) {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if ($em['failed_h2h'] || $em['unpaid_h2h'] || $em['party'] === '') {
                continue;
            }
            $key = $em['dir'].'|'.$em['date'].'|'.$em['party'];
            if ($this->isInternalTransferErp($em)) {
                $eByDayParty[$key][] = $em;
            } else {
                $nonTransferDayParty[$key] = true;
            }
        }
        $bByDay = [];
        foreach ($bank as $b) {
            if (isset($this->claimedBank[$b->id]) || isset($this->blockedBankReasons[$b->id])) {
                continue;
            }
            $bm = $this->bankMeta[$b->id];
            $bByDay[$bm['dir'].'|'.$bm['date']][] = $bm;
        }
        foreach ($eByDayParty as $k => $eList) {
            if (isset($nonTransferDayParty[$k])) {
                continue;
            }
            [$dir, $date] = explode('|', $k, 3);
            $bList = array_values(array_filter(
                $bByDay[$dir.'|'.$date] ?? [],
                fn ($bm) => ! $this->hasAnyErpTypedRefConflict($eList, $bm) && $this->nameEvidence($eList[0]['vendor_upper'], $bm) !== null
            ));
            if (! $bList || (count($eList) < 2 && count($bList) < 2)) {
                continue;
            }
            $sumE = array_sum(array_column($eList, 'paise'));
            $sumB = array_sum(array_column($bList, 'paise'));
            if ($sumE > 0 && $sumE === $sumB) {
                $this->propose(
                    array_column($eList, 'id'),
                    array_column($bList, 'id'),
                    $this->prefixRule('daily_transfer_group'),
                    $erp,
                    $bank,
                    $bridge,
                    $er
                );
            }
        }
    }

    protected function isInternalTransferErp(array $em): bool
    {
        return str_contains($em['desc'], 'REMITT') || str_contains($em['desc'], 'TRANSFER') || str_contains($em['desc'], 'TRFD');
    }

    protected function runBankServiceNetReclass(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array $er, array $br): void
    {
        // Reclassifications like SBU 99999/71106 where ERP has (+X -X +X = net +X) sharing same date & bank service ref or bank vendor
        $bankVendorErp = [];
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id])) {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if (! $em['svc_refs']) {
                continue;
            }
            foreach ($em['svc_refs'] as $ref) {
                $bankVendorErp[$em['date'].'|'.$em['paise'].'|'.$ref][] = $em;
            }
        }
        $bankBySvc = [];
        foreach ($bank as $b) {
            if (isset($this->claimedBank[$b->id]) || isset($this->blockedBankReasons[$b->id])) {
                continue;
            }
            $bm = $this->bankMeta[$b->id];
            foreach ($bm['svc_refs'] as $ref) {
                $bankBySvc[$bm['date'].'|'.$bm['paise'].'|'.$ref][] = $bm;
            }
        }
        foreach ($bankVendorErp as $k => $eList) {
            if (count($eList) < 2) {
                continue;
            }
            $bList = $bankBySvc[$k] ?? [];
            if (count($bList) !== 1) {
                continue;
            }
            $net = 0;
            foreach ($eList as $em) {
                $net += ($em['dir'] === 'DR' ? 1 : -1) * $em['paise'];
            }
            $bm = $bList[0];
            $bSigned = ($bm['dir'] === 'DR' ? 1 : -1) * $bm['paise'];
            if ($net !== 0 && $net === $bSigned && ! $this->hasAnyErpTypedRefConflict($eList, $bm)) {
                $this->propose(
                    array_unique(array_column($eList, 'id')),
                    [$bm['id']],
                    $this->prefixRule('bank_service_reclass'),
                    $erp,
                    $bank,
                    $bridge,
                    $er
                );
            }
        }
    }

    protected function runOrderedNetVendorBatches(Collection $erp, Collection $bank, array $bridge, array $period, int $windowDays, array &$er, array &$br): void
    {
        $byBankDirAmt = [];
        foreach ($bank as $b) {
            if (isset($this->claimedBank[$b->id]) || isset($this->blockedBankReasons[$b->id])) {
                continue;
            }
            $bm = $this->bankMeta[$b->id];
            $byBankDirAmt[$bm['dir'].'|'.$bm['paise']][] = $bm;
        }

        // Priority 1: Exact (date, canonical_party, non-empty reference) -> fixes Aradhana, R Singh, Shefali & IOCL/NRL check batches
        $p1 = [];
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id])) {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if ($em['party'] === '' || $em['ref'] === '' || $em['ref'] === '-') {
                continue;
            }
            $p1[$em['date'].'|'.$em['party'].'|'.$em['ref']][] = $em;
        }
        $this->allocateNetGroups($p1, $byBankDirAmt, $erp, $bank, $bridge, $er, $windowDays);
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        // Priority 2: (date, canonical_party) on remainder -> fixes Envision Exim, single-day net vendor groups, EIL job+GST
        $p2 = [];
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id])) {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if ($em['party'] === '') {
                continue;
            }
            $p2[$em['date'].'|'.$em['party']][] = $em;
        }
        $this->allocateNetGroups($p2, $byBankDirAmt, $erp, $bank, $bridge, $er, $windowDays);
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        // Priority 3: Cross-date EMP (`^\d{4,8}[-\s]`) clusters up to <= 15 days -> fixes Priyanshu, Biswajit Pal, Binod Roy
        $empBuckets = [];
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id])) {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if (! $em['is_emp'] || $em['party'] === '') {
                continue;
            }
            $empBuckets[$em['party']][] = $em;
        }
        $p3 = [];
        foreach ($empBuckets as $partyKey => $list) {
            if (count($list) < 2) {
                continue;
            }
            usort($list, fn ($a, $b) => $a['day'] <=> $b['day']);
            $cluster = [$list[0]];
            for ($i = 1; $i < count($list); $i++) {
                if ($list[$i]['day'] - $cluster[0]['day'] <= 15) {
                    $cluster[] = $list[$i];
                } else {
                    if (count($cluster) >= 2 && count($cluster) <= 12) {
                        $p3[$partyKey.'|'.$cluster[0]['date']] = $cluster;
                    }
                    $cluster = [$list[$i]];
                }
            }
            if (count($cluster) >= 2 && count($cluster) <= 12) {
                $p3[$partyKey.'|'.$cluster[0]['date']] = $cluster;
            }
        }
        $this->allocateNetGroups($p3, $byBankDirAmt, $erp, $bank, $bridge, $er, $windowDays);
        $this->commitTier($erp, $bank, $bridge, $er, $br);
    }

    protected function allocateNetGroups(array $groups, array $byBankDirAmt, Collection $erp, Collection $bank, array $bridge, array $er, int $windowDays): void
    {
        foreach ($groups as $list) {
            $unclaimed = array_values(array_filter($list, fn ($em) => ! isset($this->claimedErp[$em['id']])));
            if (count($unclaimed) < 2 || count($unclaimed) > 15) {
                continue;
            }
            $net = 0;
            $hasFail = false;
            foreach ($unclaimed as $em) {
                if ($em['failed_h2h'] || $em['unpaid_h2h']) {
                    $hasFail = true;
                    break;
                }
                $net += ($em['dir'] === 'DR' ? 1 : -1) * $em['paise'];
            }
            if ($hasFail || $net === 0) {
                continue;
            }
            $dir = $net > 0 ? 'DR' : 'CR';
            $abs = abs($net);
            $cands = [];
            foreach ($byBankDirAmt[$dir.'|'.$abs] ?? [] as $bm) {
                if (isset($this->claimedBank[$bm['id']]) || isset($this->blockedBankReasons[$bm['id']])) {
                    continue;
                }
                $allWithin = true;
                foreach ($unclaimed as $em) {
                    if (abs($bm['day'] - $em['day']) > $windowDays) {
                        $allWithin = false;
                        break;
                    }
                }
                if ($allWithin && ! $this->hasAnyErpTypedRefConflict($unclaimed, $bm) && $this->isVendorHintMatch($unclaimed[0], $bm)) {
                    $cands[] = $bm;
                }
            }
            if (count($cands) === 1) {
                $this->propose(
                    array_column($unclaimed, 'id'),
                    [$cands[0]['id']],
                    $this->prefixRule($unclaimed[0]['is_emp'] ? 'net_payroll_batch' : 'net_vendor_batch'),
                    $erp,
                    $bank,
                    $bridge,
                    $er
                );
            }
        }
    }

    protected function promoteVerifiedLegacyReviews(Collection $erp, Collection $bank, array $bridge, array $period, array $legacyReviews, array $er, array $br): void
    {
        foreach ($legacyReviews as $eid => $rev) {
            if (isset($this->claimedErp[$eid])) {
                continue;
            }
            $em = $this->erpMeta[$eid];
            if ($em['failed_h2h'] || $em['unpaid_h2h']) {
                continue;
            }
            $ev = $rev['match_evidence'] ?? [];
            $ruleName = $rev['match_rule'] ?? '';
            $eIds = $ruleName === 'vendor_batch_sum_review' && ! empty($rev['match_group_id'])
                ? array_values(array_filter(array_keys($legacyReviews), fn ($id) => ($legacyReviews[$id]['match_group_id'] ?? null) === $rev['match_group_id'] && ! isset($this->claimedErp[$id])))
                : [$eid];
            $siblingBlocked = false;
            foreach ($eIds as $siblingId) {
                $sem = $this->erpMeta[$siblingId] ?? null;
                if (! $sem || $sem['failed_h2h'] || $sem['unpaid_h2h']) {
                    $siblingBlocked = true;
                    break;
                }
            }
            if ($siblingBlocked) {
                continue;
            }
            $bIds = $ev['split_statement_line_ids'] ?? ($ev['group_statement_line_ids'] ?? ($rev['matched_statement_line_id'] ? [$rev['matched_statement_line_id']] : []));
            $bIds = array_values(array_unique(array_filter(array_map('intval', $bIds))));
            if (! $eIds || ! $bIds) {
                continue;
            }
            $allClean = true;
            foreach ($bIds as $bid) {
                if (isset($this->claimedBank[$bid]) || isset($this->blockedBankReasons[$bid])) {
                    $allClean = false;
                    break;
                }
            }
            if (! $allClean) {
                continue;
            }
            if (! $this->verifyGroupNetZeroAndProof($eIds, $bIds, $bridge)) {
                continue;
            }
            $mapped = match ($ruleName) {
                'vendor_batch_sum_review' => 'net_vendor_batch',
                'equal_amount_party_review' => 'equal_count_group',
                'delayed_clearing_review' => 'delayed_identity',
                default => null,
            };
            if ($mapped !== null) {
                $this->propose($eIds, $bIds, $this->prefixRule($mapped), $erp, $bank, $bridge, $er);
            }
        }
    }

    protected function verifyGroupNetZeroAndProof(array $eIds, array $bIds, array $bridge): bool
    {
        $eSum = 0;
        $bSum = 0;
        foreach ($eIds as $eid) {
            if (! isset($this->erpMeta[$eid])) {
                return false;
            }
            $em = $this->erpMeta[$eid];
            $eSum += ($em['dir'] === 'DR' ? 1 : -1) * $em['paise'];
        }
        foreach ($bIds as $bid) {
            if (! isset($this->bankMeta[$bid])) {
                return false;
            }
            $bm = $this->bankMeta[$bid];
            $bSum += ($bm['dir'] === 'DR' ? 1 : -1) * $bm['paise'];
        }
        if ($eSum === 0 || $eSum !== $bSum) {
            return false;
        }
        $firstE = $this->erpMeta[$eIds[0]];
        $groupEmList = array_map(fn ($id) => $this->erpMeta[$id], $eIds);
        foreach ($bIds as $bid) {
            if ($this->hasAnyErpTypedRefConflict($groupEmList, $this->bankMeta[$bid])) {
                return false;
            }
            if (! $this->isVendorHintMatch($firstE, $this->bankMeta[$bid]) && ! $this->isPurposeOrPartySplitEligible($firstE, $this->bankMeta[$bid])) {
                return false;
            }
        }

        return true;
    }

    protected function runExactUniqueSplits(Collection $erp, Collection $bank, array $bridge, array $period, int $splitWindow, array $er, array $br): void
    {
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        $unclaimedBank = $bank->filter(fn ($b) => ! isset($this->claimedBank[$b->id]) && ! isset($this->blockedBankReasons[$b->id]));

        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            if ($em['failed_h2h'] || $em['unpaid_h2h'] || $em['paise'] <= 0) {
                continue;
            }
            $pool = [];
            foreach ($unclaimedBank as $b) {
                $bm = $this->bankMeta[$b->id];
                if ($bm['dir'] !== $em['dir'] || abs($bm['day'] - $em['day']) > $splitWindow || $bm['paise'] >= $em['paise']) {
                    continue;
                }
                if (! $this->hasErpTypedRefConflict($em, $bm) && $this->isPurposeOrPartySplitEligible($em, $bm)) {
                    $pool[] = $bm;
                }
            }
            if (count($pool) < 2) {
                continue;
            }

            // When rounding tolerance is active, an exact subset AND another tolerance-band subset compete and must fail closed.
            $tolAmb = $this->amountTolerance > 0 && count($pool) <= 24
                && $this->uniqueToleranceSubset($pool, $em['paise'], $this->amountTolerance, 10) === 'AMBIGUOUS';
            if ($tolAmb) {
                $this->holdReasons[$e->id] = 'ambiguous_split';
                continue;
            }

            // 1. Check O(N) exact complete same-day bucket (if unique ERP in window matches entire day's sum)
            $dayLines = array_values(array_filter($pool, fn ($bm) => $bm['day'] === $em['day']));
            if (count($dayLines) >= 2 && array_sum(array_column($dayLines, 'paise')) === $em['paise']) {
                $sameWindowErp = $unclaimedErp->filter(function ($oe) use ($em, $splitWindow) {
                    $oem = $this->erpMeta[$oe->id];

                    return $oem['id'] !== $em['id'] && $oem['dir'] === $em['dir']
                        && abs($oem['day'] - $em['day']) <= $splitWindow
                        && $oem['party'] === $em['party'];
                })->count();
                if ($sameWindowErp === 0) {
                    $this->propose([$e->id], array_column($dayLines, 'id'), $this->prefixRule('unique_split'), $erp, $bank, $bridge, $er);
                    continue;
                }
            }

            // 2. O(N) fast unique 2-sum check
            $twoSum = $this->uniqueTwoSum($pool, $em['paise']);
            if ($twoSum === 'AMBIGUOUS') {
                $this->holdReasons[$e->id] = 'ambiguous_split';
                continue;
            }
            if (is_array($twoSum)) {
                $this->propose([$e->id], $twoSum, $this->prefixRule('unique_split'), $erp, $bank, $bridge, $er);
                continue;
            }

            // 3. Suffix-pruned bounded subset sum up to 24 items
            usort($pool, fn ($a, $b) => $b['paise'] <=> $a['paise'] ?: $a['id'] <=> $b['id']);
            if (count($pool) > 24) {
                // Keep largest candidates first if pool exceeds 24, or check if whole pool sums to target
                if (array_sum(array_column($pool, 'paise')) === $em['paise']) {
                    $this->propose([$e->id], array_column($pool, 'id'), $this->prefixRule('unique_split'), $erp, $bank, $bridge, $er);
                } else {
                    $this->holdReasons[$e->id] = 'ambiguous_split';
                }
                continue;
            }
            $subset = $this->uniqueSubsetSearch($pool, $em['paise'], 10);
            if ($subset === 'AMBIGUOUS') {
                $this->holdReasons[$e->id] = 'ambiguous_split';
            } elseif (is_array($subset) && count($subset) >= 2) {
                $this->propose([$e->id], $subset, $this->prefixRule('unique_split'), $erp, $bank, $bridge, $er);
            }
        }
    }

    /** @return array<int>|string|null */
    protected function uniqueTwoSum(array $pool, int $target): array|string|null
    {
        $seen = [];
        $hits = [];
        foreach ($pool as $bm) {
            $need = $target - $bm['paise'];
            if (isset($seen[$need])) {
                foreach ($seen[$need] as $prevId) {
                    $pair = [$prevId, $bm['id']];
                    sort($pair);
                    $hits[implode(',', $pair)] = $pair;
                    if (count($hits) > 1) {
                        return 'AMBIGUOUS';
                    }
                }
            }
            $seen[$bm['paise']][] = $bm['id'];
        }

        return count($hits) === 1 ? reset($hits) : null;
    }

    /** @return array<int>|string|null */
    protected function uniqueSubsetSearch(array $items, int $target, int $maxSize): array|string|null
    {
        $n = count($items);
        $suffix = array_fill(0, $n + 1, 0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $suffix[$i] = $suffix[$i + 1] + $items[$i]['paise'];
        }
        $solutions = [];
        $steps = 0;
        $dfs = function (int $idx, int $rem, array $picked) use (&$dfs, $items, $n, $suffix, $maxSize, &$solutions, &$steps): void {
            if (count($solutions) >= 2 || $steps++ > 8000) {
                return;
            }
            if ($rem === 0) {
                if (count($picked) >= 2) {
                    $solutions[] = $picked;
                }

                return;
            }
            if ($idx >= $n || $rem < 0 || $rem > $suffix[$idx] || count($picked) >= $maxSize) {
                return;
            }
            $item = $items[$idx];
            if ($item['paise'] <= $rem) {
                $picked[] = $item['id'];
                $dfs($idx + 1, $rem - $item['paise'], $picked);
                array_pop($picked);
            }
            if (count($solutions) < 2) {
                $dfs($idx + 1, $rem, $picked);
            }
        };
        $dfs(0, $target, []);
        if ($steps > 8000 || count($solutions) >= 2) {
            return 'AMBIGUOUS';
        }

        return count($solutions) === 1 ? $solutions[0] : null;
    }

    protected function runToleranceFallback(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array &$er, array &$br): void
    {
        if ($this->amountTolerance <= 0) {
            return;
        }
        $byBucket = [];
        foreach ($bank as $b) {
            if (isset($this->claimedBank[$b->id]) || isset($this->blockedBankReasons[$b->id])) {
                continue;
            }
            $bm = $this->bankMeta[$b->id];
            $bucket = intdiv($bm['paise'], max(1, $this->amountTolerance));
            $byBucket[$bm['dir']][$bucket][] = $bm;
        }

        // Step A: Unique 1:1 pairs within authorized rounding tolerance
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id])) {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if ($em['failed_h2h'] || $em['unpaid_h2h']) {
                continue;
            }
            $bucket = intdiv($em['paise'], max(1, $this->amountTolerance));
            $cands = [];
            for ($i = $bucket - 1; $i <= $bucket + 1; $i++) {
                foreach ($byBucket[$em['dir']][$i] ?? [] as $bm) {
                    $days = abs($bm['day'] - $em['day']);
                    if ($days > $tolerance) {
                        continue;
                    }
                    $delta = abs($bm['paise'] - $em['paise']);
                    if ($delta === 0 || $delta > $this->amountTolerance) {
                        continue;
                    }
                    if ($this->hasErpTypedRefConflict($em, $bm)) {
                        continue;
                    }
                    if ($this->evaluatePairIdentity($em, $bm, $bridge, $days, false) !== null || $this->sharesBankServiceRef($em, $bm)) {
                        $cands[] = $bm;
                    }
                }
            }
            if (count($cands) === 1) {
                $this->propose([$e->id], [$cands[0]['id']], $this->prefixRule('reference_amount_tolerance'), $erp, $bank, $bridge, $er);
            } elseif (count($cands) > 1) {
                $this->holdReasons[$e->id] = 'ambiguous_candidates';
            }
        }
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        // Step B: Unique N:1 net vendor batches within authorized rounding tolerance
        $groups = [];
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id])) {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if ($em['party'] === '' || $em['failed_h2h'] || $em['unpaid_h2h']) {
                continue;
            }
            $groups[$em['date'].'|'.$em['party']][] = $em;
        }
        $unclaimedBanks = [];
        foreach ($bank as $b) {
            if (! isset($this->claimedBank[$b->id]) && ! isset($this->blockedBankReasons[$b->id])) {
                $unclaimedBanks[] = $this->bankMeta[$b->id];
            }
        }
        foreach ($groups as $list) {
            if (count($list) < 2) {
                continue;
            }
            $net = 0;
            foreach ($list as $em) {
                $net += ($em['dir'] === 'DR' ? 1 : -1) * $em['paise'];
            }
            if ($net === 0) {
                continue;
            }
            $dir = $net > 0 ? 'DR' : 'CR';
            $abs = abs($net);
            $cands = [];
            foreach ($unclaimedBanks as $bm) {
                if ($bm['dir'] !== $dir || abs($bm['paise'] - $abs) > $this->amountTolerance) {
                    continue;
                }
                $allWithin = true;
                foreach ($list as $em) {
                    if (abs($bm['day'] - $em['day']) > $tolerance) {
                        $allWithin = false;
                        break;
                    }
                }
                if ($allWithin && ! $this->hasAnyErpTypedRefConflict($list, $bm) && $this->isVendorHintMatch($list[0], $bm)) {
                    $cands[] = $bm;
                }
            }
            if (count($cands) === 1 && $cands[0]['paise'] !== $abs) {
                $this->propose(array_column($list, 'id'), [$cands[0]['id']], $this->prefixRule('reference_amount_tolerance'), $erp, $bank, $bridge, $er);
            }
        }
        $this->commitTier($erp, $bank, $bridge, $er, $br);

        // Step C: Unique 1:N split subsets within authorized rounding tolerance
        foreach ($erp as $e) {
            if (isset($this->claimedErp[$e->id]) || ($this->holdReasons[$e->id] ?? null) === 'ambiguous_split') {
                continue;
            }
            $em = $this->erpMeta[$e->id];
            if ($em['failed_h2h'] || $em['unpaid_h2h']) {
                continue;
            }
            $splitPool = [];
            foreach ($bank as $b) {
                if (isset($this->claimedBank[$b->id]) || isset($this->blockedBankReasons[$b->id])) {
                    continue;
                }
                $bm = $this->bankMeta[$b->id];
                if ($bm['dir'] !== $em['dir'] || abs($bm['day'] - $em['day']) > max($tolerance, 5) || $bm['paise'] >= $em['paise'] + $this->amountTolerance) {
                    continue;
                }
                if (! $this->hasErpTypedRefConflict($em, $bm) && $this->isPurposeOrPartySplitEligible($em, $bm)) {
                    $splitPool[] = $bm;
                }
            }
            if (count($splitPool) >= 2 && count($splitPool) <= 16) {
                $tolSubset = $this->uniqueToleranceSubset($splitPool, $em['paise'], $this->amountTolerance, 6);
                if ($tolSubset === 'AMBIGUOUS') {
                    $this->holdReasons[$e->id] = 'ambiguous_split';
                } elseif (is_array($tolSubset) && count($tolSubset) >= 2) {
                    $this->propose([$e->id], $tolSubset, $this->prefixRule('reference_amount_tolerance'), $erp, $bank, $bridge, $er);
                }
            }
        }
        $this->commitTier($erp, $bank, $bridge, $er, $br);
    }

    /** @return array<int>|string|null */
    protected function uniqueToleranceSubset(array $items, int $target, int $limit, int $maxSize): array|string|null
    {
        usort($items, fn ($a, $b) => $b['paise'] <=> $a['paise'] ?: $a['id'] <=> $b['id']);
        $n = count($items);
        $suffix = array_fill(0, $n + 1, 0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $suffix[$i] = $suffix[$i + 1] + $items[$i]['paise'];
        }
        $solutions = [];
        $steps = 0;
        $dfs = function (int $idx, int $sum, array $picked) use (&$dfs, $items, $n, $suffix, $target, $limit, $maxSize, &$solutions, &$steps): void {
            if (count($solutions) >= 2 || $steps++ > 6000) {
                return;
            }
            if (count($picked) >= 2 && abs($sum - $target) <= $limit) {
                $solutions[] = $picked;
            }
            if ($idx >= $n || $sum > $target + $limit || $sum + $suffix[$idx] < $target - $limit || count($picked) >= $maxSize) {
                return;
            }
            $picked[] = $items[$idx]['id'];
            $dfs($idx + 1, $sum + $items[$idx]['paise'], $picked);
            array_pop($picked);
            if (count($solutions) < 2) {
                $dfs($idx + 1, $sum, $picked);
            }
        };
        $dfs(0, 0, []);
        if ($steps > 6000 || count($solutions) >= 2) {
            return 'AMBIGUOUS';
        }

        return count($solutions) === 1 ? $solutions[0] : null;
    }

    protected function sharesBankServiceRef(array $em, array $bm): bool
    {
        return (bool) array_intersect($em['svc_refs'], $bm['svc_refs']);
    }

    protected function propose(array $eIds, array $bIds, string $rule, Collection $erp, Collection $bank, array $bridge, array $er, array $extra = []): void
    {
        if (! $eIds || ! $bIds) {
            return;
        }
        $eSum = 0;
        $bSum = 0;
        foreach ($eIds as $id) {
            if (isset($this->claimedErp[$id])) {
                return;
            }
            $em = $this->erpMeta[$id];
            $eSum += ($em['dir'] === 'DR' ? 1 : -1) * $em['paise'];
        }
        foreach ($bIds as $id) {
            if (isset($this->claimedBank[$id]) || isset($this->blockedBankReasons[$id])) {
                return;
            }
            $bm = $this->bankMeta[$id];
            $bSum += ($bm['dir'] === 'DR' ? 1 : -1) * $bm['paise'];
        }
        if ($eSum === 0 || $bSum === 0) {
            return;
        }
        $delta = $bSum - $eSum;
        if (abs($delta) > $this->amountTolerance) {
            return;
        }

        $pIds = [];
        foreach ($eIds as $eid) {
            $pid = $bridge['entries'][$eid]['payment_id'] ?? null;
            if ($pid) {
                $pIds[] = (int) $pid;
            }
        }
        $this->proposals[] = [
            'erp_ids' => array_values(array_unique(array_map('intval', $eIds))),
            'bank_ids' => array_values(array_unique(array_map('intval', $bIds))),
            'payment_ids' => array_values(array_unique($pIds)),
            'rule' => $rule,
            'delta' => $delta,
            'extra' => $extra,
        ];
    }

    /** Enforce strict global reciprocal uniqueness inside the current tier before claiming IDs. */
    protected function commitTier(Collection $erp, Collection $bank, array $bridge, array &$er, array &$br): void
    {
        if (! $this->proposals) {
            return;
        }
        $eu = [];
        $bu = [];
        $pu = [];
        foreach ($this->proposals as $idx => $p) {
            foreach ($p['erp_ids'] as $id) {
                $eu[$id][] = $idx;
            }
            foreach ($p['bank_ids'] as $id) {
                $bu[$id][] = $idx;
            }
            foreach ($p['payment_ids'] as $id) {
                $pu[$id][] = $idx;
            }
        }

        $roundingApplied = 0;
        $roundingNet = 0;
        $roundingAbs = 0;
        foreach ($this->proposals as $idx => $p) {
            $ok = true;
            foreach ($p['erp_ids'] as $id) {
                if (isset($this->claimedErp[$id]) || count($eu[$id] ?? []) !== 1) {
                    $ok = false;
                    $this->holdReasons[$id] = 'ambiguous_candidates';
                }
            }
            foreach ($p['bank_ids'] as $id) {
                if (isset($this->claimedBank[$id]) || count($bu[$id] ?? []) !== 1) {
                    $ok = false;
                }
            }
            foreach ($p['payment_ids'] as $id) {
                if (isset($this->claimedPay[$id]) || count($pu[$id] ?? []) !== 1) {
                    $ok = false;
                }
            }
            if (! $ok) {
                continue;
            }

            $isBatch = count($p['erp_ids']) > 1 || count($p['bank_ids']) > 1;
            $status = $isBatch ? 'batch_matched' : 'matched';
            $groupId = $isBatch ? (string) Str::uuid() : null;
            $rule = $p['rule'];
            $delta = $p['delta'];
            $note = 'Auto-reconciled: '.$rule.'. Exact account, paise, date window and reciprocal allocation verified.';
            if ($delta !== 0) {
                $note .= ' Authorized rounding adjustment '.BankStatementParser::decimal($delta).'.';
            }

            foreach ($p['erp_ids'] as $pos => $eid) {
                $this->claimedErp[$eid] = true;
                $em = $this->erpMeta[$eid];
                $baseEv = [
                    'explanation' => static::reasonLabel($rule),
                    'erp_entry_ids' => $p['erp_ids'],
                    'group_statement_line_ids' => $p['bank_ids'],
                    'candidate_bank_line_id' => $p['bank_ids'][0],
                    'individual_allocation_known' => count($p['erp_ids']) === 1 && count($p['bank_ids']) === 1,
                    'rounding_adjustment_paise' => $delta,
                    'rounding_group_leader' => $pos === 0 && $delta !== 0,
                ] + ($em['h2h'] ? ['payment_bridge' => $em['h2h']] : []) + ($p['extra'] ?? []);
                $er[$eid] = [
                    'brs_status' => $status,
                    'matched_statement_line_id' => $p['bank_ids'][0],
                    'match_group_id' => $groupId,
                    'match_rule' => $rule,
                    'discrepancy_type' => null,
                    'match_evidence' => $baseEv,
                    'resolution_status' => 'approved',
                    'review_note' => $note,
                ];
            }
            foreach ($p['bank_ids'] as $pos => $bid) {
                $this->claimedBank[$bid] = true;
                $br[$bid] = [
                    'brs_status' => $status,
                    'erp_cash_book_entry_id' => $p['erp_ids'][0],
                    'erp_entry_ids' => $p['erp_ids'],
                    'variance_amount' => $pos === 0 ? BankStatementParser::decimal($delta) : '0.00',
                    'match_rule' => $rule,
                    'discrepancy_note' => $note,
                    'resolution_status' => 'approved',
                    'review_note' => null,
                    'evidence' => json_encode(['explanation' => static::reasonLabel($rule), 'matched_rule' => $rule], JSON_THROW_ON_ERROR),
                ];
            }
            foreach ($p['payment_ids'] as $pid) {
                $this->claimedPay[$pid] = true;
            }
            $this->ruleCounts[$rule] = ($this->ruleCounts[$rule] ?? 0) + count($p['erp_ids']);
            if ($delta !== 0) {
                $roundingApplied++;
                $roundingNet += $delta;
                $roundingAbs += abs($delta);
            }
        }
        $this->proposals = [];
        // Accumulate rounding counters safely into $this->ruleCounts['_rounding_*']
        $this->ruleCounts['_rnd_cnt'] = ($this->ruleCounts['_rnd_cnt'] ?? 0) + $roundingApplied;
        $this->ruleCounts['_rnd_net'] = ($this->ruleCounts['_rnd_net'] ?? 0) + $roundingNet;
        $this->ruleCounts['_rnd_abs'] = ($this->ruleCounts['_rnd_abs'] ?? 0) + $roundingAbs;
    }

    protected function finalizeUnresolvedStates(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array &$er, array &$br): array
    {
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        $unclaimedBank = $bank->filter(fn ($b) => ! isset($this->claimedBank[$b->id]));
        $byAmt = [];
        foreach ($unclaimedBank as $b) {
            $bm = $this->bankMeta[$b->id];
            $byAmt[$bm['dir']][$bm['paise']][] = $bm;
        }
        // Index internal ERP zero-net contra pairs (same date + paise + opposite dir + vendor)
        $erpContraByKey = [];
        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            $erpContraByKey[$em['date'].'|'.$em['paise'].'|'.$em['party']][$em['dir']][] = $em;
        }

        $excCounts = [];
        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            $cur = $er[$e->id] ?? [];
            $existingCand = $cur['matched_statement_line_id'] ?? null;
            $candIds = $existingCand && ! isset($this->claimedBank[$existingCand]) ? [(int) $existingCand] : [];
            $suggRule = $cur['match_rule'] ?? null;
            $suggReason = null;

            $reason = $this->holds[$e->id] ?? ($this->holdReasons[$e->id] ?? null);
            $sameAmtCands = array_values(array_filter(
                $byAmt[$em['dir']][$em['paise']] ?? [],
                fn ($bm) => abs($bm['day'] - $em['day']) <= max($tolerance, 15)
            ));

            if ($reason === null) {
                if ($em['failed_h2h'] || $em['unpaid_h2h']) {
                    $reason = 'h2h_rejection_conflict';
                } elseif (! $sameAmtCands) {
                    // Check wrong direction or amount mismatch
                    $opp = array_filter($byAmt[$em['dir'] === 'DR' ? 'CR' : 'DR'][$em['paise']] ?? [], fn ($bm) => abs($bm['day'] - $em['day']) <= $tolerance);
                    $reason = $opp ? 'direction_mismatch' : 'no_bank_counterpart';
                } elseif (count($sameAmtCands) === 1 && isset($this->blockedBankReasons[$sameAmtCands[0]['id']])) {
                    $reason = 'source_balance_break';
                } elseif (count($sameAmtCands) > 1) {
                    $primarySameAmt = array_values(array_filter($sameAmtCands, fn ($bm) => abs($bm['day'] - $em['day']) <= $tolerance));
                    $reason = count($primarySameAmt) > 1 ? 'ambiguous_candidates' : 'insufficient_identity';
                } else {
                    $reason = 'insufficient_identity';
                }
            }

            // Build clean 1:1 / 1:N suggested candidates for Side-by-Side Manual Match UI
            if (! $candIds && $reason !== 'h2h_rejection_conflict' && $reason !== 'source_balance_break') {
                $primarySame = array_values(array_filter(
                    $sameAmtCands,
                    fn ($bm) => ! isset($this->blockedBankReasons[$bm['id']]) && abs($bm['day'] - $em['day']) <= $tolerance
                ));
                if (count($primarySame) === 1) {
                    $candIds = [$primarySame[0]['id']];
                    $suggRule = $this->prefixRule('clearing_gl_suggestion');
                    $suggReason = 'Unique same-window signed paise counterpart (Row #'.$primarySame[0]['source_row'].'); verify narration/advice before confirming.';
                } else {
                    $splitSug = $this->suggestUnclaimedSplit($em, $unclaimedBank, $tolerance);
                    if ($splitSug) {
                        $candIds = $splitSug['bank_ids'];
                        $suggRule = $this->prefixRule($splitSug['rule']);
                        $suggReason = $splitSug['reason'];
                    }
                }
            }
            $contraPeerId = null;
            if ($reason === 'no_bank_counterpart') {
                $contra = $erpContraByKey[$em['date'].'|'.$em['paise'].'|'.$em['party']] ?? [];
                $oppList = $contra[$em['dir'] === 'DR' ? 'CR' : 'DR'] ?? [];
                if (count($oppList) === 1 && count($contra[$em['dir']] ?? []) === 1) {
                    $contraPeerId = $oppList[0]['id'];
                    $suggReason = 'Offsets ERP contra row #'.$oppList[0]['row']->source_row.' (net ₹0.00, no bank line).';
                }
            }

            $ev = array_replace(is_array($cur['match_evidence'] ?? null) ? $cur['match_evidence'] : [], [
                'explanation' => $suggReason ?? static::reasonLabel($reason),
                'candidate_bank_line_id' => $candIds[0] ?? null,
                'candidate_bank_line_ids' => $candIds,
                'suggested_erp_contra_id' => $contraPeerId,
            ]);
            $er[$e->id] = [
                'brs_status' => 'manual_action',
                'matched_statement_line_id' => $candIds[0] ?? null,
                'match_group_id' => null,
                'match_rule' => $suggRule,
                'discrepancy_type' => $reason,
                'match_evidence' => $ev,
                'resolution_status' => 'open',
                'review_note' => $suggReason ?? ($cur['review_note'] ?? null),
            ];
            $excCounts[$reason] = ($excCounts[$reason] ?? 0) + 1;
        }

        // Convert any remaining non-finalized bank 'review' lines cleanly into 'manual_action'
        foreach ($unclaimedBank as $b) {
            if (($br[$b->id]['brs_status'] ?? '') === 'review') {
                $br[$b->id]['brs_status'] = 'manual_action';
            }
        }

        $cnt = (int) ($this->ruleCounts['_rnd_cnt'] ?? 0);
        $net = (int) ($this->ruleCounts['_rnd_net'] ?? 0);
        $abs = (int) ($this->ruleCounts['_rnd_abs'] ?? 0);
        unset($this->ruleCounts['_rnd_cnt'], $this->ruleCounts['_rnd_net'], $this->ruleCounts['_rnd_abs']);

        return [
            'version' => 2,
            'mode' => $this->modeName(),
            'rules' => $this->ruleCounts,
            'erp_exception_reasons' => $excCounts,
            'rounding' => [
                'limit' => $this->toleranceText,
                'group_count' => $cnt,
                'net' => BankStatementParser::decimal($net),
                'absolute' => BankStatementParser::decimal($abs),
            ],
        ];
    }

    /** Override in bank policy subclasses to suggest unclaimed 1:N split tranches without auto-finalizing. */
    protected function suggestUnclaimedSplit(array $em, Collection $unclaimedBank, int $tolerance): ?array
    {
        return null;
    }

    protected function prefixRule(string $base): string
    {
        return str_starts_with($base, $this->rulePrefix()) ? $base : $this->rulePrefix().$base;
    }

    protected function setHold(int $erpId, string $reason, string $detail): void
    {
        $this->holds[$erpId] = $reason;
    }

    protected function employeeVariants(string $vendorRaw): array
    {
        $clean = strtoupper(trim(preg_replace('/^\d{4,8}[-\s]+/', '', $vendorRaw)));
        $tokens = preg_split('/[^A-Z]+/', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($tokens) < 2) {
            return [];
        }
        $first = $tokens[0];
        $last = end($tokens);
        $mid = count($tokens) > 2 ? implode('', array_slice($tokens, 1, -1)) : '';
        $variants = [
            $first.$mid.$last,
            $first.$last,
            $first.str_replace(['KUMAR', 'CHANDRA'], ['KR', 'CH'], $mid).$last,
            $first.str_replace(['KR', 'CH'], ['KUMAR', 'CHANDRA'], $mid).$last,
        ];
        if (strlen($mid) >= 1) {
            $variants[] = $first.$mid[0].$last;
        }
        $variants = array_values(array_unique(array_filter($variants, fn ($v) => strlen($v) >= 6)));

        return $variants;
    }

    /** @return array{utrs: array<string>, cms: array<string>} */
    protected function h2hTypedKeys(array $h2h): array
    {
        $utrs = [];
        $cms = [];
        foreach ($h2h['keys'] ?? [] as $k => $meta) {
            if (is_array($meta)) {
                $type = strtoupper((string) ($meta['type'] ?? ''));
                $val = strtoupper((string) ($meta['value'] ?? ''));
                if ($type === 'UTR' && $val !== '') {
                    $utrs[] = $val;
                } elseif ($type === 'CMS' && $val !== '') {
                    $cms[] = ltrim($val, '0') ?: $val;
                }
            }
            if (is_string($k)) {
                if (str_starts_with($k, 'TYPED:UTR:') || str_starts_with($k, 'UTR:')) {
                    $u = strtoupper(str_starts_with($k, 'TYPED:') ? substr($k, 10) : substr($k, 4));
                    if ($u !== '') {
                        $utrs[] = $u;
                    }
                } elseif (str_starts_with($k, 'PAD:') || str_starts_with($k, 'CMS_PAD:')) {
                    $c = strtoupper(str_starts_with($k, 'PAD:') ? substr($k, 4) : substr($k, 8));
                    if ($c !== '') {
                        $cms[] = ltrim($c, '0') ?: $c;
                    }
                }
            }
        }

        return [
            'utrs' => array_values(array_unique($utrs)),
            'cms' => array_values(array_unique($cms)),
        ];
    }

    protected function hasAnyErpTypedRefConflict(array $emList, array $bm): bool
    {
        foreach ($emList as $em) {
            if ($this->hasErpTypedRefConflict($em, $bm)) {
                return true;
            }
        }

        return false;
    }

    protected function hasErpTypedRefConflict(array $em, array $bm): bool
    {
        $eUtrs = [];
        $eCms = [];
        foreach (StatementReferences::extract($em['ref'].' '.$em['inv']) as $ref) {
            $type = $ref['type'] ?? '';
            $val = strtoupper((string) ($ref['value'] ?? ''));
            if ($val === '') {
                continue;
            }
            if ($type === 'UTR') {
                $eUtrs[] = $val;
            } elseif ($type === 'CMS') {
                $eCms[] = ltrim($val, '0') ?: $val;
            }
        }
        if ($eUtrs && $bm['utrs'] && ! array_intersect($eUtrs, $bm['utrs'])) {
            return true;
        }
        if ($eCms && $bm['cms'] && ! array_intersect($eCms, $bm['cms'])) {
            return true;
        }

        return false;
    }

    protected function strictBeneficiaryAgrees(array $em, array $bm, array $h2h): bool
    {
        if (! empty($h2h['invoice_verified'])) {
            return true;
        }
        $ben = (string) ($h2h['beneficiary_name'] ?? '');
        if ($ben === '') {
            return false;
        }
        $erpParty = static::party($em['vendor_upper']);
        $benParty = static::party($ben);

        return $erpParty !== '' && $benParty !== '' && $erpParty === $benParty;
    }

    protected function nameEvidence(string $erpPartyOrRaw, array $bm, bool $isPayroll = false, array $empVariants = []): ?string
    {
        $party = static::party($erpPartyOrRaw);
        $partyAlnum = str_replace(' ', '', $party);
        $bankAlnum = $bm['raw_alnum'];
        $bankParty = $bm['nar_party'];
        $txParty = $bm['tx_party'];

        if ($party !== '' && ($party === $bankParty || ($txParty !== '' && $party === $txParty))) {
            return 'exact_party';
        }
        $bankPartyAlnum = str_replace(' ', '', $bankParty);
        $txPartyAlnum = str_replace(' ', '', $txParty);
        if ($partyAlnum !== '' && strlen($partyAlnum) >= 6 && ($partyAlnum === $bankPartyAlnum || ($txPartyAlnum !== '' && $partyAlnum === $txPartyAlnum))) {
            return 'exact_party';
        }
        if ($partyAlnum !== '' && strlen($partyAlnum) >= 12 && str_contains($bankAlnum, $partyAlnum)) {
            return 'exact_party';
        }
        if ($party !== '' && strlen($partyAlnum) >= 6 && preg_match('/(?:^|[^A-Z0-9])'.preg_quote($party, '/').'(?:[^A-Z0-9]|$)/', $bm['nar'].' '.$bm['tx_party']) === 1) {
            return 'exact_party';
        }
        // Legal permutations strictly on corporate legal entities
        if (preg_match('/\b(?:LTD|PVT|CO|CORP|LLP|INC)\b/', $party)) {
            $legalErp = preg_replace('/\bAND\b/', '', $party);
            $rawNoParenStrip = strtoupper(str_replace(['(', ')'], ' ', $erpPartyOrRaw));
            $rawNoParenStrip = preg_replace('/\bAND\b/', ' ', preg_replace('/[^A-Z0-9\s]/', ' ', $rawNoParenStrip));
            $rawNoParenStrip = preg_replace('/\s+/', ' ', trim((string) $rawNoParenStrip));
            $legalForms = [
                str_replace(' ', '', $legalErp),
                str_replace(' ', '', preg_replace(['/\bPVT\b/', '/\bLTD\b/'], ['PRIVATE', 'LIMITED'], $legalErp)),
                str_replace(' ', '', preg_replace(['/\bCO\b/', '/\bPVT\b/', '/\bLTD\b/'], ['COMPANY', 'PRIVATE', 'LIMITED'], $legalErp)),
                preg_replace('/CO(?:INDIA|I)(?=LTD|$)/', 'CO', str_replace(' ', '', $legalErp)),
                preg_replace('/CO(?:INDIA|I)?LTD$/', 'COLTD', str_replace(' ', '', $legalErp)),
                str_replace(' ', '', preg_replace('/\bINDIA\b/', 'I', $legalErp)),
            ];
            if ($rawNoParenStrip !== '') {
                $legalForms[] = str_replace(' ', '', $rawNoParenStrip);
                $legalForms[] = str_replace(' ', '', preg_replace('/\bCO\b/', 'COMPANY', $rawNoParenStrip));
                $legalForms[] = str_replace(' ', '', preg_replace(['/\bCO\b/', '/\bPVT\b/', '/\bLTD\b/'], ['COMPANY', 'PRIVATE', 'LIMITED'], $rawNoParenStrip));
                $legalForms[] = str_replace(' ', '', preg_replace(['/\bCO\b/', '/\bINDIA\b/', '/\bLTD\b/'], ['COMPANY', 'I', 'LIMITED'], $rawNoParenStrip));
                $legalForms[] = str_replace(' ', '', preg_replace(['/\bCO\b/', '/\bINDIA\b/'], ['COMPANY', 'I'], $rawNoParenStrip));
            }
            $legalForms = array_values(array_unique(array_filter($legalForms, fn ($v) => strlen($v) >= 8)));
            foreach ($legalForms as $v) {
                if (str_contains($bankAlnum, $v)) {
                    return 'legal_name';
                }
            }
            // Truncated legal-expanded prefix >= 14 alnum chars (e.g., "BRIDGE & ROOF COMPANY (I")
            $segs = array_merge(
                preg_split('/[\/\*:-]+/', $bm['nar']) ?: [],
                $bm['tx_id'] !== '' ? (preg_split('/[\/\*:-]+/', $bm['tx_id']) ?: []) : []
            );
            foreach ($segs as $seg) {
                $segClean = preg_replace('/^(?:RD\s+[0-9]+\s+|(?:TRANSFER|TRF)\s+TO\s+(?:FD\/RD\s+)?[0-9]+\s+)/i', '', trim($seg));
                $segAlnum = static::alnumUpper(preg_replace('/\bAND\b/', '', strtoupper((string) $segClean)));
                if (strlen($segAlnum) >= 14) {
                    foreach ($legalForms as $lf) {
                        if (str_starts_with($lf, $segAlnum)) {
                            return 'legal_name';
                        }
                    }
                }
            }
        }
        // Scoped truncated party prefix >= 14 alnum chars (or segment >= 14 matching prefix of $partyAlnum)
        if (strlen($partyAlnum) >= 14) {
            $segs = array_merge(
                preg_split('/[\/\*:-]+/', $bm['nar']) ?: [],
                $bm['tx_id'] !== '' ? (preg_split('/[\/\*:-]+/', $bm['tx_id']) ?: []) : []
            );
            foreach ($segs as $seg) {
                $segClean = preg_replace('/^(?:RD\s+[0-9]+\s+|(?:TRANSFER|TRF)\s+TO\s+(?:FD\/RD\s+)?[0-9]+\s+)/i', '', trim($seg));
                $segAlnum = static::alnumUpper((string) $segClean);
                if (strlen($segAlnum) >= 14 && str_starts_with($partyAlnum, $segAlnum)) {
                    return 'truncated_party';
                }
            }
            $prefix14 = substr($partyAlnum, 0, 14);
            if (str_contains($bankAlnum, $prefix14)) {
                return 'truncated_party';
            }
        }
        if ($isPayroll && $empVariants) {
            foreach ($empVariants as $ev) {
                if (str_contains($bankAlnum, $ev)) {
                    return 'payroll_abbreviation';
                }
            }
        }

        return null;
    }
}
