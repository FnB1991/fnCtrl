<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/customers-review.php) and the page (app/views/customers-review.php)
$u = require_perm('customers.view');
if (!is_admin_role_user($u) || ($u['role'] ?? '') !== 'admin') {
    http_response_code(403);
    /* admins only */page_header(t('customer_review_title'));
    echo '<div class="alert error">'.h(t('permission_denied')).'</div>';
    page_footer();
    exit; // ARC-02: ends the request (a return would only leave this setup file and the action/view would still run)
}
