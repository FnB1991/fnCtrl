# Evidências do rev4, válidas para o rev4.1

O rev4.1 difere do rev4 **só** em `tests/v170_migration_admin_extended_test.php` (`6e649862…` → `7122bbb6…`; ver `../../manifest_changes_vs_consolidated_rev4.txt`). Todo o código de produção, incluindo `app/core/sql_statements.php` `fda611b6…4f99`, é byte a byte o mesmo. Por decisão do Felipe (08:48 UTC), o MariaDB e o WSL não foram repetidos por causa dessa mudança, que é só de teste. As saídas abaixo (sandbox e WSL FNB-GAMINGPC com PHP 8.3.37 + MariaDB 11.8.6, incluindo `wsl_fnb_gamingpc/raw/`) foram geradas com o ZIP do rev4 (`b14022a4…`).
A saída antiga do teste estendido (282 PASS) foi removida daqui; a atual (303 PASS) está em `../v170_migration_admin_extended_test.out`.
