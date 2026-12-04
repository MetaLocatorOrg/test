<?php
/**
 * MetaLocator REST API Sample Application - Configuration
 * 
 * Copy this file to config.php and fill in your API credentials
 */

return [
    // Your MetaLocator API Key (get this from your MetaLocator account).  The key should be a **private** scoped key.
    'api_key' => 'YOUR_API_KEY_HERE',
    
    // MetaLocator API Base URL
    'api_base_url' => 'https://admin-api.metalocator.com/api/v1',
    
    // Rate limiting settings (requests per second)
    'rate_limit_delay' => 1.0, // Delay in seconds between requests (1.0 = 1 request per second)
    
    // Batch size for bulk imports (max 200 per the API)
    'batch_size' => 50,
    
    // CSV file path (relative to this script)
    'csv_file' => 'sample_locations.csv',
    
    // Debug mode (set to true to see detailed output)
    'debug' => true,

    // import mode,
    // https://support.metalocator.com/en/articles/1655854-introduction-to-importing-data#import-options
    // one of:
    // update_existing_insert_new
    // add
    // skip_existing_insert_new
    // update_existing_skip_new
    // append
    // delete_matching
    // For replace, call the /data/bulk operation with DELETE before importing with `add`
    'mode' => 'update_existing_insert_new',

    // Export settings (used by export.php)
    // CSV file to write (relative to this script). An existing file is overwritten.
    'export_csv_file' => 'export.csv',

    // The MetaLocator table to export: typically locations, products or a custom table name
    'export_mltable' => 'locations',

    // Rows requested per API call (max 200). rate_limit_delay is applied between calls.
    'export_page_size' => 200,

    // Filters that select which records are exported. Leave empty to export everything.
    // Each key is passed to GET /data as a query parameter:
    // - Standard filters: state, country, tld, published, keyword, type, geocoded
    // - Custom fields: use the field's "safe" name: lowercase, with spaces and
    //   punctuation removed (e.g. a field named "Store Region" becomes "storeregion")
    // - An array value matches any of the listed values
    'export_filters' => [
        // 'published' => 1,
        // 'storeregion' => 'Midwest',
        // 'storeregion' => ['Midwest', 'Northeast'],
    ],
];
