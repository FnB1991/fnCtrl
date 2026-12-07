<?php

declare(strict_types=1);

/**
 * Standalone CMR PDF fixture for fnControl 1.2.2.
 * Run: php tests/fixtures/cmr_v122_pdf_fixture.php [pallet-count] > /tmp/cmr-v122.pdf
 */
$projectRoot = dirname(__DIR__, 2);
require $projectRoot . '/app/core/pdf.php';

function setting(string $key, string $default = ''): string
{
    $values = [
        'cmr_position_file' => 'app/data/cmr_field_positions_mm.csv',
        'cmr_scale_x' => '1.00',
        'cmr_scale_y' => '1.000',
        'cmr_offset_x_mm' => '0',
        'cmr_offset_y_mm' => '0',
        'reprint_search_days' => '90',
        'cmr_copies' => '1',
        'sender_name' => 'Example Sender B.V.',
        'sender_street' => 'Example Street 1',
        'sender_postcode_city' => 'Eindhoven',
        'sender_country' => 'The Netherlands',
        'place_city' => 'Eindhoven',
    ];
    return $values[$key] ?? $default;
}
function t(string $key, array $vars = []): string
{
    return $key;
}
function parse_csv_rows(string $path): array
{
    $fh = fopen($path, 'rb');
    if (!$fh) {
        throw new RuntimeException('Cannot open CMR position file');
    }
    $header = fgetcsv($fh);
    $rows = [];
    while (($row = fgetcsv($fh)) !== false) {
        if (count($row) === count($header)) {
            $rows[] = array_combine($header, $row);
        }
    }
    fclose($fh);
    return $rows;
}
function get_shipment(string $sh): array|false
{
    $pallets = max(1, min(99, (int)($GLOBALS['argv'][1] ?? 2)));
    return [
        'sh' => $sh,
        'printed_at' => gmdate('Y-m-d H:i:s'),
        'cmr_date' => '2026-11-18',
        'pallets' => $pallets,
        'ctn' => 36,
        'gross_kg' => '616.32',
        'net_kg_manual' => '',
        'goods' => 'Computer Parts',
        'instructions' => '',
        'planned_carrier' => '',
        'is_amazon' => false,
        'company' => 'Fixture Customer B.V.',
        'street' => 'Test Street 1',
        'postcode_city' => '5652 AC Eindhoven',
        'country' => 'The Netherlands',
        'refs' => [],
    ];
}
require $projectRoot . '/app/core/documents.php';
cmr_pdf('NL2611NNR0001');
