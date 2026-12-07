<?php

declare(strict_types=1);
// F-09: password_problem() must still enforce length/composition, and now also reject a short list of
// extremely common weak passwords (with basic separator/leet folding) that would otherwise pass those rules.
require dirname(__DIR__) . '/app/core/helpers.php';

$cases = [
    ['short1a', 'password_too_short'],
    ['alllettersnodigits', 'password_letters_numbers'],
    ['1234567890', 'password_letters_numbers'],
    ['Password123', 'password_too_common'],
    ['password123', 'password_too_common'],
    ['P@ssw0rd_123', 'password_too_common'],   // leet/separator-folded match
    ['Welcome123', 'password_too_common'],
    ['Admin1234', 'password_too_short'], // only 9 characters -> fails the length rule before the weak-list check even runs
    ['Xk9#mPz2@vL7qR', null],
    ['MyStrongPhrase1', null],
];
$fail = 0;
foreach ($cases as [$pw, $expected]) {
    $got = password_problem($pw);
    if ($got !== $expected) {
        echo "FAIL password_problem(" . var_export($pw, true) . "): expected " . var_export($expected, true) . ", got " . var_export($got, true) . "\n";
        $fail++;
    }
}
// A strong, non-listed password must pass cleanly.
if (password_problem('Xk9#mPz2@vL7qR') !== null) {
    echo "FAIL: a strong password was rejected\n";
    $fail++;
}

echo $fail === 0 ? "RESULT: ALL OK\n" : "RESULT: FAILED ($fail)\n";
exit($fail === 0 ? 0 : 1);
