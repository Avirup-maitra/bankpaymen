<?php

namespace App\Modules\DevInvoiceWorkflow\Tests;

use App\Modules\DevInvoiceWorkflow\Integration\GatewayUncertainException;
use App\Modules\DevInvoiceWorkflow\Integration\OracleEbsAdapter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class GatewayTest extends TestCase
{
    public function test_gateway_idempotency_contract()
    {
        Http::preventStrayRequests();
        config(['devInvoice.mode' => 'STAGING_ONLY', 'devInvoice.endpoint' => 'https://gateway.invalid/invoice', 'devInvoice.token' => 'fixture-only']);
        Http::fake(['gateway.invalid/*' => Http::response(['ref' => 'TEST', 'interface_status' => 'PENDING'])]);
        $stage = (object) ['web_invoice_ref_id' => 'TEST', 'retry_count' => 0];
        foreach ([1, 2] as $attempt) {
            $result = (new OracleEbsAdapter)->send('STAGE', $stage, false);
            $this->assertSame('PENDING', $result['interface_status']);
        }
        $requests = Http::recorded();
        $key = $requests[0][0]->header('Idempotency-Key');
        $this->assertNotEmpty($key);
        $this->assertSame($key, $requests[1][0]->header('Idempotency-Key'));
    }

    public function test_gateway_sync_polls_fresh_and_enforces_scope_and_uncertain_exceptions(): void
    {
        Http::preventStrayRequests();
        $ref = 'INVREQ-20261230-0123456789ABCDEF';
        config([
            'devInvoice.mode' => 'LIVE_EBS',
            'devInvoice.endpoint' => 'https://gateway.invalid/invoice',
            'devInvoice.token' => 'fixture-only',
            'devInvoice.allowedOrgs' => [105],
            'devInvoice.responsibilities' => [
                105 => ['user_id' => 9001, 'resp_id' => 50123, 'resp_appl_id' => 200, 'resp_name' => 'AP_DEV_SITES'],
            ],
            'devInvoice.mappedFeatures' => [],
        ]);
        $payload = json_encode(['index' => ['org_id' => 105], 'header' => ['org_id' => 105], 'lines' => [['distributions' => [['ccid' => 8253705]]]]]);
        $stage = (object) ['web_invoice_ref_id' => $ref, 'retry_count' => 0, 'payload' => $payload];

        Http::fake(['gateway.invalid/*' => Http::response(['ref' => $ref, 'interface_status' => 'IMPORTED', 'ebs_invoice_id' => '12345'])]);
        (new OracleEbsAdapter)->send('SYNC', $stage, false);
        (new OracleEbsAdapter)->send('SYNC', $stage, false);
        $recorded = Http::recorded();
        $this->assertNotSame($recorded[0][0]->header('Idempotency-Key'), $recorded[1][0]->header('Idempotency-Key'));
        $this->assertSame('AP_DEV_SITES', $recorded[0][0]['responsibility']['resp_name']);
        $this->assertSame(hash('sha256', $payload), $recorded[0][0]['payload_sha256']);

        // Reject split distributions and unauthorized OUs before transport.
        $splitPayload = json_encode(['index' => ['org_id' => 105], 'lines' => [['distributions' => [['ccid' => 1], ['ccid' => 2]]]]]);
        try {
            (new OracleEbsAdapter)->send('STAGE', (object) ['web_invoice_ref_id' => $ref, 'retry_count' => 0, 'payload' => $splitPayload], false);
            $this->fail('Expected split distribution block.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $badOrgPayload = json_encode(['index' => ['org_id' => 104], 'lines' => [['distributions' => [['ccid' => 1]]]]]);
        try {
            (new OracleEbsAdapter)->send('STAGE', (object) ['web_invoice_ref_id' => $ref, 'retry_count' => 0, 'payload' => $badOrgPayload], false);
            $this->fail('Expected unauthorized OU block.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        // Write timeouts raise GatewayUncertainException while MOCK / HTTP scheme fail closed.
        Http::fake(['gateway.invalid/*' => fn () => throw new ConnectionException('timed out')]);
        $this->expectException(GatewayUncertainException::class);
        (new OracleEbsAdapter)->send('PUSH', $stage, false);
    }

    public function test_gateway_rejects_mock_mode_and_insecure_scheme(): void
    {
        Http::preventStrayRequests();
        $stage = (object) ['web_invoice_ref_id' => 'TEST', 'retry_count' => 0];
        foreach ([
            ['devInvoice.mode' => 'MOCK', 'devInvoice.endpoint' => 'https://gateway.invalid/invoice', 'devInvoice.token' => 'fixture-only'],
            ['devInvoice.mode' => 'LIVE_EBS', 'devInvoice.endpoint' => 'http://gateway.invalid/invoice', 'devInvoice.token' => 'fixture-only'],
            ['devInvoice.mode' => 'LIVE_EBS', 'devInvoice.endpoint' => 'https://gateway.invalid/invoice', 'devInvoice.token' => ''],
        ] as $cfg) {
            config($cfg);
            try {
                (new OracleEbsAdapter)->send('STAGE', $stage, false);
                $this->fail('Expected gateway guard failure.');
            } catch (HttpException $e) {
                $this->assertSame(503, $e->getStatusCode());
            }
        }
        Http::assertNothingSent();
    }
}
