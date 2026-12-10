# fnCtrl — customer documentation

This folder is the documentation pack for companies that install and run fnCtrl themselves. It applies to the
release in the `VERSION` file. Every document is written for a technical administrator (installation, upgrade,
backup) or for the people who use fnCtrl every day (operator guide).

## Where to start

| You want to … | Read |
|---|---|
| Understand what you need before you buy or install | `FNCTRL_INSTALLATION_GUIDE.md` § 1–3 |
| Install fnCtrl on a new server | `FNCTRL_INSTALLATION_GUIDE.md`, with the exact commands in `INSTALL.md` |
| Make the new installation ready for daily work | `FNCTRL_FIRST_RUN_CHECKLIST.md` |
| Run the system: users, roles, settings, licence, API, monitoring | `FNCTRL_ADMINISTRATOR_GUIDE.md` |
| Train warehouse and office staff | `FNCTRL_OPERATOR_GUIDE.md` |
| Set up, check and restore backups | `FNCTRL_BACKUP_RESTORE_GUIDE.md` |
| Install an update or go back to the previous version | `FNCTRL_UPGRADE_AND_ROLLBACK_GUIDE.md`, with the per-release notes in `UPGRADE.md` and `ROLLBACK.md` |
| Check the security controls and what you must configure | `SECURITY.md` |
| Connect another system (REST API, webhooks) | `docs/API.md` |
| Configure Nginx | `nginx-example.conf` |

## Reference documents

| Document | Content |
|---|---|
| `INSTALL.md` | Step-by-step installation commands, permissions, cron jobs, exit codes, troubleshooting. |
| `UPGRADE.md` | What changes in every release and what to check after each upgrade. |
| `ROLLBACK.md` | How to roll back each release, the database schema notes and the last-resort database restore. |
| `SECURITY.md` | Security controls in the code, owner configuration checklist, secrets, known risks. |
| `CHANGELOG.md` (repository root) | Full change history. |
| `docs/SPEC.md` | Functional specification: roles and permissions, shipment lifecycle, documents, licence, operations. |

## Languages

The application is available in English, Portuguese and Dutch (chosen per user). CMR documents and pallet labels
are always in English, because they are international transport documents. This documentation is in English.

## Support

Report problems to your fnCtrl supplier (the support contact is shown on the Licence page). Include the fnCtrl
version (footer of every page or the `VERSION` file), what you did, what you saw, and the time it happened. Never
send real customer data, passwords, `config.php`, backups or key files with a support request.
