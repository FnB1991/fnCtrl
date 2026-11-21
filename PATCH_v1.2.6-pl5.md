# fnControl v1.2.6-pl5

**Requires:** `1.2.6-pl4`  
**Type:** incremental patch, item 7 only  
**Database migrations:** none

## Scope

This patch implements the protected-account item only. It does not change shipment, CMR/PDF, label, customer-verification, or shipment-snapshot behavior.

## Protected account configuration

- The protected login list is stored in the existing `settings` table under `protected_user_logins` as a normalized JSON array of lowercase logins.
- The setting is not rendered in the Settings page and is not part of its POST allowlist. A forged `protected_user_logins` POST value is ignored.
- Protection is keyed by login, case-insensitively. If the protected user changes their own login, the list is updated in the same database transaction so protection remains attached to that account.

## CLI

Run from the application root:

```sh
php bin/fncontrol-protect-user.php --list
php bin/fncontrol-protect-user.php <login>
php bin/fncontrol-protect-user.php --remove <login>
```

- `--list` prints the protected logins.
- `<login>` adds an existing, non-deleted account to the protected list.
- `--remove <login>` removes protection.
- Add/remove operations update the setting transactionally and create `Protected user added` / `Protected user removed` History events with source `cli`.
- Invalid syntax exits 2; an unknown account on add exits 3; a database/update failure exits 4.

## Server-side enforcement

Every target-account mutation route in `app/views/users.php` checks the target login against the protected list before writing:

- profile/data, login, role and active status (`edit_user`);
- individual permissions and restore defaults;
- temporary password generation;
- deletion.

A different actor, including another Admin, receives a server-side rejection. This is not dependent on disabled controls or browser behavior. The protected user may still manage their own account. Direct requests to the user dialog are also rejected for other actors.

## Interface

- Protected accounts display a lock indicator.
- Edit/delete controls are disabled for other users viewing a protected account.
- The dialog endpoint also returns HTTP 403 if requested directly by another user.

## Tests

- Direct POST guard tests cover edit/data, role/status, individual permissions, restore permissions, temporary password and delete actions.
- Tests verify self-management remains permitted, dialog access is denied, CLI operations and History logging are present, and Settings does not accept the protected list from POST.
- PHP lint and the existing regression suite are run for this patch.

## Package contract

- `version`: `1.2.6-pl5`
- `requires`: `1.2.6-pl4`
- `migrations`: `[]`
- `delete`: `[]`
- Manifest SHA-256 entries cover every payload file. No `config.php`, `storage/`, `install.lock`, or installer files are included.
