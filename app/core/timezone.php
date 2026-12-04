<?php
declare(strict_types=1);
/** 2.3.0 (V2): the operating timezone (config app.timezone, applied in bootstrap; Europe/Amsterdam when missing). */
function app_timezone(): DateTimeZone { static $z = null; $n = date_default_timezone_get(); if (!$z || $z->getName() !== $n) { $z = new DateTimeZone($n); } return $z; }
