# Changelog — fnControl 1.2.6-pl5

- New protected-account feature managed exclusively through the CLI.
- Server-side guard prevents other users, including Admins, from changing protected account data, role, status, permissions, temporary password or deleting it.
- Users page displays a lock and disables controls for protected accounts.
- Protection follows the account if its owner changes their own login.
- All add/remove changes are recorded in History.
- No database migration. No CMR/PDF or shipment-snapshot changes.
