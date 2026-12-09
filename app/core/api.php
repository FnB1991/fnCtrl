<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/*
 * 2.8.0: integration API (docs/API.md) and webhook.
 *
 * Requests: https://<installation>/api/v1/... (served by public/api.php). Every request carries
 * "Authorization: Bearer fnc_live_…". Only SHA-256(token) is stored. Scopes: shipments:write, shipments:read.
 * A shipment sent by the API waits in "Incoming orders" (table api_inbound) until an operator checks it and prints the
 * CMR, which creates the normal shipment. Status changes go back to the customer's system by webhook (HMAC-SHA256
 * signed) or can be read with GET /v1/shipments?updated_since=.
 */

const FN_API_SCOPES = ['shipments:write', 'shipments:read', 'shipments:read-all'];
/*
 * 2.11.0 (R5, owner decision O2): order isolation per token, stored as scope strings (no schema change).
 * - shipments:own: set by fnCtrl on every token created from 2.11.0 without shipments:read-all. The token reads, lists,
 *   downloads and cancels only the orders it created (api_inbound.token_id).
 * - shipments:read-all: chosen explicitly when the token is created; it reads, lists and downloads every API order.
 *   Cancelling stays limited to the token's own orders.
 * - a token with neither (created before 2.11.0, "legacy") keeps its 2.10 behaviour: every API order.
 * An order the token may not see answers exactly like an order that does not exist (404, same text).
 */
const FN_API_SCOPE_OWN = 'shipments:own';
const FN_API_SCOPE_READ_ALL = 'shipments:read-all';
const FN_API_RATE_PER_MINUTE = 60;
const FN_API_MAX_BODY = 65536;
const FN_WEBHOOK_EVENTS = ['shipment.received', 'shipment.printed', 'shipment.loaded', 'shipment.cancelled', 'shipment.corrected', 'shipment.loading_reverted', 'shipment.rejected', 'shipment.delivered', 'shipment.refused'];
const FN_WEBHOOK_TIMEOUT = 5;
const FN_WEBHOOK_MAX_ATTEMPTS = 8;

function api_ready(): bool
{
    return function_exists('db_column_exists') && db_column_exists('api_tokens', 'token_hash');
}
function api_enabled(): bool
{
    // 2.9.0: the integration API is a licensed module ('api')
    return setting('api_enabled', '0') === '1' && api_ready() && license_feature('api');
}

/* ---------- tokens ---------- */

/**
 * creates a token and returns it (shown once). $expiresDays 0 = no expiry.
 * @param list<string> $scopes
 */
function api_token_create(string $name, array $scopes, int $expiresDays, string $createdBy): string
{
    $name = trim(str_replace(["\r", "\n"], ' ', $name));
    if ($name === '' || mb_strlen($name) > 80) {
        throw new RuntimeException(t('api_err_token_name'));
    }
    $scopes = array_values(array_intersect(FN_API_SCOPES, $scopes));
    if (array_diff($scopes, [FN_API_SCOPE_READ_ALL]) === []) {
        throw new RuntimeException(t('api_err_token_scopes'));
    }
    // 2.11.0: reading every order needs the read permission itself; without read-all the token is isolated
    if (in_array(FN_API_SCOPE_READ_ALL, $scopes, true) && !in_array('shipments:read', $scopes, true)) {
        throw new RuntimeException(t('api_err_token_read_all'));
    }
    if (!in_array(FN_API_SCOPE_READ_ALL, $scopes, true)) {
        $scopes[] = FN_API_SCOPE_OWN;
    }
    if ($expiresDays < 0 || $expiresDays > 3650) {
        throw new RuntimeException(t('api_err_token_name'));
    }
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    $secret = '';
    for ($i = 0; $i < 32; $i++) {
        $secret .= $alphabet[random_int(0, 61)];
    }
    $token = 'fnc_live_' . $secret;
    db()->prepare('INSERT INTO api_tokens(name,token_prefix,token_hash,scopes,created_by,created_at,expires_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP(),' . ($expiresDays > 0 ? 'UTC_TIMESTAMP() + INTERVAL ' . $expiresDays . ' DAY' : 'NULL') . ')')
        ->execute([$name, substr($token, 0, 13), hash('sha256', $token), implode(' ', $scopes), $createdBy]);
    add_history(null, 'API token created', null, $name, null, 'Scopes: ' . implode(', ', $scopes) . ($expiresDays > 0 ? '; expires in ' . $expiresDays . ' days' : '; no expiry'));
    return $token;
}
function api_token_revoke(int $id, string $by): void
{
    $q = db()->prepare('SELECT name FROM api_tokens WHERE id=? AND revoked_at IS NULL');
    $q->execute([$id]);
    $name = $q->fetchColumn();
    if ($name === false) {
        throw new RuntimeException(t('api_err_token_unknown'));
    }
    db()->prepare('UPDATE api_tokens SET revoked_at=UTC_TIMESTAMP(),revoked_by=? WHERE id=?')->execute([$by, $id]);
    add_history(null, 'API token revoked', (string)$name, null, null, 'Token #' . $id);
}
/** @return list<array<string,mixed>> */
function api_tokens_list(): array
{
    return fetch_rows(pdo_query(db(), 'SELECT id,name,token_prefix,scopes,created_by,created_at,expires_at,last_used_at,last_used_ip,revoked_at FROM api_tokens ORDER BY revoked_at IS NOT NULL, id DESC'));
}
/**
 * the active token row for a bearer token, or null.
 * @return array<string,mixed>|null
 */
function api_token_find(string $token): ?array
{
    if (!preg_match('/^fnc_live_[A-Za-z0-9]{32}$/', $token)) {
        return null;
    }
    $q = db()->prepare('SELECT * FROM api_tokens WHERE token_hash=? AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at>UTC_TIMESTAMP()) LIMIT 1');
    $q->execute([hash('sha256', $token)]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}
/** @param array<string,mixed> $tok */
function api_token_has_scope(array $tok, string $scope): bool
{
    return in_array($scope, explode(' ', to_str($tok['scopes'])), true);
}
/**
 * 2.11.0 (R5): the token id whose orders this token is limited to, or null when it may use every API order.
 * Legacy tokens (neither shipments:own nor shipments:read-all) are never limited. A shipments:read-all token is limited
 * for writes (cancel) only.
 * @param array<string,mixed> $tok
 */
function api_token_owner_limit(array $tok, bool $forWrite): ?int
{
    $own = api_token_has_scope($tok, FN_API_SCOPE_OWN);
    $all = api_token_has_scope($tok, FN_API_SCOPE_READ_ALL);
    if (!$own && !$all) {
        return null;
    }
    if ($all && !$forWrite) {
        return null;
    }
    return to_int($tok['id']);
}

/* ---------- settings ---------- */

/**
 * validates and saves Settings > API (switch, webhook URL, events). A new signing secret is made when the URL is
 * first set or on request.
 * @param array<mixed> $post
 */
function api_settings_save(array $post): void
{
    $old = setting('api_enabled', '0');
    $enabled = !empty($post['api_enabled']) ? '1' : '0';
    $url = trim(to_str($post['webhook_url'] ?? ''));
    if ($url !== '') {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || strlen($url) > 300) {
            throw new RuntimeException(t('api_err_webhook_url'));
        }
    }
    $events = array_values(array_intersect(FN_WEBHOOK_EVENTS, to_str_list((array)($post['webhook_events'] ?? []))));
    save_setting('api_enabled', $enabled);
    save_setting('webhook_url', $url);
    save_setting('webhook_events', implode(' ', $events));
    if ($url !== '' && (setting('webhook_secret_enc', '') === '' || !empty($post['webhook_new_secret']))) {
        save_setting('webhook_secret_enc', totp_encrypt_secret('whsec_' . bin2hex(random_bytes(24))));
    }
    add_history(null, 'API settings changed', $old, $enabled, null, 'Webhook: ' . ($url !== '' ? parse_url($url, PHP_URL_HOST) . '; events: ' . implode(', ', $events) : 'off'));
}
function api_webhook_secret(): string
{
    $enc = setting('webhook_secret_enc', '');
    return $enc === '' ? '' : totp_decrypt_secret($enc);
}

/* ---------- HTTP helpers ---------- */

/** tests only (FNCONTROL_API_TEST): the answer that would have been sent, instead of sending it and exiting */
final class FnApiTestResponse extends Exception
{
    /**
     * @param array<mixed> $body
     * @param list<string> $headers
     */
    public function __construct(public readonly int $status, public readonly array $body, public readonly array $headers = [])
    {
        parent::__construct('API response ' . $status);
    }
}

/**
 * @param array<mixed> $body
 * @param list<string> $headers
 */
function api_json(int $status, array $body, array $headers = []): never
{
    if (defined('FNCONTROL_API_TEST')) {
        throw new FnApiTestResponse($status, $body, $headers);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($headers as $h) {
        header($h);
    }
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}
/**
 * an error in RFC 9457 problem+json form.
 * @param array<string,mixed> $extra
 * @param list<string> $headers
 */
function api_problem(int $status, string $code, string $detail, array $extra = [], array $headers = []): never
{
    if (defined('FNCONTROL_API_TEST')) {
        throw new FnApiTestResponse($status, ['code' => $code, 'detail' => $detail] + $extra, $headers);
    }
    http_response_code($status);
    header('Content-Type: application/problem+json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($headers as $h) {
        header($h);
    }
    echo json_encode(['type' => 'about:blank', 'title' => api_problem_title($status), 'status' => $status, 'code' => $code, 'detail' => $detail] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function api_problem_title(int $status): string
{
    return [400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed', 409 => 'Conflict',
        413 => 'Content Too Large', 415 => 'Unsupported Media Type', 422 => 'Unprocessable Content', 429 => 'Too Many Requests', 503 => 'Service Unavailable'][$status] ?? 'Error';
}
function api_request_is_https(): bool
{
    $https = strtolower(to_str($_SERVER['HTTPS'] ?? ''));
    if ($https !== '' && $https !== 'off') {
        return true;
    }
    if (strtolower(to_str($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https' || strtolower(to_str($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https') {
        return true;
    }
    // a local test server on this machine only
    return in_array(to_str($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true) && !empty(config_value('app', 'debug'));
}
/** the bearer token of the request, or '' */
function api_bearer(): string
{
    $h = to_str($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('getallheaders')) {
        foreach ((array)getallheaders() as $k => $v) {
            if (strtolower((string)$k) === 'authorization') {
                $h = to_str($v);
            }
        }
    }
    return preg_match('/^Bearer\s+(\S+)$/i', trim($h), $m) ? $m[1] : '';
}
/** counts this request; false when the token used its requests of the last minute */
function api_rate_ok(int $tokenId): bool
{
    $pdo = db();
    $q = $pdo->prepare('SELECT COUNT(*) FROM api_requests WHERE token_id=? AND requested_at>UTC_TIMESTAMP() - INTERVAL 60 SECOND');
    $q->execute([$tokenId]);
    if ((int)$q->fetchColumn() >= FN_API_RATE_PER_MINUTE) {
        return false;
    }
    $pdo->prepare('INSERT INTO api_requests(token_id,requested_at) VALUES(?,UTC_TIMESTAMP())')->execute([$tokenId]);
    return true;
}
/**
 * writes a History line for something the API did; the user is "api:<token name>"
 * @param array<string,mixed> $tok
 */
function api_history(array $tok, ?string $sh, string $event, string $details): void
{
    db()->prepare("INSERT INTO history(event_id,ts,user_login,sh,event_type,source,details,ip_address) VALUES(?,UTC_TIMESTAMP(),?,?,?,'api',?,?)")
        ->execute([uuidv4(), mb_substr('api:' . to_str($tok['name']), 0, 64), $sh, $event, mb_substr($details, 0, 1000), history_ip_for_storage(client_ip())]);
}

/* ---------- request handling ---------- */

/**
 * answers one API request. $path is the part after /api (for example "/v1/shipments/42").
 */
function api_handle(string $method, string $path, string $body): never
{
    if (!api_ready()) {
        api_problem(503, 'not_installed', 'The integration API needs database update 030. Ask your administrator to update the database.');
    }
    if (!api_enabled()) {
        api_problem(403, 'api_disabled', 'The integration API is switched off in Settings > API.');
    }
    if (!api_request_is_https()) {
        api_problem(403, 'https_required', 'Use HTTPS.');
    }
    $tok = api_token_find(api_bearer());
    if ($tok === null) {
        api_problem(401, 'invalid_token', 'Send a valid token: Authorization: Bearer fnc_live_…', [], ['WWW-Authenticate: Bearer realm="fnCtrl"']);
    }
    if (!api_rate_ok(to_int($tok['id']))) {
        api_problem(429, 'rate_limited', 'At most ' . FN_API_RATE_PER_MINUTE . ' requests per minute per token.', [], ['Retry-After: 60']);
    }
    db()->prepare('UPDATE api_tokens SET last_used_at=UTC_TIMESTAMP(),last_used_ip=? WHERE id=?')->execute([mb_substr((string)(client_ip() ?? ''), 0, 45), to_int($tok['id'])]);
    if (maintenance_active()) {
        api_problem(503, 'maintenance', 'fnCtrl is in maintenance. Try again later.', [], ['Retry-After: 300']);
    }
    $path = '/' . trim($path, '/');
    if ($path === '/v1/ping' && $method === 'GET') {
        api_json(200, ['ok' => true, 'token' => to_str($tok['name']), 'scopes' => explode(' ', to_str($tok['scopes'])), 'version' => trim((string)@file_get_contents(dirname(__DIR__, 2) . '/VERSION'))]);
    }
    if ($path === '/v1/shipments') {
        if ($method === 'POST') {
            api_require_scope($tok, 'shipments:write');
            api_create_order($tok, $body);
        }
        if ($method === 'GET') {
            api_require_scope($tok, 'shipments:read');
            api_list_orders(api_token_owner_limit($tok, false));
        }
        api_problem(405, 'method_not_allowed', 'Use GET or POST.', [], ['Allow: GET, POST']);
    }
    if (preg_match('#^/v1/shipments/([A-Za-z0-9-]{1,32})(/cancel|/cmr\.pdf)?$#', $path, $m)) {
        $ref = $m[1];
        $sub = $m[2] ?? '';
        if ($sub === '' && $method === 'GET') {
            api_require_scope($tok, 'shipments:read');
            $o = api_find($ref, api_token_owner_limit($tok, false));
            if ($o === null) {
                api_problem(404, 'not_found', 'No shipment or incoming order ' . $ref . '.');
            }
            api_json(200, $o);
        }
        if ($sub === '/cancel' && $method === 'POST') {
            api_require_scope($tok, 'shipments:write');
            api_cancel($tok, $ref, $body);
        }
        if ($sub === '/cmr.pdf' && $method === 'GET') {
            api_require_scope($tok, 'shipments:read');
            $o = api_find($ref, api_token_owner_limit($tok, false));
            if ($o === null || ($o['sh'] ?? null) === null) {
                api_problem(404, 'not_found', 'No printed CMR for ' . $ref . '.');
            }
            $pdf = cmr_pdf_bytes(to_str($o['sh']), true);
            if ($pdf === null) {
                api_problem(404, 'not_found', 'No printed CMR for ' . $ref . '.');
            }
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="CMR-' . to_str($o['sh']) . '.pdf"');
            header('Cache-Control: no-store');
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
            exit;
        }
        api_problem(405, 'method_not_allowed', 'This method is not allowed here.');
    }
    api_problem(404, 'not_found', 'Unknown path. See docs/API.md.');
}
/** @param array<string,mixed> $tok */
function api_require_scope(array $tok, string $scope): void
{
    if (!api_token_has_scope($tok, $scope)) {
        api_problem(403, 'insufficient_scope', 'This token does not have the permission ' . $scope . '.');
    }
}
/**
 * maps the JSON body of POST /v1/shipments to the fields of the New CMR form, and validates it with the same rules.
 * @param array<mixed> $in
 * @return array{0:array<string,mixed>,1:list<array{field:string,message:string}>}
 */
function api_order_form(array $in): array
{
    $errors = [];
    $c = is_array($in['consignee'] ?? null) ? $in['consignee'] : [];
    $str = static fn (mixed $v): string => is_scalar($v) ? trim((string)$v) : '';
    $country = $str($c['country'] ?? '');
    if ($country === '' && $str($c['country_iso'] ?? '') !== '') {
        $country = country_name_from_iso($str($c['country_iso']));
        if ($country === '') {
            $errors[] = ['field' => 'consignee.country_iso', 'message' => 'Unknown ISO 3166-1 code.'];
        }
    }
    $form = [
        'company' => $str($c['company'] ?? ''),
        'street' => $str($c['street'] ?? ''),
        'postcode_city' => $str($c['postcode_city'] ?? ''),
        'country' => $country,
        'customer_email' => $str($c['email'] ?? ''),
        'pallets' => $in['pallets'] ?? null,
        'ctn' => $in['cartons'] ?? 0,
        'gross_kg' => $in['gross_weight_kg'] ?? null,
        'net_kg_manual' => isset($in['net_weight_kg']) ? to_str($in['net_weight_kg']) : '',
        'goods' => $str($in['goods_description'] ?? ''),
        'planned_carrier' => $str($in['planned_carrier'] ?? ''),
        'planned_pickup_date' => $str($in['planned_pickup_date'] ?? ''),
        'planned_driver_name' => $str($in['planned_driver_name'] ?? ''),
        'planned_truck_plate' => $str($in['planned_truck_plate'] ?? ''),
        'planned_trailer_plate' => $str($in['planned_trailer_plate'] ?? ''),
        'instructions' => implode("\n", array_map($str, is_array($in['instructions'] ?? null) ? array_slice($in['instructions'], 0, 10) : [])),
        'crn' => [],
        'po' => [],
    ];
    if ($form['customer_email'] !== '' && !mail_valid_address($form['customer_email'])) {
        $errors[] = ['field' => 'consignee.email', 'message' => 'Not a valid e-mail address.'];
    }
    $refs = is_array($in['references'] ?? null) ? array_values($in['references']) : [];
    if (count($refs) > 10) {
        $errors[] = ['field' => 'references', 'message' => 'At most 10 references.'];
    }
    foreach (array_slice($refs, 0, 10) as $i => $r) {
        $form['crn'][$i + 1] = is_array($r) ? $str($r['crn'] ?? '') : $str($r);
        $form['po'][$i + 1] = is_array($r) ? $str($r['po'] ?? '') : '';
    }
    foreach (['pallets', 'ctn', 'gross_kg'] as $k) {
        if (!is_int($form[$k]) && !is_float($form[$k]) && !(is_string($form[$k]) && is_numeric($form[$k]))) {
            $form[$k] = '';
        }
    }
    if ($form['goods'] === '') {
        $form['goods'] = shipment_default_goods();
    }
    if ($form['country'] !== '') {
        $form['country'] = country_print_name($form['country']);
    }
    [$validation] = validate_shipment($form);
    foreach (to_arr($validation) as $msg) {
        $errors[] = ['field' => '', 'message' => to_str($msg)];
    }
    if ($form['planned_carrier'] !== '') {
        $q = db()->prepare('SELECT name FROM carriers WHERE active=1 AND LOWER(name)=LOWER(?) LIMIT 1');
        $q->execute([$form['planned_carrier']]);
        $carrier = $q->fetchColumn();
        if ($carrier === false) {
            $errors[] = ['field' => 'planned_carrier', 'message' => 'Unknown carrier. Use the name of an active carrier in fnCtrl, or leave it out.'];
        } else {
            $form['planned_carrier'] = (string)$carrier;
        }
    }
    return [$form, $errors];
}
/** @param array<string,mixed> $tok */
function api_create_order(array $tok, string $body): never
{
    $key = trim(to_str($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $key)) {
        api_problem(400, 'idempotency_key_required', 'Send an Idempotency-Key header (1-100 characters: letters, digits, . _ : -), the same one when you retry.');
    }
    if (strlen($body) > FN_API_MAX_BODY) {
        api_problem(413, 'too_large', 'The body is larger than 64 KB.');
    }
    if (!str_contains(strtolower(to_str($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
        api_problem(415, 'json_required', 'Send Content-Type: application/json.');
    }
    $in = json_decode($body, true);
    if (!is_array($in)) {
        api_problem(400, 'invalid_json', 'The body is not a JSON object.');
    }
    $hash = hash('sha256', $body);
    $pdo = db();
    $q = $pdo->prepare('SELECT id,request_hash FROM api_inbound WHERE token_id=? AND idem_key=?');
    $q->execute([to_int($tok['id']), $key]);
    $existing = $q->fetch(PDO::FETCH_ASSOC);
    if (is_array($existing)) {
        if (!hash_equals(to_str($existing['request_hash']), $hash)) {
            api_problem(409, 'idempotency_key_reused', 'This Idempotency-Key was already used with another body.');
        }
        api_json(200, api_find(to_str($existing['id'])) ?? [], ['Idempotent-Replayed: true']);
    }
    [$form, $errors] = api_order_form($in);
    if ($errors !== []) {
        api_problem(422, 'validation_failed', 'The shipment was not accepted. See errors.', ['errors' => $errors]);
    }
    $external = mb_substr(is_scalar($in['external_ref'] ?? null) ? trim((string)$in['external_ref']) : '', 0, 100);
    try {
        $pdo->prepare("INSERT INTO api_inbound(token_id,idem_key,request_hash,external_ref,payload,status,created_at,updated_at) VALUES(?,?,?,?,?,'awaiting_print',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
            ->execute([to_int($tok['id']), $key, $hash, $external, json_encode($form, JSON_UNESCAPED_UNICODE)]);
    } catch (PDOException $e) {
        // the same key sent twice at the same moment: the second one answers with the first order
        $q->execute([to_int($tok['id']), $key]);
        $again = $q->fetch(PDO::FETCH_ASSOC);
        if (is_array($again)) {
            api_json(200, api_find(to_str($again['id'])) ?? [], ['Idempotent-Replayed: true']);
        }
        throw $e;
    }
    $id = (int)$pdo->lastInsertId();
    api_history($tok, null, 'Incoming order received', 'Order #' . $id . ($external !== '' ? ' (' . $external . ')' : '') . ': ' . to_str($form['company']) . ', ' . to_str($form['pallets']) . ' pallet(s)');
    $order = api_find((string)$id) ?? [];
    webhook_queue('shipment.received', null, $order);
    $match = find_matching_customer(customer_snapshot($form));
    api_json(201, $order + ['customer_match' => $match !== null ? 'existing' : 'new'], ['Location: /api/v1/shipments/' . $id]);
}
/**
 * an incoming order (numeric id) or a shipment (SH) as the API shows it.
 * @return array<string,mixed>|null
 */
function api_find(string $ref, ?int $ownerTokenId = null): ?array
{
    $pdo = db();
    if (ctype_digit($ref)) {
        $q = $pdo->prepare('SELECT * FROM api_inbound WHERE id=?');
        $q->execute([(int)$ref]);
        $in = fetch_row($q);
        // 2.11.0 (R5): another token's order answers exactly like a missing one
        if ($in === null || ($ownerTokenId !== null && to_int($in['token_id']) !== $ownerTokenId)) {
            return null;
        }
        $s = $in['sh'] !== null ? get_shipment(to_str($in['sh'])) : null;
        return api_view($in, $s);
    }
    $s = get_shipment(strtoupper($ref));
    if ($s === null) {
        return null;
    }
    $q = $pdo->prepare('SELECT * FROM api_inbound WHERE sh=? ORDER BY id DESC LIMIT 1');
    $q->execute([to_str($s['sh'])]);
    $in = fetch_row($q);
    if ($in !== null && $ownerTokenId !== null && to_int($in['token_id']) !== $ownerTokenId) {
        return null;
    }
    // the API shows only shipments that came in through the API; other shipments stay private to the installation
    return $in !== null ? api_view($in, $s) : null;
}
/**
 * @param array<string,mixed>|null $in api_inbound row
 * @param array<string,mixed>|null $s get_shipment() row
 * @return array<string,mixed>
 */
function api_view(?array $in, ?array $s): array
{
    $iso = static fn (?string $utc): ?string => $utc === null || $utc === '' ? null : gmdate('Y-m-d\TH:i:s\Z', (int)strtotime($utc . ' UTC'));
    if ($s !== null) {
        $status = $s['cmr_status'] === 'Cancelled' ? 'cancelled' : ($s['loading_status'] === 'Loaded' ? 'loaded' : ($s['loading_status'] === 'Partial' ? 'loading' : 'printed'));
        $refs = array_map(static fn ($r) => ['crn' => to_str(to_arr($r)['crn_display'] ?: to_arr($r)['ref_value']), 'po' => to_str(to_arr($r)['po'] ?? '')], to_arr($s['refs'] ?? []));
        return [
            'id' => $in !== null ? to_int($in['id']) : null,
            'sh' => to_str($s['sh']),
            'status' => $status,
            'external_ref' => $in !== null ? to_str($in['external_ref']) : '',
            'references' => $refs,
            'consignee' => ['company' => to_str($s['company']), 'street' => to_str($s['street']), 'postcode_city' => to_str($s['postcode_city']),
                'country' => country_print_name(to_str($s['country']), to_str($s['country_iso'] ?? '')), 'country_iso' => country_resolve(to_str($s['country']), to_str($s['country_iso'] ?? ''))],
            'pallets' => to_int($s['pallets']), 'cartons' => to_int($s['ctn']), 'gross_weight_kg' => to_float($s['gross_kg']),
            'planned_carrier' => to_str($s['planned_carrier'] ?? ''),
            'cmr_date' => to_str($s['cmr_date']), 'revision' => to_int($s['rev']),
            'printed_at' => $iso(to_str($s['printed_at'])), 'loaded_at' => $iso(to_str_or_null($s['loaded_at'] ?? null)), 'loaded_by' => isset($s['loaded_by']) ? display_user_identity(to_str($s['loaded_by']))['name'] : null,
            'truck_plate' => $s['truck_plate'] ?? null,
            // 2.9.0: seal number (loading) and delivery outcome (proof of delivery)
            'seal_number' => to_str($s['seal_number'] ?? ''),
            'delivery_status' => to_str($s['delivery_status'] ?? 'not_delivered'), 'delivered_at' => $iso(to_str_or_null($s['delivered_at'] ?? null)),
            'cancelled_at' => $iso(to_str_or_null($s['cancelled_at'] ?? null)), 'cancel_reason' => $s['cancel_reason'] ?? null,
            'created_at' => $in !== null ? $iso(to_str($in['created_at'])) : $iso(to_str($s['printed_at'])),
            'updated_at' => $in !== null ? $iso(to_str($in['updated_at'])) : $iso(to_str($s['last_change_at'] ?? $s['printed_at'])),
        ];
    }
    if ($in === null) {
        return [];
    }
    $f = to_arr(json_decode(to_str($in['payload'] ?? '{}'), true) ?: []);
    $refs = [];
    foreach ((array)($f['crn'] ?? []) as $i => $crn) {
        if (to_str($crn) !== '') {
            $refs[] = ['crn' => to_str($crn), 'po' => to_str(to_arr($f['po'] ?? null)[$i] ?? '')];
        }
    }
    return [
        'id' => to_int($in['id']), 'sh' => null, 'status' => to_str($in['status']), 'external_ref' => to_str($in['external_ref']),
        'references' => $refs,
        'consignee' => ['company' => to_str($f['company'] ?? ''), 'street' => to_str($f['street'] ?? ''), 'postcode_city' => to_str($f['postcode_city'] ?? ''),
            'country' => to_str($f['country'] ?? ''), 'country_iso' => country_iso(to_str($f['country'] ?? ''))],
        'pallets' => to_int($f['pallets'] ?? 0), 'cartons' => to_int($f['ctn'] ?? 0), 'gross_weight_kg' => to_float($f['gross_kg'] ?? 0),
        'planned_carrier' => to_str($f['planned_carrier'] ?? ''),
        'status_reason' => to_str($in['status_reason']) !== '' ? to_str($in['status_reason']) : null,
        'created_at' => $iso(to_str($in['created_at'])), 'updated_at' => $iso(to_str($in['updated_at'])),
    ];
}
function api_list_orders(?int $ownerTokenId = null): never
{
    $since = trim(to_str($_GET['updated_since'] ?? ''));
    $ts = $since === '' ? 0 : strtotime($since);
    if ($since !== '' && $ts === false) {
        api_problem(400, 'invalid_parameter', 'updated_since must be an ISO 8601 date and time, for example 2026-12-08T10:00:00Z.');
    }
    $limit = max(1, min(100, to_int($_GET['limit'] ?? 50)));
    $after = max(0, to_int($_GET['after_id'] ?? 0));
    // 2.11.0 (R5): an isolated token lists only its own orders
    $q = db()->prepare('SELECT * FROM api_inbound WHERE updated_at>=? AND id>?' . ($ownerTokenId !== null ? ' AND token_id=?' : '') . ' ORDER BY id LIMIT ' . ($limit + 1));
    $q->execute($ownerTokenId !== null ? [gmdate('Y-m-d H:i:s', (int)$ts), $after, $ownerTokenId] : [gmdate('Y-m-d H:i:s', (int)$ts), $after]);
    $rows = fetch_rows($q);
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    $data = api_view_many($rows);
    api_json(200, ['data' => $data, 'has_more' => $more, 'next_after_id' => $more && $rows !== [] ? to_int($rows[count($rows) - 1]['id']) : null]);
}
/**
 * 2.11.0 (R16): the API view of many incoming orders with two more queries in all (their shipments, then the active
 * references of those shipments), instead of two per order. Same result as api_find() per id.
 * @param list<array<string,mixed>> $rows api_inbound rows
 * @return list<array<string,mixed>>
 */
function api_view_many(array $rows): array
{
    $shs = array_values(array_unique(array_filter(array_map(static fn (array $r): string => to_str($r['sh'] ?? ''), $rows), static fn (string $sh): bool => $sh !== '')));
    $ships = [];
    if ($shs !== []) {
        $marks = implode(',', array_fill(0, count($shs), '?'));
        $q = db()->prepare('SELECT * FROM shipments WHERE sh IN (' . $marks . ')');
        $q->execute($shs);
        foreach (fetch_rows($q) as $s) {
            $s['refs'] = [];
            $ships[to_str($s['sh'])] = $s;
        }
        $q = db()->prepare('SELECT * FROM shipment_refs WHERE sh IN (' . $marks . ') AND active=1 ORDER BY sh, position');
        $q->execute($shs);
        foreach (fetch_rows($q) as $r) {
            $sh = to_str($r['sh']);
            if (isset($ships[$sh])) {
                $ships[$sh]['refs'][] = $r;
            }
        }
    }
    $data = [];
    foreach ($rows as $in) {
        $sh = to_str($in['sh'] ?? '');
        $data[] = api_view($in, $sh !== '' ? ($ships[$sh] ?? null) : null);
    }
    return $data;
}
/** @param array<string,mixed> $tok */
function api_cancel(array $tok, string $ref, string $body): never
{
    $in = json_decode($body !== '' ? $body : '{}', true);
    $reason = is_array($in) && is_scalar($in['reason'] ?? null) ? trim((string)$in['reason']) : '';
    if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
        api_problem(422, 'reason_required', 'Send {"reason": "…"} (3-500 characters).');
    }
    $pdo = db();
    $o = api_find($ref, api_token_owner_limit($tok, true));
    if ($o === null) {
        api_problem(404, 'not_found', 'No shipment or incoming order ' . $ref . '.');
    }
    if ($o['sh'] === null) {
        $u = $pdo->prepare("UPDATE api_inbound SET status='cancelled',status_reason=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND status='awaiting_print'");
        $u->execute([$reason, to_int($o['id'])]);
        if ($u->rowCount() !== 1) {
            api_problem(409, 'not_cancellable', 'The order is ' . to_str($o['status']) . ' and cannot be cancelled.');
        }
        api_history($tok, null, 'Incoming order cancelled', 'Order #' . to_str($o['id']) . ': ' . $reason);
        $after = api_find(to_str($o['id'])) ?? [];
        webhook_queue('shipment.cancelled', null, $after);
        api_json(200, $after);
    }
    $sh = to_str($o['sh']);
    $done = shipment_write_locked(static function (PDO $pdo) use ($sh, $reason, $tok): bool {
        $q = $pdo->prepare('SELECT cmr_status,loading_status,rev FROM shipments WHERE sh=? FOR UPDATE');
        $q->execute([$sh]);
        $s = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($s) || $s['cmr_status'] !== 'Printed' || $s['loading_status'] !== 'Pending') {
            return false;
        }
        $pdo->prepare('UPDATE shipments SET cmr_status="Cancelled",cancelled_at=UTC_TIMESTAMP(),cancelled_by=?,cancel_reason=? WHERE sh=?')->execute([mb_substr('api:' . to_str($tok['name']), 0, 64), $reason, $sh]);
        $pdo->prepare("UPDATE api_inbound SET status='cancelled',status_reason=?,updated_at=UTC_TIMESTAMP() WHERE sh=?")->execute([$reason, $sh]);
        api_history($tok, $sh, 'Cancelled', $reason);
        return true;
    });
    if (!$done) {
        api_problem(409, 'not_cancellable', 'Shipment ' . $sh . ' is ' . to_str($o['status']) . '. Only a printed shipment that is not being loaded can be cancelled through the API.');
    }
    $after = api_find($sh) ?? [];
    webhook_queue('shipment.cancelled', $sh, $after);
    api_json(200, $after);
}

/* ---------- incoming orders (operators) ---------- */

/** @return array<string,mixed>|null an order waiting to be printed */
function api_inbound_open(int $id): ?array
{
    if (!api_ready()) {
        return null;
    }
    $q = db()->prepare("SELECT * FROM api_inbound WHERE id=? AND status='awaiting_print'");
    $q->execute([$id]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : null;
}
function api_inbound_count_open(): int
{
    if (!api_ready()) {
        return 0;
    }
    return (int)pdo_query(db(), "SELECT COUNT(*) FROM api_inbound WHERE status='awaiting_print'")->fetchColumn();
}
/**
 * the New CMR form values of an incoming order.
 * @param array<string,mixed> $row api_inbound row
 * @return array<mixed>
 */
function api_inbound_form_values(array $row): array
{
    $f = to_arr(json_decode(to_str($row['payload']), true) ?: []);
    $refs = [];
    foreach ((array)($f['crn'] ?? []) as $i => $crn) {
        if (to_str($crn) !== '') {
            $refs[] = ['crn_display' => to_str($crn), 'ref_value' => to_str($crn), 'po' => to_str(to_arr($f['po'] ?? null)[$i] ?? '')];
        }
    }
    unset($f['crn'], $f['po'], $f['customer_email']);
    $f['refs'] = $refs;
    return $f;
}
/** after the CMR of an incoming order was printed: links the order to the shipment (once) */
function api_inbound_mark_printed(int $id, string $sh): void
{
    $q = db()->prepare("SELECT payload FROM api_inbound WHERE id=? AND status='awaiting_print'");
    $q->execute([$id]);
    $payload = $q->fetchColumn();
    $u = db()->prepare("UPDATE api_inbound SET status='printed',sh=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND status='awaiting_print'");
    $u->execute([$sh, $id]);
    if ($u->rowCount() !== 1) {
        return;
    }
    add_history($sh, 'Shipment created from incoming order', null, (string)$id, null, 'Incoming order #' . $id);
    // the customer's e-mail from the order is kept when the customer has none yet
    $email = to_str(to_arr(json_decode(to_str($payload), true) ?: [])['customer_email'] ?? '');
    if ($email !== '' && mail_valid_address($email) && db_column_exists('customers', 'email')) {
        db()->prepare("UPDATE customers c JOIN shipments s ON s.customer_id=c.id SET c.email=? WHERE s.sh=? AND c.email=''")->execute([$email, $sh]);
    }
}
function api_inbound_reject(int $id, string $reason): void
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
        throw new RuntimeException(t('err_cancel_reason'));
    }
    $u = db()->prepare("UPDATE api_inbound SET status='rejected',status_reason=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND status='awaiting_print'");
    $u->execute([$reason, $id]);
    if ($u->rowCount() !== 1) {
        throw new RuntimeException(t('inbound_err_processed'));
    }
    add_history(null, 'Incoming order rejected', null, (string)$id, null, $reason);
    webhook_queue('shipment.rejected', null, api_find((string)$id) ?? []);
}

/* ---------- webhook ---------- */

/**
 * a shipment changed (called by the shipment functions): the order list shows it as updated, and the webhook is told.
 */
function api_shipment_event(string $event, string $sh): void
{
    try {
        if (!api_ready()) {
            return;
        }
        // only shipments that came in through the API are reported back
        $q = db()->prepare('SELECT COUNT(*) FROM api_inbound WHERE sh=?');
        $q->execute([$sh]);
        if ((int)$q->fetchColumn() === 0) {
            return;
        }
        db()->prepare('UPDATE api_inbound SET updated_at=UTC_TIMESTAMP() WHERE sh=?')->execute([$sh]);
        if (setting('webhook_url', '') === '') {
            return;
        }
        webhook_queue($event, $sh, api_find($sh) ?? ['sh' => $sh]);
    } catch (Throwable $e) {
        error_log('[fnControl][webhook] ' . $e->getMessage());
    }
}
/**
 * stores one delivery and sends the waiting ones after the response (or from the housekeeping task).
 * @param array<string,mixed> $data
 */
function webhook_queue(string $event, ?string $sh, array $data): void
{
    if (!api_ready() || setting('webhook_url', '') === '' || ($event !== 'ping' && !in_array($event, explode(' ', setting('webhook_events', '')), true))) {
        return;
    }
    $payload = json_encode(['id' => uuidv4(), 'event' => $event, 'created_at' => gmdate('Y-m-d\TH:i:s\Z'), 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    db()->prepare("INSERT INTO webhook_deliveries(event,sh,payload,status,next_attempt_at,created_at) VALUES(?,?,?,'pending',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$event, $sh, (string)$payload]);
    if (empty($GLOBALS['fn_webhook_flush_registered'])) {
        $GLOBALS['fn_webhook_flush_registered'] = true;
        register_shutdown_function(static function (): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            try {
                webhook_deliver_due(10);
            } catch (Throwable $e) {
                error_log('[fnControl][webhook] ' . $e->getMessage());
            }
        });
    }
}
/** 2.11.0 (R6): how long a claimed delivery is reserved for the worker that claimed it (then any worker may retry it) */
const FN_WEBHOOK_CLAIM_MINUTES = 10;
/**
 * sends the deliveries that are due; a failed one is retried later (1, 5, 15, 60 minutes … up to 8 attempts).
 * $send (tests only) replaces the network: (url, headers, body) => HTTP status code.
 * 2.11.0 (R6): each delivery is claimed first with one atomic conditional UPDATE that moves next_attempt_at
 * FN_WEBHOOK_CLAIM_MINUTES ahead; only the worker whose UPDATE changed exactly one row sends it. Parallel workers (cron,
 * the end of a web request) therefore never send the same delivery twice at the same time. Delivery is at-least-once:
 * a worker that dies after the claim leaves the row pending, and it is sent again once the claim has expired (a
 * receiver de-duplicates by X-fnCtrl-Delivery). No schema change: the existing next_attempt_at column is the claim.
 */
function webhook_deliver_due(int $max = 50, ?callable $send = null): int
{
    $url = setting('webhook_url', '');
    if ($url === '' || !api_ready()) {
        return 0;
    }
    $secret = api_webhook_secret();
    $rows = fetch_rows(pdo_query(db(), "SELECT id,event,payload,attempts FROM webhook_deliveries WHERE status='pending' AND next_attempt_at<=UTC_TIMESTAMP() ORDER BY id LIMIT " . max(1, min(200, $max))));
    $sent = 0;
    $claim = db()->prepare("UPDATE webhook_deliveries SET next_attempt_at=UTC_TIMESTAMP() + INTERVAL " . FN_WEBHOOK_CLAIM_MINUTES . " MINUTE WHERE id=? AND status='pending' AND next_attempt_at<=UTC_TIMESTAMP()");
    foreach ($rows as $r) {
        $claim->execute([to_int($r['id'])]);
        if ($claim->rowCount() !== 1) {
            continue; // another worker claimed it (or it was delivered) since the SELECT
        }
        fn_test_fault('webhook_claimed');
        $t = time();
        $sig = 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . to_str($r['payload']), $secret);
        $headers = ['Content-Type: application/json', 'User-Agent: fnCtrl-Webhook/1', 'X-fnCtrl-Event: ' . to_str($r['event']), 'X-fnCtrl-Delivery: ' . to_str($r['id']), 'X-fnCtrl-Signature: ' . $sig];
        $code = 0;
        $error = '';
        try {
            $code = $send !== null ? to_int($send($url, $headers, to_str($r['payload']))) : webhook_http_post($url, $headers, to_str($r['payload']));
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 200);
        }
        $attempts = to_int($r['attempts']) + 1;
        if ($code >= 200 && $code < 300) {
            db()->prepare("UPDATE webhook_deliveries SET status='delivered',attempts=?,last_code=?,last_error='',delivered_at=UTC_TIMESTAMP() WHERE id=?")->execute([$attempts, $code, to_int($r['id'])]);
            $sent++;
            continue;
        }
        $failed = $attempts >= FN_WEBHOOK_MAX_ATTEMPTS;
        $wait = [1, 5, 15, 60, 180, 360, 720][$attempts - 1] ?? 1440;
        db()->prepare('UPDATE webhook_deliveries SET status=?,attempts=?,last_code=?,last_error=?,next_attempt_at=UTC_TIMESTAMP() + INTERVAL ' . (int)$wait . ' MINUTE WHERE id=?')
            ->execute([$failed ? 'failed' : 'pending', $attempts, $code > 0 ? $code : null, $error !== '' ? $error : 'HTTP ' . $code, to_int($r['id'])]);
        if ($failed) {
            add_history(null, 'Webhook failed', null, to_str($r['event']), null, 'Delivery #' . to_str($r['id']) . ' gave up after ' . $attempts . ' attempts: ' . ($error !== '' ? $error : 'HTTP ' . $code));
        }
    }
    return $sent;
}
/** a webhook delivery that failed; the message is technical English text kept with the delivery and in History */
final class WebhookDeliveryError extends RuntimeException
{
}
/** @param list<string> $headers */
function webhook_http_post(string $url, array $headers, string $body): int
{
    if (!str_starts_with($url, 'https://')) {
        throw new WebhookDeliveryError('Only https:// webhook addresses are allowed.');
    }
    // the address must be a public server: no loopback, private or reserved network (the request runs on this server)
    $host = (string)parse_url($url, PHP_URL_HOST);
    $ips = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false ? [trim($host, '[]')] : (gethostbynamel($host) ?: []);
    if ($ips === []) {
        throw new WebhookDeliveryError('The webhook host name does not resolve.');
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new WebhookDeliveryError('The webhook address points to a private or reserved network.');
        }
    }
    $ctx = stream_context_create([
        'http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => FN_WEBHOOK_TIMEOUT, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $fp = @fopen($url, 'rb', false, $ctx);
    if ($fp === false) {
        throw new WebhookDeliveryError('No connection to the webhook address.');
    }
    $meta = stream_get_meta_data($fp);
    fclose($fp);
    $status = 0;
    foreach ((array)($meta['wrapper_data'] ?? []) as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', to_str($line), $m)) {
            $status = (int)$m[1];
        }
    }
    return $status;
}
/** housekeeping: old rate-limit rows and old deliveries */
function api_housekeeping(): void
{
    if (!api_ready()) {
        return;
    }
    db()->exec('DELETE FROM api_requests WHERE requested_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
    db()->exec("DELETE FROM webhook_deliveries WHERE status<>'pending' AND created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY");
    db()->exec('DELETE FROM password_links WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 30 DAY');
    webhook_deliver_due(200);
}
