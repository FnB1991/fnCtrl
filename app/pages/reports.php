<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/reports.php) and the page (app/views/reports.php)
// v1.9.0 phase 2: fnCtrl Analytics. The route itself is already gated twice before this file ever loads
// (public/index.php checks license_feature('analytics') and require_perm('reports.view')), and can()
// checks the licence again independently of role/permission -- so by the time execution reaches this
// line, access is already confirmed both by permission and by licence, for every entry point including a
// direct URL hit. require_perm() below is defense-in-depth, not the only gate.
$u = require_perm('reports.view');
