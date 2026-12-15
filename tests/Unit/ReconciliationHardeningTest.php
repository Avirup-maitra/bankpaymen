<?php

namespace Tests\Unit;

use App\Services\BrsAgeingAndBounceService;
use App\Services\BrsCloseWorkflow;
use App\Services\BrsOverlapDetector;
use App\Services\BrsPolicyRegistry;
use App\Services\DirectBrsPaymentBridge;
use App\Services\IciciReconciliationRules;
use App\Services\ReconciliationService;
use App\Services\SbiReconciliationRules;
use Carbon\Carbon;
use InvalidArgumentException;
use ReflectionMethod;
use Tests\TestCase;

class ReconciliationHardeningTest extends TestCase
{
    public function test_payment_bridge_beneficiary_match_disables_fuzzy_and_single_token_in_strict_mode(): void
    {
        $bridge = app(DirectBrsPaymentBridge::class);
        $method = new ReflectionMethod($bridge, 'beneficiaryMatches');
        $method->setAccessible(true);

        // Phonetic variance rejected in strict mode, accepted in review-only fuzzy mode
        $this->assertFalse($method->invoke($bridge, '101190-GONESH CHAKRABARTY', 'GANESH CHAKRABORTY', '', false));
        $this->assertTrue($method->invoke($bridge, '101190-GONESH CHAKRABARTY', 'GANESH CHAKRABORTY', '', true));

        // Single generic 4-letter word overlap rejected in strict mode
        $this->assertFalse($method->invoke($bridge, 'TECH ALPHA SOLUTIONS', 'TECH BETA ENTERPRISES', '', false));
        $this->assertTrue($method->invoke($bridge, 'TECH ALPHA SOLUTIONS', 'TECH BETA ENTERPRISES', '', true));

        // Exact party remains accepted in strict mode
        $this->assertTrue($method->invoke($bridge, 'TECH FAB INDUSTRIES', 'TECH FAB INDUSTRIES', '', false));

        // PAN suffixes (complete & width-truncated), M/S, and P.LTD. match cleanly in strict mode
        $this->assertTrue($method->invoke($bridge, 'A1 COMPUTERS', 'A1 COMPUTERS (PAN NO.GWHPS1465', '', false));
        $this->assertTrue($method->invoke($bridge, 'DEBASISH DAS', 'M/S DEBASISH DAS (PAN NO.ACEPD0174G)', '', false));
        $this->assertTrue($method->invoke($bridge, 'TECH FAB PVT LTD', 'TECH FAB P.LTD.', '', false));
    }

    public function test_auto_brs_party_normalization_fixes_ms_pan_pltd_and_corporate_titles(): void
    {
        $this->assertSame('ARJUN PRASAD', \App\Services\AutoBrsRuleEngine::party('M/S ARJUN PRASAD'));
        $this->assertSame('DEBASISH DAS', \App\Services\AutoBrsRuleEngine::party('M/S DEBASISH DAS (PAN NO.ACEPD0174G)'));
        $this->assertSame('A1 COMPUTERS', \App\Services\AutoBrsRuleEngine::party('A1 COMPUTERS (PAN NO.GWHPS1465'));
        $this->assertSame('J K ENGINEERS', \App\Services\AutoBrsRuleEngine::party('J.K.ENGINEERS (PAN NO.AAHPS660'));
        $this->assertSame('TECH FAB PVT LTD', \App\Services\AutoBrsRuleEngine::party('TECH FAB P.LTD.'));
        // Negative guards: never alter standalone P or corporate MR prefix
        $this->assertSame('A P ENGINEERING', \App\Services\AutoBrsRuleEngine::party('A P ENGINEERING'));
        $this->assertSame('MR CONSTRUCTION CO', \App\Services\AutoBrsRuleEngine::party('MR CONSTRUCTION COMPANY'));
        $this->assertSame('RAMESH KUMAR', \App\Services\AutoBrsRuleEngine::party('MR RAMESH KUMAR'));
    }

    public function test_reconciliation_service_excludes_cms_pad_from_exact_lookup_keys(): void
    {
        $keys = ReconciliationService::referenceLookupKeys('CMS00123456');

        $this->assertContains('CMS:00123456', $keys);
        $this->assertContains('REF:00123456', $keys);
        foreach ($keys as $key) {
            $this->assertStringStartsNotWith('CMS_PAD:', $key);
        }
    }

    public function test_overlap_detector_checks_inclusive_date_ranges(): void
    {
        $this->assertTrue(BrsOverlapDetector::rangesOverlap('2026-04-01', '2026-04-30', '2026-04-30', '2026-05-31'));
        $this->assertTrue(BrsOverlapDetector::rangesOverlap('2026-04-10', '2026-04-20', '2026-04-01', '2026-04-30'));
        $this->assertFalse(BrsOverlapDetector::rangesOverlap('2026-04-01', '2026-04-30', '2026-05-01', '2026-05-31'));
        $this->assertFalse(BrsOverlapDetector::rangesOverlap(null, '2026-04-30', '2026-04-01', '2026-04-30'));
    }

    public function test_ageing_buckets_conserve_exact_integer_paise(): void
    {
        $asOf = Carbon::parse('2026-07-01');
        $rows = [
            ['entry_date' => '2026-06-20', 'amount' => '100.25', 'bank_direction' => 'DR'], // 11d -> 0_30
            ['entry_date' => '2026-05-20', 'amount' => '200.50', 'bank_direction' => 'CR'], // 42d -> 31_60
            ['entry_date' => '2026-04-15', 'amount' => '300.10', 'bank_direction' => 'DR'], // 77d -> 61_90
            ['entry_date' => '2026-03-01', 'amount' => '400.15', 'bank_direction' => 'DR'], // 122d -> 90_plus
        ];

        $res = BrsAgeingAndBounceService::bucketRows($rows, $asOf);

        $this->assertSame(4, $res['total_count']);
        $this->assertSame(100100, $res['total_paise']);
        $this->assertSame('1001.00', $res['total_amount']);
        $this->assertSame(1, $res['stale_90_plus_count']);
        $this->assertSame('100.25', $res['buckets']['0_30']['dr_amount']);
        $this->assertSame('200.50', $res['buckets']['31_60']['cr_amount']);
        $this->assertSame('300.10', $res['buckets']['61_90']['dr_amount']);
        $this->assertSame('400.15', $res['buckets']['90_plus']['dr_amount']);
    }

    public function test_policy_registry_resolves_icici_and_sbi_and_rejects_unknown_bank(): void
    {
        $registry = new BrsPolicyRegistry();

        $this->assertSame(['ICICI', 'SBI'], $registry->supportedBanks());
        $this->assertTrue($registry->supports('icici'));
        $this->assertTrue($registry->supports('SBI'));
        $this->assertFalse($registry->supports('HDFC'));
        $this->assertInstanceOf(IciciReconciliationRules::class, $registry->resolve('ICICI'));
        $this->assertInstanceOf(SbiReconciliationRules::class, $registry->resolve('sbi'));

        $this->expectException(InvalidArgumentException::class);
        $registry->resolve('HDFC');
    }

    public function test_close_workflow_enforces_valid_forward_transitions(): void
    {
        $this->assertTrue(BrsCloseWorkflow::canTransition('OPEN', 'REVIEW'));
        $this->assertTrue(BrsCloseWorkflow::canTransition('REVIEW', 'APPROVED'));
        $this->assertTrue(BrsCloseWorkflow::canTransition('APPROVED', 'EXPORTED_TO_ORACLE'));
        $this->assertTrue(BrsCloseWorkflow::canTransition('EXPORTED_TO_ORACLE', 'POSTED'));

        $this->assertFalse(BrsCloseWorkflow::canTransition('OPEN', 'POSTED'));
        $this->assertFalse(BrsCloseWorkflow::canTransition('APPROVED', 'OPEN'));
        $this->assertFalse(BrsCloseWorkflow::canTransition('POSTED', 'APPROVED'));
    }

    public function test_date_swap_guard_catches_2027_sbi_outlier_and_allows_normal_dates(): void
    {
        $now = Carbon::parse('2026-12-15');

        // Exact real SBI outlier: tx_date=2027-05-07 vs liq_date=2025-07-30
        $this->assertTrue(\App\Imports\BankFileImport::hasSuspiciousDateSwap(
            Carbon::parse('2027-05-07'),
            Carbon::parse('2025-07-30'),
            $now
        ));

        // Future transaction date > 30 days beyond today
        $this->assertTrue(\App\Imports\BankFileImport::hasSuspiciousDateSwap(
            Carbon::parse('2027-03-01'),
            null,
            $now
        ));

        // Valid historical transaction cleared 3 days later
        $this->assertFalse(\App\Imports\BankFileImport::hasSuspiciousDateSwap(
            Carbon::parse('2026-12-01'),
            Carbon::parse('2026-12-04'),
            $now
        ));

        // Null transaction date returns false (handled by missing-date validator)
        $this->assertFalse(\App\Imports\BankFileImport::hasSuspiciousDateSwap(null, Carbon::parse('2026-12-01'), $now));
    }

    public function test_new_brs_and_admin_monitoring_routes_have_explicit_policies(): void
    {
        $this->assertSame('reconciliation.approve', \App\Support\AccessRights::ROUTES['brs.close-status'] ?? null);
        $this->assertSame('reconciliation.review', \App\Support\AccessRights::ROUTES['brs.raise-bounces'] ?? null);
        $this->assertSame('users.view', \App\Support\AccessRights::ROUTES['admin.audit-logs'] ?? null);
        $this->assertSame('users.view', \App\Support\AccessRights::ROUTES['admin.audit-logs.export'] ?? null);
        $this->assertSame('config.view', \App\Support\AccessRights::ROUTES['admin.ops-health'] ?? null);
    }
}
