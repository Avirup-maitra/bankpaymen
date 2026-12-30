# Supplier exchange in admin-only MOCK

Quick Update holds supplier defaults and site controls. The custom form adds contacts, statutory fields, relationships, classifications and masked banking. Profile edits leave invoice eligibility and payments unchanged.

## Record identity

The dev_inv_ AP and JAI mirrors use the supplied column inventory with local types and nullable fields for partial extracts. AP_SUPPLIERS uses VENDOR_ID and AP_SUPPLIER_SITES_ALL uses VENDOR_SITE_ID. Check ORG_ID and VENDOR_ID on each site. Keep SEGMENT1, PARTY_ID and the registry number separate.

JAI PARTY_REG_ID and PARTY_REG_LINE_ID are reserved for confirmed ERP records. Workbook GSTIN prefixes indicate state only. Missing classification evidence means unknown. The masked IBY projections keep EXT_BANK_ACCOUNT_ID, EXT_PAYEE_ID and INSTRUMENT_PAYMENT_USE_ID separate. Never enter full bank numbers, including in notes.

## File workflow

1. Preview supplier and site CSVs before import. Review exceptions.
2. For a profile change select the relevant site, save and simulate both reviews. Download outbound JSON from history. Rejection requires remarks.
3. For a return file download a fresh inbound template. Keep vendor, site, UUID, direction, mode and base hash intact. Populate fields using allowed_fields. AP edits are patches. Inbound FORM and MSME packets retain omitted values. Supply an explicit MSME classification. GST and bank assignments are additions. Import one JSON file up to 64 KiB. Compare stale records before preparing a fresh packet. UUIDs prevent replay. The version hash does not authenticate the sender.
4. For new suppliers submit a request, simulate both reviews and download the outbound request. After importing the ERP master export, link returned vendor and site IDs. The portal checks supplier name, PAN, OU and site code. Linking records the association only.

Run 11_toad_supplier_87701.sql and 12_toad_xxbnr_supplier.sql in a read-only reporting session. Confirm installed keys, custom fields and supported interfaces before connecting ERP. No automatic synchronization or Oracle DML is enabled.

## XXBNR Supplier Master

Download a fresh FORM or MSME template. Keep the envelope intact. Set oracle_object to XXCUST_SUPPLIER_MASTER for either entity or PO_VENDORS_DFV for MSME only. Use uppercase names from column_maps for fields. For MSME provide classification at the envelope level (MICRO, SMALL, MEDIUM, NON_MSME or UNKNOWN). Registration numbers require a positive MSME classification. Only Y and N are accepted for flags. Dates use YYYY-MM-DD. Omit blank columns. Unsupported columns and excessive lengths are rejected. Check outbound projections for the corresponding Oracle field names.

SUPPLIER_ID is nullable in this extract. SEED_SUPPLIER_ID and SUPPLIER_NO need correlation checks. REMIT_VENDOR_ID refers to a relationship. Bank staging IDs are separate from IBY assignment keys. The custom view lacks the MSME fields present on the master. MSME_DETAILS includes invoice data and cannot establish the current supplier classification alone.

## Evidence from TOAD scripts 11 and 12

The supplied unique indexes confirm AP supplier identity by VENDOR_ID and separately SEGMENT1. Sites use VENDOR_SITE_ID and an alternate key of VENDOR_ID, VENDOR_SITE_CODE and ORG_ID. The eight numbered custom rows yielded zero AP number matches. The seed and custom ID comparisons in query B depend on a successful number match, so neither ID can be ruled in or out from those counts. Never populate a custom key from the AP key by default.

For the verified OU 105 sample, JAI PARTY_ID carries AP VENDOR_ID and the populated GST PARTY_SITE_ID matches AP VENDOR_SITE_ID. The AP site also has a distinct TCA PARTY_SITE_ID. The GST state projection stores only the supplied two-digit prefix per registration line. A null site or a matching prefix cannot establish invoice eligibility. Bank owner counts refer to the matched TCA party at extract time. They provide no primary flag, dated ownership or payment authority.

| Installed procedure | Inputs of interest | Returned identity |
|---|---|---|
| AP_VENDOR_PUB_PKG.CREATE_VENDOR | P_VENDOR_REC | X_VENDOR_ID and X_PARTY_ID |
| AP_VENDOR_PUB_PKG.CREATE_VENDOR_SITE | P_VENDOR_SITE_REC | X_VENDOR_SITE_ID, X_PARTY_SITE_ID and X_LOCATION_ID |
| XXCUST_SUPPLIER_PUB_PKG.CREATE_SUPPLIER_BANK | Bank and branch names, branch number, IFSC and P_ACCOUNT_NO | X_BANK_ID, X_BRANCH_ID and X_ACCT_ID |
| IBY_DISBURSEMENT_SETUP_PUB.SET_PAYEE_INSTR_ASSIGNMENT | P_PAYEE and P_ASSIGNMENT_ATTRIBS | X_ASSIGN_ID and X_RESPONSE |

These signatures describe separate operations. A masked account cannot satisfy P_ACCOUNT_NO. No portal packet invokes these packages. Keep full account handling inside ERP. Use 13_toad_supplier_confirm.sql for name, ownership, registry and classification checks.

## Confirmation from TOAD script 13

For supplier 87701, HZ_PARTIES.PARTY_NUMBER is 195035. The PO_VENDORS_DFV row has blank MSME fields. Preserve UNKNOWN even though the AP small business and women-owned flags both read N.

Keep IBY_ACCOUNT_OWNERS keyed by ACCOUNT_OWNER_ID with the supplied alternate unique index on EXT_BANK_ACCOUNT_ID, ACCOUNT_OWNER_PARTY_ID and PRIMARY_FLAG. Display owner records only for the matching account and TCA party. Multiple accounts can have the same primary owner. ORDER_OF_PREFERENCE belongs to the payment assignment. END_DATE on the owner row has no effect on the stored assignment dates. Bank names may differ only by whitespace while their Oracle IDs differ. Preserve each ID.

The site and unscoped GST line comparison stores a same-number result for a specific vendor and pair of lines. It does not contain a GSTIN. Neither a matching prefix nor this comparison establishes which workbook GSTIN to use for any active site.
