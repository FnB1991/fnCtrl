<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/system-update.php) and the page (app/views/system-update.php)
$u = require_perm('admin.updates');
update_dirs();
update_cleanup_incoming();
$error = '';
$plan = $_SESSION['update_plan'] ?? null;
