<?php

namespace App\Modules\DevInvoiceWorkflow;

interface ExternalAnchorProvider
{
    /** Publish a periodic Merkle root of ordered signed tips to Fabric or RFC 3161. Return external receipt ID. */
    public function anchor(string $root, string $utc): string;
}
