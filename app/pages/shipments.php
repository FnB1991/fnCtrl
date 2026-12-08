<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/shipments.php) and the page (app/views/shipments.php)
$u = require_perm('shipments.view');
