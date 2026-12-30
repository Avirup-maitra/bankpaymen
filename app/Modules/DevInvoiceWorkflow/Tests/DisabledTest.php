<?php

namespace App\Modules\DevInvoiceWorkflow\Tests;

use Tests\TestCase;

final class DisabledTest extends TestCase
{
    public function createApplication()
    {
        $_ENV['DEV_INVOICE_MODULE_ENABLED'] = 'false';

        return parent::createApplication();
    }

    public function test_cold_disabled_boot()
    {
        $this->assertFalse(app('router')->has('devinv.index'));
        $this->get('/dev-module/invoices')->assertNotFound();
        $this->view('layouts.sidebar')->assertDontSee('Invoice Workflow');
    }
}
