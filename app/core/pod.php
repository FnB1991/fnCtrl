<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/*
 * 2.9.0 (module D): proof of delivery. A QR code on the CMR opens a public page (no sign-in) where the receiver
 * confirms the delivery, confirms it with reservations, or refuses it, with their name, a signature and photos. The
 * office can record the outcome too and upload documents (a signed CMR copy). The latest record sets
 * shipments.delivery_status. Off until an administrator switches it on, and only with the licence module 'pod'.
 * Records and their files are kept 2 years (housekeeping).
 */

const POD_OUTCOMES = ['delivered', 'delivered_with_reservations', 'refused'];
const POD_RETENTION_DAYS = 730;
const POD_SIGNATURE_MAX_BYTES = 300 * 1024;

function pod_ready(): bool
{
    return function_exists('db_column_exists') && db_column_exists('shipment_pod', 'outcome') && shipment_files_ready();
}
/** proof of delivery is switched on, licensed and installed */
function pod_active(): bool
{
    return setting('pod_enabled', '0') === '1' && license_feature('pod') && pod_ready();
}
/** the secret behind the links on the CMR; made once, on first use */
function pod_secret(): string
{
    $secret = setting('pod_link_secret', '');
    if (strlen($secret) !== 64) {
        $secret = bin2hex(random_bytes(32));
        db()->prepare('INSERT IGNORE INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['pod_link_secret', $secret]);
        $q = db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
        $q->execute(['pod_link_secret']);
        $secret = to_str($q->fetchColumn());
        settings_cache_put('pod_link_secret', $secret);
    }
    return $secret;
}
/*
 * 2.11.0 (R10): at most POD_POST_PER_IP_HOUR form posts per address (IP) and hour on the public page, counted like the
 * password-reset requests: in login_attempts under a marker with success=1 (the sign-in throttle reads only success=0;
 * privacy housekeeping removes the rows after 30 days). The IP kept with a proof of delivery is truncated like the History
 * IPs (IPv4 /24, IPv6 /64).
 */
const POD_POST_PER_IP_HOUR = 20;
const POD_RATE_MARKER = ':pod';
/** counts one post from $ip and says whether it is over the limit */
function pod_rate_limited(string $ip): bool
{
    $ip = mb_substr($ip !== '' ? $ip : '0.0.0.0', 0, 45);
    db()->prepare('INSERT INTO login_attempts(ip,login,success,created_at) VALUES(?,?,1,UTC_TIMESTAMP())')->execute([$ip, POD_RATE_MARKER]);
    $q = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=? AND login=? AND success=1 AND created_at>UTC_TIMESTAMP() - INTERVAL 1 HOUR');
    $q->execute([$ip, POD_RATE_MARKER]);
    return (int)$q->fetchColumn() > POD_POST_PER_IP_HOUR;
}
/** the token in the link of one shipment (the link cannot be guessed from the SH) */
function pod_token(string $sh): string
{
    return substr(hash_hmac('sha256', 'pod|' . $sh, pod_secret()), 0, 32);
}
function pod_token_valid(string $sh, string $token): bool
{
    return $sh !== '' && strlen($token) === 32 && hash_equals(pod_token($sh), $token);
}
/** the public page of a shipment (the QR code on the CMR points here) */
function pod_link(string $sh): string
{
    return mail_link('pod.php?sh=' . rawurlencode($sh) . '&t=' . pod_token($sh));
}
/** @return list<array{id:int,outcome:string,receiver_name:string,remarks:string,has_signature:bool,source:string,recorded_by:string,created_at:string}> */
function pod_records(string $sh): array
{
    if (!pod_ready()) {
        return [];
    }
    $q = db()->prepare('SELECT id,outcome,receiver_name,remarks,signature_path,source,recorded_by,created_at FROM shipment_pod WHERE sh=? ORDER BY id');
    $q->execute([$sh]);
    $out = [];
    foreach (fetch_rows($q) as $r) {
        $out[] = ['id' => to_int($r['id']), 'outcome' => to_str($r['outcome']), 'receiver_name' => to_str($r['receiver_name']), 'remarks' => to_str($r['remarks']),
            'has_signature' => to_str($r['signature_path']) !== '', 'source' => to_str($r['source']), 'recorded_by' => to_str($r['recorded_by']), 'created_at' => to_str($r['created_at'])];
    }
    return $out;
}
/** the receiver already answered on the public page (one answer per shipment; the office can still record) */
function pod_receiver_answered(string $sh): bool
{
    $q = db()->prepare("SELECT COUNT(*) FROM shipment_pod WHERE sh=? AND source='receiver'");
    $q->execute([$sh]);
    return to_int($q->fetchColumn()) > 0;
}
/**
 * the signature drawn on the public page, sent as a data: URL (JPEG or PNG). Returns the stored path or ''.
 */
function pod_store_signature(string $sh, string $dataUrl): string
{
    if ($dataUrl === '') {
        return '';
    }
    if (!preg_match('#^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
        throw new RuntimeException(t('pod_err_signature'));
    }
    $bytes = base64_decode($m[2], true);
    if ($bytes === false || strlen($bytes) > POD_SIGNATURE_MAX_BYTES || !is_array(@getimagesizefromstring($bytes))) {
        throw new RuntimeException(t('pod_err_signature'));
    }
    $sub = gmdate('Y/m');
    $dir = shipment_files_dir() . '/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException(t('err_file_save'));
    }
    $name = preg_replace('/[^A-Za-z0-9-]/', '', $sh) . '-signature-' . bin2hex(random_bytes(8)) . '.' . ($m[1] === 'jpeg' ? 'jpg' : 'png');
    if (file_put_contents($dir . '/' . $name, $bytes) === false) {
        throw new RuntimeException(t('err_file_save'));
    }
    @chmod($dir . '/' . $name, 0640);
    return $sub . '/' . $name;
}
/**
 * records a delivery outcome: from the public page (source 'receiver') or by the office ('office'). Sets the
 * shipment's delivery status, writes History, queues the webhook and sends the notification e-mail.
 * 2.10.0: the signature and the files are written first; the record, the status, History and the file rows are then
 * saved in ONE transaction under the shipment lock, where "the receiver already answered" is checked again (two taps
 * or two phones at the same moment give exactly one answer). On any failure nothing is saved and the written files
 * are removed. The webhook and the e-mail go out only after the transaction is committed.
 * @param array<mixed> $in outcome, receiver_name, remarks, signature (data: URL, receiver only)
 * @param list<array{0:string,1:string,2:int}> $files checked photos (receiver) or documents (office)
 */
function pod_record(string $sh, array $in, string $source, string $login, array $files = [], string $ip = ''): void
{
    $s = get_shipment($sh);
    if (!$s || to_str($s['cmr_status']) === 'Cancelled') {
        throw new RuntimeException(t('err_shipment_not_found'));
    }
    if (to_str($s['loading_status']) !== 'Loaded') {
        throw new RuntimeException(t('pod_err_not_loaded'));
    }
    $outcome = to_str($in['outcome'] ?? '');
    if (!in_array($outcome, POD_OUTCOMES, true)) {
        throw new RuntimeException(t('pod_err_outcome'));
    }
    $name = trim(preg_replace('/\s+/u', ' ', to_str($in['receiver_name'] ?? '')) ?? '');
    $remarks = trim(to_str($in['remarks'] ?? ''));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
        throw new RuntimeException(t('pod_err_name'));
    }
    if (mb_strlen($remarks) > 1000 || ($outcome !== 'delivered' && mb_strlen($remarks) < 3)) {
        throw new RuntimeException(t('pod_err_remarks'));
    }
    if ($source === 'receiver' && pod_receiver_answered($sh)) {
        throw new RuntimeException(t('pod_err_answered'));
    }
    $kind = $source === 'receiver' ? 'delivery' : 'pod';
    $signature = '';
    $staged = [];
    try {
        $signature = $source === 'receiver' ? pod_store_signature($sh, to_str($in['signature'] ?? '')) : '';
        $staged = shipment_file_stage($sh, $kind, $files);
        $previous = shipment_write_locked(static function (PDO $pdo) use ($sh, $source, $outcome, $name, $remarks, $signature, $login, $ip, $kind, $staged): string {
            $q = $pdo->prepare('SELECT cmr_status,loading_status,delivery_status,rev FROM shipments WHERE sh=? FOR UPDATE');
            $q->execute([$sh]);
            $row = to_arr($q->fetch(PDO::FETCH_ASSOC));
            if ($row === [] || to_str($row['cmr_status'] ?? '') === 'Cancelled') {
                throw new RuntimeException(t('err_shipment_not_found'));
            }
            if (to_str($row['loading_status'] ?? '') !== 'Loaded') {
                throw new RuntimeException(t('pod_err_not_loaded'));
            }
            if ($source === 'receiver' && pod_receiver_answered($sh)) {
                throw new RuntimeException(t('pod_err_answered'));
            }
            $pdo->prepare('INSERT INTO shipment_pod(sh,outcome,receiver_name,remarks,signature_path,source,recorded_by,ip,created_at) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP())')
                ->execute([$sh, $outcome, $name, $remarks, $signature, $source, $login, history_ip_for_storage($ip) ?? '']);
            fn_test_fault('pod_record_after_insert');
            $pdo->prepare('UPDATE shipments SET delivery_status=?,delivered_at=UTC_TIMESTAMP() WHERE sh=?')->execute([$outcome, $sh]);
            $before = to_str($row['delivery_status'] ?? '') !== '' ? to_str($row['delivery_status']) : 'not_delivered';
            $event = $outcome === 'refused' ? 'Delivery refused' : 'Delivery confirmed';
            add_history($sh, $event, $before, $outcome, to_int($row['rev'] ?? 0), ($source === 'receiver' ? 'Receiver' : 'Office') . ': ' . $name . ($remarks !== '' ? ' · ' . mb_substr($remarks, 0, 200) : ''), $source === 'receiver' ? 'pod' : 'web');
            shipment_file_commit($pdo, $sh, $kind, $staged, $source === 'receiver' ? '' : $login);
            return $before;
        });
    } catch (Throwable $e) {
        shipment_file_discard($staged);
        if ($signature !== '' && !str_contains($signature, '..')) {
            @unlink(shipment_files_dir() . '/' . $signature);
        }
        throw $e;
    }
    unset($previous);
    if (function_exists('api_shipment_event')) {
        api_shipment_event($outcome === 'refused' ? 'shipment.refused' : 'shipment.delivered', $sh);
    }
    pod_notify($s, $outcome, $name, $remarks);
}
/**
 * the notification e-mail to the company address set in General settings (when e-mail and the address are set)
 * @param array<mixed> $s get_shipment() row
 */
function pod_notify(array $s, string $outcome, string $name, string $remarks): void
{
    $to = trim(setting('pod_notify_email', ''));
    if ($to === '' || !mail_configured() || !mail_valid_address($to)) {
        return;
    }
    try {
        $sh = to_str($s['sh']);
        $label = ['delivered' => 'Delivered', 'delivered_with_reservations' => 'Delivered with reservations', 'refused' => 'Refused'][$outcome] ?? $outcome;
        mail_send(['to' => [$to], 'subject' => 'Proof of delivery ' . $sh . ': ' . $label, 'text' =>
            "Shipment: {$sh}\nConsignee: " . to_str($s['company']) . "\nOutcome: {$label}\nReceived by: {$name}\n" . ($remarks !== '' ? "Remarks: {$remarks}\n" : '')
            . "\nDetails: " . mail_link('index.php?p=detail&sh=' . rawurlencode($sh)) . "\n\n-- \n" . mail_site_name() . "\n"]);
    } catch (Throwable $e) {
        error_log('[fnControl][pod] notification failed: ' . $e->getMessage());
    }
}
/**
 * the QR code of the proof-of-delivery link, drawn as squares in box 19 of the CMR
 * @param array{sx:float,sy:float,ox:float,oy:float} $cal printer calibration (cmr_print_transform)
 */
function pod_draw_qr(MiniPDF $pdf, string $link, array $cal): void
{
    require_once dirname(__DIR__) . '/Lib/QR/qrlib.php';
    $matrix = QRcode::text($link, false, QR_ECLEVEL_M, 1, 0);
    if (!is_array($matrix) || $matrix === []) {
        return;
    }
    $size = 20.0;
    $n = count($matrix);
    $cell = $size / $n;
    [$x0, $y0] = cmr_apply_transform($cal, 178.0, 194.5);
    foreach ($matrix as $row => $line) {
        $line = to_str($line);
        for ($col = 0; $col < strlen($line); $col++) {
            if ($line[$col] === '1') {
                $pdf->fillRect($x0 + $col * $cell, $y0 + $row * $cell, $cell + 0.02, $cell + 0.02, [0.0, 0.0, 0.0]);
            }
        }
    }
    $pdf->text($x0 - 1.5, $y0 + 8, 'Scan to confirm', 6, false, 'right');
    $pdf->text($x0 - 1.5, $y0 + 11, 'delivery', 6, false, 'right');
}
/**
 * the proof-of-delivery report of a shipment (PDF): shipment, outcome(s), signature and JPEG photos
 * @param array<mixed> $s get_shipment() row
 */
function pod_pdf(array $s): MiniPDF
{
    $sh = to_str($s['sh']);
    $pdf = new MiniPDF(210, 297);
    $pdf->text(18, 20, 'Proof of delivery', 16, true);
    $pdf->text(18, 28, 'Shipment ' . $sh . ' · CMR date ' . date_text('d-m-Y', to_str($s['cmr_date'])), 10);
    $y = 40.0;
    foreach ([['Sender', setting('sender_name', '')], ['Consignee', to_str($s['company']) . ', ' . to_str($s['postcode_city']) . ', ' . country_print_name(to_str($s['country']), to_str($s['country_iso'] ?? ''))],
        ['Packages', to_str($s['pallets']) . ' pallet(s), ' . to_str($s['ctn']) . ' carton(s), ' . number_format(to_float($s['gross_kg']), 2, '.', '') . ' kg'],
        ['Carrier', to_str($s['loaded_carrier'] ?? '') ?: to_str($s['planned_carrier'] ?? '')], ['Truck / seal', trim(to_str($s['truck_plate'] ?? '') . ' / ' . to_str($s['seal_number'] ?? ''), ' /')],
        ['Loaded at', fmt_local(to_str_or_null($s['loaded_at'] ?? null))]] as [$k, $v]) {
        $pdf->text(18, $y, $k, 9, true);
        $pdf->text(55, $y, to_str($v), 9, false, 'left', 140);
        $y += 6;
    }
    $labels = ['delivered' => 'Delivered', 'delivered_with_reservations' => 'Delivered with reservations', 'refused' => 'Refused'];
    foreach (pod_records($sh) as $r) {
        $y += 6;
        if ($y > 230) {
            $pdf->addPage();
            $y = 20;
        }
        $pdf->line(18, $y - 4, 192, $y - 4);
        $pdf->text(18, $y, ($labels[$r['outcome']] ?? $r['outcome']) . ' · ' . fmt_local($r['created_at']), 11, true);
        $y += 6;
        $pdf->text(18, $y, 'Received by: ' . $r['receiver_name'] . ' (' . ($r['source'] === 'receiver' ? 'confirmed by the receiver' : 'recorded by ' . $r['recorded_by']) . ')', 9);
        foreach (array_slice(explode("\n", wordwrap(str_replace("\r", '', $r['remarks']), 110, "\n", true)), 0, 8) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $y += 5;
            $pdf->text(18, $y, $line, 9);
        }
        $sig = pod_signature_bytes($r['id']);
        if ($sig !== '') {
            $y += 4;
            $h = $pdf->jpeg(18, $y, 60, $sig, 30);
            $y += $h;
        }
        $y += 2;
    }
    foreach (shipment_file_list($sh, 'delivery') as $photo) {
        $file = shipment_file_get($photo['id']);
        if ($file === null || $file['mime'] !== 'image/jpeg') {
            continue;
        }
        if ($y > 200) {
            $pdf->addPage();
            $y = 20;
        }
        $y += 4;
        $y += $pdf->jpeg(18, $y, 80, (string)file_get_contents($file['path']), 70);
    }
    $pdf->text(18, 287, 'Generated by fnCtrl on ' . fmt_local(gmdate('Y-m-d H:i:s')), 7);
    return $pdf;
}
/** the stored signature of a record as JPEG bytes ('' when none or not a JPEG) */
function pod_signature_bytes(int $podId): string
{
    $q = db()->prepare('SELECT signature_path FROM shipment_pod WHERE id=?');
    $q->execute([$podId]);
    $path = to_str($q->fetchColumn());
    if ($path === '' || str_contains($path, '..') || !str_ends_with($path, '.jpg')) {
        return '';
    }
    $file = shipment_files_dir() . '/' . $path;
    return is_file($file) ? (string)file_get_contents($file) : '';
}
/** housekeeping: proof-of-delivery records and delivery files older than 2 years are removed. Returns the count. */
function pod_purge_old(): int
{
    // 2.10.1: never during maintenance (an update is running)
    if (!pod_ready() || (function_exists('maintenance_active') && maintenance_active())) {
        return 0;
    }
    $n = 0;
    $old = db()->prepare("SELECT id,file_path FROM shipment_files WHERE kind IN ('delivery','pod') AND created_at < UTC_TIMESTAMP() - INTERVAL " . POD_RETENTION_DAYS . ' DAY');
    $old->execute();
    foreach (fetch_rows($old) as $r) {
        // 2.10.0: the row goes first, the file after: a failed delete never leaves a row that points to nothing
        $path = to_str($r['file_path']);
        db()->prepare('DELETE FROM shipment_files WHERE id=?')->execute([to_int($r['id'])]);
        shipment_file_unlink_safe($path);
        $n++;
    }
    $sigs = db()->prepare('SELECT id,signature_path FROM shipment_pod WHERE created_at < UTC_TIMESTAMP() - INTERVAL ' . POD_RETENTION_DAYS . ' DAY');
    $sigs->execute();
    foreach (fetch_rows($sigs) as $r) {
        $path = to_str($r['signature_path']);
        db()->prepare('DELETE FROM shipment_pod WHERE id=?')->execute([to_int($r['id'])]);
        shipment_file_unlink_safe($path);
        $n++;
    }
    return $n;
}
