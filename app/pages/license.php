<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/license.php) and the page (app/views/license.php)
/*
 * Licence page (admins). installation code, current licence, install a licence file.
 * online check. aligned layout, coloured states, customer/supplier details sent by fnAdmin.
 */
$u = require_perm('admin.settings');
if (($u['role'] ?? '') !== 'admin') {
    http_response_code(403);
    page_header(t('forbidden'));
    echo '<div class="alert error">' . h(t('permission_denied')) . '</div>';
    page_footer();
    exit;
}
