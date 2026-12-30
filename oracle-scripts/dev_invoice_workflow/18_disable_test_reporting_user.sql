-- Emergency disable / rollback only. Do not run as part of setup.
-- Bind the original numeric :created_user_id from 16. F9 the block without the slash.
-- Locks future logins, removes the pilot grants and preserves the user for review.
-- Existing sessions need separate DBA review. No DROP USER or CASCADE.
declare
    expected_id number := :created_user_id;
    n number;
begin
    if nvl(sys_context('USERENV','DB_UNIQUE_NAME'),'?') <> 'CDBDEV'
       or nvl(sys_context('USERENV','CON_NAME'),'?') <> 'DEV'
       or nvl(sys_context('USERENV','SERVICE_NAME'),'?') <> 'dev' then
        raise_application_error(-20001,'STOP: expected CDBDEV / DEV / dev');
    end if;
    select count(*) into n from dba_users where username='XXBNR_PORTAL_RO'
       and user_id=expected_id and common='NO' and oracle_maintained='N';
    if n <> 1 then
        raise_application_error(-20007,'STOP: account mismatch.');
    end if;
    execute immediate 'alter user XXBNR_PORTAL_RO account lock container=current';
    select count(*) into n from dba_sys_privs where grantee='XXBNR_PORTAL_RO' and privilege='CREATE SESSION';
    if n=1 then
        execute immediate 'revoke create session from XXBNR_PORTAL_RO container=current';
    end if;
    for obj in (select distinct table_name from dba_tab_privs where grantee='XXBNR_PORTAL_RO'
                and owner='AP' and privilege='READ'
                and table_name in ('AP_SUPPLIERS','AP_SUPPLIERS#','AP_SUPPLIER_SITES_ALL','AP_SUPPLIER_SITES_ALL#')) loop
        execute immediate 'revoke read on AP.'||dbms_assert.simple_sql_name(obj.table_name)||' from XXBNR_PORTAL_RO';
    end loop;
end;
/
