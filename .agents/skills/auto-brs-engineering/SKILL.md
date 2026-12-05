---
name: auto-brs-engineering
description: >-
  Workflow for diagnosing Two-Book / Three-Way BRS exceptions in live SQLite/MySQL
  sessions and extending deterministic, audit-safe Auto-BRS rules (ICICI & SBI)
  without sacrificing paise conservation or uniqueness invariants. Use whenever the
  user asks to improve automatic BRS matching, analyze BRS sessions, or extend
  SBI/ICICI reconciliation coverage.
---

# Auto-BRS Diagnostic & Extension Runbook

Follow this systematic process instead of adding ad-hoc review heuristics.

## Step 1: Audit Real Unresolved Data Before Writing Code

Inspect the latest `DirectBrsSession` in `.local/database.sqlite` using a helper script in scratch that loads `dev/environment.php` before `vendor/autoload.php`:

1. Group `direct_brs_erp_states` + `erp_cash_book_entries` by `brs_status`, `match_rule`, and `discrepancy_type` (`erp_exception_reasons`).
2. Group `direct_brs_line_states` + `bank_statement_lines` by `brs_status` and `match_rule`.
3. Inspect the highest-value samples inside `insufficient_identity`, `no_bank_counterpart`, and `ambiguous_candidates` along with candidate bank lines in the ±15d date window matching the exact amount and direction.

## Step 2: Classify Each Pattern Strictly

Before adding a rule, verify which bucket a recurring mismatch belongs to:
- **Deterministic safe pattern** (can auto-finalize in `*ReconciliationRules`): Exact signed paise conservation + unambiguous party/reference/purpose evidence on *both* sides + global uniqueness across candidates.
- **Group / Batch pattern** (`N:1`, `1:N`, `N:M`): Only auto-finalize if whole-group net paise matches cleanly and either no competing external claim exists (`complete_group`) or subset decomposition is strictly unique (`uniqueSubset`).
- **Genuine exception** (must remain `manual_action`): Running-balance break neighbors, unpaid/rejected H2H conflicts, non-unique identical same-day transfers/GST challans, paise discrepancies, or truly missing counterparts.

## Step 3: Implement Inside Dedicated Policy Classes

- Keep `DirectBrsPeriod`, `DirectBrsPaymentBridge`, `BrsResponseReferenceIndex`, and `BrsApprovalEvidence` intact.
- Add ICICI automatic rules in `app/Services/IciciReconciliationRules.php` and mirror the same propose-then-verify pattern when building SBI automatic rules.
- Never silently auto-confirm a row that fails exact paise conservation, H2H status validation, or reciprocal uniqueness.

## Step 4: Verify with Fixture DataProviders & Full Test Suite

1. Add test cases (including negative/rejection guard cases proving partial names, wrong directions, balance breaks, phonetic guesses, and competing splits stay blocked) in `tests/Feature/IciciAutomaticBrsTest.php`, `tests/Feature/DirectBrsSafetyTest.php`, or `tests/Feature/DirectTwoBookBrsTest.php`.
2. Run tests sequentially (`BypassSandbox: true` on Windows):
   `php -d opcache.enable_cli=0 -d memory_limit=512M vendor/bin/phpunit`
3. Verify zero route/view compilation errors (`php -d opcache.enable_cli=0 dev/artisan.php route:cache` / `view:cache`, then clear).
4. Re-check `adjusted_proof_difference === '0.00'` and `review === 0` (for automatic runs).
