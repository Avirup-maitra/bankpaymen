# Per-user menu and action rights

Open **Users & rights**, select a user, and expand **Access rights · menus and actions**. Each permission has three settings: Use role default, Allow, or Deny. The table shows both the role default and effective access. Supply a reason when saving; changes are audited with actor, target, before/after settings and reason. Passwords are never written to this audit metadata.

Covered modules: Overview, Transactions, Exceptions, Reconciliation, Processing, Bank files, Bulk upload, Upload preview, Global exports, Users and Configuration. Read/write/download/delete actions are separate. Reconciliation separates templates, master import, cash-book import, matching and review notes. Configuration remains read-only; this release does not add a web-based server configuration writer.

## Rules

- Existing accounts keep their role defaults until overrides are saved. ADMIN has the full default set; VIEWER retains its existing read/download access; UPLOADER additionally retains case/reconciliation operations. Bulk bank uploads were previously administrator-only and remain so by default; grant Upload menu and Submit files explicitly when delegating this work.
- Denying a parent menu disables its actions even if an action is marked Allow. Menu rights and action rights are checked server-side, including direct URLs, POST requests, downloads and monitoring endpoints. Unmapped business routes fail closed.
- The separate **Access all users’ payment data** right controls cross-user visibility. Without it, transaction/file/reconciliation queries remain owner-scoped, even for an ADMIN. Global exports require this right as well as the export menu/action permissions. It does not grant other menus automatically.
- Master mappings still belong to the uploader. Reconciliation checks responses belonging to the ERP instruction's owner; all-users visibility does not allow cross-owner financial matching.
- Only an ADMIN with Users menu and Manage access rights may change permissions. No user may edit their own rights. A user manager cannot create, reset, delete or modify an account with broader effective rights than their own. Changing role presets requires rights-management permission. Administrator accounts require a rights administrator to manage them.
- You cannot deactivate/demote/delete your own administrator account. Profile and sign-out remain available to active users with no business menus. Login falls back to the first allowed menu, or Profile when none are allowed.
- Rights are refreshed on each authenticated request. Revocation applies to an already signed-in session on its next request. Disabled accounts are logged out. Large queued reconciliation runs recheck the initiating user's run permission when execution starts. Already accepted bank imports are not cancelled by a later menu change.
- Role changes preserve explicit overrides. Set a permission back to Use role default to remove its override. The editor is intentionally read-only for your own account; create another authorized administrator if someone must manage your access.

## Example

For a user who should view transactions but not export them: keep Transactions → View transactions allowed and set Export filtered data / individual response to Deny. To remove the entire reconciliation menu and all its actions, deny Reconciliation → View reconciliation and mappings.

## Deployment

Apply `2026_11_07_000002_add_user_access_rights.php` to add the nullable JSON override column. No existing account permissions are modified by the migration. Build assets, rebuild route/view caches and restart queue workers. Confirm at least one active administrator retains Users menu and rights-management access before rollout. Review the deployment guide and validate role/override combinations on staging.

Automated coverage includes route-policy completeness, direct-URL denial, view/action separation, explicit upload grants, global export scope, audit records, self-edit prevention, delegated escalation prevention, transaction deletion ownership, inactive accounts, login destination selection and revocation in an existing session. Local browser inspection confirmed the permissions screen renders with no console errors. No production server or existing user's overrides were changed during implementation.

Final validation: 72 tests / 336 assertions passed on both SQLite and disposable MariaDB 10.4.32. Production asset build, route/view caching and browser console checks passed.
