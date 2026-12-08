<?php

declare(strict_types=1);

// ARC-02: POST handling for the 'references' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/references.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/references.php in the same scope.
csrf_check();
try {
    $res = ref_setup_handle_post($_POST);
    if ($res['saved']) {
        flash('ok', t('ref_saved'));
        redirect(app_url('settings') . '#references');
    }
    $refState = $res['state'];
} catch (Throwable $e) {
    flash('error', user_error_message($e, 'references'));
    redirect(app_url('references'));
}
