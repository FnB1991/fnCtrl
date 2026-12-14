<?php

declare(strict_types=1);

require_once __DIR__ . '/_source_match.php';
/**
 * Render smoke test for the views touched by fnControl 1.1.0-pl2.
 * Uses a deterministic PDO-compatible in-memory fixture; no production DB is opened.
 */
class Pl2FakeStatement extends PDOStatement
{
    private array $params = [];
    public function __construct(private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        $this->params = $params ?? [];
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($mode === PDO::FETCH_COLUMN && src_has($this->sql, 'FROM carriers')) {
            return ['DHL'];
        }
        if (src_has($this->sql, 'SELECT s.*,(SELECT GROUP_CONCAT')) {
            return [[
                'sh' => 'NL2611700016','rev' => 0,'company' => 'Example Customer BV','country_iso' => 'NL',
                'crns' => 'CRN-123456','cmr_status' => 'Cancelled','loading_status' => 'Pending',
                'pallets' => 2,'ctn' => 13,'cmr_date' => '2026-11-17','printed_at' => '2026-11-17 12:15:00',
                'planned_carrier' => 'DHL','loaded_carrier' => '','gross_kg' => '120.00'
            ]];
        }
        if (src_has($this->sql, 'SELECT printed_at,loaded_at FROM shipments')) {
            return [['printed_at' => gmdate('Y-m-d H:i:s'),'loaded_at' => null]];
        }
        if (src_has($this->sql, 'SELECT sh,company,cmr_status,loading_status,pallets,ctn FROM shipments')) {
            return [[
                'sh' => 'NL2611700016','company' => 'Example Customer BV','cmr_status' => 'Cancelled',
                'loading_status' => 'Pending','pallets' => 2,'ctn' => 13
            ]];
        }
        if (src_has($this->sql, 'FROM cmr_fields')) {
            $fields = [];
            foreach ([
                ['g_l3',21.1,130.6,36.1,4.0,'Arial 9pt',9,'left'],
                ['g_desc',21.1,177.4,88.3,4.2,'Arial bold 10pt',10,'left'],
                ['g_v3',57.2,130.6,14.1,4.0,'Arial 9pt',9,'center'],
                ['g_u3',72.3,130.6,20.1,4.0,'Arial 9pt',9,'left'],
                ['g_u1',72.3,122.6,20.1,4.0,'Arial 9pt',9,'left'],
                ['e_city',44.3,253.3,18.0,3.8,'Arial 9pt, right aligned',9,'right'],
                ['e_date',69.3,253.3,30.0,3.8,'Arial 9pt',9,'left'],
                ['y_name',83.0,264.9,29.7,4.0,'Arial 9pt',9,'left'],
                ['y_truck',83.0,272.8,29.7,4.0,'Arial 9pt',9,'left'],
                ['y_date',83.0,280.7,29.7,4.0,'Arial 9pt',9,'left'],
            ] as [$key,$x,$y,$w,$h,$font,$size,$align]) {
                $fields[] = ['field_key' => $key,'x_mm' => $x,'y_mm' => $y,'w_mm' => $w,'h_mm' => $h,'font' => $font,'size_pt' => $size,'align' => $align];
            }
            return $fields;
        }
        if (src_has($this->sql, 'TIMESTAMPDIFF(DAY,printed_at')) {
            return [];
        }
        if (src_has($this->sql, 'GROUP BY loading_status')) {
            return [['loading_status' => 'Pending', 'n' => 3], ['loading_status' => 'Partial', 'n' => 1]];
        } // RX-06
        if (src_has($this->sql, 'SELECT company,COUNT(*) shipments')) {
            return [['company' => 'Example Customer BV','shipments' => 4,'pallets' => 8]];
        }
        if (src_has($this->sql, 'SELECT carrier,COUNT(*) shipments')) {
            return [['carrier' => 'DHL','shipments' => 3,'pallets' => 6]];
        }
        if (src_has($this->sql, 'FROM customers')) {
            return [['id' => 1,'company' => 'Example Customer BV','street' => 'Street 1','postcode_city' => 'Eindhoven','country' => 'Netherlands','country_iso' => 'NL','active' => 1]];
        }
        if (src_has($this->sql, 'FROM carriers')) {
            return [['id' => 1,'name' => 'DHL','contact' => 'Ops','phone' => '123','email' => 'ops@example.test','notes' => '','active' => 1]];
        }
        if (src_has($this->sql, 'FROM users WHERE deleted_at IS NULL ORDER BY') || src_has($this->sql, 'FROM users ORDER BY')) {
            return [['id' => 2,'login' => 'warehouse-op','display_name' => 'Warehouse Operator','role' => 'operator','active' => 1,'last_login_at' => null]];
        }
        if (src_has($this->sql, 'FROM history')) {
            return [];
        }
        if (src_has($this->sql, 'FROM pallets')) {
            return [];
        }
        return [];
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        // RX-06: the dashboard reads the month and today counts in one row
        if (src_has($this->sql, 'month_n')) {
            return ['month_n' => 2, 'month_p' => 2, 'today_n' => 2, 'today_p' => 2];
        }
        return false;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        if (src_has($this->sql, "loading_status='Pending'")) {
            return 3;
        }
        if (src_has($this->sql, "loading_status='Partial'")) {
            return 1;
        }
        if (src_has($this->sql, "loading_status='Loaded'")) {
            return 2;
        }
        return 2;
    }
}
class Pl2FakePDO extends PDO
{
    public function __construct()
    {
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new Pl2FakeStatement($query);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return new Pl2FakeStatement($query);
    }
}
$GLOBALS['pl2_db'] = new Pl2FakePDO();
function db(): PDO
{
    return $GLOBALS['pl2_db'];
}
// v1.9.0 Fase 3: dashboard.php now calls the real report_filters_normalize()/report_compare()/
// report_pct_label()/report_pct_class() from app/core/reports.php (via can('reports.view'), stubbed
// true above) instead of duplicating that logic -- so this smoke harness needs the real file, same as
// it already needs the view files themselves. Its SQL (unrecognized by Pl2FakeStatement) falls through
// to that class's empty-result default, which is fine for a render smoke test.
require_once dirname(__DIR__).'/app/core/reports.php';
// v2.2.0: the real planned-transport helpers (Outbound rows, automatic CMR date); before migration 027 the columns are absent
function db_column_exists(string $table, string $column): bool
{
    return false;
}
require_once dirname(__DIR__).'/app/core/cache.php'; // 2.12.1: Dashboard rankings cache, in a temporary folder
$GLOBALS['FN_CACHE_DIR'] = sys_get_temp_dir().'/fn-cache-'.bin2hex(random_bytes(6));
require_once dirname(__DIR__).'/app/core/planned_transport.php';
require_once dirname(__DIR__).'/app/core/shipment_templates.php'; // 2.9.0: Duplicate / templates on New CMR
require_once dirname(__DIR__).'/app/core/shipment_files.php'; // 2.9.0: loading photos on the detail page
require_once dirname(__DIR__).'/app/core/pod.php'; // 2.9.0: proof of delivery on the detail page
if (!defined('CMR_MULTI_MAX')) {
    define('CMR_MULTI_MAX', 50); // 2.9.0: documents.php is not loaded by this render test
}
function require_perm(string $permission): array
{
    return ['id' => 1,'login' => 'pl2-test','display_name' => 'PL2 Test','role' => 'admin'];
}
function require_login(): array
{
    return ['id' => 1,'login' => 'pl2-test','display_name' => 'PL2 Test','role' => 'admin'];
}
function country_print_name(string $country, string $iso = ''): string
{
    return strtoupper(trim($country)) === 'NETHERLANDS' ? 'The Netherlands' : trim($country);
}
function country_iso(string $country): string
{
    return strtoupper($country) === 'NETHERLANDS' ? 'NL' : '';
}
function can(string $permission): bool
{
    return true;
}
function current_user(): array
{
    return ['id' => 1,'login' => 'pl2-test','display_name' => 'PL2 Test','role' => 'admin'];
}
function current_lang(): string
{
    return 'en';
}
function format_weight(mixed $value, bool $unit = true): string
{
    $v = number_format((float)$value, 2, '.', '');
    return $unit ? $v.' kg' : $v;
}
function format_weight_compact(mixed $value): string
{
    return number_format((float)$value, 0, '.', ',').' kg';
} // v2.2.3: detail KPI weight
function user_error_message(Throwable $e, string $context = 'app'): string
{
    return $e->getMessage();
}
function display_user_identity(string $login): array
{
    return ['name' => $login,'login' => $login];
}
function setting(string $key, string $default = ''): string
{
    return $default;
}
require_once dirname(__DIR__).'/app/core/settings_values.php'; // shipment_default_goods(), session_limits()
// v1.4.0-pl4: new.php shows the installation's reference format (references.php is loaded by bootstrap in the app)
if (!function_exists('normalize_crn')) {
    function normalize_crn(string $c): string
    {
        return strtoupper((string)preg_replace('/[\s\-_\.\/]+/u', '', trim($c)));
    }
}
require_once dirname(__DIR__).'/app/core/references.php';
require_once dirname(__DIR__).'/app/core/license.php'; // v1.4.0-pl6
function is_protected_user_login(string $login): bool
{
    return false;
}
function t(string $key, array $vars = []): string
{
    $map = ['status_cancelled' => 'Cancelled','status_pending' => 'Pending','status_printed' => 'Printed',
        'status_loaded' => 'Loaded','status_partial' => 'Partial','welcome' => 'Dashboard',
        'dashboard_activity_14_days' => 'Activity','dashboard_created' => 'Created',
        'dashboard_loaded' => 'Loaded','recent_shipments' => 'Recent shipments',
        'dashboard_top_customers' => 'Top customers','dashboard_top_carriers' => 'Top carriers',
        'dashboard_last_3_months' => 'Last 3 months','dashboard_shipments' => 'Shipments',
        'th_pallets' => 'Pallets','th_customer' => 'Customer','planned_carrier' => 'Carrier',
        'th_sh_rev' => 'SH / Rev','th_reference' => 'References','status' => 'Status',
        'th_qty' => 'Quantity','th_date' => 'Date','actions' => 'Actions','search' => 'Search',
        'all_statuses' => 'All statuses','date_from' => 'From','date_to' => 'To',
        'shipment_search_placeholder' => 'SH, customer, CRN or PO','export_csv' => 'Export CSV',
        'no_records' => 'No records','correct' => 'Correct','reprint' => 'Reprint',
        'more_actions' => 'More actions','history_link' => 'History','cancel' => 'Cancel',
        'cancel_reason' => 'Reason','confirm_cancel' => 'Confirm cancellation',
        'close' => 'Close','select_shipment' => 'Select shipment','loading' => 'Loading',
        'request_failed' => 'Request failed','reprint_document' => 'Document',
        'print_labels' => 'Labels','both' => 'Both','reprint_reason' => 'Reason',
        'continue' => 'Continue','cancel_reason' => 'Reason','cmr_status' => 'CMR status',
        'loading_status' => 'Loading status','pallets' => 'Pallets','gross_kg' => 'Gross weight (kg)','gross_weight' => 'Gross weight',
        'shipment' => 'Shipment','shipment_details' => 'Shipment details','customer' => 'Customer',
        'street' => 'Street','postcode_city' => 'Postcode / City','country' => 'Country','iso' => 'ISO',
        'cmr_date' => 'CMR date','qty' => 'Quantity','goods' => 'Goods','instructions' => 'Instructions',
        'created_by' => 'Created by','created_at' => 'Created at','loaded_by' => 'Loaded by',
        'loaded_at' => 'Loaded at','actual_carrier' => 'Actual carrier','truck_plate' => 'Truck plate',
        'load_notes' => 'Load notes','cancel_reason' => 'Cancel reason','active_references' => 'References',
        'th_position' => 'Position','th_crn' => 'CRN','th_po' => 'PO','pallet_number' => 'Pallet',
        'pallet_code' => 'Code','pallet_status' => 'Status','scanned_at_by' => 'Scanned at / by',
        'history' => 'History','th_user' => 'User','th_event' => 'Event','th_details' => 'Details'];
    $v = $map[$key] ?? $key;
    foreach ($vars as $k => $value) {
        $v = str_replace('{'.$k.'}', (string)$value, $v);
    }
    return $v;
}
function h(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function h_wbr(mixed $v): string
{
    return (string)preg_replace('/([.@_-])(?=.)/u', '$1<wbr>', h($v));
}
function csp_nonce(): string
{
    return 'pl2-render-test-nonce';
}
function app_relative_path_text(string $value): string
{
    return str_replace(dirname(__DIR__), '.', $value);
}
function asset_url(string $path): string
{
    return $path.'?v=fixture';
}
function qty_label(int $n): string
{
    return $n.' cartons';
}
function country_display_name(string $c, string $i = ''): string
{
    return $c;
} // v2.3.0
require_once dirname(__DIR__).'/app/core/history_text.php'; // v2.3.0: shared History renderer
if (!function_exists('admin_2fa_policy_active')) {
    function admin_2fa_policy_active(): bool
    {
        return false;
    }
} // v2.3.0 (bug 8) stub
if (!function_exists('stale_pending_days')) {
    function stale_pending_days(): int
    {
        return 2;
    }
} // v2.3.0 (M1) stub
if (!function_exists('is_admin_role_user')) {
    function is_admin_role_user(?array $u = null): bool
    {
        $u ??= (function_exists('current_user') ? current_user() : null);
        return is_array($u) && ($u['role'] ?? '') === 'admin';
    }
} // v2.3.0 (F-14) stub
if (!defined('FN_ADMIN_ROLE_ONLY')) {
    define('FN_ADMIN_ROLE_ONLY', '@admin-role');
}
function fmt_local(?string $v): string
{
    return $v ?? '—';
}
function parse_csv_rows(string $file): array
{
    $rows = [];
    $fh = fopen($file, 'rb');
    if (!$fh) {
        return $rows;
    }$headers = fgetcsv($fh);
    if (!$headers) {
        fclose($fh);
        return $rows;
    }
    while (($row = fgetcsv($fh)) !== false) {
        if (count($row) === count($headers)) {
            $rows[] = array_combine($headers, $row);
        }
    }fclose($fh);
    return $rows;
}

function app_url(string $page = 'dashboard', array $params = []): string
{
    return 'index.php?'.http_build_query(['p' => $page] + $params);
}
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="test">';
}
function csrf_token(): string
{
    return 'test';
}
if (!function_exists('customer_online_verification_enabled')) {
    function customer_online_verification_enabled(): bool
    {
        return false;
    }
}
function page_header(string $title): void
{
    echo '<!doctype html><html><body><h1>'.h($title).'</h1>';
}
function page_footer(): void
{
    echo '</body></html>';
}
function get_shipment(string $sh): array|false
{
    return ['sh' => $sh,'rev' => 0,'company' => 'Example Customer BV','country_iso' => 'NL','crns' => 'CRN-123456',
        'cmr_status' => 'Cancelled','loading_status' => 'Pending','pallets' => 2,'ctn' => 13,
        'cmr_date' => '2026-11-17','printed_at' => '2026-11-17 12:15:00','planned_carrier' => 'DHL',
        'loaded_carrier' => '','gross_kg' => '120.00','street' => 'Street 1','postcode_city' => 'Eindhoven',
        'country' => 'Netherlands','goods' => 'Goods','instructions' => '','printed_by' => 'pl2-test',
        'loaded_by' => '','loaded_at' => null,'truck_plate' => '','load_notes' => '','cancel_reason' => 'Test cancellation',
        'net_kg_manual' => null,'refs' => []];
}
function flash(string $type, string $message): void
{
}
function redirect(string $url): never
{
    throw new RuntimeException('Unexpected redirect in GET render: '.$url);
}
function require_post(): void
{
}
function permission_catalog(): array
{
    return ['dashboard.view','shipments.view','shipments.create','shipments.print','shipments.correct','shipments.cancel','shipments.export','loading.view','loading.confirm','customers.view','customers.edit','customers.export','carriers.view','carriers.edit','carriers.export','history.view','admin.users','admin.settings','admin.updates','admin.database','admin.integrity','admin.page_setup'];
}
function permission_default(string $role, string $permission): bool
{
    if ($role === 'admin') {
        return true;
    }if (str_starts_with($permission, 'admin.') || str_ends_with($permission, '.export')) {
        return false;
    }return $role === 'operator' || ($role === 'viewer' && $permission === 'dashboard.view');
}
function roles_all(): array
{
    return [['key' => 'admin','name_en' => 'Admin','name_pt' => 'Administrador','name_nl' => 'Beheerder','is_system' => 1],['key' => 'operator','name_en' => 'Operator','name_pt' => 'Operador','name_nl' => 'Operator','is_system' => 1],['key' => 'viewer','name_en' => 'Viewer','name_pt' => 'Visualizador','name_nl' => 'Kijker','is_system' => 1]];
}
function role_name(array $role): string
{
    return $role['name_en'];
}
function role_permission_default(string $role, string $permission): bool
{
    return permission_default($role, $permission);
}

$view = $argv[1] ?? '';
if ($view === 'dashboard') {
    $_GET = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require dirname(__DIR__).'/app/views/dashboard.php';
} elseif ($view === 'shipments') {
    $_GET = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require dirname(__DIR__).'/app/views/shipments.php';
} elseif ($view === 'detail') {
    $_GET = ['sh' => 'NL2611700016'];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require dirname(__DIR__).'/app/views/detail.php';
} elseif (in_array($view, ['customers','carriers','users','new','password'], true)) {
    $_GET = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require dirname(__DIR__).'/app/views/'.$view.'.php';
} else {
    $views = ['dashboard','shipments','detail','customers','carriers','users','new','password'];
    $failed = [];
    foreach ($views as $name) {
        $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($name);
        exec($cmd.' 2>&1', $lines, $code);
        $html = implode("\n", $lines);
        $lines = [];
        $ok = $code === 0 && src_has($html, '<!doctype html>');
        if ($name === 'shipments') {
            $ok = $ok && src_has($html, 'class="pill cancelled">Cancelled</span>') && !preg_match('/class="pill pending">Pending<\/span>/', $html);
        }
        if ($name === 'detail') {
            $ok = $ok && src_has($html, 'detail-kpi-pill">Cancelled</span>') && !str_contains($html, 'detail-kpi-pill">Pending</span>') && src_has($html, '<strong>120 kg</strong>');
        } // v2.2.3 (D6): statuses as list pills, compact weight
        if ($name === 'dashboard') {
            $ok = $ok && src_has($html, 'class="pill cancelled">Cancelled</span>') && !preg_match('/class="pill pending">Pending<\/span>/', $html);
        }
        if ($name === 'customers') {
            $ok = $ok && src_has($html, 'Example Customer BV');
        }
        if ($name === 'carriers') {
            $ok = $ok && src_has($html, 'DHL');
        }
        if ($name === 'users') {
            $ok = $ok && src_has($html, 'Warehouse Operator');
        }
        if ($name === 'new') {
            $ok = $ok && src_has($html, 'shipment-form')
                && src_has($html, 'data-cmr-bind="g_l3"')
                && src_has($html, 'data-cmr-bind="g_desc"')
                && !str_contains($html, 'data-cmr-bind="g_v3"')
                && !str_contains($html, 'data-cmr-bind="g_u3"')
                // 2.11.x UI-01: the field box (left top width height font weight) travels in data-box, applied by
                // shipment-form.js through the CSSOM, so it also works when the view is loaded as a fragment.
                && preg_match('/data-cmr-bind="[A-Za-z0-9_]+" data-align="[a-z]*" data-box="[0-9.]+ [0-9.]+ [0-9.]+ [0-9.]+ [0-9.]+ 700"/', $html) === 1
                && !preg_match('/<style\b/i', $html);
        }
        if ($name === 'customers') {
            $ok = $ok && src_has($html, 'assets/customers.js?v=fixture');
        }
        if ($name === 'shipments') {
            $ok = $ok && src_has($html, 'assets/shipments.js?v=fixture');
        }
        if ($name === 'new') {
            $ok = $ok && src_has($html, 'assets/shipment-form.js?v=fixture');
        }
        if ($name === 'password') {
            $ok = $ok && src_has($html, 'autocomplete="current-password"') && src_has($html, 'autocomplete="new-password"');
        }
        echo ($ok ? 'PASS ' : 'FAIL ').$name.' view executed with simulated PDO; rendered fixture data checked'."\n";
        if (!$ok) {
            $failed[] = $name;
            echo substr($html, 0, 1600)."\n";
        }
    }
    echo count($views) - count($failed).'/'.count($views).' view renders passed'."\n";
    exit($failed ? 1 : 0);
}
