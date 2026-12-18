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
    private array $partyCache = [];
    private array $legalForms = [];
    private array $primaryErp = [];
    private array $primaryBank = [];
    private array $ambiguousBankOwners = [];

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
            'icici_dtax_daily_pool' => 'Closed same-day Direct Tax (GIB/DTAX) statutory pool conserved exact signed paise.',
            'sbi_bg_commission_family' => 'SBI BG/TS guarantee charge family (commission, GST, SFMS/postage) matched ERP charge by exact guarantee ID.',
            'sbi_invoice_batch_rtgs_cr' => 'SBI multi-voucher same-invoice inter-office CR batch conserved exact paise against unique ICICI-to-SBI RTGS credit (0-1d).',
            'sbi_nrl_pool_account' => 'Numaligarh Refinery identity appears in both the ERP party and bank narration/reference.',
            'sbi_mstc_scrap' => 'SBI MSTC scrap receipt matched ERP scrap disposal voucher.',
            'sbi_bank_service' => 'SBI internal WCDL, liquidity charge, CMP fee, margin or interest matched bank ledger.',
            'cash_deposit', 'icici_cash_deposit', 'sbi_cash_deposit' => 'Same-day cash deposit (CR) matched BY CASH statement credit.',
            'reference_amount_tolerance', 'icici_reference_amount_tolerance', 'sbi_reference_amount_tolerance' => 'Authorized paise rounding tolerance applied against unique counterpart.',
            'sbi_clearing_gl_suggestion' => 'SBI clearing-GL transfer omits beneficiary/sender name; exact counterpart suggested for manual confirmation.',
            'source_balance_break' => 'Bank statement row borders a running-balance break and is blocked from auto-finalization.',
            'h2h_rejection_conflict' => 'Latest H2H response is rejected/unpaid or conflicts with statement settlement evidence.',
            'amount_mismatch' => 'The same CMS or UTR has a different amount outside the authorized tolerance.',
            'date_mismatch' => 'The same CMS or UTR falls outside the permitted clearing window.',
            'direction_mismatch' => 'The corresponding bank movement is in the opposite direction.',
            'candidate_limit' => 'The candidate pool is too large to prove a unique allocation safely.',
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

        // All rules see the same unallocated universe. Intermediate rule families
        // may propose, but must not consume a row before competing rules run.

        // ============================================================
        // TIER 1: Exact Paise (delta === 0) 1:1 & Balanced Groups
        // ============================================================
        $this->runExactOneToOneTier($erp, $bank, $bridge, $tolerance, $er, false);

        $this->runEqualCountPartyAndPurposeGroups($erp, $bank, $bridge, $period, $tolerance, $er, $br);
        $this->runDailyTransferGroups($erp, $bank, $bridge, $period, $tolerance, $er, $br);

        // ============================================================
        // TIER 2: Facility Families, Service Reclass, Net Batches & Unique 1:N Splits
        // ============================================================
        $this->bankSpecificFamilies($erp, $bank, $bridge, $period, $tolerance, $er, $br);
        $this->runBankServiceNetReclass($erp, $bank, $bridge, $period, $tolerance, $er, $br);

        $this->runOrderedNetVendorBatches($erp, $bank, $bridge, $period, max($tolerance, 15), $er, $br);

        $this->promoteVerifiedLegacyReviews($erp, $bank, $bridge, $period, $legacyReviews, $er, $br);

        $this->runExactUniqueSplits($erp, $bank, $bridge, $period, $tolerance, $er, $br);

        // ============================================================
        // TIER 3: Authorized Rounding Tolerance Fallback (0 < |delta| <= limit)
        // ============================================================
        if ($this->amountTolerance > 0) {
            $this->runToleranceFallback($erp, $bank, $bridge, $period, $tolerance, $er, $br);
        }

        // Apply the primary window to every rule, including earlier suggestions,
        // multi-date vendor groups and splits. A delayed claim can never displace
        // a primary claim on any of the three ledgers.
        $primary = $later = $primaryPayments = [];
        foreach ($this->proposals as $proposal) {
            $erpDays = array_map(fn ($id) => $this->erpMeta[$id]['day'], $proposal['erp_ids']);
            $bankDays = array_map(fn ($id) => $this->bankMeta[$id]['day'], $proposal['bank_ids']);
            if (max($erpDays) - min($bankDays) > $tolerance || max($bankDays) - min($erpDays) > 15) {
                continue;
            }
            if (max($bankDays) - min($erpDays) > $tolerance) {
                $later[] = $proposal;
                continue;
            }
            $primary[] = $proposal;
            foreach ($proposal['erp_ids'] as $id) $this->primaryErp[$id] = true;
            foreach ($proposal['bank_ids'] as $id) $this->primaryBank[$id] = true;
            foreach ($proposal['payment_ids'] as $id) $primaryPayments[$id] = true;
        }
        foreach ($this->ambiguousBankOwners as $id => $owners) {
            $this->primaryBank[$id] = true;
            $this->primaryErp += $owners;
        }
        $this->proposals = $later;
        $this->runExactOneToOneTier($erp, $bank, $bridge, $tolerance, $er, true);
        if ($tolerance < 5) {
            $this->runExactUniqueSplits($erp, $bank, $bridge, $period, 5, $er, $br, $tolerance);
        }
        foreach ($this->proposals as $proposal) {
            if (!array_intersect_key($this->primaryErp, array_flip($proposal['erp_ids']))
                && !array_intersect_key($this->primaryBank, array_flip($proposal['bank_ids']))
                && !array_intersect_key($primaryPayments, array_flip($proposal['payment_ids']))) {
                $primary[] = $proposal;
            }
        }
        $this->proposals = $primary;
        $this->commitProposals($erp, $bank, $bridge, $er, $br);

        // ============================================================
        // POST-TIER: Fail-closed classification + Actionable Suggestion Linking
        // ============================================================
        return $this->finalizeUnresolvedStates($erp, $bank, $bridge, $period, $tolerance, $er, $br);
    }

    private function resetState(Collection $erp, Collection $bank, array $bridge, array $period, array &$er, array &$br): void
    {
        $this->partyCache = $this->legalForms = [];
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
        $this->primaryErp = $this->primaryBank = [];
        $this->ambiguousBankOwners = [];

        $seed = [];
        foreach ($erp as $e) {
            $st = $er[$e->id]['brs_status'] ?? null;
            if (in_array($st, ['out_of_period', 'duplicate'], true)) {
                $this->claimedErp[$e->id] = true;
            }
            if ($st === 'matched' || $st === 'batch_matched') {
                $key = $er[$e->id]['match_group_id'] ?? 'erp:'.$e->id;
                $seed[$key]['erp'][] = $e->id;
                $seed[$key]['bank'][] = $er[$e->id]['matched_statement_line_id'];
                $seed[$key]['rule'] = $er[$e->id]['match_rule'];
                $er[$e->id]['brs_status'] = 'unpresented';
                $er[$e->id]['matched_statement_line_id'] = null;
                $er[$e->id]['match_group_id'] = null;
                $er[$e->id]['match_rule'] = null;
                $er[$e->id]['match_evidence'] = [];
                $er[$e->id]['resolution_status'] = 'open';
                $er[$e->id]['review_note'] = null;
            }
            $meta = $this->buildErpMeta($e, $bridge);
            $meta['purpose'] = $this->purposeKey($meta);
            $this->erpMeta[$e->id] = $meta;
        }

        $reviewRows = $period['review_rows'] ?? [];
        foreach ($bank as $b) {
            $st = $br[$b->id]['brs_status'] ?? null;
            if (in_array($st, ['out_of_period', 'duplicate', 'unbooked_sweep', 'unbooked_bounce'], true)) {
                $this->claimedBank[$b->id] = true;
            }
            if (in_array($st, ['matched', 'batch_matched'], true)) {
                $br[$b->id]['brs_status'] = $b->direction === 'DR' ? 'unbooked_debit' : 'unbooked_credit';
                $br[$b->id]['erp_cash_book_entry_id'] = null;
                $br[$b->id]['erp_entry_ids'] = null;
                $br[$b->id]['match_rule'] = null;
                $br[$b->id]['resolution_status'] = 'open';
                $br[$b->id]['review_note'] = null;
                $br[$b->id]['evidence'] = null;
            }
            if (isset($reviewRows[$b->source_row])) {
                $this->blockedBankReasons[$b->id] = 'source_balance_break';
            }
            $meta = $this->buildBankMeta($b);
            $meta['purpose'] = $this->bankPurposeKey($meta);
            $this->bankMeta[$b->id] = $meta;
            foreach ($b->references ?? [] as $ref) {
                $key = ($ref['type'] ?? '').':'.($ref['value'] ?? '');
                foreach ($bridge['failed_by_ref'][$key] ?? [] as $failure) {
                    if ($failure['date'] && abs($this->utcDay(Carbon::parse($failure['date'])) - $this->bankMeta[$b->id]['day']) <= 15
                        && abs(BankStatementParser::paise($failure['amount']) - $this->bankMeta[$b->id]['paise']) <= $this->amountTolerance) {
                        $this->blockedBankReasons[$b->id] = 'h2h_rejection_conflict';
                    }
                }
            }
        }
        $this->indexReferenceLinks();
        foreach ($seed as $p) {
            $this->propose($p['erp'], array_values(array_unique($p['bank'])), $p['rule'], $erp, $bank, $bridge, $er);
        }
    }

    /**
     * Keep exact typed references as constraints, never as stand-alone matches.
     * A uniquely identified line must be inside the allocation even when the
     * payment is split. A different same-name debit cannot replace that line.
     */
    private function indexReferenceLinks(): void
    {
        $index = [];
        foreach ($this->bankMeta as $bid => $bm) {
            if (isset($this->claimedBank[$bid])) {
                continue;
            }
            foreach (['utrs', 'cms'] as $type) {
                foreach ($bm[$type] as $value) {
                    $key = $type.':'.$value;
                    $index[$key] = isset($index[$key]) ? false : $bid;
                }
            }
        }

        foreach ($this->erpMeta as $eid => $em) {
            $keys = $this->h2hTypedKeys($em['h2h'] ?? []);
            foreach ($em['typed_refs'] as $ref) {
                if ($ref['type'] === 'UTR') {
                    $keys['utrs'][] = $ref['value'];
                } elseif ($ref['type'] === 'CMS') {
                    $keys['cms'][] = ltrim($ref['value'], '0') ?: $ref['value'];
                }
            }
            foreach ($keys as $type => $values) {
                foreach ($values as $value) {
                    $bid = $index[$type.':'.$value] ?? null;
                    if ($bid) {
                        $this->erpMeta[$eid]['required_bank_ids'][$bid] = true;
                        $this->bankMeta[$bid]['referenced_by'][$eid] = true;
                    }
                }
            }
        }
    }

    private function referenceDiscrepancy(array $em, int $tolerance): ?string
    {
        $ids = array_keys($em['required_bank_ids'] ?? []);
        if (!$ids) {
            return null;
        }
        if (count($ids) > 1) {
            return 'ambiguous_candidates';
        }
        $bid = $ids[0];
        if (isset($this->blockedBankReasons[$bid])) {
            return $this->blockedBankReasons[$bid];
        }
        $bm = $this->bankMeta[$bid];
        if ($bm['dir'] !== $em['dir']) {
            return 'direction_mismatch';
        }
        if (abs($bm['paise'] - $em['paise']) > $this->amountTolerance) {
            return 'amount_mismatch';
        }
        $days = $bm['day'] - $em['day'];
        if ($days < -$tolerance || $days > 15) {
            return 'date_mismatch';
        }

        return null;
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
        $typedRefs = StatementReferences::extract($refUpper.' '.$invUpper.' '.$descUpper);
        foreach ($typedRefs as $r) {
            if (($r['type'] ?? '') === 'BANK_SERVICE') {
                $svcRefs[] = $r['value'];
            }
        }

        $failedH2h = false;
        if (! empty($bridge['failed_by_ref'])) {
            foreach ($typedRefs as $typedRef) {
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
            'typed_refs' => $typedRefs,
            'utrs' => array_values(array_map(fn ($r) => $r['value'], array_filter(
                $typedRefs,
                fn ($r) => ($r['type'] ?? '') === 'UTR'
            ))),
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

        $segments = $legalSegments = [];
        foreach (preg_split('/[\/\*:-]+/', $narUpper.'/'.$txIdUpper) as $segment) {
            $clean = preg_replace('/^(?:RD\s+[0-9]+\s+|(?:TRANSFER|TRF)\s+TO\s+(?:FD\/RD\s+)?[0-9]+\s+)/i', '', trim($segment));
            $segments[] = static::alnumUpper($clean);
            $legalSegments[] = static::alnumUpper(preg_replace('/\bAND\b/', '', $clean));
        }
        return [
            'row' => $b,
            'id' => $b->id,
            'source_row' => $b->source_row,
            'paise' => BankStatementParser::paise((string) $b->amount),
            'dir' => $b->direction,
            'day' => $this->utcDay($b->value_date),
            'date' => $b->value_date->toDateString(),
            'nar' => $narUpper,
            'segments' => $segments,
            'legal_segments' => $legalSegments,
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
                if ($delayedPass && $absDays <= $tolerance && $this->evaluatePairIdentity($em, $bm, $bridge, $absDays, false) !== null) {
                    $primaryExists = true;
                }
                if ($delayedPass && (isset($this->primaryErp[$e->id]) || isset($this->primaryBank[$bm['id']]))) continue;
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

            foreach ($verified as $win) {
                $rule = $win['days'] > $tolerance ? $this->prefixRule('delayed_identity') : $this->prefixRule($win['ev']['rule']);
                $this->propose([$e->id], [$win['bm']['id']], $rule, $erp, $bank, $bridge, $er, [
                    'candidate_bank_line_id' => $win['bm']['id'],
                    'reason_detail' => $win['ev']['detail'] ?? '',
                ]);
            }
            if (! $verified && $blockedHits) {
                $reason = $this->blockedBankReasons[array_key_first($blockedHits)];
                $this->setHold($e->id, $reason, static::reasonLabel($reason));
            } elseif (count($verified) > 1 && ! $delayedPass) {
                // Defer to balanced same-day disambiguation or ambiguous hold
                $this->holdReasons[$e->id] = $this->holdReasons[$e->id] ?? 'ambiguous_candidates';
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
            if (! $eIds || ! $bIds || count($eIds) !== count(array_unique($eIds))) {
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

    protected function runExactUniqueSplits(Collection $erp, Collection $bank, array $bridge, array $period, int $splitWindow, array $er, array $br, ?int $primaryWindow = null): void
    {
        $unclaimedErp = $erp->filter(fn ($e) => ! isset($this->claimedErp[$e->id]));
        // Bound split searches to the configured direction and calendar window.
        $byDay = [];
        foreach ($this->bankMeta as $id => $bm) {
            if (!isset($this->claimedBank[$id]) && !isset($this->blockedBankReasons[$id]) && !isset($this->primaryBank[$id])) {
                $byDay[$bm['dir']][$bm['day']][] = $bm;
            }
        }
        foreach ($unclaimedErp as $e) {
            $em = $this->erpMeta[$e->id];
            if (isset($this->primaryErp[$e->id]) || $em['failed_h2h'] || $em['unpaid_h2h'] || $em['paise'] <= 0) continue;
            $pool = [];
            $max = $em['paise'] + $this->amountTolerance;
            for ($day = $em['day'] - ($primaryWindow ?? $splitWindow); $day <= $em['day'] + $splitWindow; $day++) {
                foreach ($byDay[$em['dir']][$day] ?? [] as $bm) {
                    if ($bm['paise'] >= $max || $bm['paise'] <= 0) continue;
                    if (!$this->referenceConflict($em, $bm) && $this->isPurposeOrPartySplitEligible($em, $bm)) {
                        $pool[] = $bm;
                    }
                }
            }
            if ($primaryWindow !== null && (!$pool || max(array_column($pool, 'day')) <= $em['day'] + $primaryWindow)) continue;
            if (array_sum(array_column($pool, 'paise')) < $em['paise'] - $this->amountTolerance) continue;
            if ($pool) {
                $min = min(array_column($pool, 'paise'));
                $pool = array_values(array_filter($pool, fn ($b) => $b['paise'] + $min <= $max));
            }
            if (count($pool) < 2) {
                continue;
            }

            // Search all subset sizes over the entire eligible pool. A unique
            // two-sum or same-day total does not rule out a three-tranche alternative.
            if (count($pool) > 24) {
                $this->holdReasons[$e->id] = 'candidate_limit';
                foreach ($pool as $candidate) $this->ambiguousBankOwners[$candidate['id']][$e->id] = true;
                continue;
            }
            $participants = [];
            $subset = $this->uniqueToleranceSubset($pool, $em['paise'], $this->amountTolerance, count($pool), $participants);
            if ($subset === 'AMBIGUOUS' || $subset === 'LIMIT') {
                $this->holdReasons[$e->id] = $subset === 'LIMIT' ? 'candidate_limit' : 'ambiguous_split';
                foreach ($participants as $id) {
                    $this->ambiguousBankOwners[$id][$e->id] = true;
                }
            } elseif (is_array($subset) && count($subset) >= 2) {
                $this->propose([$e->id], $subset, $this->prefixRule('unique_split'), $erp, $bank, $bridge, $er);
            }
        }
    }

    protected function uniqueSubsetSearch(array $items, int $target, int $maxSize): array|string|null
    {
        return $this->uniqueToleranceSubset($items, $target, 0, $maxSize);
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
            foreach ($cands as $candidate) {
                $this->propose([$e->id], [$candidate['id']], $this->prefixRule('reference_amount_tolerance'), $erp, $bank, $bridge, $er);
            }
            if (count($cands) > 1) {
                $this->holdReasons[$e->id] = 'ambiguous_candidates';
            }
        }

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

    }

    protected function uniqueToleranceSubset(array $items, int $target, int $limit, int $maxSize, array &$participants = []): array|string|null
    {
        usort($items, fn ($a, $b) => $b['paise'] <=> $a['paise'] ?: $a['id'] <=> $b['id']);
        $n = count($items);
        $suffix = array_fill(0, $n + 1, 0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $suffix[$i] = $suffix[$i + 1] + $items[$i]['paise'];
        }
        $solution = null;
        $used = [];
        $multiple = false;
        $steps = 0;
        // Record a subset only on adding its last element. Skipping later items
        // must not count the same solution again. Only actual competitors are held.
        $dfs = function (int $idx, int $sum, array $picked) use (&$dfs, $items, $n, $suffix, $target, $limit, $maxSize, &$solution, &$steps, &$used, &$multiple): void {
            if (++$steps > 8000 || $idx >= $n || $sum + $suffix[$idx] < $target - $limit
                || count($picked) >= $maxSize || ($multiple && count($used) === $n)) {
                return;
            }
            $next = $sum + $items[$idx]['paise'];
            if ($next <= $target + $limit) {
                $picked[] = $items[$idx]['id'];
                if (count($picked) >= 2 && $next >= $target - $limit) {
                    $multiple = $solution !== null;
                    $solution ??= $picked;
                    $used += array_fill_keys($picked, true);
                }
                $dfs($idx + 1, $next, $picked);
                array_pop($picked);
            }
            $dfs($idx + 1, $sum, $picked);
        };
        $dfs(0, 0, []);
        unset($dfs);
        if ($steps > 8000) {
            $participants = array_column($items, 'id');
            return 'LIMIT';
        }
        $participants = array_keys($used);

        return $multiple ? 'AMBIGUOUS' : $solution;
    }

    protected function sharesBankServiceRef(array $em, array $bm): bool
    {
        return (bool) array_intersect($em['svc_refs'], $bm['svc_refs']);
    }

    protected function propose(array $eIds, array $bIds, string $rule, Collection $erp, Collection $bank, array $bridge, array $er, array $extra = []): void
    {
        if (! $eIds || ! $bIds || count($eIds) !== count(array_unique($eIds)) || count($bIds) !== count(array_unique($bIds))) {
            return;
        }
        $eSum = 0;
        $bSum = 0;
        $erpSet = array_fill_keys($eIds, true);
        $bankSet = array_fill_keys($bIds, true);
        foreach ($eIds as $id) {
            if (isset($this->claimedErp[$id]) || array_diff_key($this->erpMeta[$id]['required_bank_ids'] ?? [], $bankSet)) {
                return;
            }
            $em = $this->erpMeta[$id];
            $eSum += ($em['dir'] === 'DR' ? 1 : -1) * $em['paise'];
        }
        foreach ($bIds as $id) {
            if (isset($this->claimedBank[$id]) || isset($this->blockedBankReasons[$id])
                || array_diff_key($this->bankMeta[$id]['referenced_by'] ?? [], $erpSet)) {
                return;
            }
            $bm = $this->bankMeta[$id];
            $bSum += ($bm['dir'] === 'DR' ? 1 : -1) * $bm['paise'];
        }
        if (! BrsAmountTolerance::accepts($eSum, $bSum, $this->amountTolerance)) {
            return;
        }
        $delta = $bSum - $eSum;

        foreach ($eIds as $id) {
            $em = $this->erpMeta[$id];
            if ($em['failed_h2h'] || $em['unpaid_h2h']) {
                $this->setHold($id, 'h2h_rejection_conflict', 'Latest H2H response is rejected or unpaid.');
                return;
            }
            // Each typed identity must have a compatible counterpart in the group.
            if (! array_filter($bIds, fn ($bid) => ! $this->referenceConflict($em, $this->bankMeta[$bid]))) return;
        }
        foreach ($bIds as $bid) {
            if (! array_filter($eIds, fn ($eid) => ! $this->referenceConflict($this->erpMeta[$eid], $this->bankMeta[$bid]))) return;
        }

        $pIds = [];
        foreach ($eIds as $eid) {
            $pid = $bridge['entries'][$eid]['payment_id'] ?? null;
            if ($pid) {
                $pIds[] = (int) $pid;
            }
        }
        if (count($pIds) !== count(array_unique($pIds))) {
            foreach ($eIds as $eid) $this->holdReasons[$eid] = 'ambiguous_candidates';
            return;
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

    /** Verify reciprocal uniqueness across all eligible proposals before allocating any row. */
    private function commitProposals(Collection $erp, Collection $bank, array $bridge, array &$er, array &$br): void
    {
        if (! $this->proposals) {
            return;
        }
        // Identical allocations discovered by two rules are one proposal, not a collision.
        $unique = [];
        foreach ($this->proposals as $p) {
            sort($p['erp_ids']); sort($p['bank_ids']);
            $key = implode(',', $p['erp_ids']).'|'.implode(',', $p['bank_ids']);
            $unique[$key] ??= $p;
        }
        $this->proposals = array_values($unique);
        // Only a complete, exact many-to-many group may absorb interchangeable
        // individual pairings. Never discard a competing split or net allocation.
        $singles = [];
        foreach ($this->proposals as $i => $p) {
            if (count($p['erp_ids']) === 1 && count($p['bank_ids']) === 1 && $p['delta'] === 0) {
                $singles[$p['erp_ids'][0]][$p['bank_ids'][0]] = $i;
            }
        }
        foreach ($this->proposals as $group) {
            if ($group['delta'] !== 0 || count($group['erp_ids']) < 2) continue;
            if (count($group['bank_ids']) < 2 && !$this->isReversalReissue($group['erp_ids'])) continue;
            $members = array_fill_keys($group['bank_ids'], true);
            foreach ($group['erp_ids'] as $eid) {
                foreach (array_intersect_key($singles[$eid] ?? [], $members) as $idx) {
                    unset($this->proposals[$idx]);
                }
            }
        }
        // A closed exact same-day STAT:DTAX pool absorbs contained non-H2H sub-proposals so it does not self-collide.
        foreach ($this->proposals as $poolGroup) {
            if ($poolGroup['rule'] !== 'icici_dtax_daily_pool' || $poolGroup['delta'] !== 0) {
                continue;
            }
            $poolErps = array_fill_keys($poolGroup['erp_ids'], true);
            $poolBanks = array_fill_keys($poolGroup['bank_ids'], true);
            foreach ($this->proposals as $idx => $p) {
                if ($p === $poolGroup || $p['delta'] !== 0 || ! empty($p['payment_ids'])) {
                    continue;
                }
                $erpInside = ! array_diff_key(array_fill_keys($p['erp_ids'], true), $poolErps);
                $bankInside = ! array_diff_key(array_fill_keys($p['bank_ids'], true), $poolBanks);
                if ($erpInside && $bankInside) {
                    unset($this->proposals[$idx]);
                }
            }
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
            $closedGroup = $this->resolvesSplitAmbiguity($p);
            foreach ($p['erp_ids'] as $id) {
                if (isset($this->holds[$id]) || isset($this->claimedErp[$id]) || count($eu[$id] ?? []) !== 1
                    || (! $closedGroup && in_array($this->holdReasons[$id] ?? '', ['ambiguous_split', 'candidate_limit'], true))) {
                    $ok = false;
                    $this->holdReasons[$id] ??= 'ambiguous_candidates';
                }
            }
            foreach ($p['bank_ids'] as $id) {
                if (isset($this->claimedBank[$id]) || count($bu[$id] ?? []) !== 1 || (! $closedGroup && isset($this->ambiguousBankOwners[$id]))) {
                    $ok = false;
                }
            }
            foreach ($p['payment_ids'] as $id) {
                if (isset($this->claimedPay[$id]) || count($pu[$id] ?? []) !== 1) {
                    $ok = false;
                }
            }
            if (! $ok) {
                foreach ($p['erp_ids'] as $id) $this->holdReasons[$id] ??= 'ambiguous_candidates';
                continue;
            }

            $isBatch = count($p['erp_ids']) > 1 || count($p['bank_ids']) > 1;
            $status = $isBatch ? 'batch_matched' : 'matched';
            $groupId = $isBatch ? (string) Str::uuid() : null;
            $rule = $p['rule'];
            $delta = $p['delta'];
            $note = 'Auto-reconciled: '.$rule.'. Account, date window and signed allocation verified.';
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
                    'variance_amount' => $pos === 0 ? BankStatementParser::decimal(abs($delta)) : '0.00',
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

    private function isReversalReissue(array $ids): bool
    {
        if (count($ids) !== 3) return false;
        $net = [];
        foreach ($ids as $id) {
            $row = $this->erpMeta[$id];
            if (!$row['is_emp'] || $row['inv'] === '') return false;
            $key = $row['party'].'|'.$row['inv'].'|'.$row['day'].'|'.$row['paise'];
            $net[$key] = ($net[$key] ?? 0) + ($row['dir'] === 'DR' ? 1 : -1);
        }
        return count($net) === 2 && in_array(0, $net, true);
    }

    private function resolvesSplitAmbiguity(array $proposal): bool
    {
        // A closed N:M pool proves only the whole group, never individual pairings.
        if ($proposal['delta'] !== 0 || count($proposal['erp_ids']) < 2) return false;
        foreach ($this->ambiguousBankOwners as $bid => $owners) {
            if (array_intersect(array_keys($owners), $proposal['erp_ids']) && ! in_array($bid, $proposal['bank_ids'], true)) return false;
            if (in_array($bid, $proposal['bank_ids'], true) && array_diff(array_keys($owners), $proposal['erp_ids'])) return false;
        }
        return true;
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

            $reason ??= $this->referenceDiscrepancy($em, $tolerance);
            if ($reason === null) {
                if ($em['failed_h2h'] || $em['unpaid_h2h']) {
                    $reason = 'h2h_rejection_conflict';
                } elseif (! $sameAmtCands) {
                    // Check wrong direction or amount mismatch
                    $opp = array_filter($byAmt[$em['dir'] === 'DR' ? 'CR' : 'DR'][$em['paise']] ?? [], fn ($bm) => abs($bm['day'] - $em['day']) <= $tolerance);
                    $reason = $opp ? 'direction_mismatch' : 'no_bank_counterpart';
                } elseif (count($sameAmtCands) === 1 && isset($this->blockedBankReasons[$sameAmtCands[0]['id']])) {
                    $reason = $this->blockedBankReasons[$sameAmtCands[0]['id']];
                } elseif (count($sameAmtCands) > 1) {
                    $primarySameAmt = array_values(array_filter($sameAmtCands, fn ($bm) => abs($bm['day'] - $em['day']) <= $tolerance));
                    $reason = count($primarySameAmt) > 1 ? 'ambiguous_candidates' : 'insufficient_identity';
                } else {
                    $reason = 'insufficient_identity';
                }
            }

            // Build clean 1:1 / 1:N suggested candidates for Side-by-Side Manual Match UI
            if ($existingCand && isset($this->bankMeta[$existingCand])
                && (isset($this->blockedBankReasons[$existingCand]) || $this->referenceConflict($em, $this->bankMeta[$existingCand]))) {
                $candIds = [];
                $suggRule = null;
            }
            if (! $candIds && !in_array($reason, ['h2h_rejection_conflict', 'source_balance_break', 'amount_mismatch', 'date_mismatch'], true)) {
                $primarySame = array_values(array_filter(
                    $sameAmtCands,
                    fn ($bm) => !isset($this->blockedBankReasons[$bm['id']]) && !$this->referenceConflict($em, $bm)
                        && abs($bm['day'] - $em['day']) <= $tolerance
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
            if (isset($this->blockedBankReasons[$b->id])) {
                $reason = $this->blockedBankReasons[$b->id];
                $br[$b->id]['brs_status'] = 'manual_action';
                $br[$b->id]['erp_entry_ids'] = null;
                $br[$b->id]['erp_cash_book_entry_id'] = null;
                $br[$b->id]['match_rule'] = $reason;
                $br[$b->id]['discrepancy_note'] = static::reasonLabel($reason);
                $br[$b->id]['resolution_status'] = 'open';
            }
            if (($br[$b->id]['brs_status'] ?? '') === 'review') {
                $br[$b->id]['brs_status'] = 'manual_action';
            }
        }

        $cnt = (int) ($this->ruleCounts['_rnd_cnt'] ?? 0);
        $net = (int) ($this->ruleCounts['_rnd_net'] ?? 0);
        $abs = (int) ($this->ruleCounts['_rnd_abs'] ?? 0);
        unset($this->ruleCounts['_rnd_cnt'], $this->ruleCounts['_rnd_net'], $this->ruleCounts['_rnd_abs']);

        return [
            'version' => 3,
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
        foreach ($em['typed_refs'] ?? StatementReferences::extract($em['ref'].' '.$em['inv']) as $ref) {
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

    protected function referenceConflict(array $em, array $bm): bool
    {
        if ($this->hasErpTypedRefConflict($em, $bm)) return true;
        if ($em['bg_ids'] && $bm['bg_ids'] && ! array_intersect($em['bg_ids'], $bm['bg_ids'])) return true;
        $keys = $this->h2hTypedKeys($em['h2h'] ?? []);
        return ($keys['utrs'] && $bm['utrs'] && ! array_intersect($keys['utrs'], $bm['utrs']))
            || ($keys['cms'] && $bm['cms'] && ! array_intersect($keys['cms'], $bm['cms']));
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
        $party = $this->partyCache[$erpPartyOrRaw] ??= static::party($erpPartyOrRaw);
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
            if (!isset($this->legalForms[$erpPartyOrRaw])) {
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
                $this->legalForms[$erpPartyOrRaw] = $legalForms;
            }
            $legalForms = $this->legalForms[$erpPartyOrRaw];
            foreach ($legalForms as $v) {
                if (str_contains($bankAlnum, $v)) {
                    return 'legal_name';
                }
            }
            // Truncated legal-expanded prefix >= 14 alnum chars (e.g., "BRIDGE & ROOF COMPANY (I")
            foreach ($bm['legal_segments'] ?? [] as $segAlnum) {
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
            foreach ($bm['segments'] ?? [] as $segAlnum) {
                if (strlen($segAlnum) >= 14 && str_starts_with($partyAlnum, $segAlnum)) {
                    return 'truncated_party';
                }
            }
            $prefix14 = substr($partyAlnum, 0, 14);
            if (str_contains($bankAlnum, $prefix14)) {
                return 'truncated_party';
            }
        }
        if ($isPayroll && $empVariants && preg_match('/\b(?:SALARY|PAYROLL)\b/', $bm['nar'])) {
            foreach ($empVariants as $ev) {
                if (str_contains($bankAlnum, $ev)) {
                    return 'payroll_abbreviation';
                }
            }
        }

        return null;
    }
}
