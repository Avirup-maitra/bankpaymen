<?php

namespace App\Modules\DevInvoiceWorkflow\Integration;

final class MockEbsAdapter implements EbsIntegrationAdapter
{
    public function send(string $operation, object $stage, bool $reject): array
    {
        $id = $stage->stg_batch_id;

        return match ($operation) {
            'STAGE' => ['interface_status' => 'PENDING'],
            'PUSH','RETRY' => ['interface_status' => 'PUSHED_TO_EBS_INTF', 'group_id' => "MOCK-G-$id", 'ebs_request_id' => "MOCK-R-$id", 'error_message' => null],
            'SYNC' => $reject ? ['interface_status' => 'REJECTED_EBS', 'error_message' => 'AP_INTERFACE_REJECTIONS · INVALID_ACCOUNT — inactive GL combination (mock)'] : ['interface_status' => 'IMPORTED', 'ebs_invoice_id' => "MOCK-AP-$id"],
        };
    }
}
