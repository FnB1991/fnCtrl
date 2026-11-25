# Changelog

## 1.8.0

### Appearance
- Added a dark mode: a Light / Dark / Automatic (follow device) control under Settings → Appearance. The CSS theme
  itself (125 colour tokens, `:root[data-theme="dark"]`) already existed, tested, since 1.7.0 but had no way to be
  turned on; this wires it up with a small CSS-policy-compliant external script (`assets/theme-init.js`) that sets
  the theme before first paint to avoid a flash of the wrong theme. The choice is saved per-browser (localStorage),
  not per-account — no database change; see `docs/SPEC.md` §12 for the fuller per-user/5-palette plan this is a
  first step toward.
- Applied to every page that renders its own `<head>`: the main app shell, the login page, and the privacy page.

### Documentation
- Corrected the version header in `release/production/SECURITY.md` (was still 1.7.1) and rewrote `README.md` to
  remove references to deleted files and describe the workflow actually in use.

### Shipments
- Fixed a double-submission gap on the main "new shipment" form: a double-click, a browser "resend form" after a
  dropped connection, or a repeated request made with no JavaScript could create two shipments from what the user
  experienced as a single submission. The form now carries a one-time, session-bound token; the server claims and
  records it in the **same database transaction** as the shipment write itself (new `shipment_create_attempts`
  table, migration `023_shipment_create_attempts.sql`), so a resubmission of the same attempt replays the original
  result rather than writing a second shipment. No change to SH numbering, reference modes, or any existing
  validation rule. Not a security fix.

## 1.7.3

### Loading
- Fixed a layout-spacing bug in the Camada 1 batch-select checkbox: the checkbox and its "x/y scanned" hint had no
  gap between them and could visually crowd or overlap on narrow/mobile widths.

### Admin / What's new
- The in-app "What's new" page (`app/data/changelog.php`) had not been updated since 1.3.0 even though VERSION
  reached 1.7.2. Added entries for 1.7.1 and 1.7.2.

## 1.7.2

### References
- The customer-reference format wizard now accepts a reference whose counter embeds a single letter (e.g.
  `3D0035`), not only a plain digit counter — previously three otherwise-consistent examples were rejected as
  inconsistent if only one of them had this shape.

### Loading
- Fixed a layout shift in the Camada 1 batch-action bar: selecting the first shipment row no longer moves the rows
  below it.
- Corrected the loading-scan manual-entry placeholder example.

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
