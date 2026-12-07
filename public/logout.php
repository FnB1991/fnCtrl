<?php

declare(strict_types=1);
require dirname(__DIR__).'/app/core/bootstrap.php';
require_post();
csrf_check();
logout_user();
