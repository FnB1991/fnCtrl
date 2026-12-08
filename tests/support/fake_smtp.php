<?php

declare(strict_types=1);
/*
 * tests only: a one-connection SMTP server on 127.0.0.1 for tests/v280_mail_test.php. Prints the port, answers one
 * session (EHLO with AUTH LOGIN, no STARTTLS) and writes everything the client sent to the log file in argv[1].
 * argv[2] = "reject-rcpt" answers 550 to RCPT TO.
 */
$log = (string)($argv[1] ?? '');
$mode = (string)($argv[2] ?? '');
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
        $say('250 AUTH LOGIN');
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
