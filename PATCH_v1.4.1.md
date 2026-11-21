# fnControl 1.4.1

Requires 1.4.0-pl6. From this version on, releases are versions (1.4.1, 1.5.0, …) instead of a patch level per small change. This is the first package that must be signed with fnAdmin (`fnadmin-sign-update.php`).

## Fix: running the tests on a live installation deleted the 2FA key
- `tests/totp_crypto_test.php` and `tests/totp_login_flow_test.php` deleted `storage/secrets/totp.key` of the installation they ran in. Running `composer test` on a server therefore broke everyone's 2FA (the key was gone; 1.4.0-pl6 correctly refused to make a new one silently).
- `totp_secret_key_path()` honours `FN_TEST_TOTP_KEY_PATH` on the command line only; both tests now use a temporary key and refuse to run on a non-temporary path. The web always uses the installation's own key.
- `bin/run-tests.php` snapshots `storage/secrets` before the suite; anything a test removed or changed is put back and reported as a failure.
- New `tests/v141_tests_keep_secrets_test.php`: no test may use the real key or write into the real `storage/`.

## After installing
If 2FA was set up again after the key was lost, nothing else is needed. Run `composer test` again only after this version is installed.
