<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/references.php) and the page (app/views/references.php)
/* "Reference format" page (admins). Same form as the first-access wizard step. */
$u = require_perm('admin.settings');
$refState = ref_setup_state_from_config();
