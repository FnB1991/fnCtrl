<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/timezone.php';
// v1.9.0 Fase 2: FNCTRL Analytics aggregation layer. Every indicator here is built only from data that
// already exists and is already trusted (shipments.pallets, cmr_status/loading_status, printed_at/
// cmr_date/loaded_at, planned_carrier/loaded_carrier) -- nothing speculative was added. This file is also
// what app/views/dashboard.php calls into for its Fase 3 custom-period mode, so the aggregation logic
// lives in exactly one place.
//
// Security note: every filter value here is either checked against a fixed whitelist (date_field,
// group_by, carrier_field, status) or cast to a safe scalar type (int for customer_id, Y-m-d-validated
// strings for dates) before it ever reaches a query, and every value that does reach a query goes in as a
// bound PDO parameter, never string-interpolated. report_filters_normalize() is the single choke point: a
// saved filter's JSON, a GET parameter, and a freshly-submitted form all pass through it before anything
// else in this file sees them.

const FN_REPORT_DATE_FIELDS = ['cmr', 'printed', 'loaded'];
const FN_REPORT_GROUP_BY = ['', 'customer', 'carrier'];
const FN_REPORT_CARRIER_FIELDS = ['loaded', 'planned'];
const FN_REPORT_STATUSES = ['', 'Printed', 'Cancelled', 'Pending', 'Partial', 'Loaded'];

function report_date_column(string $dateField): string
{
    return match ($dateField) {
        'loaded' => 'loaded_at', 'printed' => 'printed_at', default => 'cmr_date'
    };
}

/**
 * 'loaded' = the carrier that actually loaded the shipment (NULL/excluded until loading_status='Loaded');
 * 'planned' = the assigned/planned carrier, regardless of status. Deliberately NOT the same expression
 * dashboard.php uses for its top-carriers ranking (CASE WHEN Loaded THEN loaded_carrier ELSE
 * planned_carrier END): that blended fallback is the right choice for a quick "best guess" ranking
 * widget, but it would make the two Analytics options indistinguishable for any non-Loaded shipment
 * (both would show planned_carrier), which fails the approved spec's "clearly differentiated" requirement.
 * Here 'loaded' means only shipments that have actually loaded; 'planned' means the plan, full stop.
 */
function report_carrier_expr(string $carrierField): string
{
    return $carrierField === 'planned'
        ? "NULLIF(TRIM(planned_carrier),'')"
        : "CASE WHEN loading_status='Loaded' THEN NULLIF(TRIM(loaded_carrier),'') ELSE NULL END";
}

/**
 * Normalizes/validates a raw filter array (from $_GET or a decoded saved_filters row) into a safe,
 * fully-typed shape. Every function below only ever consumes the output of this function.
 * @param array<mixed> $raw
 * @return array{date_field:string,from:string,to:string,customer_id:?int,carrier:?string,carrier_field:string,status:string,group_by:string}
 */
function report_filters_normalize(array $raw): array
{
    $rawDateField = to_str($raw['date_field'] ?? '');
    $rawGroupBy = to_str($raw['group_by'] ?? '');
    $rawCarrierField = to_str($raw['carrier_field'] ?? '');
    $rawStatus = to_str($raw['status'] ?? '');
    $dateField = in_array($rawDateField, FN_REPORT_DATE_FIELDS, true) ? $rawDateField : 'cmr';
    $groupBy = in_array($rawGroupBy, FN_REPORT_GROUP_BY, true) ? $rawGroupBy : '';
    $carrierField = in_array($rawCarrierField, FN_REPORT_CARRIER_FIELDS, true) ? $rawCarrierField : 'loaded';
    $status = in_array($rawStatus, FN_REPORT_STATUSES, true) ? $rawStatus : '';
    $tz = app_timezone();
    $today = new DateTimeImmutable('today', $tz);
    $validDate = static fn ($v): bool => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1;
    $from = $validDate($raw['from'] ?? null) ? to_str($raw['from']) : $today->modify('-29 days')->format('Y-m-d');
    $to = $validDate($raw['to'] ?? null) ? to_str($raw['to']) : $today->format('Y-m-d');
    if ($from > $to) {
        [$from, $to] = [$to, $from];
    }
    $customerId = isset($raw['customer_id']) && ctype_digit(to_str($raw['customer_id'])) && to_int($raw['customer_id']) > 0 ? to_int($raw['customer_id']) : null;
    $carrier = trim(to_str($raw['carrier'] ?? ''));
    if ($carrier === '' || mb_strlen($carrier) > 150) {
        $carrier = null;
    }
    return ['date_field' => $dateField, 'from' => $from, 'to' => $to, 'customer_id' => $customerId, 'carrier' => $carrier, 'carrier_field' => $carrierField, 'status' => $status, 'group_by' => $groupBy];
}

/**
 * WHERE clause + bound params for one explicit date range, reusing the already-normalized filters for
 * every other dimension (customer/carrier/status). cmr_date is a DATE column (compared as plain Y-m-d);
 * printed_at/loaded_at are UTC DATETIME columns (the app-timezone local day boundary is converted to
 * UTC before binding, same approach as shipments.php).
 * @return array{0:string,1:list<mixed>}
 * @param array<mixed> $f
 */
function report_where(array $f, string $from, string $to): array
{
    $col = report_date_column(to_str($f['date_field']));
    $tz = app_timezone();
    $utc = new DateTimeZone('UTC');
    $fromLocal = new DateTimeImmutable($from . ' 00:00:00', $tz);
    $toLocalExclusive = (new DateTimeImmutable($to . ' 00:00:00', $tz))->modify('+1 day');
    if ($f['date_field'] === 'cmr') {
        $fromArg = $from;
        $toArg = $toLocalExclusive->setTimezone($tz)->format('Y-m-d');
    } else {
        $fromArg = $fromLocal->setTimezone($utc)->format('Y-m-d H:i:s');
        $toArg = $toLocalExclusive->setTimezone($utc)->format('Y-m-d H:i:s');
    }
    $sql = "$col IS NOT NULL AND $col>=? AND $col<?";
    $args = [$fromArg, $toArg];
    if ($f['customer_id'] !== null) {
        $sql .= ' AND customer_id=?';
        $args[] = $f['customer_id'];
    }
    if ($f['carrier'] !== null) {
        $carrierExpr = report_carrier_expr(to_str($f['carrier_field']));
        $sql .= " AND $carrierExpr=?";
        $args[] = $f['carrier'];
    }
    if ($f['status'] !== '') {
        if (in_array($f['status'], ['Printed', 'Cancelled'], true)) {
            $sql .= ' AND cmr_status=?';
            $args[] = $f['status'];
        } else {
            $sql .= ' AND cmr_status=\'Printed\' AND loading_status=?';
            $args[] = $f['status'];
        }
    }
    return [$sql, $args];
}

/**
 * Totals, status breakdown, and (if requested) grouped rows for one date range.
 * Pallet volume always comes from shipments.pallets (the declared/planned count) -- never from COUNT(*) on
 * the `pallets` table, which reflects scan-completion state, not the declared total. Requirement from the
 * approved plan, enforced here in the one place every indicator goes through.
 * @param array<mixed> $f
 * @return array{shipments:int, pallets:int, by_status:array<string,int>, groups:array<mixed>}
 */
function report_period_summary(array $f, string $from, string $to): array
{
    $pdo = db();
    [$where, $args] = report_where($f, $from, $to);
    $totals = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(pallets),0) pallets FROM shipments WHERE $where");
    $totals->execute($args);
    $t = $totals->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'pallets' => 0];
    $statusQ = $pdo->prepare("SELECT cmr_status,loading_status,COUNT(*) n FROM shipments WHERE $where GROUP BY cmr_status,loading_status");
    $statusQ->execute($args);
    $byStatus = ['Printed' => 0, 'Cancelled' => 0, 'Pending' => 0, 'Partial' => 0, 'Loaded' => 0];
    foreach ($statusQ->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['cmr_status'] === 'Cancelled') {
            $byStatus['Cancelled'] += (int)$r['n'];
            continue;
        }
        $byStatus['Printed'] += (int)$r['n'];
        if (isset($byStatus[$r['loading_status']])) {
            $byStatus[$r['loading_status']] += (int)$r['n'];
        }
    }
    $groups = [];
    if ($f['group_by'] === 'customer') {
        $q = $pdo->prepare("SELECT customer_id, company, COUNT(*) n, COALESCE(SUM(pallets),0) pallets FROM shipments WHERE $where GROUP BY customer_id, company ORDER BY n DESC, pallets DESC, company LIMIT 200");
        $q->execute($args);
        $groups = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($groups as &$g) {
            $g['label'] = (string)$g['company'];
        } unset($g);
    } elseif ($f['group_by'] === 'carrier') {
        $carrierExpr = report_carrier_expr(to_str($f['carrier_field']));
        $q = $pdo->prepare("SELECT $carrierExpr AS carrier_label, COUNT(*) n, COALESCE(SUM(pallets),0) pallets FROM shipments WHERE $where AND $carrierExpr IS NOT NULL GROUP BY carrier_label ORDER BY n DESC, pallets DESC, carrier_label LIMIT 200");
        $q->execute($args);
        $groups = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($groups as &$g) {
            $g['label'] = (string)$g['carrier_label'];
        } unset($g);
    }
    $totalN = max(1, to_int($t['n']));
    foreach ($groups as &$g) {
        $g['share_pct'] = round(100 * (int)$g['n'] / $totalN, 1);
    } unset($g);
    return ['shipments' => to_int($t['n']), 'pallets' => to_int($t['pallets']), 'by_status' => $byStatus, 'groups' => $groups];
}

/**
 * print-to-load lead time for the filtered shipments that were loaded: average, median and the share loaded
 * within 24 hours, from printed_at to loaded_at (the moment the loading was recorded as happening). Minutes, or null
 * when no shipment in the range was loaded.
 * @param array<mixed> $f
 * @return array<mixed>
 */
function report_lead_time(array $f): array
{
    [$where, $args] = report_where($f, to_str($f['from']), to_str($f['to']));
    $q = db()->prepare("SELECT TIMESTAMPDIFF(MINUTE,printed_at,loaded_at) m FROM shipments WHERE $where AND cmr_status='Printed' AND loading_status='Loaded' AND printed_at IS NOT NULL AND loaded_at IS NOT NULL AND loaded_at>=printed_at");
    $q->execute($args);
    $m = to_int_list($q->fetchAll(PDO::FETCH_COLUMN));
    sort($m);
    $n = count($m);
    if ($n === 0) {
        return ['n' => 0, 'avg' => null, 'median' => null, 'within_24h_pct' => null];
    }
    $median = $n % 2 ? $m[intdiv($n, 2)] : intdiv($m[$n / 2 - 1] + $m[$n / 2], 2);
    $within = count(array_filter($m, static fn (int $x): bool => $x <= 1440));
    return ['n' => $n, 'avg' => (int)round(array_sum($m) / $n), 'median' => $median, 'within_24h_pct' => round(100 * $within / $n, 1)];
}

/** "2 d 3 h", "5 h 20 min" or "45 min" for a number of minutes, in the user's language. */
function report_duration_label(?int $minutes): string
{
    if ($minutes === null) {
        return '—';
    }
    $d = intdiv($minutes, 1440);
    $h = intdiv($minutes % 1440, 60);
    $min = $minutes % 60;
    if ($d > 0) {
        return t('duration_days_hours', ['d' => (string)$d, 'h' => (string)$h]);
    }
    if ($h > 0) {
        return t('duration_hours_minutes', ['h' => (string)$h, 'm' => (string)$min]);
    }
    return t('duration_minutes', ['m' => (string)$min]);
}

/**
 * Current period vs. the immediately-preceding period of the same length (days inclusive on both ends).
 * A zero-valued previous period never causes a division: the percentage is null ("n/a / new") whenever
 * there is no prior baseline to compare against, and 0.0 when both periods are genuinely zero.
 * @param array<mixed> $f
 * @return array{period:array{from:mixed,to:mixed,days:int}, previous_period:array{from:string,to:string}, shipments:array{current:int,previous:int,diff:int,pct:float|null}, pallets:array{current:int,previous:int,diff:int,pct:float|null}, current:array{shipments:int, pallets:int, by_status:array<string,int>, groups:array<mixed>}, previous:array{shipments:int, pallets:int, by_status:array<string,int>, groups:array<mixed>}}
 */
function report_compare(array $f): array
{
    $tz = app_timezone();
    $from = new DateTimeImmutable(to_str($f['from']), $tz);
    $to = new DateTimeImmutable(to_str($f['to']), $tz);
    $days = (int)$from->diff($to)->days + 1;
    $current = report_period_summary($f, to_str($f['from']), to_str($f['to']));
    $prevTo = $from->modify('-1 day');
    $prevFrom = $prevTo->modify('-' . ($days - 1) . ' days');
    $previous = report_period_summary($f, $prevFrom->format('Y-m-d'), $prevTo->format('Y-m-d'));
    $delta = static function (int $cur, int $prev): array {
        $diff = $cur - $prev;
        $pct = $prev > 0 ? round(100 * $diff / $prev, 1) : ($cur > 0 ? null : 0.0);
        return ['current' => $cur, 'previous' => $prev, 'diff' => $diff, 'pct' => $pct];
    };
    return [
        'period' => ['from' => $f['from'], 'to' => $f['to'], 'days' => $days],
        'previous_period' => ['from' => $prevFrom->format('Y-m-d'), 'to' => $prevTo->format('Y-m-d')],
        'shipments' => $delta($current['shipments'], $previous['shipments']),
        'pallets' => $delta($current['pallets'], $previous['pallets']),
        'current' => $current, 'previous' => $previous,
    ];
}

/**
 * Shared formatting for a report_compare() delta's ['pct'] value, so app/views/reports.php and the
 * Dashboard's period-comparison panel (Fase 3) render the exact same thing for the exact same number,
 * rather than each view growing its own slightly-different copy. null means "no previous-period value to
 * compare against" (report_compare() never returns NAN/INF -- see its own division-by-zero guard).
 */
function report_pct_label(?float $pct, int $current): string
{
    if ($pct === null) {
        return $current > 0 ? '+' . t('report_new') : '—';
    }
    return ($pct > 0 ? '+' : '') . number_format($pct, 1, '.', ',') . '%';
}
function report_pct_class(?float $pct): string
{
    if ($pct === null || $pct === 0.0) {
        return 'muted';
    }
    return $pct > 0 ? 'ok' : 'warn';
}

/**
 * Saved filters are strictly per-user: every query here is scoped by user_id, never just by filter id.
 * @return array<mixed>
 */
function report_saved_filters(int $userId): array
{
    $st = db()->prepare('SELECT id,name,filters,created_at FROM saved_filters WHERE user_id=? ORDER BY name');
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** @return array<mixed> */
function report_saved_filter_get(int $userId, int $id): ?array
{
    $st = db()->prepare('SELECT id,name,filters FROM saved_filters WHERE user_id=? AND id=?');
    $st->execute([$userId, $id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}
/** @param array<mixed> $filters */
function report_saved_filter_save(int $userId, string $name, array $filters): void
{
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 80) {
        throw new RuntimeException(t('err_report_filter_name'));
    }
    $json = json_encode($filters, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException(t('err_report_filter_name'));
    }
    $pdo = db();
    $st = $pdo->prepare('SELECT id FROM saved_filters WHERE user_id=? AND name=?');
    $st->execute([$userId, $name]);
    $existing = $st->fetchColumn();
    if ($existing) {
        $pdo->prepare('UPDATE saved_filters SET filters=? WHERE id=? AND user_id=?')->execute([$json, $existing, $userId]);
    } else {
        $pdo->prepare('INSERT INTO saved_filters(user_id,name,filters,created_at) VALUES(?,?,?,UTC_TIMESTAMP())')->execute([$userId, $name, $json]);
    }
}
function report_saved_filter_delete(int $userId, int $id): void
{
    db()->prepare('DELETE FROM saved_filters WHERE user_id=? AND id=?')->execute([$userId, $id]);
}

/**
 * Streams the aggregate (never the raw shipment rows) as CSV, exactly mirroring what the screen shows.
 * @param array<mixed> $f
 * @param array<mixed> $compare
 */
function report_csv_export(array $f, array $compare): void
{
    header('Content-Type:text/csv; charset=utf-8');
    header('Content-Disposition:attachment; filename="fnctrl-analytics-export.csv"');
    $out = output_stream();
    csv_export_begin($out);
    $row = static function (array $cells) use ($out) {
        csv_export_row($out, $cells);
    };
    $row([t('report_period'), to_str($f['from']) . ' - ' . to_str($f['to'])]);
    $row([t('report_previous_period'), to_str(to_arr($compare['previous_period'])['from']) . ' - ' . to_str(to_arr($compare['previous_period'])['to'])]);
    $row([t('report_total_shipments'), to_arr($compare['shipments'])['current'], to_arr($compare['shipments'])['previous']]);
    $row([t('report_total_pallets'), to_arr($compare['pallets'])['current'], to_arr($compare['pallets'])['previous']]);
    $row([]);
    $row([t('status'), t('dashboard_shipments')]);
    foreach (to_arr(to_arr($compare['current'])['by_status']) as $status => $n) {
        $row([t('status_' . strtolower($status)), $n]);
    }
    if ($f['group_by'] !== '') {
        $row([]);
        $row([$f['group_by'] === 'customer' ? t('th_customer') : t('loading_carrier'), t('dashboard_shipments'), t('th_pallets'), t('report_share')]);
        foreach (to_arr(to_arr($compare['current'])['groups']) as $g) {
            $g = to_arr($g);
            $row([$g['label'], $g['n'], $g['pallets'], to_str($g['share_pct']) . '%']);
        }
    }
    exit;
}
