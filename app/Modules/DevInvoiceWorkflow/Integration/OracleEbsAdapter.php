<?php

namespace App\Modules\DevInvoiceWorkflow\Integration;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class OracleEbsAdapter implements EbsIntegrationAdapter
{
    public function send(string $operation, object $stage, bool $reject): array
    {
        $mode = config('devInvoice.mode');
        $url = config('devInvoice.endpoint');
        $token = config('devInvoice.token');
        abort_unless(! $reject && in_array($mode, ['STAGING_ONLY', 'LIVE_EBS'], true) && $token && filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https', 503, 'Gateway unavailable');
        abort_unless(is_string($stage->web_invoice_ref_id ?? null) && $stage->web_invoice_ref_id !== '', 409, 'Missing web invoice reference.');
        $responsibility = null;
        $payloadHash = null;
        if (isset($stage->payload)) {
            $payload = json_decode((string) $stage->payload, true);
            abort_unless(is_array($payload), 409, 'Malformed staged payload.');
            if (! in_array('multi_distribution', config('devInvoice.mappedFeatures', []), true)) {
                foreach ($payload['lines'] ?? [] as $line) {
                    abort_if(count($line['distributions'] ?? []) > 1, 409, 'Multi-distribution Oracle mapping requires instance approval.');
                }
            }
            $org = (int) ($payload['index']['org_id'] ?? $payload['header']['org_id'] ?? 0);
            abort_unless(in_array($org, [103, 104, 105], true) && in_array($org, array_map('intval', config('devInvoice.allowedOrgs', [])), true), 409, 'Operating unit is not authorized for EBS gateway transfer.');
            $responsibility = config("devInvoice.responsibilities.$org");
            abort_unless(is_array($responsibility) && ! empty($responsibility['user_id']) && ! empty($responsibility['resp_id']) && ((int) ($responsibility['resp_appl_id'] ?? 0) === 200) && filled($responsibility['resp_name'] ?? null), 409, 'EBS responsibility allowlist missing for operating unit.');
            $payloadHash = hash('sha256', (string) $stage->payload);
        }
        // SYNC must poll live EBS status on every call rather than replaying a cached write key.
        $parts = [$stage->web_invoice_ref_id, $operation, $stage->retry_count];
        if ($operation === 'SYNC') {
            $parts[] = bin2hex(random_bytes(16));
        }
        $key = hash('sha256', implode('|', $parts));
        $write = in_array($operation, ['STAGE', 'PUSH', 'RETRY'], true);
        try {
            $response = Http::withoutRedirecting()->withToken($token)->acceptJson()->withHeaders(['Idempotency-Key' => $key])->connectTimeout(3)->timeout(12)->post($url, array_filter([
                'mode' => $mode,
                'operation' => $operation,
                'stage' => $stage,
                'payload_sha256' => $payloadHash,
                'responsibility' => $responsibility,
            ], fn ($v) => $v !== null));
        } catch (ConnectionException $e) {
            if ($write) {
                throw new GatewayUncertainException('Unknown gateway outcome. Reconcile by reference.', $e);
            }
            abort(503, 'Unknown gateway outcome. Reconcile by reference.');
        }
        if ($response->serverError()) {
            if ($write) {
                throw new GatewayUncertainException('Unknown gateway outcome from server error. Reconcile by reference.');
            }
            abort(503, 'Unknown gateway outcome. Reconcile by reference.');
        }
        $data = $response->json();
        if (! $response->successful()) {
            abort(502, 'Gateway rejected request.');
        }
        if (! is_array($data) || ($data['ref'] ?? null) !== $stage->web_invoice_ref_id) {
            if ($write) {
                throw new GatewayUncertainException('Unverified gateway response for reference. Reconcile before retry.');
            }
            abort(502);
        }

        return $data;
    }
}
