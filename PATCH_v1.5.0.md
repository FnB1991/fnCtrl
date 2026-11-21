# fnControl 1.5.0 — online licence check

Requires 1.4.1. Must be signed in fnAdmin (Updates → Sign a release) before installing.

## Added
- Online licence check against fnAdmin (https://licence.fnsolutions.online/api/check.php):
  - every 30 seconds while someone is using fnControl, and every minute from cron (bin/fncontrol-license-check.php);
  - the answer is signed with the licence key (L1), carries our nonce, licence number and installation hash, and must be
    no older than 10 minutes; forged or replayed answers are ignored.
- Revoked, suspended or unregistered licence: fnControl is blocked completely (admins can still open Admin → Licence).
- Renewal or upgrade in fnAdmin (more users, modules, new validity): the new licence is installed automatically.
- No valid contact with fnAdmin for 3 days: warning for admins. For 7 days: blocked until fnAdmin answers again.
- Admin → Licence: "Online check" section (last answer, last confirmation, last problem) and a "Check now" button.
- fnAdmin sees per installation the last contact, the fnControl version and the number of active users.

## Required cron (as the site user, every minute)
  * * * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-license-check.php >/dev/null 2>&1

## Before installing
The licence installed in fnControl must exist and be active in fnAdmin 1.3, otherwise the installation is blocked within
a minute ("not registered").
