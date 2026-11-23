# Changelog

## 1.7.0

First consolidated release. It replaces the per-patch history (1.0.x to 1.6.1). The full history stays in git; no
earlier version notes are shipped.

### Updates
- Update packages are format 2. Each package declares, in `base`, the SHA-256 that every file it replaces or deletes
  must have in the installation. The server refuses the package, before any change, when an installed file differs or
  when a new file already exists locally. The `VERSION` file is no longer the only check.
- The release builder `bin/fncontrol-build-update.php` creates the package from two clean trees (the base release and
  the new release). It declares the base hashes itself, lists new migrations and never includes `storage/`, `config.php`
  or `.git/`.
- An update is checked before the update lock is taken and before any file is touched.

### Database
- Migrations run under a named lock (`fncontrol_migrations`), so two runs cannot overlap.
- Migration SQL is split by one shared splitter; statements that the runner cannot apply safely are rejected.

### Security and operation
- Security headers are sent on every response: `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin`.
- PHP errors are not shown to visitors; they go to the log.
- The installer checks the `zip` and `fileinfo` PHP extensions.

### Upgrade
- Upgrade only from the exact release tree the package declares. A package built for another base is refused. See
  `release/production/UPGRADE.md`.
