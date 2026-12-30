-- Read-only DEV review. Standard Payables Invoice Workbench only.
-- Treat returned conditions, action values and context IDs as private configuration.
-- dataset rules
select r.id,r.form_name,r.function_name,r.sequence,r.enabled,r.trigger_event,
       r.trigger_object,r.fire_in_enter_query,r.description,r.condition
from apps.fnd_form_custom_rules r
where (r.form_name='APXINWKB' or r.function_name in
       (select ff.function_name from apps.fnd_form_functions ff join apps.fnd_form f
        on f.form_id=ff.form_id and f.application_id=ff.application_id
        where f.form_name='APXINWKB'))
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by r.sequence,r.id;
-- dataset actions
select a.rule_id,a.sequence,a.enabled,a.action_type,a.target_object,a.property_name,
       a.property_value,a.message_type,a.message_text,a.builtin_type,a.builtin_arguments,
       a.language,a.menu_action,a.menu_argument_short,a.menu_argument_long
from apps.fnd_form_custom_actions a join apps.fnd_form_custom_rules r on r.id=a.rule_id
where (r.form_name='APXINWKB' or r.function_name in
       (select ff.function_name from apps.fnd_form_functions ff join apps.fnd_form f
        on f.form_id=ff.form_id and f.application_id=ff.application_id
        where f.form_name='APXINWKB'))
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by a.rule_id,a.sequence,a.action_id;
-- dataset scopes
select s.rule_id,s.level_id,s.level_value,s.level_value_application_id
from apps.fnd_form_custom_scopes s join apps.fnd_form_custom_rules r on r.id=s.rule_id
where (r.form_name='APXINWKB' or r.function_name in
       (select ff.function_name from apps.fnd_form_functions ff join apps.fnd_form f
        on f.form_id=ff.form_id and f.application_id=ff.application_id
        where f.form_name='APXINWKB'))
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by s.rule_id,s.level_id,s.level_value;
