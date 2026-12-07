<?php

declare(strict_types=1);

require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $value, ?string $encoding = null): string
    {
        return strtolower($value);
    }
}
$failures = 0;
$check = static function (string $name, bool $ok) use (&$failures): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
};

$readCsv = static function (string $path): array {
    $fh = fopen($path, 'rb');
    if (!$fh) {
        throw new RuntimeException('Cannot open ' . $path);
    }
    $header = fgetcsv($fh);
    $rows = [];
    while (($row = fgetcsv($fh)) !== false) {
        if (count($row) === count($header)) {
            $rows[$row[0]] = array_combine($header, $row);
        }
    }
    fclose($fh);
    return $rows;
};

$positions = $readCsv($root . '/app/data/cmr_field_positions_mm.csv');
$check('gross summary fields removed from the print-position CSV', !isset($positions['g_v3'], $positions['g_u3']));
$check('Goods label at 21.1 / 130.6 / 36.1', ($positions['g_l3']['x_mm'] ?? '') === '21.1' && ($positions['g_l3']['y_mm'] ?? '') === '130.6' && ($positions['g_l3']['width_mm'] ?? '') === '36.1' && src_has($positions['g_l3']['content'] ?? '', 'Goods:'));
$check('goods description at 57.2 / 130.6 / 88.0, bold 9pt', ($positions['g_desc']['x_mm'] ?? '') === '57.2' && ($positions['g_desc']['y_mm'] ?? '') === '130.6' && ($positions['g_desc']['width_mm'] ?? '') === '88.0' && ($positions['g_desc']['font'] ?? '') === 'Arial bold 9pt');
$check('box 21 city and date at y=245.5, left aligned', ($positions['e_city']['x_mm'] ?? '') === '46.0' && ($positions['e_city']['y_mm'] ?? '') === '245.5' && ($positions['e_city']['width_mm'] ?? '') === '13.8' && ($positions['e_city']['font'] ?? '') === 'Arial 8pt, left aligned' && ($positions['e_date']['x_mm'] ?? '') === '69.3' && ($positions['e_date']['y_mm'] ?? '') === '245.5' && src_has($positions['e_city']['font'] ?? '', 'left aligned') && src_has($positions['e_date']['font'] ?? '', 'left aligned'));
$check('box 23 positions updated', ($positions['y_name']['y_mm'] ?? '') === '263.0' && ($positions['y_truck']['y_mm'] ?? '') === '270.0' && ($positions['y_date']['y_mm'] ?? '') === '277.0');

$documents = (string)file_get_contents($root . '/app/core/documents.php');
$check('CMR keeps gross weight in box 11', src_has($documents, "'box11'=>number_format"));
$check('CMR goods summary and singular/plural pallet label', src_has($documents, "'g_l3'=>'Goods:'") && src_has($documents, "'Pallet'") && src_has($documents, "'Pallets'"));
$check('CMR PDF no longer supplies gross summary values', !str_contains($documents, "'g_v3'=>") && !str_contains($documents, "'g_u3'=>"));

require_once $root . '/app/core/helpers.php';
require_once $root . '/app/core/shipments.php';
$rawSnapshot = customer_snapshot(['company' => 'Fixture','street' => 'Rd.,X','postcode_city' => 'City,NL','country' => 'Netherlands']);
$check('customer snapshot stays raw while saved customer address normalizes', $rawSnapshot['street'] === 'Rd.,X' && $rawSnapshot['postcode_city'] === 'City,NL' && normalize_address_commas($rawSnapshot['street']) === 'Rd., X' && normalize_address_commas($rawSnapshot['postcode_city']) === 'City, NL');

$shipments = (string)file_get_contents($root . '/app/core/shipments.php');
$insertAt = src_pos($shipments, "INSERT INTO customers('.implode(',',\$cols).')");
$normalizeStreetAt = src_pos($shipments, "normalize_address_commas(\$snapshot['street'])");
$normalizeCityAt = src_pos($shipments, "normalize_address_commas(\$snapshot['postcode_city'])");
$snapshotAt = src_pos($shipments, '$snapshot=customer_snapshot($d)');
$check('save-customer INSERT normalizes street and postcode_city', $insertAt !== false && $normalizeStreetAt !== false && $normalizeCityAt !== false && $normalizeStreetAt < $insertAt && $normalizeCityAt < $insertAt);
$snapshotBody = substr($shipments, src_pos($shipments, 'function customer_snapshot'), src_pos($shipments, 'function find_matching_customer') - src_pos($shipments, 'function customer_snapshot'));
$check('shipment snapshot remains raw while customer insert normalizes separately', $snapshotAt !== false && src_has($snapshotBody, "trim((string)(\$d['street']??''))") && src_has($shipments, 'customer_insert_from_shipment'));

$view = (string)file_get_contents($root . '/app/views/new.php');
$check('preview reads CMR positions from the same configured CSV as the PDF', src_has($view, "setting('cmr_position_file','app/data/cmr_field_positions_mm.csv')") && src_has($view, 'parse_csv_rows($cmrPositionPath)') && !str_contains($view, '$cmrPositionOverrides') && !str_contains($view, 'FROM cmr_fields'));
$check('preview initializes singular/plural Pallet label', src_has($view, "'g_u1'=>") && src_has($view, "'Pallet':'Pallets'"));

$js = (string)file_get_contents($root . '/public/assets/shipment-form.js');
$check('live CMR preview updates Pallet / Pallets and omits gross summary binding', (bool)preg_match('/'.src_code_regex('g_u1:()=>').'\s*\(?\s*'.src_code_regex('parseInt(form.elements.pallets.value||\'1\',10)===1?\'Pallet\':\'Pallets\'').'/', $js) && !str_contains($js, 'g_v3:'));

$migration016 = (string)file_get_contents($root . '/sql/migrations/016_customer_comma_spacing.sql');
$check('existing migration 016 carries the PDO::exec-safe DO 1 no-op', src_has($migration016, 'DO 1;') && !str_contains($migration016, "\nSELECT"));

$installedVersion = trim((string)file_get_contents($root . '/VERSION'));
$check('installed VERSION file is at least 1.2.2 (does not depend on stale root manifest)', version_compare($installedVersion, '1.2.2', '>='));

echo "\n" . ($failures ? "FAIL: $failures regression checks\n" : "PASS: all regression checks\n");
exit($failures ? 1 : 0);
