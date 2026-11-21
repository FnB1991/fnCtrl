# fnControl 1.1.2-pl2 (hotfix)

**Requires:** 1.1.2-pl1 · **Migrations:** none

## Fix
Integrity view (`app/views/integrity.php`): the baseline reader accepted only `app|public|lang` paths, while 1.1.2 added `bin/` to both the baseline generator and the live scan. As a result `bin/fncontrol-2fa-reset.php` was permanently shown as **Extra**. The reader now also accepts `bin/`.

No other code, schema or translation changes.
