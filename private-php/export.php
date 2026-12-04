<?php
/**
 * MetaLocator REST API Sample Application - CSV Export
 *
 * This sample application demonstrates how to export a large list of records
 * from MetaLocator into a local CSV file using the REST API.
 *
 * Features:
 * - Pages through records using GET /api/v1/data with limit/limitstart
 * - Uses the "total" in the first response to report progress and know when to stop
 * - Requests at most 200 rows per call (the API maximum)
 * - Waits between requests (rate_limit_delay) to stay well under rate limits
 * - Backs off and retries when the API responds with 429 Too Many Requests
 * - Filters the export with standard and custom field filters from config.php
 * - Streams rows to disk as they arrive, so memory use stays flat for large exports
 *
 * Requirements:
 * - PHP 7.0 or higher
 * - cURL extension enabled
 * - A MetaLocator private-scoped API key
 *
 * Usage:
 * 1. Copy config.example.php to config.php
 * 2. Edit config.php with your API credentials and export settings
 * 3. Run: php export.php
 */

// Check for required PHP version
if (version_compare(PHP_VERSION, '7.0.0', '<')) {
    die("Error: This script requires PHP 7.0 or higher. Current version: " . PHP_VERSION . "\n");
}

// Check for cURL extension
if (!extension_loaded('curl')) {
    die("Error: The cURL extension is required but not installed.\n");
}

// Load configuration
$configFile = __DIR__ . '/config.php';
if (!file_exists($configFile)) {
    die("Error: Configuration file not found. Please copy config.example.php to config.php and configure it.\n");
}
$config = require $configFile;

// Validate configuration
if (empty($config['api_key']) || $config['api_key'] === 'YOUR_API_KEY_HERE') {
    die("Error: Please configure your API key in config.php\n");
}

// Export settings, with defaults for config files created before export.php existed
$exportFile    = $config['export_csv_file'] ?? 'export.csv';
$exportTable   = $config['export_mltable'] ?? 'locations';
$exportFilters = $config['export_filters'] ?? [];
$rateLimit     = (float)($config['rate_limit_delay'] ?? 1.0);
$debug         = !empty($config['debug']);

// The /data API returns at most 200 rows per request, so never ask for more
$pageSize = min(200, max(1, (int)($config['export_page_size'] ?? 200)));

// How many times to retry a request that was rate limited (HTTP 429)
$maxRetries = 5;

/**
 * Log a message to console with timestamp
 */
function log_message($message, $debug = true) {
    if ($debug) {
        echo "[" . date('Y-m-d H:i:s') . "] " . $message . "\n";
    }
}

/**
 * Pause for a (possibly fractional) number of seconds
 */
function pause($seconds) {
    if ($seconds > 0) {
        usleep((int)($seconds * 1000000));
    }
}

/**
 * Build a query string for the /data API.
 *
 * Array values become repeated "field[]=value" parameters, which the API
 * treats as "match any of these values".
 */
function build_query(array $params) {
    $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

    // http_build_query writes field[0]=a&field[1]=b; the API expects field[]=a&field[]=b
    return preg_replace('/%5B\d+%5D=/', '%5B%5D=', $query);
}

/**
 * Send a GET request to the API and return the decoded result.
 *
 * Returns an array with 'http_code', 'response' (decoded JSON), 'retry_after'
 * (seconds, from the Retry-After header when present) and 'error' (cURL errors).
 */
function api_get($url, $apiKey) {
    $retryAfter = null;

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Accept: application/json',
        'X-API-Key: ' . $apiKey,
    ]);

    // Capture the Retry-After header so a 429 can wait exactly as long as the API asks
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $header) use (&$retryAfter) {
        if (stripos($header, 'Retry-After:') === 0) {
            $retryAfter = (int)trim(substr($header, strlen('Retry-After:')));
        }
        return strlen($header);
    });

    $body = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    return [
        'http_code' => $httpCode,
        'response' => $curlError ? null : json_decode($body, true),
        'raw_response' => $body,
        'retry_after' => $retryAfter,
        'error' => $curlError ? 'cURL Error: ' . $curlError : null,
    ];
}

/**
 * Fetch one page of records, retrying with an increasing delay when rate limited.
 *
 * Returns ['total' => matching records across all pages, 'results' => records on
 * this page], or throws on any other failure.
 */
function fetch_page($baseUrl, array $params, $apiKey, $maxRetries, $debug) {
    $url = $baseUrl . '/data?' . build_query($params);

    for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
        log_message("GET " . $url, $debug);
        $result = api_get($url, $apiKey);

        if ($result['error']) {
            throw new Exception($result['error']);
        }

        // 429 Too Many Requests: wait (Retry-After, or 2, 4, 8... seconds) and try again
        if ($result['http_code'] == 429) {
            $wait = $result['retry_after'] ?: pow(2, $attempt + 1);
            log_message("Rate limited (HTTP 429). Waiting {$wait}s before retrying...");
            pause($wait);
            continue;
        }

        if ($result['http_code'] < 200 || $result['http_code'] >= 300) {
            $error = $result['response']['error'] ?? $result['raw_response'];
            throw new Exception("HTTP " . $result['http_code'] . ": " . $error);
        }

        // A successful response looks like {total, limit, limitstart, results: [...]}
        // "total" is the number of records matching the filters across all pages.
        $response = $result['response'];
        if (!isset($response['total'], $response['results']) || !is_array($response['results'])) {
            throw new Exception("Unexpected response: " . $result['raw_response']);
        }

        return [
            'total' => (int)$response['total'],
            'results' => $response['results'],
        ];
    }

    throw new Exception("Still rate limited after $maxRetries retries. Increase rate_limit_delay in config.php.");
}

/**
 * Convert a record into a CSV row that follows the column order in $columns.
 *
 * Nested values (such as tags or params) are written as JSON so no data is lost.
 */
function record_to_row(array $record, array $columns) {
    $row = [];
    foreach ($columns as $column) {
        $value = $record[$column] ?? '';
        $row[] = (is_array($value) || is_object($value)) ? json_encode($value) : $value;
    }
    return $row;
}

// ─── Main execution ────────────────────────────────────────────────────────────

echo "\n";
echo "MetaLocator REST API Sample - CSV Export\n";
echo str_repeat("=", 50) . "\n";
echo "API Base URL: " . $config['api_base_url'] . "\n";
echo "Table:        " . $exportTable . "\n";
echo "Filters:      " . (count($exportFilters) ? json_encode($exportFilters) : '(none, exporting all records)') . "\n";
echo "Page size:    " . $pageSize . " rows per request\n";
echo "Delay:        " . $rateLimit . "s between requests\n";
echo "Output file:  " . $exportFile . "\n";
echo str_repeat("=", 50) . "\n\n";

$outputPath = (strpos($exportFile, '/') === 0) ? $exportFile : __DIR__ . '/' . $exportFile;

$handle = null;         // output file, opened when the first record arrives
$columns = null;        // CSV header, taken from the first record returned
$extraColumns = [];     // fields that appear in later records but not in the header
$total = null;          // records matching the filters, reported by the first page
$totalPages = 0;
$limitstart = 0;        // offset of the next page
$page = 0;
$totalRows = 0;
$previousFirstId = null;
$startTime = microtime(true);

try {
    do {
        $page++;

        // Standard and custom field filters are passed straight through as query parameters
        $params = array_merge($exportFilters, [
            'mltable' => $exportTable,
            'limit' => $pageSize,
            'limitstart' => $limitstart,
        ]);

        $result = fetch_page($config['api_base_url'], $params, $config['api_key'], $maxRetries, $debug);
        $records = $result['results'];
        $count = count($records);

        // The first page tells us how many records match, and so how many requests to expect
        if ($total === null) {
            $total = $result['total'];
            $totalPages = (int)ceil($total / $pageSize);

            if ($total === 0) {
                echo "No records match the filters. Nothing was exported.\n\n";
                exit(0);
            }

            log_message(number_format($total) . " record(s) match. Exporting in $totalPages request(s)...");
        }

        // Records can be deleted while an export runs, so an empty page also means we're done
        if ($count === 0) {
            break;
        }

        // Safety check: if the API returned the same page twice, stop rather than loop forever
        $firstId = $records[0]['id'] ?? null;
        if ($firstId !== null && $firstId === $previousFirstId) {
            throw new Exception("The API returned the same page twice (offset $limitstart). Stopping to avoid an endless loop.");
        }
        $previousFirstId = $firstId;

        // Open the file and write the CSV header once, using the fields of the first record
        if ($handle === null) {
            $handle = fopen($outputPath, 'w');
            if (!$handle) {
                throw new Exception("Unable to open $outputPath for writing.");
            }
            $columns = array_keys($records[0]);
            fputcsv($handle, $columns, ',', '"', '\\');
        }

        foreach ($records as $record) {
            foreach (array_diff(array_keys($record), $columns) as $extra) {
                $extraColumns[$extra] = true;
            }
            fputcsv($handle, record_to_row($record, $columns), ',', '"', '\\');
        }

        $totalRows += $count;
        $limitstart += $count;
        log_message("[$page/$totalPages] ✓ Exported $count row(s), "
            . number_format($totalRows) . " of " . number_format($total));

        // Be kind to the API: wait before asking for the next page
        if ($totalRows < $total) {
            pause($rateLimit);
        }
    } while ($totalRows < $total);
} catch (Exception $e) {
    if ($handle) {
        fclose($handle);
    }
    echo "\n✗ Export stopped on request $page: " . $e->getMessage() . "\n";
    echo "  $totalRows of " . (int)$total . " row(s) were written to $outputPath before the error.\n\n";
    exit(1);
}

fclose($handle);

if (count($extraColumns) > 0) {
    echo "\nNote: some records had fields not in the CSV header and they were skipped: "
        . implode(', ', array_keys($extraColumns)) . "\n";
}

// The count can drift if records are added or deleted while the export runs
if ($totalRows !== $total) {
    echo "\nNote: the API reported $total matching record(s) but $totalRows were exported. "
        . "Records may have been added or deleted during the export.\n";
}

// Print summary
$elapsed = round(microtime(true) - $startTime, 1);
echo "\n" . str_repeat("=", 50) . "\n";
echo "Export Summary\n";
echo str_repeat("=", 50) . "\n";
echo "Rows Matched:  $total\n";
echo "Rows Exported: $totalRows\n";
echo "Pages Fetched: $page\n";
echo "Elapsed Time:  {$elapsed}s\n";
echo "Output File:   $outputPath\n";
echo str_repeat("=", 50) . "\n\n";
