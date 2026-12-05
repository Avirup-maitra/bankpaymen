# Workspace Engineering Rules — Pay Transaction & Two-Book BRS

These project-wide architectural and reconciliation principles capture lessons learned from moving BRS Engine v3 (review-queue heavy) to Auto-BRS Engine v5 (deterministic auto-finalization verified on ICICI Session #8). Follow these strictly on every BRS, H2H, Cash Book, or bank-module change.

## 1. Core Auto-BRS Decision Model

- **Finalize uniquely verified matches automatically; never bury valid matches in a manual review queue.**
  If ERP and Bank agree on exact account, signed integer paise, bounded date window, and a uniquely verified identity link (party, legal-name variant, ≥14-char prefix, payroll abbreviation, purpose/statutory rule, H2H UTR/check, or unique group/split), mark them `matched` or `batch_matched` automatically. Reserve `manual_action` strictly for rows that genuinely lack proof.
- **Separate policy from plumbing.**
  Keep period & balance-break verification (`DirectBrsPeriod`), H2H 3-way indexing (`DirectBrsPaymentBridge`, `BrsResponseReferenceIndex`), approval hashing (`BrsApprovalEvidence`), and bank-specific finalization policies (`IciciReconciliationRules`, future SBI auto-rules) in cohesive, testable classes rather than monolithic conditionals.

## 2. Mandatory Mathematical & Accounting Invariants

- **Exact integer paise conservation**: Every 1:1 or `N:M` proposal must conserve exact signed paise (`ERP sum === Bank sum !== 0`). Zero unverified rounding offsets (`amount_mismatch` stays an exception unless explicitly authorized).
- **Propose-then-verify global uniqueness**: Never greedily consume rows one rule at a time where two rules or candidates could collide. Collect all valid proposals first, enforce reciprocal 1-to-1 uniqueness across ERP IDs, Bank line IDs, and H2H `payment_id`s, and send any collision to `ambiguous_candidates`.
- **Unique subset sums for splits (`1:N`)**: A split proposal (`uniqueSubset`) is valid only if *exactly one* subset of eligible bank lines equals the ERP paise total across the entire candidate pool; multiple valid subsets must fail closed as `ambiguous_split`.
- **Hard safety blocks (fail closed, never guess)**:
  - `source_balance_break`: Never auto-match bank rows adjacent to a running-balance break.
  - `h2h_rejection_conflict`: Never auto-match an ERP row whose latest H2H `payment_identity` status is rejected/unpaid or conflicts with settlement evidence.
  - `UTR`/`CMS` conflicts: Never pair rows carrying conflicting typed `UTR` or `CMS` references.
  - **Primary window first**: Delayed clearings (e.g., 4–15 days) are fallback only and must never compete with candidates inside the primary tolerance window.

## 3. Deterministic Identity Rules (No Unsafe Fuzziness)

- **Never rely on phonetic approximations for auto-finalization.** Phonetic guesses are not audit proof.
- **Scoped normalization only**:
  - Legal-name permutations (`LTD`/`LIMITED`, `CO`/`COMPANY`, `INDIA`/`I`, `AND`/`&`) only when corporate legal suffixes exist—never corrupt personal employee names.
  - Truncated party prefixes require **≥14 alphanumeric characters** (`truncated_party`) or an approved bank-statement truncation rule; short prefixes are insufficient.
  - Employee middle-name abbreviations (`KR`, `CH`, initials) apply **only** when ERP carries an employee prefix (`^\d{4,8}[-\s]`) AND statement narration indicates salary/payroll.
  - Purpose & statutory matches (`GIB/.../GST|DTAX|EPFO|STAX`, `GRIPS`/`SBI MOPS`, `PREPAID CARD`, `BG STAMP PAPER`, `BALMER/`) require *both* sides to agree—bank code alone without matching ERP purpose/tax context must not auto-match.
- **Always emit structured exception diagnostics (`erp_exception_reasons`)**: Classify every unresolved ERP row explicitly (`no_bank_counterpart`, `insufficient_identity`, `ambiguous_candidates`, `ambiguous_split`, `amount_mismatch`, `direction_mismatch`, `date_mismatch`, `source_balance_break`, `h2h_rejection_conflict`, `candidate_limit`) and verify `adjusted_proof_difference == 0.00`.

## 4. Separation of Non-ERP Sweeps & Production Scale

- Isolate SISO / sweep facilities (`REVERSAL OF SI`, `TRANSFER FROM/TO`, `AUTO SWEEP`, `TRF TO MOD`) into `unbooked_sweep` excluded from operational unbooked totals.
- Preserve strict leading-zero account behavior where bank formats require it (ICICI), and normalize cross-width CBS padding (`11 <-> 17` digits) strictly scoped to `SBI` (≥10 unpadded digits).
- Never use unindexed `TEXT LIKE` scans in H2H lookups—use indexed columns and `bank_transaction_references` (`BrsResponseReferenceIndex`).
- Always verify changes by adding deterministic fixture/data-provider tests (`IciciAutomaticBrsTest` / `DirectTwoBookBrsTest` / `DirectBrsSafetyTest`) confirming 0 review leaks, conserved paise, and 0 bank-line reuse, then running full PHPUnit (`php -d opcache.enable_cli=0 -d memory_limit=512M vendor/bin/phpunit`).
