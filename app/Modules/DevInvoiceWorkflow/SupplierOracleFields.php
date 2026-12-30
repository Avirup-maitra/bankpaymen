<?php

namespace App\Modules\DevInvoiceWorkflow;

final class SupplierOracleFields
{
    // Field aliases only. No assumption about the custom record's primary key.
    private const FORM = [
        'CONTACT_PERSON' => 'authorized_person', 'EMAIL' => 'email', 'AREA_OF_WORK' => 'area_of_work',
        'EPF_NO' => 'epf_no', 'ESIC_NO' => 'esic_no', 'REMARKS' => 'remarks',
        'REMIT_VENDOR_ID' => 'related_vendor_id', 'REMIT_FROM_DATE' => 'relationship_from',
        'REMIT_TO_DATE' => 'relationship_to', 'REMIT_PRIMARY' => 'primary_flag', 'REMIT_REMARKS' => 'additional_info',
    ];

    private const MSME = [
        'MSME_CONTEXT' => 'context', 'MSME_REGISTRATION_NO' => 'udyam_number',
        'MSME_VENDOR_CATEGORY' => 'vendor_category', 'MSME_SUB_CATEGORY' => 'msme_sub_category',
        'MSME_CATEGORY' => 'msme_category', 'MSME_WOMEN' => 'women_flag',
    ];

    public static function mappings(string $entity): array
    {
        return match ($entity) {
            'FORM' => ['XXCUST_SUPPLIER_MASTER' => self::FORM],
            'MSME' => ['XXCUST_SUPPLIER_MASTER' => self::MSME, 'PO_VENDORS_DFV' => [
                'CONTEXT' => 'context', 'MSME_REGISTRATION_NO' => 'udyam_number',
                'MSME_VENDOR_CATEGORY' => 'vendor_category', 'MSME_VENDOR_SUB_CATEGORY' => 'msme_sub_category',
                'MSME_CATEGORY' => 'msme_category', 'WOMEN_Y_N_' => 'women_flag',
            ]],
            default => [],
        };
    }

    public static function describe(array $packet): array
    {
        $maps = self::mappings($packet['entity']);
        if (! $maps) {
            return $packet;
        }
        $packet['column_maps'] = $maps;
        if ($packet['direction'] === 'OUT') {
            foreach ($maps as $object => $map) {
                foreach ($map as $column => $name) {
                    if (isset($packet['fields'][$name])) {
                        $packet['projections'][$object][$column] = $packet['fields'][$name];
                    }
                }
            }
        }

        return $packet;
    }

    public static function normalize(array $packet): array
    {
        if (! array_key_exists('oracle_object', $packet)) {
            return $packet;
        }
        $entity = $packet['entity'] ?? null;
        $object = $packet['oracle_object'];
        Entry::check(is_string($entity) && is_string($object) && isset(self::mappings($entity)[$object]), 'Unsupported Oracle field mapping.');
        $map = self::mappings($entity)[$object];
        $data = $packet['fields'] ?? null;
        Entry::check(is_array($data) && $data && ! array_diff_key($data, $map), 'Use the mapped Oracle column names only.');
        $values = [];
        foreach ($data as $key => $value) {
            Entry::check(is_string($value) || is_int($value), 'Supply a value for each included column.');
            $value = trim((string) $value);
            Entry::check($value !== '', 'Omit blank Oracle columns.');
            $values[$map[$key]] = $value;
        }
        if ($entity === 'MSME') {
            $values['classification'] = $packet['classification'] ?? null;
        }
        $packet['fields'] = $values;

        return $packet;
    }
}
