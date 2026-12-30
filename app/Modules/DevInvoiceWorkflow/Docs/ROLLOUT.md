# Go-live and rollback checklist

## Before any activation

- [ ] Confirm the clone uses isolated MySQL, dedicated runtime and migration credentials, private storage, TLS, debug off and secure cookies. Verify the trigger grants with the DBA and reserve application-only access to files and logs. Back up configuration and test restore.
- [ ] Start with the switch off and confirm that no module navigation or route is available. Enable only in the development environment after reviewing the environment template. Confirm 404 for anonymous and unauthorized accounts with and without CSRF. Confirm password, MFA and revoked sessions remain enforced.
- [ ] Verify mobile, keyboard, dark mode, print output and session expiration in a browser. Exercise two simultaneous approvals from independent connections against the clone. Require one commit and one stale response. Inspect MySQL trigger enforcement, exact decimal handling and duplicate-key rollback.
- [ ] Complete both PHPUnit suites. Verify no business or banking tables are referenced by module migrations. Reconcile mock successes, rejections and replay. Test upload MIME and size controls, PHP post limits and antivirus policy.
- [ ] Before any real approvals obtain separate authorization to extend the fixed development identity ceiling. Provision actual role assignments and test distinct maker and approvers. Disable sandbox and exclude all simulated data. Review OTP_PHASE_2.md, retention and independent anchoring requirements. A configuration change alone cannot enable multi-person approval.
- [ ] Require DBA review and compilation of all scripts on an EBS clone. Confirm EBS source lookup, group sequence, DFF, request arguments, organizational permissions, rejection lookup, taxes, accounting and retry policy. Provision and test the gateway described in GATEWAY.md. Validate transport timeouts, remote commit with lost response, duplicate requests and mixed valid/invalid siblings. Reconcile imported IDs and document supporting evidence before live approval.

## Stop and preserve

1. Disable DEV_INVOICE_MODULE_ENABLED and refresh configuration and route caches through the deployment process. Restart long-running workers if applicable. Confirm the sidebar link disappears and the routes return 404. Suspend gateway access and independently review any already submitted EBS requests.
2. Preserve header versions, ledger snapshots, tips, private files, sync attempts, logs and Oracle references. Reconcile in-flight operations using the unique web reference before resuming or withdrawing.
3. To withdraw code, remove only the added provider registration and sidebar conditional, refresh compiled views and caches, and withdraw the module after retention review. Avoid overwriting unrelated workspace changes.
4. Leave portal evidence intact. The migration intentionally refuses automatic down operations. Any later archival or teardown requires a reviewed inventory restricted to the new dev_inv_ tables and triggers. Never roll back a shared migration batch. Oracle 04_rollback_dev_objects.sql is separately guarded and restricted to the named custom objects. It cannot reverse an imported invoice. Use the authorized Payables procedure for any accounting correction.
