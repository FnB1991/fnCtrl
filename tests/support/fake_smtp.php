<?php

declare(strict_types=1);
/*
 * tests only: a one-connection SMTP server on 127.0.0.1 for tests/v280_mail_test.php. Prints the port, answers one
 * session (EHLO with AUTH LOGIN, no STARTTLS) and writes everything the client sent to the log file in argv[1].
 * argv[2] = "reject-rcpt" answers 550 to RCPT TO; "starttls" (2.11.0, tests/v2110_mail_auth_test.php) also offers
 * STARTTLS with the certificate and key in argv[3] (PEM, both in one file) and logs "--TLS--" once encrypted; "slow"
 * waits 2 seconds before its greeting.
 */
$log = (string)($argv[1] ?? '');
$mode = (string)($argv[2] ?? '');
$cert = (string)($argv[3] ?? '');
$srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$srv) {
    exit(1);
}
echo explode(':', (string)stream_socket_get_name($srv, false))[1] . "\n";
fflush(STDOUT);
$c = @stream_socket_accept($srv, 10);
if (!$c) {
    exit(1);
}
$seen = '';
$say = static function (string $line) use ($c): void {
    fwrite($c, $line . "\r\n");
};
if ($mode === 'slow') {
    sleep(2); // a slow mail server (2.11.0, tests/v2110_security_mariadb_test.php)
}
$say('220 fake.test ESMTP');
$inData = false;
$authStep = 0;
while (($line = fgets($c)) !== false) {
    $seen .= $line;
    if ($inData) {
        if ($line === ".\r\n") {
            $inData = false;
            $say('250 queued');
        }
        continue;
    }
    if ($authStep === 1) {
        $authStep = 2;
        $say('334 UGFzc3dvcmQ6');
        continue;
    }
    if ($authStep === 2) {
        $authStep = 0;
        $say('235 ok');
        continue;
    }
    $cmd = strtoupper(substr(trim($line), 0, 4));
    if ($cmd === 'EHLO') {
        $say('250-fake.test');
        if ($mode === 'starttls' && !str_contains($seen, '--TLS--')) {
            $say('250-STARTTLS');
        }
        $say('250 AUTH LOGIN');
    } elseif ($cmd === 'STAR' && $mode === 'starttls') {
        $say('220 go ahead');
        stream_context_set_option($c, 'ssl', 'local_cert', $cert);
        if (!stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
            break;
        }
        $seen .= "--TLS--\r\n";
    } elseif ($cmd === 'AUTH') {
        $authStep = 1;
        $say('334 VXNlcm5hbWU6');
    } elseif ($cmd === 'MAIL') {
        $say('250 ok');
    } elseif ($cmd === 'RCPT') {
        $say($mode === 'reject-rcpt' ? '550 no such user' : '250 ok');
    } elseif ($cmd === 'DATA') {
        $inData = true;
        $say('354 go ahead');
    } elseif ($cmd === 'QUIT') {
        $say('221 bye');
        break;
    } else {
        $say('500 what');
    }
}
file_put_contents($log, $seen);
