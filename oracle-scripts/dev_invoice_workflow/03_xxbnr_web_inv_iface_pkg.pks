-- TEST review only. The caller must supply the approved batch controls.
create package xxbnr_web_inv_iface_pkg authid definer as
 procedure push_approved_to_interface(p_batch_id number,x_group_id out number,x_status out varchar2,x_msg out varchar2);
 procedure submit_ap_import(p_group_id number,p_org_id number,p_control_count number,p_control_total number,p_user_id number,p_resp_id number,p_resp_appl_id number,x_request_id out number,x_status out varchar2,x_msg out varchar2);
 procedure sync_import_status(p_group_id number,x_status out varchar2,x_msg out varchar2);
end xxbnr_web_inv_iface_pkg;
/
