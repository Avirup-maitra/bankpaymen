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

        $this->assertFalse(BrsCloseWorkflow::canTransition('OPEN', 'APPROVED'));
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
        $this->assertSame('reconciliation.run', \App\Support\AccessRights::ROUTES['brs.preflight'] ?? null);
        $this->assertSame('reconciliation.export', \App\Support\AccessRights::ROUTES['brs.export-sheet'] ?? null);
        $this->assertSame('reconciliation.approve', \App\Support\AccessRights::ROUTES['brs.carry-forward'] ?? null);
        $this->assertSame('users.permissions', \App\Support\AccessRights::ROUTES['admin.audit-logs'] ?? null);
        $this->assertSame('users.permissions', \App\Support\AccessRights::ROUTES['admin.audit-logs.export'] ?? null);
        $nonAdmin = new \App\Models\User(['role' => \App\Constants\Role::SUPERUSER, 'is_active' => true, 'permission_overrides' => ['users.view' => true, 'users.permissions' => true]]);
        $this->assertFalse($nonAdmin->isAdmin());
        $this->assertFalse($nonAdmin->hasAccess('users.permissions'));
        $admin = new \App\Models\User(['role' => \App\Constants\Role::ADMIN, 'is_active' => true, 'permission_overrides' => []]);
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue($admin->hasAccess('users.permissions'));
        $this->assertSame('config.view', \App\Support\AccessRights::ROUTES['admin.ops-health'] ?? null);
        $this->assertSame('reconciliation.mapping', \App\Support\AccessRights::ROUTES['reconciliation.mappings.store'] ?? null);
        $this->assertSame('reconciliation.mapping', \App\Support\AccessRights::ROUTES['reconciliation.mappings.destroy'] ?? null);
        $this->assertSame('reconciliation.statements', \App\Support\AccessRights::ROUTES['statements.supersede'] ?? null);
    }

    public function test_statement_chain_link_distinguishes_duplicate_period_from_balance_gap(): void
    {
        $service = app(\App\Services\BrSWorkbenchService::class);
        $method = new ReflectionMethod($service, 'chainLink');
        $method->setAccessible(true);

        $makeStmt = function (int $id, string $from, string $to, string $open, string $close, string $dr, string $cr, int $rows): \App\Models\BankStatement {
            $s = new \App\Models\BankStatement();
            $s->id = $id;
            $s->original_filename = "stmt_{$id}.xls";
            $s->date_from = Carbon::parse($from);
            $s->date_to = Carbon::parse($to);
            $s->row_count = $rows;
            $s->debit_total = $dr;
            $s->credit_total = $cr;
            $s->controls = ['derived_opening_balance' => $open, 'closing_balance' => $close];

            return $s;
        };

        $apr1 = $makeStmt(1, '2026-04-01', '2026-04-30', '278813092.67', '1467242850.87', '17180832450.17', '18260617421.18', 1499);
        $apr2 = $makeStmt(3, '2026-04-01', '2026-04-30', '278813092.67', '1467242850.87', '17180832450.17', '18260617421.18', 1499);
        $aprDiff = $makeStmt(4, '2026-04-01', '2026-04-30', '278813092.67', '1467242851.87', '17180832450.17', '18260617422.18', 1499);
        $mayExact = $makeStmt(5, '2026-05-01', '2026-05-31', '1467242850.87', '1500000000.00', '100.00', '32757249.13', 10);
        $mayGap = $makeStmt(6, '2026-05-01', '2026-05-31', '1467242855.87', '1500000000.00', '100.00', '32757244.13', 10);

        $dup = $method->invoke($service, $apr1, $apr2);
        $this->assertSame('duplicate', $dup['status']);
        $this->assertNull($dup['difference']);
        $this->assertSame(30, $dup['overlap_days']);

        $conflict = $method->invoke($service, $apr1, $aprDiff);
        $this->assertSame('same_period_conflict', $conflict['status']);
        $this->assertNull($conflict['difference']);

        $exact = $method->invoke($service, $apr2, $mayExact);
        $this->assertSame('exact', $exact['status']);
        $this->assertSame('0.00', $exact['difference']);
        $this->assertSame(0, $exact['overlap_days']);

        $gap = $method->invoke($service, $apr2, $mayGap);
        $this->assertSame('gap', $gap['status']);
        $this->assertSame('5.00', $gap['difference']);
    }

    public function test_all_blade_templates_compile_without_stray_uncompiled_directives(): void
    {
        $blade = app('blade.compiler');
        $viewsPath = resource_path('views');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($viewsPath));
        $checked = 0;

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $compiled = $blade->compileString((string) file_get_contents($file->getPathname()));
            $checked++;
            $this->assertDoesNotMatchRegularExpression(
                '/(?:^\s*|[^\s@])@(?:php|endphp|if|elseif|else|endif|foreach|endforeach)\b/m',
                $compiled,
                'Uncompiled Blade directive found in '.$file->getPathname()
            );

            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = proc_open([PHP_BINARY, '-l'], $descriptors, $pipes);
            $this->assertIsResource($proc);
            fwrite($pipes[0], $compiled);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            $this->assertSame(0, $exit, 'Compiled Blade syntax error in '.$file->getPathname().': '.$stdout.$stderr);
        }

        $this->assertGreaterThan(10, $checked);
    }

    public function test_only_active_admin_and_superuser_can_manage_bank_mappings(): void
    {
        $admin = new \App\Models\User();
        $admin->role = 'ADMIN';
        $admin->is_active = true;
        $this->assertTrue($admin->canManageBankMappings());

        $super = new \App\Models\User();
        $super->role = 'SUPERUSER';
        $super->is_active = true;
        $this->assertTrue($super->canManageBankMappings());

        $inactiveAdmin = new \App\Models\User();
        $inactiveAdmin->role = 'ADMIN';
        $inactiveAdmin->is_active = false;
        $this->assertFalse($inactiveAdmin->canManageBankMappings());

        $uploader = new \App\Models\User();
        $uploader->role = 'UPLOADER';
        $uploader->is_active = true;
        $uploader->permission_overrides = ['reconciliation.mapping' => true];
        $this->assertFalse($uploader->canManageBankMappings());

        $viewer = new \App\Models\User();
        $viewer->role = 'VIEWER';
        $viewer->is_active = true;
        $viewer->permission_overrides = ['reconciliation.mapping' => true];
        $this->assertFalse($viewer->canManageBankMappings());
        $this->assertNotContains('reconciliation.mapping', \App\Support\AccessRights::defaults('UPLOADER'));
        $this->assertNotContains('reconciliation.mapping', \App\Support\AccessRights::defaults('CORPORATE'));
        $this->assertNotContains('reconciliation.mapping', \App\Support\AccessRights::defaults('VIEWER'));
    }

    public function test_brs_session_summary_verdicts_and_labels_are_deterministic(): void
    {
        $ok = \App\Services\BrsSessionSummaryService::buildVerdict(0, 0, 0, 0, 0, 0, 0);
        $this->assertSame('ok', $ok['tone']);
        $this->assertTrue($ok['adjusted_balanced']);

        $explained = \App\Services\BrsSessionSummaryService::buildVerdict(0, 51582653450, 40718174731, 6, 10864478719, 63, 72);
        $this->assertSame('warn', $explained['tone']);
        $this->assertTrue($explained['adjusted_balanced']);
        $this->assertStringContainsString('6 statement running-balance break(s)', $explained['detail']);

        $var = \App\Services\BrsSessionSummaryService::buildVerdict(12500, 12500, 0, 0, 0, 2, 1);
        $this->assertSame('critical', $var['tone']);
        $this->assertFalse($var['adjusted_balanced']);
        $this->assertStringContainsString('125.00', $var['detail']);

        $this->assertSame('Manual side-by-side match', \App\Services\BrsSessionSummaryService::ruleShortLabel('manual_side_by_side'));
        $this->assertSame('Exact party name', \App\Services\BrsSessionSummaryService::ruleShortLabel('icici_exact_party'));
        $this->assertSame('No bank counterpart found', \App\Services\BrsSessionSummaryService::exceptionMeta('no_bank_counterpart')['label']);
    }
}
