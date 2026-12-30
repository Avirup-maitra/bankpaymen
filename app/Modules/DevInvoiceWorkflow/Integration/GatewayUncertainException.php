<?php

namespace App\Modules\DevInvoiceWorkflow\Integration;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Raised when a remote write gateway call fails or returns an unverifiable response,
 * leaving Oracle staging/interface state uncertain until reconciled by web reference.
 */
final class GatewayUncertainException extends HttpException
{
    public function __construct(string $message = 'Unknown gateway outcome. Reconcile by reference.', ?\Throwable $previous = null)
    {
        parent::__construct(503, $message, $previous);
    }
}
