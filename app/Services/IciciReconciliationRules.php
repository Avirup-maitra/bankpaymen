<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Reusable ICICI finalization policy. Each allocation is proposed before any row is
 * consumed. Exact paise, bounded dates, identified parties and reciprocal uniqueness
 * are mandatory; no session IDs, invoice IDs or source-row numbers are hard-coded.
 */
class IciciReconciliationRules
{
    private array $identities = [];
    private array $proposals = [];
    private array $holds = [];
    private array $usedErp = [];
    private array $usedBank = [];

    public function apply(Collection $erp, Collection $bank, array $bridge, array $period, int $tolerance, array &$er, array &$br): array
    {
        $this->identities = $this->proposals = $this->holds = $this->usedErp = $this->usedBank = [];
        foreach ($er as $id => $p) {
            if (in_array($p['brs_status'], ['matched', 'batch_matched'], true)) {
                $this->usedErp[$id] = true;
            }
        }
        foreach ($br as $id => $p) {
            if (in_array($p['brs_status'], ['matched', 'batch_matched'], true)) {
                $this->usedBank[$id] = true;
            }
        }
        $availableE = $erp->reject(fn ($e) => isset($this->usedErp[$e->id]));
        $availableB = $bank->reject(fn ($b) => isset($this->usedBank[$b->id]));
        $byAmount = [];
        foreach ($availableB as $b) {
            $byAmount[$b->direction.'|'.$b->amount][] = $b;
        }
        // Full beneficiary/check/UTR links and exact narration identities, including delayed clearing.
        foreach ($availableE as $e) {
            $pool = $byAmount[$e->bank_direction.'|'.$e->amount] ?? [];
            if (count($pool) > 500) {
                $this->holds[$e->id] = 'candidate_limit';
                continue;
            }
            foreach ($pool as $b) {
                if (! $this->within($e, $b, $tolerance, 15)) {
                    continue;
                }
                $identity = $this->identity($e, $b);
                $payment = $bridge['entries'][$e->id] ?? null;
                $h2h = $payment && $this->paymentIdentity($e, $payment)
                    && abs($this->day($b, 'value_date') - $this->dateDay($payment['date'])) <= $tolerance;
                if (! $identity && $h2h && $this->nameEvidence($payment['beneficiary_name'], $b->narration)) {
                    $identity = 'h2h_beneficiary';
                }
                $ref = $h2h && $this->paymentReference($payment, $b);
                if (! $identity && ! $ref) {
                    continue;
                }
                $rule = $ref ? 'icici_h2h_check_utr' : ($h2h ? 'icici_h2h_internal_sequence' : 'icici_'.$identity);
                if ($this->day($b, 'value_date') - $this->day($e, 'entry_date') > $tolerance) {
                    $rule = 'icici_delayed_identity';
                }
                $this->propose([$e->id], [$b->id], $rule, $erp, $bank, $bridge, $period, $er,
                    ['identity' => $identity, 'h2h' => $h2h ? $payment : null]);
            }
        }
        // Apply the configured posting window first. Extended clearings are a fallback,
        // and cannot compete with a supported candidate already in the primary window.
        $primaryE = $primaryB = $primaryBCount = $primaryECount = [];
        foreach ($this->proposals as $p) if ($p['rule'] !== 'icici_delayed_identity') {
            foreach ($p['e'] as $id) { $primaryE[$id] = true; $primaryECount[$id] = ($primaryECount[$id] ?? 0) + 1; }
            foreach ($p['b'] as $id) { $primaryB[$id] = true; $primaryBCount[$id] = ($primaryBCount[$id] ?? 0) + 1; }
        }
        $uniquePrimaryB = [];
        foreach ($this->proposals as $key => $p) {
            if ($p['rule'] === 'icici_delayed_identity'
                && (isset($primaryE[$p['e'][0]]) || isset($primaryB[$p['b'][0]]))) {
                unset($this->proposals[$key]);
                continue;
            }
            if ($p['rule'] !== 'icici_delayed_identity' && count($p['e']) === 1 && count($p['b']) === 1
                && ($primaryECount[$p['e'][0]] ?? 0) === 1 && ($primaryBCount[$p['b'][0]] ?? 0) === 1) {
                $uniquePrimaryB[$p['b'][0]] = true;
            }
        }
        // Previously discovered net payroll, unique split and equal-count groups must independently pass the automatic policy.
        $groups = [];
        foreach ($er as $eid => $p) {
            if ($p['brs_status'] !== 'review' || isset($this->usedErp[$eid])) {
                continue;
            }
            $key = $p['match_group_id'] ?: 'single:'.$eid;
            $groups[$key]['e'][] = $eid;
            $ev = $p['match_evidence'] ?? [];
            $sids = $ev['group_statement_line_ids'] ?? $ev['split_statement_line_ids'] ?? [$p['matched_statement_line_id']];
            foreach (array_filter($sids) as $sid) {
                $groups[$key]['b'][$sid] = true;
            }
            $groups[$key]['rule'] = $p['match_rule'];
        }
        foreach ($groups as $g) {
            $eids = $g['e']; $sids = array_keys($g['b'] ?? []);
            if (count($eids) + count($sids) <= 2 || ! $sids) {
                continue;
            }
            $valid = true;
            foreach ($eids as $eid) {
                foreach ($sids as $sid) {
                    $valid = $valid && isset($bank[$sid]) && $this->identity($erp[$eid], $bank[$sid])
                        && $this->within($erp[$eid], $bank[$sid], $tolerance, 15);
                }
            }
            if (! $valid) {
                continue;
            }
            // A split must be unique across all eligible bank rows (excluding lines already uniquely claimed 1:1 in primary proposals).
            if (count($eids) === 1 && count($sids) > 1) {
                $e = $erp[$eids[0]];
                $eligible = $availableB->filter(fn ($b) => $b->direction === $e->bank_direction
                    && (! isset($uniquePrimaryB[$b->id]) || in_array($b->id, $sids, true))
                    && $this->within($e, $b, $tolerance, 5) && $this->identity($e, $b)
                    && BankStatementParser::paise($b->amount) < BankStatementParser::paise($e->amount))->values();
                $sameDayPool = $eligible->filter(fn ($b) => $this->day($b, 'value_date') === $this->day($e, 'entry_date'))->values()->all();
                $allFromSameDay = count($sameDayPool) >= count($sids)
                    && ! array_diff($sids, array_map(fn ($b) => $b->id, $sameDayPool));
                $pool = ($allFromSameDay && count($eligible) > 16) ? $sameDayPool : $eligible->all();
                $unique = $this->uniqueSubset($pool, BankStatementParser::paise($e->amount));
                if ($unique === null || array_diff($unique, $sids) || array_diff($sids, $unique)) {
                    $this->holds[$e->id] = 'ambiguous_split';
                    continue;
                }
            }
            $rule = match ($g['rule']) {
                'vendor_batch_sum_review' => 'icici_net_payroll_batch',
                'split_bank_tranche_review' => 'icici_unique_split',
                'equal_amount_party_review' => 'icici_equal_count_group',
                default => 'icici_reference_batch',
            };
            $complete = in_array($rule, ['icici_equal_count_group', 'icici_net_payroll_batch'], true);
            $this->propose($eids, $sids, $rule, $erp, $bank, $bridge, $period, $er, ['individual_allocation_known' => false], $complete);
        }
        $this->feeAndLcGroups($availableE, $availableB, $erp, $bank, $bridge, $period, $er);
        $this->dailyTransferGroups($availableE, $availableB, $erp, $bank, $bridge, $period, $er);
        $this->equalCountPurposeGroups($availableE, $availableB, $erp, $bank, $bridge, $period, $er);

        // A complete same-day group may replace only its wholly contained alternatives.
        // Any external claim still blocks the entire group.
        foreach ($this->proposals as $key => $group) {
            if (! isset($this->proposals[$key]) || ! $group['complete_group']) {
                continue;
            }
            foreach ($this->proposals as $otherKey => $other) {
                if ($key !== $otherKey && ! array_diff($other['e'], $group['e']) && ! array_diff($other['b'], $group['b'])) {
                    unset($this->proposals[$otherKey]);
                }
            }
        }
        $eu = $bu = $pu = [];
        foreach ($er as $eid => $state) {
            if (isset($this->usedErp[$eid], $state['match_evidence']['payment_bridge']['payment_id'])) {
                $pu[$state['match_evidence']['payment_bridge']['payment_id']]['existing:'.$eid] = true;
            }
        }
        foreach ($this->proposals as $key => $p) {
            foreach ($p['e'] as $id) $eu[$id][$key] = true;
            foreach ($p['b'] as $id) $bu[$id][$key] = true;
            if ($pid = $p['evidence']['h2h']['payment_id'] ?? null) $pu[$pid][$key] = true;
        }
        $counts = [];
        foreach ($this->proposals as $key => $p) {
            $unique = true;
            foreach ($p['e'] as $id) $unique = $unique && count($eu[$id]) === 1;
            foreach ($p['b'] as $id) $unique = $unique && count($bu[$id]) === 1;
            if ($pid = $p['evidence']['h2h']['payment_id'] ?? null) $unique = $unique && count($pu[$pid]) === 1;
            if (! $unique) {
                foreach ($p['e'] as $id) $this->holds[$id] = 'ambiguous_candidates';
                continue;
            }
            $group = count($p['e']) > 1 || count($p['b']) > 1;
            $gid = $group ? (string) Str::uuid() : null;
            $note = 'Auto-reconciled: '.$p['rule'].'. Exact account, paise, date window and reciprocal allocation verified.';
            foreach ($p['e'] as $id) {
                $evidence = ['decision' => 'auto_reconciled', 'explanation' => $note, 'erp_entry_ids' => $p['e'],
                    'group_statement_line_ids' => $p['b'], 'individual_allocation_known' => ! $group,
                    'signed_erp_paise' => $p['sum'], 'signed_bank_paise' => $p['sum']] + $p['evidence'];
                if ($p['evidence']['h2h'] ?? null) $evidence['payment_bridge'] = $p['evidence']['h2h'];
                $er[$id] = ['brs_status' => $group ? 'batch_matched' : 'matched', 'matched_statement_line_id' => $p['b'][0],
                    'match_rule' => $p['rule'], 'discrepancy_type' => null, 'match_evidence' => $evidence, 'match_group_id' => $gid];
                $this->usedErp[$id] = true;
                $counts[$p['rule']] = ($counts[$p['rule']] ?? 0) + 1;
            }
            foreach ($p['b'] as $id) {
                $br[$id] = ['brs_status' => $group ? 'batch_matched' : 'matched',
                    'erp_cash_book_entry_id' => count($p['e']) === 1 ? $p['e'][0] : null, 'erp_entry_ids' => $p['e'],
                    'variance_amount' => '0.00', 'match_rule' => $p['rule'], 'discrepancy_note' => $note];
                $this->usedBank[$id] = true;
            }
        }
        $reasons = [];
        foreach ($availableE as $e) {
            if (isset($this->usedErp[$e->id])) continue;
            $p = $er[$e->id] ?? null;
            $reason = $this->holds[$e->id] ?? match ($p['brs_status'] ?? '') {
                'amount_mismatch', 'direction_mismatch', 'date_mismatch' => $p['brs_status'],
                'ambiguous' => 'ambiguous_candidates',
                'review' => 'insufficient_identity',
                default => 'no_bank_counterpart',
            };
            if (! empty($bridge['unpaid_entries'][$e->id])) $reason = 'h2h_rejection_conflict';
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            $er[$e->id] = [
                'brs_status' => 'manual_action', 'matched_statement_line_id' => null, 'match_group_id' => null,
                'match_rule' => $p['match_rule'] ?? null, 'discrepancy_type' => $reason,
                'match_evidence' => ['explanation' => self::reasonLabel($reason),
                    'exception_reason' => $reason, 'candidate_evidence' => $p['match_evidence'] ?? null,
                    'candidate_bank_line_id' => $p['matched_statement_line_id'] ?? null,
                    'h2h_exceptions' => $bridge['unpaid_entries'][$e->id] ?? []],
            ];
        }
        foreach ($availableB as $b) {
            if (isset($this->usedBank[$b->id])) continue;
            if (in_array($br[$b->id]['brs_status'] ?? '', ['review', 'ambiguous'], true)) {
                $br[$b->id] = ['brs_status' => 'manual_action', 'erp_cash_book_entry_id' => null, 'erp_entry_ids' => null,
                    'variance_amount' => '0.00', 'match_rule' => null,
                    'discrepancy_note' => 'Manual action required: identity/allocation is not uniquely established; inspect the source evidence.'];
            }
        }
        return ['version' => 1, 'rules' => $counts, 'erp_exception_reasons' => $reasons, 'proposals' => count($this->proposals)];
    }

    private function propose(array $eids, array $bids, string $rule, Collection $erp, Collection $bank, array $bridge, array $period, array $existing, array $evidence = [], bool $complete = false): void
    {
        sort($eids); sort($bids);
        $es = $bs = 0;
        foreach ($eids as $id) {
            if (isset($this->usedErp[$id]) || ! empty($bridge['unpaid_entries'][$id])
                || in_array($existing[$id]['brs_status'] ?? '', ['amount_mismatch', 'direction_mismatch'], true)) return;
            $e = $erp[$id];
            $es += BankStatementParser::paise($e->amount) * ($e->bank_direction === 'DR' ? 1 : -1);
        }
        foreach ($bids as $id) {
            if (! isset($bank[$id]) || isset($this->usedBank[$id])) return;
            $b = $bank[$id];
            if (isset($period['review_rows'][$b->source_row])) {
                foreach ($eids as $eid) $this->holds[$eid] = 'source_balance_break';
                return;
            }
            foreach ($eids as $eid) if ($this->referenceConflict($erp[$eid], $b)) return;
            $bs += BankStatementParser::paise($b->amount) * ($b->direction === 'DR' ? 1 : -1);
        }
        if ($es !== $bs || $es === 0) return;
        $key = implode(',', $eids).'|'.implode(',', $bids);
        if (! isset($this->proposals[$key]) || $complete) {
            $this->proposals[$key] = ['e' => $eids, 'b' => $bids, 'rule' => $rule,
                'sum' => $es, 'evidence' => $evidence, 'complete_group' => $complete];
        }
    }

    public static function party(string $name): string
    {
        $name = strtoupper($name);
        $name = preg_replace('/^\d{4,8}(?:\s*-\s*|\s+)/', '', $name);
        $name = preg_replace('/(?:\(\s*PAN\b.*$|\bPAN\s*(?:NO\.?|NUMBER)?\s*[:.].*$|\bPAN\s+NO\.?\b.*$)/', '', $name);
        $name = preg_replace('/^\s*(?:MR|MRS|MS|DR|SHRI|SRI)\b\.?\s*/', '', $name);
        $name = preg_replace('/\b(?:PRIVATE|PVT|LIMITED|LTD|COMPANY|CO|AND|CMD)\b/', '', $name);
        return preg_replace('/[^A-Z0-9]/', '', $name);
    }

    public function identity($e, $b): ?string
    {
        $key = $e->id.':'.$b->id;
        if (array_key_exists($key, $this->identities)) return $this->identities[$key];
        $n = strtoupper((string) $b->narration);
        $text = strtoupper($e->vendor_name.' '.$e->invoice_num.' '.$e->description);
        $isEmp = (bool) preg_match('/^(\d{4,8})[-\s]/', (string) $e->vendor_name, $em);
        $isPayroll = $isEmp && preg_match('/SALARY|PAYROLL/', $n);
        $isEmpCms = $isEmp && str_starts_with($n, 'CMS/') && str_starts_with(strtoupper((string) $e->invoice_num), $em[1].'/');
        $identity = $this->nameEvidence((string) $e->vendor_name, $n, $isPayroll, $isEmpCms);
        if (! $identity && str_starts_with(strtoupper((string) $e->invoice_num), 'BALMER/')
            && str_contains(self::party($n), 'BALMERLAWRIE')) $identity = 'travel_agent';
        if (! $identity && (str_contains($n, 'PREPAID CARD') || str_contains($n, 'PREPAID POOL'))
            && (str_contains($text, 'CASH CARD') || str_contains($text, 'CARD-CANCEL') || preg_match('#/CAR(?:D)?/#', (string) $e->invoice_num) || str_contains($text, '-CARD-'))) $identity = 'prepaid_card';
        if (! $identity && str_contains($n, 'BG STAMP PAPER') && str_contains($text, 'BG STAMP PAPER')) $identity = 'stamp_service';
        if (! $identity && preg_match('#^GIB/\d+/\s*(DTAX|GST|EPFO|STAX)\b#', $n, $m)) {
            $valid = match ($m[1]) {
                'DTAX' => preg_match('/INCOME TAX|\bTDS\b|\/ITD\//', $text),
                'GST' => preg_match('/GOODS AND SERVICES TAX|\bGST\b/', $text),
                'EPFO' => preg_match('/PROVIDENT FUND|\bEPFO\b|\bPF-/', $text),
                'STAX' => preg_match('/PROFESSIONAL TAX|P[.\s-]?TAX/', $text),
            };
            if ($valid) $identity = 'statutory_'.$m[1];
        }
        if (! $identity && preg_match('/PROFESSIONAL\s*TAX|P[.\s-]?TAX/', $text)
            && preg_match('/GRIPS|SBI MOPS|DIRC OF A|DIRECTORAT/', $n)) $identity = 'professional_tax';
        if (! $identity && str_contains($n, 'WORLDLINE') && preg_match('/\bALC\b|LABO[U]?R/', $text)) $identity = 'worldline_labor';
        if (! $identity && str_contains($n, 'SBI MOPS') && preg_match('/TENDER\s*FEE/', $text)) $identity = 'tender_fee';
        return $this->identities[$key] = $identity;
    }

    private function nameEvidence(string $name, string $narration, bool $payroll = false, bool $empCms = false): ?string
    {
        $party = self::party($name);
        if (strlen($party) < 4 || in_array($party, ['ICICIBANK', 'BANK', 'SUPPLIER', 'CARD', 'SALARY', 'PAYMENT'], true)) return null;
        $upper = strtoupper($narration);
        $segments = preg_split('#/#', $upper) ?: [];
        if (preg_match('/^CMS\/[^\/]*\/(.+)$/', $upper, $m)) $segments[] = trim($m[1]);
        if (preg_match('/^TRF\s+TO\s+FD\/RD\s+[0-9]+\s+(.+)$/', $upper, $m)) $segments[] = trim($m[1]);
        if (preg_match('/^(?:NEFT|RTGS)-[A-Z0-9]+-([^-]+)-/', $upper, $m)) $segments[] = $m[1];
        $variants = [$party => 'exact_party'];
        $raw = preg_replace('/^\d{4,8}(?:\s*-\s*|\s+)/', '', strtoupper($name));
        $raw = preg_replace('/(?:\(\s*PAN\b.*$|\bPAN\s*(?:NO\.?|NUMBER)?\s*[:.].*$|\bPAN\s+NO\.?\b.*$)/', '', $raw);
        $rawAlnum = preg_replace('/[^A-Z0-9]/', '', preg_replace('/^\s*(?:MR|MRS|MS|DR|SHRI|SRI)\b\.?\s*/', '', $raw));
        if ($rawAlnum !== '') $variants[$rawAlnum] ??= 'exact_party';
        if (preg_match('/\b(?:PRIVATE|PVT|LIMITED|LTD|COMPANY|CO)\b/', $raw)) {
            // Compare whole legal-name variants; never remove CO/AND substrings from a person's name.
            $legal = str_replace('&', ' AND ', $raw);
            foreach (['PRIVATE', 'PVT', ''] as $pvt) foreach (['CO', 'COMPANY', ''] as $co) foreach (['INDIA', 'I'] as $india) foreach (['AND', ''] as $and) {
                $v = preg_replace('/\b(?:PRIVATE|PVT)\b/', $pvt, $legal);
                $v = preg_replace('/\b(?:CO|COMPANY)\b/', $co, $v);
                $v = preg_replace('/\bINDIA\b/', $india, $v);
                $v = preg_replace('/\bAND\b/', $and, $v);
                foreach (['LTD', 'LIMITED', ''] as $ltd) {
                    $c = preg_replace('/\b(?:LTD|LIMITED)\b/', $ltd, $v);
                    $alnum = preg_replace('/[^A-Z0-9]/', '', $c);
                    if ($alnum !== '') $variants[$alnum] ??= 'legal_name';
                }
            }
        }
        if ($payroll) foreach ($this->employeeVariants($name) as $v) $variants[$v] ??= 'payroll_abbreviation';
        if ($empCms) foreach ($this->employeeCmsMiddleVariants($name) as $v) $variants[$v] ??= 'payroll_abbreviation';
        foreach ($segments as $segment) {
            $keys = [self::party($segment), preg_replace('/[^A-Z0-9]/', '', $segment)];
            foreach ($keys as $key) {
                if ($key === '') continue;
                if (isset($variants[$key])) return $variants[$key];
                if (strlen($key) >= 14) {
                    foreach ($variants as $variant => $_rule) {
                        if (strlen($variant) > strlen($key) && str_starts_with($variant, $key)) {
                            return 'truncated_party';
                        }
                    }
                }
            }
        }
        return null;
    }

    private function employeeVariants(string $name): array
    {
        $raw = preg_replace('/^\d{4,8}(?:\s*-\s*|\s+)/', '', strtoupper($name));
        $raw = preg_replace('/(?:\(\s*PAN\b.*$|\bPAN\s*(?:NO\.?|NUMBER)?\s*[:.].*$|\bPAN\s+NO\.?\b.*$)/', '', $raw);
        $raw = preg_replace('/^\s*(?:MR|MRS|MS|DR|SHRI|SRI)\b\.?\s*/', '', $raw);
        $words = preg_split('/[^A-Z]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        if (count($words) >= 2 && in_array($words[0], ['MD', 'SK'], true)) {
            $rest = array_slice($words, 1);
            $restJoined = implode('', $rest);
            if (count($rest) >= 2 && strlen($restJoined) >= 7) {
                $out[] = $restJoined;
            }
        }
        if (count($words) === 2 && strlen($words[0]) >= 3 && strlen($words[1]) >= 4) {
            $out[] = $words[0].'KUMAR'.$words[1];
            $out[] = $words[0].'KR'.$words[1];
            return array_values(array_unique($out));
        }
        if (count($words) < 3 || count($words) > 4 || strlen($words[0]) < 4 || strlen(end($words)) < 2) return array_values(array_unique($out));
        $first = array_shift($words); $last = array_pop($words);
        $middle = implode('', $words);
        $out[] = $first.$last;
        $out[] = $first.implode('', array_map(fn ($w) => $w[0], $words)).$last;
        $out[] = $first.str_replace(['KUMAR', 'CHANDRA'], ['KR', 'CH'], $middle).$last;
        $out[] = $first.str_replace(['KR', 'CH'], ['KUMAR', 'CHANDRA'], $middle).$last;
        return array_values(array_unique($out));
    }

    private function employeeCmsMiddleVariants(string $name): array
    {
        $raw = preg_replace('/^\d{4,8}(?:\s*-\s*|\s+)/', '', strtoupper($name));
        $raw = preg_replace('/^\s*(?:MR|MRS|MS|DR|SHRI|SRI)\b\.?\s*/', '', $raw);
        $words = preg_split('/[^A-Z]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) !== 3 || strlen($words[0]) < 4 || strlen($words[2]) < 4) return [];
        if (! in_array($words[1], ['KUMAR', 'KR', 'CHANDRA', 'CH', 'PRASAD', 'KANTI', 'NATH'], true)) return [];
        return [$words[0].$words[2], $words[0].str_replace(['KUMAR', 'CHANDRA'], ['KR', 'CH'], $words[1]).$words[2]];
    }

    private function paymentIdentity($e, array $p): bool
    {
        if ($p['invoice_verified'] ?? false) return true;
        return ($p['link'] ?? '') === 'check_and_beneficiary'
            && (self::party($e->vendor_name) === self::party($p['beneficiary_name'])
                || (preg_match('/^\d{4,8}[-\s]/', (string)$e->vendor_name)
                    && in_array(self::party($p['beneficiary_name']), $this->employeeVariants($e->vendor_name), true))
                || (str_starts_with(strtoupper((string) $e->invoice_num), 'BALMER/') && self::party($p['beneficiary_name']) === 'BALMERLAWRIE'));
    }

    private function paymentReference(array $p, $b): bool
    {
        foreach ($b->references ?? [] as $ref) {
            if (isset($p['keys']['TYPED:'.StatementReferences::key($ref)])) return true;
        }
        return false;
    }

    private function referenceConflict($e, $b): bool
    {
        foreach (['UTR', 'CMS'] as $type) {
            $a = array_column(array_filter($e->references ?? [], fn ($r) => $r['type'] === $type), 'value');
            $c = array_column(array_filter($b->references ?? [], fn ($r) => $r['type'] === $type), 'value');
            if ($a && $c && ! array_intersect($a, $c)) return true;
        }
        return false;
    }

    private function within($e, $b, int $early, int $late): bool
    {
        $days = $this->day($b, 'value_date') - $this->day($e, 'entry_date');
        return $days >= -$early && $days <= $late;
    }

    private function uniqueSubset(array $pool, int $target): ?array
    {
        if (count($pool) > 16) return null;
        $hits = [];
        $walk = function ($i, $left, $ids) use (&$walk, &$hits, $pool) {
            if (count($hits) > 1) return;
            if ($left === 0 && count($ids) >= 2) { $hits[] = $ids; return; }
            if ($i >= count($pool) || $left <= 0 || count($ids) >= 5) return;
            $walk($i + 1, $left - BankStatementParser::paise($pool[$i]->amount), [...$ids, $pool[$i]->id]);
            $walk($i + 1, $left, $ids);
        };
        $walk(0, $target, []);
        return count($hits) === 1 ? $hits[0] : null;
    }

    private function feeAndLcGroups($ae, $ab, $erp, $bank, $bridge, $period, $er): void
    {
        $ordered = $ab->sortBy('source_row')->values();
        foreach ($ordered as $i => $b) {
            if (! preg_match('/^SISO CHARGES FOR /i', $b->narration) || $b->direction !== 'DR') continue;
            $next = [$ordered[$i+1] ?? null, $ordered[$i+2] ?? null];
            if (! $next[0] || ! $next[1] || $next[0]->source_row !== $b->source_row+1 || $next[1]->source_row !== $b->source_row+2) continue;
            $types = [];
            foreach ($next as $tax) {
                if ($tax->direction !== 'DR' || $this->day($tax,'value_date') !== $this->day($b,'value_date')
                    || ! preg_match('/^(CGST|SGST)\d+$/', $tax->narration, $m)
                    || BankStatementParser::paise($tax->amount)*100 !== BankStatementParser::paise($b->amount)*9) continue 2;
                $types[$m[1]] = true;
            }
            if (count($types) !== 2) continue;
            foreach ($ae as $e) {
                if ($e->bank_direction === 'DR' && $this->day($e,'entry_date') === $this->day($b,'value_date')
                    && self::party((string)$e->description) === self::party($b->narration)) {
                    $this->propose([$e->id], [$b->id,$next[0]->id,$next[1]->id], 'icici_fee_plus_gst', $erp,$bank,$bridge,$period,$er,
                        ['base_charge_paise'=>BankStatementParser::paise($b->amount),'tax_rate_each_percent'=>9]);
                }
            }
        }
        $services = [];
        foreach ($ab as $b) {
            if (preg_match('#^NTS/(?:DE-)?([A-Z0-9]+)[ /-]#i', $b->narration, $m)) {
                $services[$this->day($b,'value_date').'|'.$m[1]][] = $b;
            }
        }
        $families = [];
        foreach ($ae as $e) if ($e->invoice_num) {
            $base = preg_replace('#/BCH$#i', '', $e->invoice_num);
            $families[$this->day($e,'entry_date').'|'.$base][] = $e;
        }
        foreach ($families as $family) {
            if (count($family)<2 || count($family)>10) continue;
            $principal = null;
            foreach ($family as $e) if (! preg_match('#/BCH$#i', $e->invoice_num) && self::party($e->vendor_name)!=='ICICIBANK') $principal=$e;
            if (! $principal) continue;
            foreach ($services as $service) {
                if (count($service)<2 || count($service)>10 || ! $this->within($principal,$service[0],3,3)) continue;
                $named = false;
                foreach ($service as $b) $named = $named || (bool)$this->identity($principal,$b);
                if (! $named) continue;
                $this->propose(array_map(fn($e)=>$e->id,$family), array_map(fn($b)=>$b->id,$service),
                    'icici_lc_invoice_fee_family',$erp,$bank,$bridge,$period,$er,['individual_allocation_known'=>false]);
            }
        }
    }

    private function dailyTransferGroups($ae, $ab, $erp, $bank, $bridge, $period, $er): void
    {
        $groups = [];
        foreach ($ae as $e) {
            if (! preg_match('/FUND TRANSFER|AMOUNT REMITTED TO HO/i', (string)$e->description)) continue;
            $groups[$this->day($e,'entry_date').'|'.$e->bank_direction.'|'.self::party($e->vendor_name)][]=$e;
        }
        foreach ($groups as $entries) {
            $e=$entries[0];
            $lines=$ab->filter(fn($b)=>$b->direction===$e->bank_direction && $this->day($b,'value_date')===$this->day($e,'entry_date')
                && in_array($this->identity($e,$b),['exact_party','exact_remitter','legal_name'],true))->values()->all();
            if (count($entries)+count($lines)<3 || count($entries)>100 || count($lines)>100 || !$lines) continue;
            $this->propose(array_map(fn($e)=>$e->id,$entries),array_map(fn($b)=>$b->id,$lines),
                'icici_daily_transfer_group',$erp,$bank,$bridge,$period,$er,['individual_allocation_known'=>false],true);
        }
    }

    private function equalCountPurposeGroups($ae, $ab, $erp, $bank, $bridge, $period, $er): void
    {
        $erpGroups = [];
        foreach ($ae as $e) {
            $text = strtoupper($e->vendor_name.' '.$e->invoice_num.' '.$e->description);
            if (preg_match('#/CAR(?:D)?/#', (string) $e->invoice_num) || str_contains($text, 'CASH CARD')) {
                $erpGroups['prepaid_card|'.$this->day($e, 'entry_date').'|'.$e->bank_direction.'|'.$e->amount][] = $e;
            }
        }
        $bankGroups = [];
        foreach ($ab as $b) {
            $n = strtoupper((string) $b->narration);
            if (str_contains($n, 'PREPAID CARD') || str_contains($n, 'PREPAID POOL')) {
                $bankGroups['prepaid_card|'.$this->day($b, 'value_date').'|'.$b->direction.'|'.$b->amount][] = $b;
            }
        }
        foreach ($erpGroups as $k => $entries) {
            $lines = $bankGroups[$k] ?? [];
            if (count($entries) >= 2 && count($entries) === count($lines)) {
                $this->propose(
                    array_map(fn ($e) => $e->id, $entries),
                    array_map(fn ($b) => $b->id, $lines),
                    'icici_equal_count_group',
                    $erp,
                    $bank,
                    $bridge,
                    $period,
                    $er,
                    ['individual_allocation_known' => false, 'identity' => 'prepaid_card'],
                    true
                );
            }
        }
    }

    private function day($row, string $field): int { return $this->dateDay($row->getRawOriginal($field)); }
    private function dateDay(string $date): int { return (int)floor(strtotime(substr($date,0,10).' UTC')/86400); }

    public static function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'source_balance_break' => 'Manual action required: candidate touches a source running-balance break.',
            'h2h_rejection_conflict' => 'Manual action required: rejected/unpaid H2H response conflicts with settlement evidence.',
            'ambiguous_split', 'ambiguous_candidates', 'candidate_limit' => 'Manual action required: competing allocations cannot be uniquely established.',
            'amount_mismatch' => 'Manual action required: ERP and bank amounts differ; no rounding adjustment was posted.',
            'direction_mismatch' => 'Manual action required: ERP and bank debit/credit directions conflict.',
            'date_mismatch' => 'Manual action required: reference clearing lies outside the permitted date window.',
            'insufficient_identity' => 'Manual action required: amount/date agree but party or payment identity is not established.',
            default => 'Manual action required: no uniquely supported bank counterpart; check missing source coverage or outstanding payment.',
        };
    }
}
