# Development invoice workflow

See [SBU setup, batch control and supplier imports](SBU_AND_SUPPLIERS.md) for the admin pilot.

The route prefix is /dev-module/invoices. The only shared registrations are bootstrap/providers.php and the workspace sidebar. The provider registers no routes while disabled. Access checks the web guard, active ADMIN role, session version, password, MFA, configured allowlist and fixed development identity. The module uses its own route middleware group including Laravel CSRF. It does not add menu permissions, queue tasks or public storage links.

## Isolated installation

Use a disposable development clone with its own database, session files, cache paths and storage. PHP requires BCMath, fileinfo and the normal portal extensions. Keep the web root at public/. Review Docs/environment.example. For solo testing set DEV_INVOICE_MODULE_ENABLED and DEV_APPROVAL_SANDBOX_SIMULATION to true in the clone, keep MOCK and leave OTP false. Use APP_ENV=local. Rebuild configuration, routes and views in that clone after changing flags. Do not copy a production configuration cache into it.

Review the migration before running these commands only in the clone. The module never registers its migration directory automatically. The seeder is for a fresh local or testing database only.

```sh
php artisan migrate --path=app/Modules/DevInvoiceWorkflow/Database/Migrations
php artisan db:seed --class='App\Modules\DevInvoiceWorkflow\Database\MockSeeder'
```

The fixture uses unit 1 EAST, vendor 1, site 1 and segments 1 / 100 / 0 / 1 / 2 / 20 / 5010 / 00000. Enter one item with quantity 1, price 10.005 and amount 10.01. Save, submit, try approving without simulation, then explicitly simulate each role. Verify the certificate, stage, push and sync. Check simulated rejection before sync to exercise retry.

## Accounting and audit decisions

* The business key uses trimmed upper-case invoice numbers and the April–March fiscal year from the invoice date. Oracle duplicate validation also checks preceding fiscal years. Credit and debit memos use negative totals. Quantities and prices have six decimal places, rates ten and amounts two. Round each product half away from zero. Header GST is a breakdown of explicit TAX distributions. The header never creates additional tax automatically. A draft must already balance.
* Active lookup rows have mode-specific mock flags. GL labels are hyphen-joined segments in config order. Set statutoryRequired by invoice type, for example STANDARD mapped to gstin and place_of_supply. Populate one inclusive absolute-amount matrix slab per applicable combination. Missing or overlapping slabs stop submission. Freeze ordered roles on each submission. The only real identity is the maker. The real assignment map defaults empty. No real multi-user rollout is enabled.
* Every change locks the header and checks the submitted version. The header tip, control tuple, line amounts, supplier, document digests and route steps are verified before transition. Each row stores canonical snapshots, ordered arrays and sorted object keys. Genesis is 64 zeroes. The SHA-256 input is the literal dev-invoice-v1 followed by a vertical bar and canonical JSON evidence, including action, actor, role, comments, OTP, previous hash, state and payload digest. The evidence copy permits field diagnostics. This is an extension of the proposed concatenation formula. PKs are storage identifiers. An attacker able to replace all evidence and the tip requires independent anchoring for detection. ExternalAnchorProvider reserves that integration.
* MySQL triggers deny ledger updates and deletes. Grant runtime SELECT and INSERT only on the chain, deny DDL, TRUNCATE and trigger management. Keep migration credentials separate. Restrict lookups and matrices to read-only access. SQLite tests deliberately allow tamper injection. Retain revision snapshots, private files and logs per audit policy. Private files are outside the webroot and served as downloads. A failed filesystem or database operation can leave an unreferenced private file. Reconcile files with committed digests before supervised retention cleanup.
* The local staging header owns control fields for its lines. Simulation is sticky. No simulated history can leave MOCK. Mode is frozen on creation. Gateway calls are synchronous and bounded while holding the invoice lock. There is no distributed commit. See GATEWAY.md before configuring any remote endpoint.

## Verification

Run from the repository root in a disposable shell. Tests/runtime.sh points PHP at an isolated test cache and in-memory SQLite. It uses system pdo_sqlite or an optional matching locally extracted CLI extension. The module suite lives outside the default PHPUnit discovery directories.

```sh
source app/Modules/DevInvoiceWorkflow/Tests/runtime.sh || exit 1
php app/Modules/DevInvoiceWorkflow/Tests/compile.php
php -d opcache.enable_cli=0 -d memory_limit=512M vendor/bin/phpunit app/Modules/DevInvoiceWorkflow/Tests
node --check "$runtime/entry.js"
php -d opcache.enable_cli=0 -d memory_limit=512M vendor/bin/phpunit
```

See OTP_PHASE_2.md and ROLLOUT.md for the remaining activation controls.
