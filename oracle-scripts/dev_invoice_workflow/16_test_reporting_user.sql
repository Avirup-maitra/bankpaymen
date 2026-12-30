-- Oracle 19c DEV only. DBA review required. Use a fresh privileged TEST PDB
-- administration session in the EBS run edition. No APPS credentials in the portal.
-- Run as a script (F5 in TOAD). DDL commits independently. If a step fails, stop.
-- READ covers ALL rows and columns of the two objects. Do not run if the approved
-- scope is restricted to one supplier or OU. No roles, quotas or write privileges.
-- A. Create once, locked and without a password. An existing account is never reused.
declare
    n number;
begin
    if nvl(sys_context('USERENV','DB_UNIQUE_NAME'),'?') <> 'CDBDEV'
       or nvl(sys_context('USERENV','CON_NAME'),'?') <> 'DEV'
       or nvl(sys_context('USERENV','SERVICE_NAME'),'?') <> 'dev' then
        raise_application_error(-20001,'STOP: expected CDBDEV / DEV / dev');
    end if;
    select count(*) into n from dba_users where username='XXBNR_PORTAL_RO';
    if n <> 0 then
        raise_application_error(-20002,'STOP: existing account. Review before any further action.');
    end if;
    select count(*) into n from dba_synonyms
     where owner='APPS' and db_link is null and table_owner='AP'
       and ((synonym_name='AP_SUPPLIERS' and table_name in ('AP_SUPPLIERS','AP_SUPPLIERS#'))
         or (synonym_name='AP_SUPPLIER_SITES_ALL' and table_name in ('AP_SUPPLIER_SITES_ALL','AP_SUPPLIER_SITES_ALL#')));
    if n <> 2 then
        raise_application_error(-20003,'STOP: verify both local APPS synonyms and edition with the EBS DBA.');
    end if;
    execute immediate 'create user XXBNR_PORTAL_RO no authentication account lock container=current';
    execute immediate 'grant read on APPS.AP_SUPPLIERS to XXBNR_PORTAL_RO';
    execute immediate 'grant read on APPS.AP_SUPPLIER_SITES_ALL to XXBNR_PORTAL_RO';
    -- CREATE SESSION is intentionally deferred to script 17.
end;
/

-- B. Record the numeric USER_ID for scripts 17 and 18. Verify LOCKED and two READ grants.
select username,user_id,created,account_status,authentication_type,common
from dba_users where username='XXBNR_PORTAL_RO';

select owner,table_name,privilege,grantable
from dba_tab_privs where grantee='XXBNR_PORTAL_RO' order by owner,table_name;

-- C. After successful setup ONLY, set a password using your DBA's secure password
-- workflow. SQL*Plus interactive command in this same verified TEST PDB:
-- PASSWORD XXBNR_PORTAL_RO
-- Leave the account locked. Never put a password in a .sql file or command line.
