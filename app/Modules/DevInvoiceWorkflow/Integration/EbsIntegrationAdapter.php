<?php

namespace App\Modules\DevInvoiceWorkflow\Integration;

interface EbsIntegrationAdapter
{
    public function send(string $operation, object $stage, bool $reject): array;
}
