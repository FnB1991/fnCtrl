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
        // 2.11.0 (R7): an address typed as a private or reserved IP is refused at once (host names are checked at delivery)
        $literal = trim(to_str($parts['host']), '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false && !webhook_ip_is_public($literal)) {
            throw new RuntimeException(t('api_err_webhook_private'));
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
    if (strtolower(to_str($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https') {
        return true;
    }
    // 2.11.0 (R8, O1): X-Forwarded-Proto is believed only from a trusted proxy (anyone can send the header)
    if (strtolower(trim(to_str($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https' && ip_is_trusted_proxy(trim(to_str($_SERVER['REMOTE_ADDR'] ?? '')), trusted_proxy_list())) {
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
    api_license_gate($method);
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
/**
 * 2.11.2: the licence applies to the API exactly as to the screens. A blocked installation (licence revoked, customer
 * suspended, or no valid online answer for 7 days) answers every request with 403 licence_blocked; a read-only
 * installation (licence expired after the grace period, trial ended) still answers reads and refuses every write.
 */
function api_license_gate(string $method): void
{
    $problem = api_license_problem(license_state(), $method);
    if ($problem !== null) {
        api_problem(403, $problem[0], $problem[1]);
    }
}
/**
 * The licence answer of api_license_gate() for a licence state (pure, for the tests): null = the request may go on,
 * otherwise [problem code, detail].
 * @param array<mixed> $state as returned by license_state()
 * @return array{0:string,1:string}|null
 */
function api_license_problem(array $state, string $method): ?array
{
    if (to_str($state['status'] ?? '') === 'blocked') {
        return ['licence_blocked', 'The fnCtrl licence of this installation is blocked. Ask your fnCtrl administrator.'];
    }
    if ($method !== 'GET' && empty($state['writable'])) {
        return ['licence_read_only', 'The fnCtrl licence of this installation is read-only. Reading still works; ask your fnCtrl administrator.'];
    }
    return null;
}
/**
 * 2.11.2: the API field name for a New CMR form field reported by validate_shipment() ('' when there is none).
 */
function api_error_field(string $formField): string
{
    $map = ['company' => 'consignee.company', 'street' => 'consignee.street', 'postcode_city' => 'consignee.postcode_city',
        'country' => 'consignee.country_iso', 'customer_vat_number' => 'consignee.vat_number', 'pallets' => 'pallets', 'ctn' => 'cartons',
        'gross_kg' => 'gross_weight_kg', 'net_kg_manual' => 'net_weight_kg', 'goods' => 'goods_description',
        'instructions' => 'instructions', 'planned_carrier' => 'planned_carrier', 'planned_pickup_date' => 'planned_pickup_date',
        'planned_driver_name' => 'planned_driver_name', 'planned_truck_plate' => 'planned_truck_plate',
        'planned_trailer_plate' => 'planned_trailer_plate'];
    if (isset($map[$formField])) {
        return $map[$formField];
    }
    if (preg_match('/^(crn|po)\[(\d+)\]$/', $formField, $m)) {
        return 'references[' . ((int)$m[2] - 1) . '].' . $m[1];
    }
    return '';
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
    $validated = validate_shipment($form);
    // 2.11.2: name the API field of each message (validate_shipment() keeps the first message per form field)
    $fieldOf = [];
    foreach (to_arr($validated[5] ?? []) as $formField => $fieldMsg) {
        $fieldOf[to_str($fieldMsg)] ??= api_error_field(to_str($formField));
    }
    foreach (to_arr($validated[0] ?? []) as $msg) {
        $errors[] = ['field' => $fieldOf[to_str($msg)] ?? '', 'message' => to_str($msg)];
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
/**
 * 2.11.0 (R7): true only for an address on the public internet. Everything else is refused as a webhook target,
 * because the request runs on this server: IPv4 0/8, 10/8, 100.64/10 (carrier-grade NAT), 127/8, 169.254/16,
 * 172.16/12, 192.0.0/24, 192.0.2/24, 192.88.99/24, 192.168/16, 198.18/15, 198.51.100/24, 203.0.113/24, 224/4 (multicast),
 * 240/4 (reserved and broadcast); IPv6 outside 2000::/3 (this covers ::, ::1, IPv4-mapped ::ffff:0:0/96,
 * IPv4-compatible ::/96, 64:ff9b::/96 NAT64, 100::/64, fc00::/7, fe80::/10, ff00::/8) and inside 2000::/3: 2001::/23
 * (Teredo and other special use), 2001:db8::/32 and 3fff::/20 (documentation), 2002::/16 (6to4).
 */
function webhook_ip_is_public(string $ip): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return false;
    }
    $in = static function (string $bin, string $net, int $bits): bool {
        $n = (string)inet_pton($net);
        if (strlen($n) !== strlen($bin)) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (strncmp($bin, $n, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($bin[$bytes]) & $mask) === (ord($n[$bytes]) & $mask);
    };
    if (strlen($bin) === 4) {
        foreach ([['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4]] as [$net, $bits]) {
            if ($in($bin, $net, $bits)) {
                return false;
            }
        }
        return true;
    }
    if (!$in($bin, '2000::', 3)) {
        return false;
    }
    foreach ([['2001::', 23], ['2001:db8::', 32], ['2002::', 16], ['3fff::', 20]] as [$net, $bits]) {
        if ($in($bin, $net, $bits)) {
            return false;
        }
    }
    return true;
}
/**
 * 2.11.0 (R7): the A and AAAA addresses of a host name, looked up once per delivery. Tests replace the lookup with
 * $GLOBALS['FN_TEST_WEBHOOK_RESOLVE'] (only under the test bootstrap).
 * @return list<string>
 */
function webhook_resolve(string $host): array
{
    if (defined('FNCONTROL_TEST_BOOTSTRAP') && is_callable($GLOBALS['FN_TEST_WEBHOOK_RESOLVE'] ?? null)) {
        return array_values(array_map('to_str', (array)$GLOBALS['FN_TEST_WEBHOOK_RESOLVE']($host)));
    }
    $ips = [];
    foreach ((@dns_get_record($host, DNS_A | DNS_AAAA) ?: []) as $r) {
        $ip = to_str($r['ip'] ?? $r['ipv6'] ?? '');
        if ($ip !== '') {
            $ips[] = $ip;
        }
    }
    if ($ips === []) {
        $ips = gethostbynamel($host) ?: [];
    }
    return array_values(array_unique($ips));
}
/**
 * 2.11.0 (R7): checks a webhook address and fixes where the request goes. The host name is resolved ONCE; every
 * address it has (A and AAAA) must be public, and the connection is then made to that checked address only (no second
 * lookup, so a DNS answer that changes between check and connect cannot redirect it: DNS rebinding). The host name
 * stays in the TLS handshake (SNI) and in the certificate check, and in the Host header.
 * @return array{host:string,port:int,ip:string,path:string}
 */
function webhook_target(string $url): array
{
    $p = parse_url($url);
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || to_str($p['host'] ?? '') === '' || isset($p['user']) || isset($p['pass'])) {
        throw new WebhookDeliveryError('Only https:// webhook addresses are allowed.');
    }
    $host = strtolower(trim(to_str($p['host'] ?? ''), '[]'));
    $port = to_int($p['port'] ?? 443);
    $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
    $ips = $literal ? [$host] : webhook_resolve($host);
    if ($ips === []) {
        throw new WebhookDeliveryError('The webhook host name does not resolve.');
    }
    foreach ($ips as $ip) {
        if (!webhook_ip_is_public($ip)) {
            throw new WebhookDeliveryError('The webhook address points to a private or reserved network.');
        }
    }
    $path = to_str($p['path'] ?? '') === '' ? '/' : to_str($p['path'] ?? '');
    if (isset($p['query'])) {
        $path .= '?' . to_str($p['query']);
    }
    return ['host' => $host, 'port' => $port, 'ip' => $ips[0], 'path' => $path];
}
/** @param list<string> $headers */
function webhook_http_post(string $url, array $headers, string $body): int
{
    return webhook_send_pinned(webhook_target($url), $url, $headers, $body);
}
/**
 * 2.11.0 (R7): sends to the address webhook_target() checked. $cafile and $noCurl exist for the tests only (a local
 * receiver with its own certificate authority, and the path without cURL).
 * @param array{host:string,port:int,ip:string,path:string} $t
 * @param list<string> $headers
 */
function webhook_send_pinned(array $t, string $url, array $headers, string $body, string $cafile = '', bool $noCurl = false): int
{
    if (function_exists('curl_init') && !$noCurl) {
        $ch = curl_init($url);
        $ipForResolve = str_contains($t['ip'], ':') ? '[' . $t['ip'] . ']' : $t['ip'];
        $opts = [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => FN_WEBHOOK_TIMEOUT, CURLOPT_TIMEOUT => FN_WEBHOOK_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            // the checked address only: no second DNS lookup by cURL, and no proxy from the environment
            CURLOPT_RESOLVE => [$t['host'] . ':' . $t['port'] . ':' . $ipForResolve], CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ];
        if ($cafile !== '') {
            $opts[CURLOPT_CAINFO] = $cafile;
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $code = to_int(curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
        $primary = to_str(curl_getinfo($ch, CURLINFO_PRIMARY_IP));
        $err = curl_error($ch);
        if ($res === false) {
            throw new WebhookDeliveryError('No connection to the webhook address' . ($err !== '' ? ': ' . mb_substr($err, 0, 120) : '') . '.');
        }
        if ($primary !== '' && @inet_pton($primary) !== @inet_pton($t['ip'])) {
            throw new WebhookDeliveryError('The webhook connection did not use the checked address.');
        }
        return $code;
    }
    // without cURL: a TLS socket to the checked address, with the host name for SNI and the certificate check
    $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $t['host'], 'SNI_enabled' => true, 'allow_self_signed' => false];
    if ($cafile !== '') {
        $ssl['cafile'] = $cafile;
    }
    $ctx = stream_context_create(['ssl' => $ssl]);
    $addr = str_contains($t['ip'], ':') ? '[' . $t['ip'] . ']' : $t['ip'];
    $fp = @stream_socket_client('tls://' . $addr . ':' . $t['port'], $errno, $errstr, FN_WEBHOOK_TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
    if ($fp === false) {
        throw new WebhookDeliveryError('No connection to the webhook address.');
    }
    stream_set_timeout($fp, FN_WEBHOOK_TIMEOUT);
    $hostHeader = $t['host'] . ($t['port'] !== 443 ? ':' . $t['port'] : '');
    if (str_contains($t['host'], ':')) {
        $hostHeader = '[' . $t['host'] . ']' . ($t['port'] !== 443 ? ':' . $t['port'] : '');
    }
    fwrite($fp, 'POST ' . $t['path'] . " HTTP/1.1\r\nHost: " . $hostHeader . "\r\n" . implode("\r\n", $headers) . "\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    $line = (string)fgets($fp, 1024);
    fclose($fp);
    return preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) ? (int)$m[1] : 0;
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
