<?php

declare(strict_types=1);
/*
 * Copy this file to config.php in the project root only after installation.
 * The web installer writes config.php automatically outside public/.
 */
return [
    // false = report only (Content-Security-Policy-Report-Only); use only for diagnosis
    'csp_enforce' => true,
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'cmr_web',
        'user' => 'cmr_user',
        'pass' => 'CHANGE_ME',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'timezone' => 'Europe/Amsterdam',
        'base_url' => '',
        'installed' => true,
        'app_secret' => 'GENERATE_A_RANDOM_64_CHARACTER_SECRET',
        // 'debug' => false, // v1.6.1: true only while diagnosing a problem: PHP errors would then appear in the page.
        // 'admin_2fa_fail_open' => false, // v2.2.3: emergency only. true lets admins sign in with the password alone while
        //                                 // this server cannot read its 2FA keys (sodium / storage/secrets). Remove it again.
    ],
    // Optional (v1.2.7-pl22): require signed update packages. Create the key pair on your own computer with
    // php bin/fncontrol-update-sign.php keygen <secret-key-file>, then paste the printed public key here.
    // 'updates' => ['public_key' => 'BASE64_ED25519_PUBLIC_KEY'],
    // Optional (2.13.1): without a licence, fnCtrl registers this installation with the supplier every minute
    // (company name and first admin's e-mail). false switches that off, for staging, demo or offline installations;
    // a licence must then be pasted on the Licence page.
    // 'license' => ['register' => false],
];
