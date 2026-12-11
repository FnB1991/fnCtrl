# fnCtrl production-readiness audit — 2.12.0 (commit 1382fd72c8dfc311bce74d32a9eb91291c5484f5)

Read-only audit, 2026-12-10. Nothing was fixed. Start with `11-veredito.md`.

| File | Item |
|---|---|
| 00-base.txt | 1 Base: commit, clean tree, package equivalence, runtime, extensions, dev vs prod config, debug flags |
| 02a..02f | 2 Tools: composer audit, npm audit, PHPStan max, semgrep, gitleaks, dangerous-function grep |
| 03-autz.md | 3 Authorization matrix (routes x roles), IDOR, API token isolation |
| 04-sessao.md | 4 Session |
| 05-entrada.md | 5 Input/output: SQL, XSS, upload, path traversal, SSRF, CSRF |
| 06-exposicao.md | 6 Secrets and exposure |
| 07-erro.md | 7 Errors and logging, DB failure mid-write |
| 08-deploy.md | 8 Data and deploy: migrations, backup/restore, rollback |
| 09-deps.md | 9 Dependencies (EOL/CVE) |
| 10-refutacao.md | 10 Refutation of every OK |
| 11-veredito.md | 11 Verdict, blockers, NOT covered |
| evidence/ | raw command output and the probe scripts used (API tokens redacted) |
