<?php

declare(strict_types=1);

/**
 * Set up by app/pages/reports.php (shared request setup, same scope):
 * @var array<mixed> $u
 */

// ARC-02: POST handling for the 'reports' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/reports.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/reports.php in the same scope.
csrf_check();
$action = to_str($_POST['action'] ?? '');
try {
    if ($action === 'save_filter') {
        require_perm('reports.view');
        $raw = $_POST['filters'] ?? [];
        if (!is_array($raw)) {
            throw new RuntimeException(t('err_report_filter_name'));
        }
        report_saved_filter_save(to_int($u['id']), to_str($_POST['filter_name'] ?? ''), report_filters_normalize($raw));
        flash('ok', t('report_filter_saved'));
    } elseif ($action === 'delete_filter') {
        require_perm('reports.view');
        report_saved_filter_delete(to_int($u['id']), to_int($_POST['filter_id'] ?? 0));
        flash('ok', t('report_filter_deleted'));
    } else {
        throw new RuntimeException(t('err_invalid_action'));
    }
} catch (Throwable $e) {
    flash('error', user_error_message($e, 'reports'));
}
redirect(app_url('reports'));
