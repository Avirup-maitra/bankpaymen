<?php

namespace App\Services;

use App\Models\DirectBrsLineState;
use App\Models\DirectBrsSession;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Builds an audit-safe, exact-paise executive summary and report model
 * for a persisted Two-Book BRS session (used on screen and printable reports).
 */
class BrsSessionSummaryService
{
    /**
     * Pure human-readable short title for any automatic, legacy, or manual rule code.
     */
    public static function ruleShortLabel(string $rule): string
    {
        return match ($rule) {
            'manual_side_by_side' => 'Manual side-by-side match',
            'icici_exact_party', 'sbi_exact_party', 'exact_party' => 'Exact party name',
            'icici_legal_name', 'sbi_legal_name', 'legal_name' => 'Legal-name variant',
            'icici_truncated_party', 'sbi_truncated_party', 'truncated_party' => 'Truncated party prefix (≥14 chars)',
            'icici_payroll_abbreviation', 'payroll_abbreviation' => 'Payroll employee abbreviation',
            'icici_net_payroll_batch' => 'Net payroll batch',
            'sbi_net_vendor_batch', 'net_vendor_batch' => 'Net vendor batch',
            'icici_h2h_internal_sequence', 'sbi_h2h_internal_sequence', 'h2h_internal_sequence' => 'H2H internal sequence link',
            'icici_h2h_check_utr', 'sbi_h2h_check_utr', 'h2h_check_utr' => 'H2H check / UTR link',
            'exact_ref_amount_date' => 'Exact ref + amount + date',
            'icici_statutory_GST', 'sbi_statutory_GST' => 'Statutory GST challan',
            'icici_statutory_DTAX', 'sbi_statutory_DTAX' => 'Direct Tax (DTAX) challan',
            'icici_statutory_EPFO', 'sbi_statutory_EPFO' => 'EPFO challan',
            'icici_statutory_STAX', 'sbi_statutory_STAX' => 'Service / Statutory tax',
            'icici_professional_tax' => 'Professional tax',
            'icici_prepaid_card' => 'Prepaid card load',
            'icici_equal_count_group', 'sbi_equal_count_group', 'equal_count_group' => 'Equal-count group match',
            'icici_daily_transfer_group', 'sbi_daily_transfer_group', 'daily_transfer_group' => 'Same-day transfer pool',
            'icici_unique_split', 'sbi_unique_split', 'unique_split' => 'Unique split tranches (1:N)',
            'icici_bank_service_reclass', 'sbi_bank_service_reclass', 'bank_service_reclass' => 'Bank service reclassification',
            'icici_fee_plus_gst', 'fee_plus_gst' => 'Bank fee + GST split',
            'icici_lc_invoice_fee_family', 'lc_invoice_fee_family' => 'LC / BG fee family',
            'icici_stamp_service' => 'BG stamp paper / service',
            'icici_worldline_labor' => 'Worldline / labor portal',
            'icici_reference_amount_tolerance', 'sbi_reference_amount_tolerance', 'reference_amount_tolerance' => 'Ref + rounding tolerance',
            'icici_delayed_identity', 'sbi_delayed_identity', 'delayed_identity' => 'Delayed clearing (4–15 days)',
            'icici_cash_deposit', 'sbi_cash_deposit', 'cash_deposit' => 'Cash deposit (BY CASH)',
            'sbi_bg_commission_family' => 'SBI BG commission family',
            'sbi_nrl_pool_account' => 'SBI NRL pool transfer',
            'sbi_mstc_scrap' => 'SBI MSTC scrap receipt',
            'sbi_bank_service' => 'SBI bank service charge',
            'payment_response_review' => 'Verified H2H response pair',
            'amount_date_vendor_review' => 'Amount + date + vendor pair',
            'vendor_batch_sum_review' => 'Vendor batch sum',
            'delayed_clearing_review' => 'Delayed clearing review',
            'split_bank_tranche_review' => 'Split bank tranche review',
            'equal_amount_party_review' => 'Equal amount party review',
            default => ucfirst(str_replace('_', ' ', $rule)),
        };
    }

    /**
     * Plain-English label and action hint for any ERP discrepancy/exception code.
     *
     * @return array{label: string, action: string}
     */
    public static function exceptionMeta(string $reason): array
    {
        return match ($reason) {
            'no_bank_counterpart', 'unpresented' => [
                'label' => 'No bank counterpart found',
                'action' => 'Confirm unpresented cheque/payment or check next month’s statement.',
            ],
            'ambiguous_split' => [
                'label' => 'Multiple split subsets match',
                'action' => 'Pick the exact bank tranche(s) in Side-by-Side Manual Match.',
            ],
            'ambiguous_candidates', 'ambiguous' => [
                'label' => 'Multiple matching candidates',
                'action' => 'Verify invoice/UTR narration and link the true pair manually.',
            ],
            'source_balance_break' => [
                'label' => 'Near statement balance break',
                'action' => 'Obtain a complete statement for missing rows before clearing.',
            ],
            'h2h_rejection_conflict' => [
                'label' => 'H2H rejection conflict',
                'action' => 'Verify whether payment bounced/failed and pass reversal if needed.',
            ],
            'insufficient_identity' => [
                'label' => 'Missing / weak narration proof',
                'action' => 'Check bank advice / UTR and pair manually if confirmed.',
            ],
            'amount_mismatch' => [
                'label' => 'Amount mismatch',
                'action' => 'Verify bank charges, TDS, or short credit before posting.',
            ],
            'direction_mismatch' => [
                'label' => 'DR/CR direction mismatch',
                'action' => 'Check whether entry was posted on the opposite side in ERP.',
            ],
            'date_mismatch' => [
                'label' => 'Outside date tolerance',
                'action' => 'Verify clearing date and confirm delayed settlement manually.',
            ],
            'review' => [
                'label' => 'Pending reviewer confirmation',
                'action' => 'Verify candidate evidence and confirm matched pairs.',
            ],
            default => [
                'label' => ucfirst(str_replace('_', ' ', $reason)),
                'action' => 'Inspect transaction details and record resolution note.',
            ],
        };
    }

    /**
     * Compact label, chip, and severity metadata for any DirectBrsPeriod source check message.
     *
     * @return array{code: string, chip: string, title: string, detail: string, metric: ?string, severity: string}
     */
    public static function sourceCheckMeta(string $message, int $breaksCount = 0, ?string $breaksTotal = null): array
    {
        if (str_contains($message, 'out of source order')) {
            return [
                'code' => 'value_date_order',
                'chip' => 'Value dates out of order',
                'title' => 'Value dates out of order',
                'detail' => $message,
                'metric' => null,
                'severity' => 'warn',
            ];
        }

        if (str_contains($message, 'unexplained differences')) {
            $countLabel = $breaksCount > 0 ? $breaksCount.' balance break'.($breaksCount === 1 ? '' : 's') : 'Balance breaks';
            $metric = $breaksCount > 0
                ? $breaksCount.' row'.($breaksCount === 1 ? '' : 's').($breaksTotal !== null && $breaksTotal !== '' ? ' · ₹'.Money::format($breaksTotal) : '')
                : null;

            return [
                'code' => 'balance_breaks',
                'chip' => $countLabel,
                'title' => 'Running-balance breaks',
                'detail' => $message,
                'metric' => $metric,
                'severity' => 'warn',
            ];
        }

        if (str_contains($message, 'ERP export does not establish coverage')) {
            return [
                'code' => 'erp_period_coverage',
                'chip' => 'Incomplete ERP period',
                'title' => 'ERP period coverage gap',
                'detail' => $message,
                'metric' => null,
                'severity' => 'warn',
            ];
        }

        if (str_contains($message, 'Bank statement does not establish coverage')) {
            return [
                'code' => 'bank_period_coverage',
                'chip' => 'Incomplete bank period',
                'title' => 'Bank period coverage gap',
                'detail' => $message,
                'metric' => null,
                'severity' => 'warn',
            ];
        }

        if (str_contains($message, 'ERP opening or closing balance is missing')) {
            return [
                'code' => 'erp_balance_missing',
                'chip' => 'ERP balances missing',
                'title' => 'ERP opening or closing missing',
                'detail' => $message,
                'metric' => null,
                'severity' => 'warn',
            ];
        }

        if (str_contains($message, 'ERP opening plus movements does not equal')) {
            return [
                'code' => 'erp_balance_mismatch',
                'chip' => 'ERP balance mismatch',
                'title' => 'ERP control total mismatch',
                'detail' => $message,
                'metric' => null,
                'severity' => 'warn',
            ];
        }

        if (str_contains($message, 'no running balance')) {
            return [
                'code' => 'missing_running_balance',
                'chip' => 'Missing running balance',
                'title' => 'Missing running balance',
                'detail' => $message,
                'metric' => null,
                'severity' => 'warn',
            ];
        }

        if (str_contains($message, 'Bank opening or cutoff balance is unavailable')) {
            return [
                'code' => 'bank_balance_unavailable',
                'chip' => 'Bank balance unavailable',
                'title' => 'Bank opening or cutoff unavailable',
                'detail' => $message,
                'metric' => null,
                'severity' => 'warn',
            ];
        }

        if (str_contains($message, 'no transactions in the selected period')) {
            return [
                'code' => 'empty_period_side',
                'chip' => 'Empty period side',
                'title' => 'No transactions on one side',
                'detail' => $message,
                'metric' => null,
                'severity' => 'warn',
            ];
        }

        return [
            'code' => 'source_check',
            'chip' => 'Source check',
            'title' => 'Source check',
            'detail' => $message,
            'metric' => null,
            'severity' => 'warn',
        ];
    }

    /**
     * Build compact, display-ready source validation issues from a persisted session summary.
     * Preserves every underlying check message without altering approval evidence or math.
     *
     * @param  array<string, mixed>  $summary
     * @return array{has_issues: bool, count: int, items: list<array{code: string, chip: string, title: string, detail: string, metric: ?string, severity: string}>}
     */
    public static function buildSourceIssues(array $summary): array
    {
        $items = [];

        if (empty($summary['erp_snapshots'])) {
            $items[] = [
                'code' => 'legacy_run',
                'chip' => 'Legacy run',
                'title' => 'Legacy reconciliation run',
                'detail' => 'ERP results were not stored separately for this session. Re-run the pair to produce a verifiable report.',
                'metric' => null,
                'severity' => 'warn',
            ];
        }

        $breaks = is_array($summary['balance_breaks'] ?? null) ? $summary['balance_breaks'] : [];
        $breaksCount = count($breaks);
        $breaksTotal = isset($summary['statement_breaks_total']) && $summary['statement_breaks_total'] !== ''
            ? (string) $summary['statement_breaks_total']
            : null;

        foreach ($summary['source_checks'] ?? [] as $check) {
            if (! is_string($check) || trim($check) === '') {
                continue;
            }
            $items[] = self::sourceCheckMeta($check, $breaksCount, $breaksTotal);
        }

        $ov = is_array($summary['overlap_warnings'] ?? null) ? $summary['overlap_warnings'] : [];
        $ovStmts = is_array($ov['overlapping_statements'] ?? null) ? $ov['overlapping_statements'] : [];
        $ovBank = is_array($ov['double_cleared_bank_lines'] ?? null) ? $ov['double_cleared_bank_lines'] : [];
        $ovErp = is_array($ov['double_cleared_erp_entries'] ?? null) ? $ov['double_cleared_erp_entries'] : [];

        if ($ovStmts || $ovBank || $ovErp) {
            $detailParts = [];
            $metricParts = [];
            if ($ovStmts) {
                $stmtIds = array_values(array_filter(array_map(fn ($s) => isset($s['statement_id']) ? '#'.$s['statement_id'] : null, $ovStmts)));
                $detailParts[] = count($ovStmts).' overlapping bank statement period(s)'.($stmtIds ? ' ('.implode(', ', $stmtIds).')' : '');
                $metricParts[] = count($ovStmts).' stmt'.(count($ovStmts) === 1 ? '' : 's');
            }
            if ($ovBank) {
                $detailParts[] = count($ovBank).' bank line(s) also matched in another session';
                $metricParts[] = count($ovBank).' bank';
            }
            if ($ovErp) {
                $detailParts[] = count($ovErp).' ERP entry/entries also matched in another session';
                $metricParts[] = count($ovErp).' ERP';
            }

            $hasDoubleClear = ! empty($ovBank) || ! empty($ovErp);
            $items[] = [
                'code' => 'overlap',
                'chip' => $hasDoubleClear ? 'Double-cleared rows' : 'Overlapping period',
                'title' => $hasDoubleClear ? 'Cross-session double clearing' : 'Overlapping statement period',
                'detail' => ucfirst(implode('; ', $detailParts)).'.',
                'metric' => implode(' · ', $metricParts),
                'severity' => $hasDoubleClear ? 'critical' : 'warn',
            ];
        }

        return [
            'has_issues' => $items !== [],
            'count' => count($items),
            'items' => $items,
        ];
    }

    /**
     * Pure verdict generator from exact integer paise totals.
     *
     * @return array{tone: string, headline: string, detail: string, adjusted_balanced: bool}
     */
    public static function buildVerdict(
        ?int $adjustedProofPaise,
        ?int $rawProofPaise,
        ?int $openingDiffPaise,
        int $breaksCount,
        int $breaksPaise,
        int $erpOpenCount,
        int $bankOpenCount
    ): array {
        $adjustedBalanced = $adjustedProofPaise === 0;

        if ($adjustedBalanced && $erpOpenCount === 0 && $bankOpenCount === 0 && $breaksCount === 0 && ($openingDiffPaise === null || $openingDiffPaise === 0)) {
            return [
                'tone' => 'ok',
                'headline' => 'Fully reconciled and balanced',
                'detail' => 'Every in-period ERP and operational bank entry is matched with ₹0.00 proof difference.',
                'adjusted_balanced' => true,
            ];
        }

        if ($adjustedBalanced && ($breaksCount > 0 || ($openingDiffPaise !== null && $openingDiffPaise !== 0))) {
            $parts = [];
            if ($openingDiffPaise !== null && $openingDiffPaise !== 0) {
                $parts[] = 'prior-period opening difference (₹'.Money::format(BankStatementParser::decimal($openingDiffPaise)).')';
            }
            if ($breaksCount > 0) {
                $parts[] = $breaksCount.' statement running-balance break(s) (₹'.Money::format(BankStatementParser::decimal($breaksPaise)).')';
            }

            return [
                'tone' => 'warn',
                'headline' => 'Allocation math balanced (₹0.00 adjusted diff)',
                'detail' => 'The raw proof variance is fully explained by '.implode(' and ', $parts).'. Review open items below to close the period.',
                'adjusted_balanced' => true,
            ];
        }

        if ($adjustedBalanced) {
            return [
                'tone' => 'warn',
                'headline' => 'Allocation math balanced (₹0.00 diff)',
                'detail' => $erpOpenCount.' ERP item(s) and '.$bankOpenCount.' operational bank item(s) remain open for action or timing follow-up.',
                'adjusted_balanced' => true,
            ];
        }

        $displayPaise = $adjustedProofPaise ?? $rawProofPaise;

        return [
            'tone' => 'critical',
            'headline' => 'Reconciliation variance requires review',
            'detail' => $displayPaise !== null
                ? 'Adjusted proof difference of ₹'.Money::format(BankStatementParser::decimal($displayPaise)).' remains unresolved.'
                : 'Closing balances are incomplete in one or both source files; verify source balances.',
            'adjusted_balanced' => false,
        ];
    }

    /**
     * Build the full executive summary & printable report model from persisted session states.
     *
     * @return array<string, mixed>
     */
    public function build(DirectBrsSession $session): array
    {
        $summary = $session->summary ?? [];
        $paise = static fn ($value): int => BankStatementParser::paise(Money::parse((string) $value) ?? '0.00');
        $dec = static fn (int $p): string => BankStatementParser::decimal($p);

        $erpMatchedCount = $erpMatchedAutoCount = $erpMatchedManualCount = 0;
        $erpMatchedPaise = $erpMatchedAutoPaise = $erpMatchedManualPaise = 0;
        $erpOpenDrCount = $erpOpenCrCount = 0;
        $erpOpenDrPaise = $erpOpenCrPaise = 0;
        $erpOutsideCount = 0;

        $ruleGroups = [];
        $exceptionGroups = [];

        DB::table('direct_brs_erp_states as s')
            ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
            ->where('s.direct_brs_session_id', $session->id)
            ->select(['s.id', 's.brs_status', 's.match_rule', 's.discrepancy_type', 'e.amount', 'e.bank_direction'])
            ->orderBy('s.id')
            ->chunkById(1000, function ($rows) use (
                &$erpMatchedCount, &$erpMatchedAutoCount, &$erpMatchedManualCount,
                &$erpMatchedPaise, &$erpMatchedAutoPaise, &$erpMatchedManualPaise,
                &$erpOpenDrCount, &$erpOpenCrCount, &$erpOpenDrPaise, &$erpOpenCrPaise,
                &$erpOutsideCount, &$ruleGroups, &$exceptionGroups, $paise
            ) {
                foreach ($rows as $row) {
                    if ($row->brs_status === 'out_of_period') {
                        $erpOutsideCount++;
                        continue;
                    }
                    $amtPaise = $paise($row->amount);
                    if (in_array($row->brs_status, ['matched', 'batch_matched'], true)) {
                        $erpMatchedCount++;
                        $erpMatchedPaise += $amtPaise;
                        $ruleKey = trim((string) ($row->match_rule ?: 'unknown'));
                        $isManual = $ruleKey === 'manual_side_by_side';
                        if ($isManual) {
                            $erpMatchedManualCount++;
                            $erpMatchedManualPaise += $amtPaise;
                        } else {
                            $erpMatchedAutoCount++;
                            $erpMatchedAutoPaise += $amtPaise;
                        }
                        $ruleGroups[$ruleKey] ??= [
                            'rule' => $ruleKey,
                            'label' => self::ruleShortLabel($ruleKey),
                            'detail' => AutoBrsRuleEngine::reasonLabel($ruleKey),
                            'source' => $isManual ? 'manual' : 'auto',
                            'count' => 0,
                            'paise' => 0,
                        ];
                        $ruleGroups[$ruleKey]['count']++;
                        $ruleGroups[$ruleKey]['paise'] += $amtPaise;
                    } else {
                        $reasonKey = trim((string) ($row->discrepancy_type ?: $row->brs_status ?: 'unclassified'));
                        $meta = self::exceptionMeta($reasonKey);
                        $exceptionGroups[$reasonKey] ??= [
                            'reason' => $reasonKey,
                            'label' => $meta['label'],
                            'action' => $meta['action'],
                            'dr_count' => 0,
                            'dr_paise' => 0,
                            'cr_count' => 0,
                            'cr_paise' => 0,
                            'total_count' => 0,
                            'total_paise' => 0,
                        ];
                        if ($row->bank_direction === 'DR') {
                            $erpOpenDrCount++;
                            $erpOpenDrPaise += $amtPaise;
                            $exceptionGroups[$reasonKey]['dr_count']++;
                            $exceptionGroups[$reasonKey]['dr_paise'] += $amtPaise;
                        } else {
                            $erpOpenCrCount++;
                            $erpOpenCrPaise += $amtPaise;
                            $exceptionGroups[$reasonKey]['cr_count']++;
                            $exceptionGroups[$reasonKey]['cr_paise'] += $amtPaise;
                        }
                        $exceptionGroups[$reasonKey]['total_count']++;
                        $exceptionGroups[$reasonKey]['total_paise'] += $amtPaise;
                    }
                }
            }, 's.id', 'id');

        $erpOpenCount = $erpOpenDrCount + $erpOpenCrCount;
        $erpOpenPaise = $erpOpenDrPaise + $erpOpenCrPaise;
        $erpTotalCount = $erpMatchedCount + $erpOpenCount;
        $erpTotalPaise = $erpMatchedPaise + $erpOpenPaise;

        $erpMatchPct = $erpTotalCount > 0 ? round(100 * $erpMatchedCount / $erpTotalCount, 2) : 0.0;
        $erpAutoPct = $erpTotalCount > 0 ? round(100 * $erpMatchedAutoCount / $erpTotalCount, 2) : 0.0;
        $erpManualPct = $erpTotalCount > 0 ? round(100 * $erpMatchedManualCount / $erpTotalCount, 2) : 0.0;
        $erpValuePct = $erpTotalPaise > 0 ? round(100 * $erpMatchedPaise / $erpTotalPaise, 2) : 0.0;

        $bankMatchedCount = $bankMatchedPaise = 0;
        $bankOpenDrCount = $bankOpenDrPaise = $bankOpenCrCount = $bankOpenCrPaise = 0;
        $bankSisoCount = $bankSisoDrPaise = $bankSisoCrPaise = 0;
        $bankExcludedCount = 0;
        $bankBounceCount = 0;
        $bankOpenBuckets = [];

        DirectBrsLineState::where('direct_brs_session_id', $session->id)
            ->with('statementLine:id,direction,amount,narration')
            ->orderBy('id')
            ->chunkById(1000, function ($rows) use (
                &$bankMatchedCount, &$bankMatchedPaise,
                &$bankOpenDrCount, &$bankOpenDrPaise, &$bankOpenCrCount, &$bankOpenCrPaise,
                &$bankSisoCount, &$bankSisoDrPaise, &$bankSisoCrPaise,
                &$bankExcludedCount, &$bankBounceCount, &$bankOpenBuckets, $paise
            ) {
                foreach ($rows as $state) {
                    $sl = $state->statementLine;
                    if (! $sl) {
                        continue;
                    }
                    if (in_array($state->brs_status, ['duplicate', 'out_of_period'], true)) {
                        $bankExcludedCount++;
                        continue;
                    }
                    $amtPaise = $paise($sl->amount);
                    if ($state->brs_status === 'unbooked_sweep') {
                        $bankSisoCount++;
                        if ($sl->direction === 'DR') {
                            $bankSisoDrPaise += $amtPaise;
                        } else {
                            $bankSisoCrPaise += $amtPaise;
                        }
                        continue;
                    }
                    if (in_array($state->brs_status, ['matched', 'batch_matched'], true)) {
                        $bankMatchedCount++;
                        $bankMatchedPaise += $amtPaise;
                        continue;
                    }
                    if ($state->brs_status === 'unbooked_bounce') {
                        $bankBounceCount++;
                    }
                    $tax = StatementTaxonomy::classify($sl->narration, $sl->direction);
                    $bucketLabel = $tax['label'];
                    $bankOpenBuckets[$bucketLabel] ??= [
                        'key' => $tax['key'],
                        'label' => $bucketLabel,
                        'count' => 0,
                        'dr_paise' => 0,
                        'cr_paise' => 0,
                        'total_paise' => 0,
                    ];
                    $bankOpenBuckets[$bucketLabel]['count']++;
                    $bankOpenBuckets[$bucketLabel]['total_paise'] += $amtPaise;
                    if ($sl->direction === 'DR') {
                        $bankOpenDrCount++;
                        $bankOpenDrPaise += $amtPaise;
                        $bankOpenBuckets[$bucketLabel]['dr_paise'] += $amtPaise;
                    } else {
                        $bankOpenCrCount++;
                        $bankOpenCrPaise += $amtPaise;
                        $bankOpenBuckets[$bucketLabel]['cr_paise'] += $amtPaise;
                    }
                }
            });

        $bankOpenCount = $bankOpenDrCount + $bankOpenCrCount;
        $bankOpsTotalCount = $bankMatchedCount + $bankOpenCount;

        // Sort rules by count desc, then paise desc
        usort($ruleGroups, fn (array $a, array $b) => [$b['count'], $b['paise']] <=> [$a['count'], $a['paise']]);
        $ruleBreakdown = array_map(fn (array $r) => $r + [
            'amount' => $dec($r['paise']),
            'share_pct' => $erpMatchedCount > 0 ? round(100 * $r['count'] / $erpMatchedCount, 2) : 0.0,
        ], $ruleGroups);

        // Sort exceptions by total paise desc, then count desc
        usort($exceptionGroups, fn (array $a, array $b) => [$b['total_paise'], $b['total_count']] <=> [$a['total_paise'], $a['total_count']]);
        $exceptionBreakdown = array_map(fn (array $x) => $x + [
            'dr_amount' => $dec($x['dr_paise']),
            'cr_amount' => $dec($x['cr_paise']),
            'total_amount' => $dec($x['total_paise']),
        ], $exceptionGroups);

        // Sort open bank categories by total paise desc
        usort($bankOpenBuckets, fn (array $a, array $b) => [$b['total_paise'], $b['count']] <=> [$a['total_paise'], $a['count']]);
        $bankOpenBreakdown = array_map(fn (array $b) => $b + [
            'dr_amount' => $dec($b['dr_paise']),
            'cr_amount' => $dec($b['cr_paise']),
            'total_amount' => $dec($b['total_paise']),
        ], array_values($bankOpenBuckets));

        $bankClosingPaise = $session->bank_closing_balance !== null ? $paise($session->bank_closing_balance) : null;
        $erpClosingPaise = $session->erp_closing_balance !== null ? $paise($session->erp_closing_balance) : null;
        $rawProofPaise = $session->proof_difference !== null ? $paise($session->proof_difference) : null;
        $openDiffPaise = array_key_exists('opening_difference', $summary) && $summary['opening_difference'] !== null
            ? $paise($summary['opening_difference'])
            : null;
        $breaksPaise = $paise($summary['statement_breaks_total'] ?? '0.00');
        $breaksCount = count($summary['balance_breaks'] ?? []);
        $adjustedProofPaise = array_key_exists('adjusted_proof_difference', $summary) && $summary['adjusted_proof_difference'] !== null
            ? $paise($summary['adjusted_proof_difference'])
            : null;
        $autoRoundNetPaise = $paise($summary['rounding_adjustments']['net'] ?? '0.00');
        $manualVarNetPaise = $paise($summary['manual_variance_net'] ?? '0.00');
        $sisoNetPaise = $bankSisoCrPaise - $bankSisoDrPaise;
        $reconciledFromBankPaise = array_key_exists('reconciled_from_bank', $summary) && $summary['reconciled_from_bank'] !== null
            ? $paise($summary['reconciled_from_bank'])
            : null;

        $verdict = self::buildVerdict(
            $adjustedProofPaise,
            $rawProofPaise,
            $openDiffPaise,
            $breaksCount,
            $breaksPaise,
            $erpOpenCount,
            $bankOpenCount
        );

        $nextActions = [];
        if ($bankBounceCount > 0) {
            $nextActions[] = ['label' => "Review {$bankBounceCount} payment bounce/return item(s) and pass ERP reversal / re-issue.", 'tab' => 'exceptions'];
        }
        if ($erpOpenCount > 0) {
            $topReason = $exceptionBreakdown[0] ?? null;
            $hint = $topReason ? " (top: {$topReason['total_count']} {$topReason['label']})" : '';
            $nextActions[] = ['label' => "Follow up {$erpOpenCount} open ERP item(s) worth ₹".Money::format($dec($erpOpenPaise)).$hint.'.', 'tab' => 'exceptions'];
        }
        if ($bankOpenCount > 0) {
            $nextActions[] = ['label' => "Book or clear {$bankOpenCount} operational bank line(s) (DR ₹".Money::format($dec($bankOpenDrPaise)).' / CR ₹'.Money::format($dec($bankOpenCrPaise)).').', 'tab' => 'exceptions'];
        }
        if ($breaksCount > 0) {
            $nextActions[] = ['label' => "Check {$breaksCount} bank-statement running-balance break(s) totalling ₹".Money::format($dec($breaksPaise)).'.', 'tab' => 'all'];
        }
        if ($openDiffPaise !== null && $openDiffPaise !== 0) {
            $nextActions[] = ['label' => 'Document prior-period opening balance difference (₹'.Money::format($dec($openDiffPaise)).').', 'tab' => null];
        }
        $closeStatus = strtoupper((string) ($session->close_status ?: 'OPEN'));
        if ($closeStatus !== 'POSTED') {
            $nextActions[] = ['label' => "Update period close status once exceptions are resolved (currently {$closeStatus}).", 'tab' => null];
        }

        return [
            'verdict' => $verdict,
            'coverage' => [
                'erp_total_count' => $erpTotalCount,
                'erp_total_paise' => $erpTotalPaise,
                'erp_total_amount' => $dec($erpTotalPaise),
                'erp_matched_count' => $erpMatchedCount,
                'erp_matched_paise' => $erpMatchedPaise,
                'erp_matched_amount' => $dec($erpMatchedPaise),
                'erp_matched_auto_count' => $erpMatchedAutoCount,
                'erp_matched_auto_amount' => $dec($erpMatchedAutoPaise),
                'erp_matched_manual_count' => $erpMatchedManualCount,
                'erp_matched_manual_amount' => $dec($erpMatchedManualPaise),
                'erp_open_count' => $erpOpenCount,
                'erp_open_paise' => $erpOpenPaise,
                'erp_open_amount' => $dec($erpOpenPaise),
                'erp_open_dr_count' => $erpOpenDrCount,
                'erp_open_dr_amount' => $dec($erpOpenDrPaise),
                'erp_open_cr_count' => $erpOpenCrCount,
                'erp_open_cr_amount' => $dec($erpOpenCrPaise),
                'erp_outside_count' => $erpOutsideCount,
                'erp_match_pct' => $erpMatchPct,
                'erp_auto_pct' => $erpAutoPct,
                'erp_manual_pct' => $erpManualPct,
                'erp_value_pct' => $erpValuePct,
                'bank_ops_total_count' => $bankOpsTotalCount,
                'bank_matched_count' => $bankMatchedCount,
                'bank_matched_amount' => $dec($bankMatchedPaise),
                'bank_open_count' => $bankOpenCount,
                'bank_open_dr_count' => $bankOpenDrCount,
                'bank_open_dr_amount' => $dec($bankOpenDrPaise),
                'bank_open_cr_count' => $bankOpenCrCount,
                'bank_open_cr_amount' => $dec($bankOpenCrPaise),
                'bank_siso_count' => $bankSisoCount,
                'bank_siso_dr_amount' => $dec($bankSisoDrPaise),
                'bank_siso_cr_amount' => $dec($bankSisoCrPaise),
                'bank_siso_net_amount' => $dec($sisoNetPaise),
                'bank_excluded_count' => $bankExcludedCount,
                'bank_bounce_count' => $bankBounceCount,
            ],
            'rule_breakdown' => $ruleBreakdown,
            'exception_breakdown' => $exceptionBreakdown,
            'bank_open_breakdown' => $bankOpenBreakdown,
            'balance_bridge' => [
                'bank_opening' => $summary['bank_opening'] ?? null,
                'bank_closing' => $bankClosingPaise !== null ? $dec($bankClosingPaise) : null,
                'open_erp_dr' => $dec($erpOpenDrPaise),
                'open_erp_cr' => $dec($erpOpenCrPaise),
                'open_bank_dr' => $dec($bankOpenDrPaise),
                'open_bank_cr' => $dec($bankOpenCrPaise),
                'siso_dr' => $dec($bankSisoDrPaise),
                'siso_cr' => $dec($bankSisoCrPaise),
                'siso_net' => $dec($sisoNetPaise),
                'rounding_adj_net' => $dec($autoRoundNetPaise),
                'manual_var_net' => $dec($manualVarNetPaise),
                'total_adj_net' => $dec($autoRoundNetPaise + $manualVarNetPaise),
                'reconciled_from_bank' => $reconciledFromBankPaise !== null ? $dec($reconciledFromBankPaise) : null,
                'erp_closing' => $erpClosingPaise !== null ? $dec($erpClosingPaise) : null,
                'raw_proof_diff' => $rawProofPaise !== null ? $dec($rawProofPaise) : null,
                'opening_diff' => $openDiffPaise !== null ? $dec($openDiffPaise) : null,
                'breaks_count' => $breaksCount,
                'breaks_total' => $dec($breaksPaise),
                'adjusted_proof_diff' => $adjustedProofPaise !== null ? $dec($adjustedProofPaise) : null,
            ],
            'source_issues' => self::buildSourceIssues($summary),
            'next_actions' => $nextActions,
        ];
    }

    /**
     * Pure exact-paise sign contract for Bank Pass Book -> ERP Bank Book reconciliation.
     * Ensures: bank_closing - siso_net - opening_diff - breaks_total - erp_dr - bank_cr + bank_dr + erp_cr + adj_net === erp_closing.
     *
     * @return array<string, ?int>
     */
    public static function traditionalSheetPaise(
        ?int $bankClosingPaise,
        int $sisoNetPaise,
        ?int $openingDiffPaise,
        int $breaksPaise,
        int $openErpDrPaise,
        int $openBankCrPaise,
        int $openBankDrPaise,
        int $openErpCrPaise,
        int $totalAdjNetPaise,
        ?int $erpClosingPaise
    ): array {
        $effectiveOpenDiff = $openingDiffPaise ?? 0;
        $adjustedBank = $bankClosingPaise !== null
            ? $bankClosingPaise - $sisoNetPaise - $effectiveOpenDiff - $breaksPaise
            : null;
        $computedBook = $adjustedBank !== null
            ? $adjustedBank - $openErpDrPaise - $openBankCrPaise + $openBankDrPaise + $openErpCrPaise + $totalAdjNetPaise
            : null;
        $checkDiff = ($computedBook !== null && $erpClosingPaise !== null)
            ? $computedBook - $erpClosingPaise
            : null;

        return [
            'bank_closing' => $bankClosingPaise,
            'siso_net' => $sisoNetPaise,
            'opening_diff' => $openingDiffPaise,
            'pooling_combined' => $sisoNetPaise + $effectiveOpenDiff,
            'breaks_total' => $breaksPaise,
            'adjusted_bank_balance' => $adjustedBank,
            'open_erp_dr' => $openErpDrPaise,
            'open_bank_cr' => $openBankCrPaise,
            'open_bank_dr' => $openBankDrPaise,
            'open_erp_cr' => $openErpCrPaise,
            'total_adj_net' => $totalAdjNetPaise,
            'computed_book_balance' => $computedBook,
            'erp_closing' => $erpClosingPaise,
            'check_diff' => $checkDiff,
        ];
    }

    /**
     * Build the classic 1-page corporate BRS statement (Pass Book -> Pooling/SISO -> A/B/C/D -> ERP Bank Book).
     * When $full is false and a section has more than 12 rows, summarizes that section by category with exact paise totals.
     *
     * @return array<string, mixed>
     */
    public function buildTraditionalSheet(DirectBrsSession $session, bool $full = false): array
    {
        $exec = $this->build($session);
        $bridge = $exec['balance_bridge'];
        $summary = $session->summary ?? [];
        $paise = static fn ($value): int => BankStatementParser::paise(Money::parse((string) $value) ?? '0.00');
        $dec = static fn (?int $p): ?string => $p === null ? null : BankStatementParser::decimal($p);

        $erpOpenRows = DB::table('direct_brs_erp_states as s')
            ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
            ->where('s.direct_brs_session_id', $session->id)
            ->whereNotIn('s.brs_status', ['matched', 'batch_matched', 'out_of_period'])
            ->select(['e.source_row', 'e.entry_date', 'e.vendor_name', 'e.invoice_num', 'e.reference', 'e.description', 'e.bank_direction', 'e.amount', 's.discrepancy_type', 's.brs_status'])
            ->orderBy('e.entry_date')
            ->orderBy('e.source_row')
            ->orderBy('e.id')
            ->get();

        $bankStateQuery = \App\Models\DirectBrsLineState::where('direct_brs_session_id', $session->id)
            ->with('statementLine')
            ->whereNotIn('brs_status', ['matched', 'batch_matched', 'out_of_period', 'duplicate', 'unbooked_sweep']);
        $bankOpenStates = BankStatementOrder::applyStateChronologicalOrder($bankStateQuery, 'asc')->get();

        $secA = [];
        $secD = [];
        $secAPaise = $secDPaise = 0;
        foreach ($erpOpenRows as $row) {
            $amtPaise = $paise($row->amount);
            $ref = trim((string) ($row->reference ?: ($row->invoice_num ?: 'Row '.$row->source_row)));
            $party = trim((string) ($row->vendor_name ?: ($row->description ?: 'ERP Entry')));
            $reasonKey = (string) ($row->discrepancy_type ?: $row->brs_status ?: 'other');
            $item = [
                'party' => $party,
                'ref' => $ref.' · Row '.$row->source_row,
                'date' => $row->entry_date ? \Carbon\Carbon::parse($row->entry_date)->format('d.m.Y') : '—',
                'amount_paise' => $amtPaise,
                'amount' => $dec($amtPaise),
                'group_label' => self::exceptionMeta($reasonKey)['label'],
                'is_summary' => false,
            ];
            if ($row->bank_direction === 'DR') {
                $secA[] = $item;
                $secAPaise += $amtPaise;
            } else {
                $secD[] = $item;
                $secDPaise += $amtPaise;
            }
        }

        $secB = [];
        $secC = [];
        $secBPaise = $secCPaise = 0;
        foreach ($bankOpenStates as $st) {
            $sl = $st->statementLine;
            if (! $sl) {
                continue;
            }
            $amtPaise = $paise($sl->amount);
            $tax = StatementTaxonomy::classify((string) $sl->narration, (string) $sl->direction);
            $ref = trim((string) ($sl->statement_transaction_id ?: 'Bank Line')).' · Row '.$sl->source_row;
            $item = [
                'party' => trim((string) $sl->narration) ?: ($tax['label'] ?? 'Bank Transaction'),
                'ref' => $ref,
                'date' => $sl->value_date ? $sl->value_date->format('d.m.Y') : '—',
                'amount_paise' => $amtPaise,
                'amount' => $dec($amtPaise),
                'group_label' => $tax['label'] ?? 'Operational Bank Entry',
                'is_summary' => false,
            ];
            if ($sl->direction === 'CR') {
                $secB[] = $item;
                $secBPaise += $amtPaise;
            } else {
                $secC[] = $item;
                $secCPaise += $amtPaise;
            }
        }

        $collapse = static function (array $items, bool $expand) use ($dec): array {
            if ($expand || count($items) <= 12) {
                return ['rows' => $items, 'collapsed' => false, 'item_count' => count($items)];
            }
            $groups = [];
            foreach ($items as $item) {
                $key = $item['group_label'];
                $groups[$key] ??= ['count' => 0, 'paise' => 0];
                $groups[$key]['count']++;
                $groups[$key]['paise'] += $item['amount_paise'];
            }
            uasort($groups, fn (array $a, array $b) => $b['paise'] <=> $a['paise']);
            $rows = [];
            foreach ($groups as $label => $g) {
                $rows[] = [
                    'party' => $label.' ('.$g['count'].' item'.($g['count'] === 1 ? '' : 's').')',
                    'ref' => 'Grouped — use Full view',
                    'date' => '—',
                    'amount_paise' => $g['paise'],
                    'amount' => $dec($g['paise']),
                    'group_label' => $label,
                    'is_summary' => true,
                ];
            }

            return ['rows' => $rows, 'collapsed' => true, 'item_count' => count($items)];
        };

        $totalsPaise = self::traditionalSheetPaise(
            $bridge['bank_closing'] !== null ? $paise($bridge['bank_closing']) : null,
            $paise($bridge['siso_net']),
            $bridge['opening_diff'] !== null ? $paise($bridge['opening_diff']) : null,
            $paise($bridge['breaks_total']),
            $secAPaise,
            $secBPaise,
            $secCPaise,
            $secDPaise,
            $paise($bridge['total_adj_net']),
            $bridge['erp_closing'] !== null ? $paise($bridge['erp_closing']) : null
        );

        $secAData = $collapse($secA, $full);
        $secBData = $collapse($secB, $full);
        $secCData = $collapse($secC, $full);
        $secDData = $collapse($secD, $full);

        return [
            'full' => $full,
            'has_collapsed_sections' => $secAData['collapsed'] || $secBData['collapsed'] || $secCData['collapsed'] || $secDData['collapsed'],
            'period_from' => $summary['period_from'] ?? $session->statement->date_from->toDateString(),
            'period_to' => $summary['period_to'] ?? $session->statement->date_to->toDateString(),
            'bank_opening' => $bridge['bank_opening'],
            'erp_opening' => $summary['erp_opening'] ?? null,
            'siso_count' => $exec['coverage']['bank_siso_count'],
            'siso_dr' => $bridge['siso_dr'],
            'siso_cr' => $bridge['siso_cr'],
            'rounding_adj_net' => $bridge['rounding_adj_net'],
            'manual_var_net' => $bridge['manual_var_net'],
            'breaks_count' => $bridge['breaks_count'],
            'order_basis' => $summary['bank_order_basis'] ?? 'source_row',
            'source_issues' => $exec['source_issues'],
            'totals' => array_map($dec, $totalsPaise),
            'totals_paise' => $totalsPaise,
            'sections' => [
                'A' => $secAData + [
                    'op' => 'LESS',
                    'code' => 'A)',
                    'title' => 'Payment made in ERP, not yet presented into bank',
                    'total' => $dec($secAPaise),
                    'total_paise' => $secAPaise,
                ],
                'B' => $secBData + [
                    'op' => 'LESS',
                    'code' => 'B)',
                    'title' => 'Bank credited amount, not yet reflected in bank book',
                    'total' => $dec($secBPaise),
                    'total_paise' => $secBPaise,
                ],
                'C' => $secCData + [
                    'op' => 'ADD',
                    'code' => 'C)',
                    'title' => 'Bank debited amount, not yet reflected in bank book',
                    'total' => $dec($secCPaise),
                    'total_paise' => $secCPaise,
                ],
                'D' => $secDData + [
                    'op' => 'ADD',
                    'code' => 'D)',
                    'title' => 'Amount credited / received in bank book, not yet reflected in bank statement',
                    'total' => $dec($secDPaise),
                    'total_paise' => $secDPaise,
                ],
            ],
        ];
    }
}
