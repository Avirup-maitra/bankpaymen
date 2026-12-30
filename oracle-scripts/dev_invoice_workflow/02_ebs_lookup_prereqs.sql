-- REVIEW ONLY. Register WEB_INVOICE_PORTAL via the Payables SOURCE lookup form,
-- enable and date-effect it, and confirm it appears in the import source LOV.
-- Provision the submitting responsibility, operating-unit access, request group,
-- supplier sites, currencies, rates, terms, tax configuration and postable CCIDs.
-- Confirm custom staging grants, EBS online patching compliance, APPS synonyms,
-- sequence names, line match columns, rejection lookup type and reference mapping.
select lookup_code,displayed_field from ap_lookup_codes
 where lookup_type='SOURCE' and lookup_code='WEB_INVOICE_PORTAL';
select sequence_owner,sequence_name from all_sequences where sequence_name in
 ('AP_INVOICES_INTERFACE_S','AP_INVOICE_LINES_INTERFACE_S','AP_INTERFACE_GROUPS_S');
select application_id,descriptive_flexfield_name,column_seq_num,end_user_column_name,application_column_name
 from fnd_descr_flex_column_usages where descriptive_flexfield_name='$SRS$.APXIIMPT'
 and enabled_flag='Y' order by column_seq_num;
-- Existing AP invoices use ATTRIBUTE15. Leave it untouched.
-- REFERENCE_KEY5 is provisional. See 28_test_ap_reference_keys.sql.
-- Require owner clearance and prove propagation before enabling the gateway.
-- Map GST, TDS, IRN, HSN and WHT from payload_json through approved India
-- localization configuration. Reject unmapped statutory fields at the gateway.
