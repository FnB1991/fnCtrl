<?php

declare(strict_types=1);
/*
 * 2.9.0: proof of delivery, public page. The QR code on the CMR opens pod.php?sh=…&t=… (t = a signed token, so the
 * link cannot be guessed from the shipment number). The receiver confirms the delivery, confirms it with reservations,
 * or refuses it, with a name, an optional signature and up to 5 photos. One answer per shipment. No sign-in; only
 * available while an administrator has proof of delivery switched on (and the licence includes it).
 */
if (!defined('FNCONTROL_TEST_BOOTSTRAP')) {
    require dirname(__DIR__) . '/app/core/bootstrap.php';
}
require_once dirname(__DIR__) . '/app/core/lang_links.php';
require_once dirname(__DIR__) . '/app/core/product.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer', true);
header('X-Robots-Tag: noindex, nofollow');
$lang = current_lang();
$T = require dirname(__DIR__) . '/lang/' . lang_code($lang) . '.php';
$sh = trim(to_str($_GET['sh'] ?? $_POST['sh'] ?? ''));
$token = to_str($_GET['t'] ?? $_POST['t'] ?? '');
$error = '';
$done = false;
$s = null;
if (pod_active() && pod_token_valid($sh, $token)) {
    $s = get_shipment($sh);
    if ($s && to_str($s['cmr_status']) === 'Cancelled') {
        $s = null;
    }
}
// 2.11.0 (R10): every post counts per address, also with a wrong link; over the limit nothing is processed
$limited = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && pod_active() && pod_rate_limited(client_ip() ?? '')) {
    $limited = true;
    http_response_code(429);
    header('Retry-After: 3600');
    $error = t('pod_err_rate_limited');
}
if ($s !== null && !$limited && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    try {
        $photos = shipment_file_uploads($_FILES, 'photos', 'delivery', DELIVERY_PHOTOS_MAX);
        pod_record($sh, $_POST, 'receiver', '', $photos, client_ip() ?? '');
        $done = true;
    } catch (Throwable $e) {
        $error = user_error_message($e, 'pod');
    }
}
$appName = product_name();
$senderName = setting('sender_name', '');
$answered = $s !== null && pod_receiver_answered($sh);
?>
<!doctype html><html lang="<?=h($lang)?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><meta name="robots" content="noindex,nofollow"><title><?=h(t('pod_title'))?> · <?=h($senderName !== '' ? $senderName : $appName)?></title><link rel="icon" href="favicon.svg" type="image/svg+xml"><meta name="theme-color" content="#14263D"><?=theme_init_script()?><link rel="stylesheet" href="<?=h(asset_url('assets/app.css'))?>"></head><body class="login pod-page"><main id="main" class="loginbox"><div class="card">
<h1 class="pod-title"><?=h(t('pod_title'))?></h1>
<?php if ($s === null):?>
<div class="alert warn"><?=h(t('pod_link_invalid'))?></div>
<?php else:?>
<dl class="pod-summary"><dt>SH</dt><dd><b><?=h(to_str($s['sh']))?></b></dd><dt><?=h(t('pod_sender'))?></dt><dd><?=h($senderName)?></dd><dt><?=h(t('pod_consignee'))?></dt><dd><?=h(to_str($s['company']))?>, <?=h(to_str($s['postcode_city']))?></dd><dt><?=h(t('th_pallets'))?></dt><dd><?=to_int($s['pallets'])?> · <?=h(qty_label(to_int($s['ctn'])))?></dd></dl>
<?php if ($done):?><div class="alert ok" role="status"><?=h(t('pod_thank_you'))?></div>
<?php elseif ($answered):?><div class="alert ok" role="status"><?=h(t('pod_already_answered'))?></div>
<?php elseif (to_str($s['loading_status']) !== 'Loaded'):?><div class="alert warn"><?=h(t('pod_err_not_loaded'))?></div>
<?php else:?>
<?php if ($error !== ''):?><div class="alert error" role="alert"><?=h($error)?></div><?php endif;?>
<form method="post" enctype="multipart/form-data" class="pod-form" id="pod-form"><?=csrf_field()?><input type="hidden" name="sh" value="<?=h($sh)?>"><input type="hidden" name="t" value="<?=h($token)?>"><input type="hidden" name="signature" id="pod-signature-data" value="">
<fieldset class="pod-outcome"><legend><?=h(t('pod_outcome'))?></legend>
<?php foreach (POD_OUTCOMES as $i => $o):?><label class="dialog-check"><input type="radio" name="outcome" value="<?=h($o)?>" <?=$i === 0 ? 'checked' : ''?> required> <?=h(t('delivery_status_'.$o))?></label><?php endforeach;?>
</fieldset>
<label><?=h(t('pod_receiver_name'))?><input name="receiver_name" maxlength="120" minlength="2" autocomplete="name" required></label>
<label><?=h(t('pod_remarks'))?><textarea name="remarks" maxlength="1000" rows="3"></textarea><small class="field-help"><?=h(t('pod_remarks_help'))?></small></label>
<div class="pod-signature"><span class="pod-signature-label"><?=h(t('pod_signature'))?></span><canvas id="pod-signature-pad" width="600" height="200" aria-label="<?=h(t('pod_signature'))?>"></canvas><button type="button" class="btn-secondary btn-sm" id="pod-signature-clear"><?=h(t('pod_signature_clear'))?></button></div>
<label><?=h(t('pod_photos'))?><input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" capture="environment" multiple><small class="field-help"><?=h(t('pod_photos_help', ['max' => (string)DELIVERY_PHOTOS_MAX]))?></small></label>
<button class="primary"><?=h(t('pod_submit'))?></button>
</form>
<script src="<?=h(asset_url('assets/pod.js'))?>"></script>
<?php endif;?>
<?php endif;?>
<p class="muted pod-footer"><?=h(t('pod_footer', ['company' => rtrim($senderName !== '' ? $senderName : $appName, '.')]))?></p>
</div></main></body></html>
