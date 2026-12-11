# 09 — Dependencies (EOL / CVE)

Evidence: `evidence/09-deps.txt`, `02a-composer-audit.txt`, `02b-npm-audit.txt`. Sources for support dates: php.net
supported-versions page and endoflife.date/mariadb, both read on 2026-12-10 (URLs at the end).

## 9.1 Runtime

| Component | Where | Version | Support status (2026-12-10) | Status |
|---|---|---|---|---|
| PHP | production (project notes) | 8.5 | active support until 31 Dec 2027, security until 31 Dec 2029 | version NOT VERIFIED on prod |
| PHP | minimum (`composer.json` `"php": ">=8.3"`), harness | 8.3.6 (Ubuntu 8.3.6-0ubuntu0.24.04.14) | active support ended 31 Dec 2025; **security-only until 31 Dec 2027** | VERIFIED (harness) |
| PHP | CI matrix | 8.3, 8.5 (`.github/workflows/*.yml:20`) | PHP 8.4 is not in CI | VERIFIED |
| MariaDB | harness | 10.11.14 (Ubuntu package) | LTS, community EOL 16 Feb 2028; upstream latest 10.11.20 (Ubuntu backports fixes into its own versioning) | VERIFIED (harness) |
| MariaDB | CI | 11.8 (`image: mariadb:11.8`) | LTS, community EOL 04 Jun 2028 | VERIFIED |
| MariaDB | production | unknown | — | **NOT VERIFIED** (project notes: "check prod MariaDB version" still open since 2026-12-08) |
| nginx | harness | 1.24.0-2ubuntu7.21 | Ubuntu 24.04 LTS package, patched by Ubuntu | VERIFIED (harness) |
| Web server / proxy | production | CloudPanel nginx + Cloudflare | — | NOT VERIFIED |
| PHP extensions required | `composer.json` | pdo, mbstring, sodium (+ curl, zip, gd/fileinfo per `00-base.txt`) | — | VERIFIED (harness) |

No runtime component in the tested/declared set is end-of-life today. **DEPS-01 LOW**: PHP 8.3 is security-only and
reaches EOL on 31 Dec 2027; installs on 8.3 must plan the move (8.5 already in CI).

## 9.2 Application dependencies

| Component | Version | Type | Finding | Status |
|---|---|---|---|---|
| Composer runtime deps | none | — | `require` holds only PHP + extensions; no `composer.lock` committed → `composer audit` "No packages". Nothing third-party is installed by Composer at runtime. | VERIFIED (`02a`) |
| phpstan/phpstan 2.3.7, friendsofphp/php-cs-fixer 3.95.33 | dev only | not shipped (`git archive` / full ZIP contain no `vendor/`, `00-base.txt`) | `composer audit` with a generated lock: no advisories. | VERIFIED (`02a`) |
| npm | none | — | no `package.json`. | VERIFIED (`02b`) |
| FPDF (bundled) | 1.9, dated 2026-05-31 (`app/Lib/FPDF/fpdf.php:5-6`) | runtime | CVE-2025-65875 (AddFont code execution, CVSS 8.8) is listed for "1.86 and earlier"; 1.9 is newer and loads `.json` font definitions via `_loadfont` (`fpdf.php:443-462`) and rejects `/` or `\` in the file name (`:455-456`). The app never calls `AddFont` outside the library (grep: none). → not exploitable here. | VERIFIED (code) |
| PHP QR Code (bundled) | 1.1.4 build 2010100721 (`app/Lib/QR/VERSION`) | runtime | **DEPS-02 LOW**: unmaintained since 2010. Used only to encode app-generated strings (POD links, labels); file cache dir `app/Lib/QR/cache/`. semgrep flagged `rand()` in `qrmask.php` (mask choice, not security). No CVE lookup possible (see 9.3). | VERIFIED (code) / CVE NOT VERIFIED |
| jsQR (bundled JS) | 1.4.0 | runtime (browser scanner) | **DEPS-03 LOW**: last upstream release 1.4.0 (2021). Decodes camera frames client-side only. CVE lookup NOT VERIFIED. | NOT VERIFIED (CVE) |
| Inter font | "not recorded" (`third_party.json`) | static asset | version not recorded; fonts carry no executable code. INFO. | VERIFIED |
| Integrity of bundled files | — | — | `php bin/fncontrol-third-party.php` → "All bundled files match third_party.json". | VERIFIED |

## 9.3 Limits of this item

- Automated vulnerability lookups (`api.osv.dev`) were **blocked** by the audit environment network policy (HTTP 403),
  so CVE status of PHP QR Code 1.1.4 and jsQR 1.4.0 rests only on the absence of known advisories found by web search,
  not on a database query. NOT VERIFIED.
- Production PHP / MariaDB / nginx exact builds and their patch level: NOT VERIFIED.
- semgrep registry rulesets (p/php, p/owasp) were unreachable (403); only repo rules + custom rules were run (`02d`).

## Sources
- https://www.php.net/supported-versions.php
- https://www.endoflife.date/mariadb
- https://osv.dev/vulnerability/CVE-2025-65875

Every "OK" above is challenged in `10-refutacao.md` (section 9).
