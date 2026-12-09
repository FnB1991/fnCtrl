<?php

declare(strict_types=1);

/**
 * Set up by app/pages/new.php (shared request setup, same scope):
 * @var string $edit
 * @var bool $partial
 * @var array<mixed> $values
 * @var int $inboundId
 */

// ARC-02: POST handling for the 'new' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/new.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/new.php in the same scope.
csrf_check();
/* the verified date and source are set only by the server (below), never taken from the request */
unset($_POST['customer_verified_at'],$_POST['customer_verified_source']);
if (!empty($_POST['customer_verify_check'])) {
    $candidate = customer_snapshot($_POST);
    $existingCustomer = find_matching_customer($candidate);
    if ($existingCustomer === null && customer_online_verification_enabled()) {
        // the save never calls the online services: it only reads the stored result of the background check.
        // A suggestion the operator did not take is not forced on them (saved as typed, not verified).
        $verification = customer_verify_cache_get(['company' => $_POST['company'] ?? '','street' => $_POST['street'] ?? '','postcode_city' => $_POST['postcode_city'] ?? '','country' => $_POST['country'] ?? '','country_iso' => country_iso(to_str($_POST['country'] ?? '')),'vat_number' => $_POST['customer_vat_number'] ?? '']) ?? ['available' => false];
        if (!empty($verification['differences'])) {
            $verification = ['available' => true,'verified_at' => null,'source' => 'manual'];
        }
        $_POST['customer_verified_at'] = $verification['verified_at'] ?? '';
        $_POST['customer_verified_source'] = to_str($verification['source'] ?? (!empty($verification['available']) ? implode('+', to_str_list($verification['sources'] ?? [])) : ''));
    }
}
try {
    // 2026-11-25 (revised after the post-implementation audit, fixes C-1 and M-1): the double-
    // submission guard (scoped to $edit==='' only; the correction path is unchanged) is now applied
    // by passing the token straight into save_shipment(), which claims/replays it INSIDE its own
    // transaction -- see shipment_claim_attempt_in_transaction() in app/core/shipments.php for why
    // that closes the gap a separate, outside claim could not.
    // Session binding (M-1): a token is only honoured here if it is one THIS session actually issued
    // (tracked in $_SESSION['_shipment_create_tokens'] -- see its population below, mirroring how
    // csrf_token() keeps its own token server-side rather than trusting whatever the client posts).
    // A token that does not belong to this session (forged, stolen, or replayed from someone else's
    // page) is treated the same as a missing one: save_shipment() simply runs with no idempotency
    // token for that single submission, rather than ever acting on another session's attempt row.
    //
    // 2026-11-25 (critical idempotency race remediation, post-c334de5): PREVIOUSLY this line removed
    // the token from $_SESSION the instant it was used, on the theory that "consumed" tokens should
    // force any resubmission to mint a fresh one. That was the actual root cause of the staging
    // concurrency failure (two simultaneous same-token submissions produced two real shipments,
    // NL2611M0002/NL2611M0003, while shipment_create_attempts recorded only one row): PHP's default
    // session handler serializes requests sharing a session (an exclusive file lock held for the
    // request's duration), so the two requests do not race on $_SESSION at all -- they run strictly
    // one after another. The FIRST request to run reached this line, unset() its own token, and
    // released the session lock; by the time the SECOND request (carrying the identical token) ran
    // the check above, the token had already been removed, so $sessionToken came back null and
    // save_shipment() was called with NO token -- which shipment_claim_attempt_in_transaction()
    // treats exactly like a missing/malformed token (deliberately, for callers that never send one)
    // and lets through unconditionally, bypassing the DB-level idempotency guard entirely.
    // The token is therefore no longer removed from the session after use. Session membership here
    // only proves PROVENANCE (this token was actually issued to this session, so csrf_check() plus
    // this check together reject a forged or foreign-session token); it is not what makes creation
    // idempotent. Idempotency itself is enforced exactly once, atomically, by the UNIQUE KEY on
    // shipment_create_attempts.token inside save_shipment()'s own GET_LOCK()+transaction -- so a
    // second same-session submission carrying the same (still-registered) token now correctly
    // replays the first result instead of creating a second shipment, whether the two requests are
    // truly concurrent or simply a user resubmitting after success.
    // 2.8.0: inbound_id (an incoming API order opened in this form) was checked by app/pages/new.php
    $_POST['inbound_id'] = $inboundId;
    $postedToken = to_str($_POST['create_token'] ?? '');
    $sessionToken = ($edit === '' && isset(to_arr($_SESSION['_shipment_create_tokens'] ?? null)[$postedToken])) ? $postedToken : null;
    $sh = save_shipment($_POST, $edit !== '' ? $edit : null, $sessionToken);
    if (!empty($GLOBALS['FN_LAST_CUSTOMER_CREATED'])) {
        flash('ok', t('customer_auto_saved', ['company' => to_str($_POST['company'] ?? '')]));
    } elseif (customer_online_verification_enabled() && empty($_POST['customer_verified_source']) && find_matching_customer(customer_snapshot($_POST)) === null) {
        flash('warn', !empty(to_arr($verification ?? null)['message']) ? to_str(to_arr($verification ?? null)['message']) : t('customer_verify_unavailable'));
    }
    // a planned-transport-only correction keeps the revision and CMR date, so it is not sent to printing
    $plannedOnly = ($GLOBALS['FN_LAST_CORRECTION_KIND'] ?? '') === 'planned';
    $savedMessage = $plannedOnly ? t('planned_transport_saved') : t('shipment_saved');
    if ($partial) {
        flash('ok', $savedMessage);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true,'message' => $savedMessage]);
        exit;
    }
    if ($plannedOnly) {
        flash('ok', $savedMessage);
        redirect(app_url('detail', ['sh' => $sh]));
    }
    if (!can('shipments.print')) {
        flash('ok', t('shipment_saved'));
        redirect(app_url('shipments'));
    }$action = to_str($_POST['submit_action'] ?? 'both');
    $only = $action === 'cmr' ? 'cmr' : ($action === 'labels' ? 'labels' : '');
    redirect(app_url('print-docs', ['sh' => $sh,'only' => $only,'first' => 1,'auto' => 1]));
} catch (Throwable $e) {
    if ($e instanceof ShipmentValidationException) {
        // 2.11.x UI-11: the view lists every message and marks each field; no run-on paragraph in a flash message
        $formErrors = ['messages' => $e->messages, 'fields' => $e->fields];
        if ($partial) {
            http_response_code(422);
        }
    } elseif ($partial) {
        http_response_code(422);
        $partialError = user_error_message($e, 'new-cmr');
    } else {
        flash('error', user_error_message($e, 'new-cmr'));
    }$values = array_merge($values, $_POST);
    $values['refs'] = [];
    for ($i = 1;$i <= 10;$i++) {
        $cv = trim(to_str(to_arr($_POST['crn'] ?? null)[$i] ?? ''));
        $pv = trim(to_str(to_arr($_POST['po'] ?? null)[$i] ?? ''));
        if ($cv !== '' || $pv !== '') {
            $values['refs'][] = ['crn_display' => $cv,'ref_value' => $cv,'po' => $pv];
        }
    }
}
