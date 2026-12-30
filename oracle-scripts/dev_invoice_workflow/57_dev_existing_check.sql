-- One read-only TOAD statement, APPS / DEV, F9. No binds. Do not run 54 again.
-- Compare the visible APPS procedure to the supplied 54 without printing its source.
-- Different formatting can cause REVIEW. Never overwrite an existing object on this result.
with target as (
 select sys_context('USERENV','CURRENT_EDITION_NAME') current_edition from dual
 where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
   and sys_context('USERENV','CON_NAME')='DEV'
   and sys_context('USERENV','SERVICE_NAME')='dev'
   and sys_context('USERENV','SESSION_USER')='APPS'
   and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
), objects_found as (
 select owner,object_type,status,edition_name,last_ddl_time,count(*) over () object_count
 from all_objects where object_name='XXBNR_DEV_AP_CHECK'
), source_lines as (
 select line, floor((line-1)/32) chunk_no,
   rawtohex(standard_hash(utl_i18n.string_to_raw('>'||
     case when line=1 then regexp_replace(rtrim(text,chr(13)||chr(10)||chr(9)||' '),
       '^[[:space:]]*procedure[[:space:]]+','PROCEDURE ',1,1,'i')
     else rtrim(text,chr(13)||chr(10)||chr(9)||' ') end,'AL32UTF8'),'SHA256')) line_hash
 from user_source where name='XXBNR_DEV_AP_CHECK' and type='PROCEDURE'
), chunks as (
 select chunk_no,count(*) n,
  rawtohex(standard_hash(listagg(line_hash,'') within group(order by line),'SHA256')) digest
 from source_lines group by chunk_no
), expected as (
 select 0 chunk_no,'513DBF721574DF2B0D9C5007A9546EE1AC35FD5294014D2367FE07ADBAB55913' digest from dual
 union all select 1 chunk_no,'5472AE4A58FACEBBCE3549585F4A60CECF454B0A64460D42753694D116F7DF94' digest from dual
 union all select 2 chunk_no,'8B537EC5F5D0A1A72A4A088AB9C103C047F35C320209A7DB5D38A61056D288C3' digest from dual
 union all select 3 chunk_no,'D2BAE6EF96C88755B64A3993585CF1F28E84A22485EFF4B5A446EFB06E38AF4D' digest from dual
), evidence as (
 select t.current_edition,o.owner,o.object_type,o.status,o.edition_name,o.last_ddl_time,o.object_count,
  (select count(*) from user_errors where name='XXBNR_DEV_AP_CHECK'
    and type='PROCEDURE' and attribute='ERROR') compile_errors,
  case when (select sum(n) from chunks)=124
    and (select count(*) from chunks c join expected e on e.chunk_no=c.chunk_no and e.digest=c.digest)
      =(select count(*) from expected) then 'MATCH' else 'REVIEW' end source_54,
  (select count(*) from apps.fnd_executables where executable_name='XXBNR_DEV_AP_CHECK') exe_rows,
  (select count(*) from apps.fnd_concurrent_programs where concurrent_program_name='XXBNR_DEV_AP_CHECK') program_rows
 from target t left join objects_found o on 1=1
)
select case
 when owner is null then 'STOP - verify login and edition'
 when object_count<>1 or owner<>'APPS' or object_type<>'PROCEDURE' then 'STOP - DBA review name collision'
 when status<>'VALID' or compile_errors<>0 then 'STOP - run 47 B for errors'
 when source_54<>'MATCH' then 'STOP - compare stored procedure with 54'
 when exe_rows=0 and program_rows=0 then 'SKIP 54 - review 56 then register CHECK'
 when exe_rows=1 and program_rows=0 then 'SKIP 54 - verify existing executable'
 else 'SKIP 54 - inspect registration with 53 and 56'
 end next_step,e.*
from evidence e
order by e.owner,e.object_type;
