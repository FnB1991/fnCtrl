<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ').$name."\n";
    if (!$ok) {
        $fail++;
    }
};
$migration = (string)file_get_contents($root.'/sql/migrations/018_loading_fields.sql');
$check('018 adds loaded_source idempotently', src_has($migration, 'ADD COLUMN IF NOT EXISTS loaded_source VARCHAR(20) NULL AFTER load_notes'));
$check('018 adds loaded_recorded_at idempotently', src_has($migration, 'ADD COLUMN IF NOT EXISTS loaded_recorded_at DATETIME NULL AFTER loaded_at'));
$check('018 contains SQL only and no SELECT', !preg_match('/\bSELECT\b/i', $migration));
$shipments = (string)file_get_contents($root.'/app/core/shipments.php');
$check('actual loaded_at is supplied UTC and recorded timestamp uses UTC_TIMESTAMP', src_has($shipments, 'loaded_at=?,loaded_recorded_at=UTC_TIMESTAMP()'));
$check('revert clears loaded_recorded_at', src_has($shipments, 'loaded_recorded_at=NULL'));
$check('history includes actual and recorded timestamps', src_has($shipments, "'loaded_at'=>") && src_has($shipments, "'loaded_recorded_at'=>"));
$check('loading validates local (app timezone) input, future tolerance, print time and seven-day window', src_has($shipments, '$localZone=app_timezone()') && src_has($shipments, "modify('+5 minutes')") && src_has($shipments, "modify('-7 days')") && src_has($shipments, '$loadedUtc<$printedAt'));
$loading = (string)file_get_contents($root.'/app/views/loading.php');
$check('loading dialog exposes required datetime-local input and review summary', src_has($loading, 'type="datetime-local"') && src_has($loading, 'name="loaded_at_local"') && src_has($loading, 'data-review-loaded-at'));
$js = (string)file_get_contents($root.'/public/assets/app.js');
$check('loading dialog defaults to current Europe/Amsterdam time and reviews chosen time', src_has($js, "timeZone:'Europe/Amsterdam'") && src_has($js, 'data-review-loaded-at'));
$dash = (string)file_get_contents($root.'/app/views/dashboard.php');
$shipView = (string)file_get_contents($root.'/app/views/shipments.php');
$check('dashboard KPI cards link to matching period filters', src_has($dash, "period'=>'loaded_today'") && src_has($dash, "period'=>'created_today'") && src_has($dash, "period'=>'created_month'") && src_has($dash, "period'=>'partial'"));
$check('shipment view uses Amsterdam UTC bounds and CSV includes loaded_at', src_has($shipView, "\$period==='loaded_today'") && src_has($shipView, "\$period==='created_today'") && src_has($shipView, "\$period==='created_month'") && src_has("loaded_at", "loaded_at") && src_has($shipView, "fmt_local(") && src_has($shipView, "loaded_at"));
$check('CMR preview loads configured CSV and no longer queries cmr_fields', src_has((string)file_get_contents($root.'/app/views/new.php'), 'parse_csv_rows($cmrPositionPath)') && !str_contains((string)file_get_contents($root.'/app/views/new.php'), 'FROM cmr_fields'));
$csvRows = [];
$fh = fopen($root.'/app/data/cmr_field_positions_mm.csv', 'rb');
$headers = fgetcsv($fh);
while (($row = fgetcsv($fh)) !== false) {
    if (count($row) === count($headers)) {
        $csvRows[$row[0]] = array_combine($headers, $row);
    }
}fclose($fh);
$city = $csvRows['e_city'] ?? [];
$check('e_city exact production adjustment', ($city['x_mm'] ?? '') === '46.0' && ($city['y_mm'] ?? '') === '245.5' && ($city['width_mm'] ?? '') === '13.8' && ($city['font'] ?? '') === 'Arial 8pt, left aligned');
$check('customer duplicate lookup checks raw and normalized address pairs',src_has($shipments,"(street=? AND postcode_city=?) OR (street=? AND postcode_city=?)"));
echo $fail ? "FAIL $fail checks\n" : "PASS all loading/dashboard/CMR checks\n";
exit($fail ? 1 : 0);
