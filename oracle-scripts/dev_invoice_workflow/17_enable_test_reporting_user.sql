-- DEV only. Run after 16 succeeds and a password has been set securely.
-- TOAD: run the entire anonymous block as a statement (F9, exclude trailing slash).
-- Bind :created_user_id to the numeric USER_ID returned by 16, not an ERP vendor ID.
declare
    expected_id number := :created_user_id;
    n number;
begin
    if nvl(sys_context('USERENV','DB_UNIQUE_NAME'),'?') <> 'CDBDEV'
       or nvl(sys_context('USERENV','CON_NAME'),'?') <> 'DEV'
       or nvl(sys_context('USERENV','SERVICE_NAME'),'?') <> 'dev' then
        raise_application_error(-20001,'STOP: expected CDBDEV / DEV / dev');
    end if;
    select count(*) into n from dba_users
     where username='XXBNR_PORTAL_RO' and user_id=expected_id and common='NO'
       and oracle_maintained='N' and account_status='LOCKED' and authentication_type='PASSWORD';
    if n <> 1 then
        raise_application_error(-20004,'STOP: verify user ID, password setup and locked status.');
    end if;
    select count(*) into n from dba_tab_privs
     where grantee='XXBNR_PORTAL_RO' and owner='AP' and privilege='READ' and grantable='NO'
       and table_name in ('AP_SUPPLIERS','AP_SUPPLIERS#','AP_SUPPLIER_SITES_ALL','AP_SUPPLIER_SITES_ALL#')
       and exists (select 1 from dba_synonyms s where s.owner='APPS' and s.db_link is null
           and s.synonym_name=rtrim(dba_tab_privs.table_name,'#')
           and s.table_owner=dba_tab_privs.owner and s.table_name=dba_tab_privs.table_name);
    if n <> 2 then
        raise_application_error(-20005,'STOP: expected both AP read grants.');
    end if;
    select (select count(*) from dba_tab_privs where grantee='XXBNR_PORTAL_RO')
         + (select count(*) from dba_col_privs where grantee='XXBNR_PORTAL_RO')
         + (select count(*) from dba_sys_privs where grantee='XXBNR_PORTAL_RO')
         + (select count(*) from dba_role_privs where grantee='XXBNR_PORTAL_RO') into n from dual;
    if n <> 2 then
        raise_application_error(-20006,'STOP: unexpected grants. Review account.');
    end if;
    execute immediate 'grant create session to XXBNR_PORTAL_RO container=current';
    execute immediate 'alter user XXBNR_PORTAL_RO account unlock container=current';
end;
/
