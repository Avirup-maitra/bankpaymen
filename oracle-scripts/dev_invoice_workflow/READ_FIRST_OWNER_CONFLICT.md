# Stop fresh installation pending owner review

Script 27 C shows APPS constraints for both staging tables. Keep the current objects intact and leave the gateway disabled. The build guide applies only to a clean installation. Do not run 01, 04, 33, 34 or 42–46 while the conflict remains.

1. Run 48 A in DEV APPS. Only if both APPS names are TABLE, run 48 B. Preserve counts and errors. Empty tables do not prove that objects are unused.
2. Ask the Apps DBA to inventory all editions with 38 A and check dependencies, triggers, synonyms, grants, package bindings and any active requests. Verify ownership using the deployment record.
3. If data exists, preserve the rows, IDs, sequence state and audit references and reconcile any requests before planning migration. If empty, still require a DBA-reviewed plan and backup. No automatic drop, rename or transfer is included.
4. For the intended split design the DBA must resolve the APPS name conflicts before installing same-name synonyms. Re-run 37 and 48 after remediation. Review partial installations individually.
