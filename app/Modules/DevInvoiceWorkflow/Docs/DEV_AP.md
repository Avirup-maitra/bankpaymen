# Payables on CDBDEV

Only the designated portal administrator has access. The dashboard reads separately published DEV snapshots. Portal invoices remain local MOCK records. No automatic synchronization runs.

## Refresh and review

From the portal host run the following in a private terminal as the operator.

```bash
bash /var/www/pay_transaction/app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --ap
```

Confirm the authorized CDBDEV target. Enter the TEST password only at the hidden prompt. This refreshes accounting, invoice activity and retained interface totals for 103, 104 and 105, then captures the standard APXINWKB configuration. Use --forms for a configuration-only retry. Use --all to refresh supplier and accounting data for all three OUs. Each publication is independent. Verify timestamps in the [dashboard](https://epayment.bridgeroof.in/dev-module/invoices/integration/dashboard) after an interruption. Retained interface totals can include other sources and exclude purged records.

## Enter invoices

Choose the correct operating unit and job. Howrah uses 88888 under SBU-III. Corporate uses 99999 without an SBU. Sites uses the job master mapping. Use the dashboard for manual entry or follow these steps for CSV.

1. Create an empty INR batch with the expected invoice count and signed control total.
2. Download the template from [Bulk invoice entry](https://epayment.bridgeroof.in/dev-module/invoices/workbench/bulk). Use UTF-8, YYYY-MM-DD dates and text formatting for codes. Enter one distribution per record. Fill all columns through sac_code. Use numeric Oracle vendor, site and combination IDs.
3. Group by invoice and line. Repeat the same header and line fields on every split. Number lines from 1 within each invoice and distributions from 1 within each line. Signed splits must add up exactly to the line amount. Avoid deducting the same tax twice. Only non-PO entries are supported. Limit each file to 200 invoices and 1,000 distributions within the displayed size limit.
4. Preview, resolve every error and confirm the unchanged file against the same batch. Creation revalidates the data and saves the whole batch or none. Open the drafts to add supporting documents and review the tax treatment before requesting local approval.

## Before enabling outbound TEST

Keep forms-private.json in private operator storage. Never execute extracted expressions or send raw configuration to the browser. The portal shows only counts. For every enabled rule record the function, event, sequence, condition, scope, action and expected outcome. Identify UI behavior, defaults, mandatory values, warnings, blocks and external dependencies. Review any CUSTOM.pll logic and package calls separately. Zero visible rows alone give no assurance of coverage.

Map each applicable restriction to shared server validation and recheck it at the interface boundary with the real EBS responsibility. Compare accepted and rejected examples in Forms, manual portal entry and CSV for each applicable OU and responsibility. Test duplicate invoices, holds, periods, GST, TDS, splits, control totals and changes since refresh. Leave unresolved rules blocked. See the [DBA handoff](../../../../oracle-scripts/dev_invoice_workflow/TEST_DBA_HANDOFF.md) for the source, reference, approval and reconciliation gates. Simulated approvals cannot qualify.
