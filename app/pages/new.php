<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/new.php) and the page (app/views/new.php)
$partial = to_str($_GET['partial'] ?? '') === '1';
$partialError = '';
/** @var array{messages: array<string>, fields: array<mixed>} $formErrors 2.11.x UI-11: validation messages shown as a list and beside each field */
$formErrors = ['messages' => [], 'fields' => []];
$edit = to_str($_GET['edit'] ?? '');
$u = require_perm($edit !== '' ? 'shipments.correct' : 'shipments.create');
$old = $edit !== '' ? get_shipment($edit) : null;
if ($edit !== '' && (!$old || $old['cmr_status'] === 'Cancelled' || $old['loading_status'] === 'Loaded')) {
    $blockedMessage = (!$old || $old['cmr_status'] === 'Cancelled') ? t('err_cancelled_correct') : t('err_loaded_correct');
    if ($partial) {
        http_response_code(409);
        header('Content-Type: text/plain; charset=utf-8');
        exit($blockedMessage);
    }flash('error', $blockedMessage);
    redirect(app_url('shipments'));
}
$values = $old ?? ['company' => '','street' => '','postcode_city' => '','country' => '','pallets' => 1,'ctn' => '','gross_kg' => '','net_kg_manual' => '','goods' => shipment_default_goods(),'planned_carrier' => '','planned_pickup_date' => '','planned_driver_name' => '','planned_truck_plate' => '','planned_trailer_plate' => '','cmr_date' => date('Y-m-d'),'instructions' => 'Keep dry!','refs' => [],'is_amazon' => 0];
// the CMR date is never chosen in the form; it is the date of this save (creation or correction), shown read-only
$values['cmr_date'] = shipment_cmr_date_today();
// 2026-11-25, revised after the post-implementation audit (fixes M-1): idempotency token for the
// new-shipment creation form (see shipment_claim_attempt_in_transaction() in app/core/shipments.php).
// One token per form instance: a fresh token on first load, the same token carried through a
// validation-error re-render (set below from $_POST) so a retry after fixing the error reuses it
// rather than minting a new row each time. Correction (edit) is not in scope for this protection.
//
// 2026-11-25 (staging validation, Phase 4): PREVIOUSLY this trusted a posted token only if it was
// present in $_SESSION['_shipment_create_tokens'] (the same principle csrf_token() uses). That
// extra check turned out to be actively harmful: live concurrency testing against real MariaDB and
// real nginx+PHP-FPM (not the SQLite test shim, and not the php -S dev server) showed a real, narrow
// race in which a second near-simultaneous request on the SAME session, carrying the IDENTICAL
// posted token as the first, can read $_SESSION before the first request's session write has
// finished -- i.e. before the GET that originally minted the token has made it durable. When that
// happens this code minted a brand-new token for the "losing" request, which silently defeated the
// entire DB-level idempotency guarantee below (shipment_claim_attempt_in_transaction() is correct
// and atomic, but only as strong as the guarantee that two retries of "the same attempt" actually
// carry the same token). The session-presence check added no real security value on top of
// csrf_check() below (which already proves the POST came from this session's own form) -- within a
// session a user could already choose any create_token value freely -- so it is removed. Any
// syntactically valid token (the same format shipment_claim_attempt_in_transaction() itself
// requires) is now trusted directly; the DB-level claim/replay check is the sole, atomic source of
// truth for idempotency, with no session-timing dependency. Tokens are still recorded in
// $_SESSION['_shipment_create_tokens'] below (capped to the last 20) purely so a validation-error
// re-render can tell which token belongs to the in-progress form; that bookkeeping is no longer
// load-bearing for correctness.
$postedCreateToken = to_str($_POST['create_token'] ?? '');
$createToken = ($edit === '' && $postedCreateToken !== '' && preg_match('/^[a-f0-9]{32}$/', $postedCreateToken)) ? $postedCreateToken : ($edit === '' ? bin2hex(random_bytes(16)) : '');
if ($createToken !== '' && !isset(to_arr($_SESSION['_shipment_create_tokens'] ?? null)[$createToken])) {
    $createTokens = to_arr($_SESSION['_shipment_create_tokens'] ?? []);
    $createTokens[$createToken] = time();
    if (count($createTokens) > 20) {
        $createTokens = array_slice($createTokens, -20, null, true);
    }
    $_SESSION['_shipment_create_tokens'] = $createTokens;
}
// 2.5.0: the customer is compared with the saved customers and checked online in the background while the form is
// filled in (api-customer-match / api-customer-verify); there is no review screen on save any more.
unset($_SESSION['new_customer_verification']);
// 2.8.0: a shipment received through the API ("Incoming orders") opens here prefilled; printing it links the order
$inboundId = 0;
if ($edit === '') {
    $inboundId = to_int($_POST['inbound_id'] ?? $_GET['inbound'] ?? 0);
    $inboundRow = $inboundId > 0 ? api_inbound_open($inboundId) : null;
    if ($inboundRow === null) {
        $inboundId = 0;
    } elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        $values = array_merge($values, api_inbound_form_values($inboundRow));
    }
}
// 2.9.0: "Duplicate" (?duplicate=SH) and shipment templates (?template=ID) prefill the consignee, cargo and carrier
$prefillNotice = '';
if ($edit === '' && $inboundId === 0 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $duplicateSh = trim(to_str($_GET['duplicate'] ?? ''));
    $duplicateSource = $duplicateSh !== '' ? get_shipment($duplicateSh) : null;
    $template = shipment_template_get(to_int($_GET['template'] ?? 0));
    if ($duplicateSource) {
        $values = array_merge($values, shipment_copy_values($duplicateSource));
        $prefillNotice = t('duplicate_notice', ['sh' => to_str($duplicateSource['sh'])]);
    } elseif ($template !== null) {
        $values = array_merge($values, $template['values']);
        $prefillNotice = t('template_notice', ['name' => $template['name']]);
    }
}
