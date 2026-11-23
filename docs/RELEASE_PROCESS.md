# Release process

Every change that reaches a server goes through this process. Nothing is edited on a production server by hand.

## Rules

1. `VERSION` describes the code. A release commit has the exact version in `VERSION`, and the changelog entry for it.
2. A package is built only from two clean trees: the base release commit and the new release commit (`git archive`
   or a fresh checkout). Never from a working copy with local changes, never from a server.
3. The server verifies the installed files against the package's `base` hashes before it changes anything.
   Installations that do not match the base are refused. Fix the installation first; do not bypass the check.
4. Packages are signed with the author key kept outside the repository. Unsigned packages are not released.
5. A package is tested on staging (MariaDB 11.8) from a copy of production, including a rollback, before production.

## Steps

1. Work on a feature branch. Run `php bin/run-tests.php` (lint and every test) until it passes.
2. Merge to `main` only after review. Tag the commit `vX.Y.Z`.
3. Export the base and the release trees:

   ```
   git archive --format=tar --prefix=base/ <previous-tag> | tar -x -C /tmp/fnrel
   git archive --format=tar --prefix=release/ <tag> | tar -x -C /tmp/fnrel
   ```

4. Build the package:

   ```
   php bin/fncontrol-build-update.php /tmp/fnrel/base /tmp/fnrel/release /tmp/fnControl-<version>.zip
   ```

5. Sign it on the author machine:

   ```
   php bin/fncontrol-update-sign.php sign /tmp/fnControl-<version>.zip <secret-key-file>
   php bin/fncontrol-update-sign.php verify /tmp/fnControl-<version>.zip <public-key-base64>
   ```

6. Install on staging from a copy of production, check the result, and test rollback.
7. Install on production through the update panel, with a database and file backup taken first.

## Release-branch housekeeping

- Keep one changelog entry per release, not per patch. Previous history is in git.
- Do not add per-patch documents to the repository.
- Remove files that no code or test reads; if a test reads a document, change the test.
