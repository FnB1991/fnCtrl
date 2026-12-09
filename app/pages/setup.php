<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/setup.php) and the page (app/views/setup.php)
/*
 * first-access wizard. Shown to admins while setting setup_wizard_pending=1 (set by the installer).
 * Four steps: 1 sender (box 1 and label header), 2 reference format (v1.4.0-pl4), 3 place of issue (box 21) + CMR
 * printer, 4 label printer.
 * Skipping is allowed: the New CMR warnings stay until sender and place of issue are filled in.
 * Existing installations never had the setting, so they never see the wizard.
 */
$u = require_perm('admin.settings');
$step = max(1, min(4, to_int($_GET['step'] ?? 1)));
$refState = null;
$finish = static function (string $how): void {
    save_setting('setup_wizard_pending', '0');
    add_history(null, 'Setup wizard ' . $how, null, null, null, 'First-access wizard', 'web');
};
