#!/usr/bin/env bash
# FNCTRL - consolidado REV4.1 (executor B25 round4.1) 2026-11-22, variante em 2 fases para rodar sem senha via "wsl -u root" (Remote Control).
# Roda SOMENTE no WSL do FNB-GAMINGPC. NUNCA no fnhost. Nao altera codigo; MariaDB so descartavel (mariadbd proprio em pasta temporaria).
#   fase 1 (usuario normal):  bash run_consolidated_wsl_rc.sh user
#        -> extrai o ZIP, composer install (so o phpstan ja declarado), PHPStan nivel 4 com php8.3
#        -> imprime WORK=<pasta> e grava em $HOME/fnctrl_integration_rev4_1_out/work_path
#   fase 2 (root):            bash run_consolidated_wsl_rc.sh root <WORK>
#        -> suite completa, teste MariaDB do UE, verificacao do executor B25 (referencia), tudo com php8.3
set -u
DIR="/mnt/c/Users/fnbar/OneDrive/Documentos/Test/fnctrl_integration/rev4_1"
ZIP="$DIR/fnctrl_working_copy_sim79_consolidated_rev4_1_2026-11-22.zip"
CHECK="$DIR/b25_executor_mariadb_check.php"
EXPECTED_SHA="3ce15dd6f46df8e2c92154ae98c9882836b8d502606d21b3a4dfa6756598d825"
EXPECTED_CHECK_SHA="e62e47669200dfd48aa49651955b06aff6ece7b43764104fd67fd57c17c77982"
DYN="$DIR/b25_dynamic_sql_mariadb_check.php"
EXPECTED_DYN_SHA="0faf2e3043efe49034f5a2351b270d263cc1d0c086251c00f50bd1f89a719809"
die() { echo "PARADO: $*"; exit 1; }
[ "$(hostname)" = "FNB-GAMINGPC" ] || die "so roda no WSL do FNB-GAMINGPC (host atual: $(hostname))"
command -v php8.3 >/dev/null || die "php8.3 nao instalado"
[ "$(sha256sum "$ZIP" | cut -d' ' -f1)" = "$EXPECTED_SHA" ] || die "SHA-256 do ZIP diferente"
[ "$(sha256sum "$CHECK" | cut -d' ' -f1)" = "$EXPECTED_CHECK_SHA" ] || die "SHA-256 do script de verificacao diferente"
[ "$(sha256sum "$DYN" | cut -d' ' -f1)" = "$EXPECTED_DYN_SHA" ] || die "SHA-256 do script de SQL dinamico diferente"
case "${1:-}" in
user)
  [ "$(id -u)" -ne 0 ] || die "fase user: rode como usuario normal"
  command -v composer >/dev/null || die "composer nao instalado"
  OUT="$HOME/fnctrl_integration_rev4_1_out"; mkdir -p "$OUT"
  WORK="$(mktemp -d "$HOME/fnctrl_integration_rev4_1.XXXXXX")"; unzip -q "$ZIP" -d "$WORK" || die "falha ao extrair"
  cd "$WORK/sim79" || die "cd falhou"
  composer install --no-interaction --no-progress 2>&1 | tail -5
  [ -x vendor/bin/phpstan ] || die "phpstan nao foi instalado"
  {
    echo "date: $(date -u +%Y-%m-%dT%H:%M:%SZ)  host: $(hostname)  user: $(id -un)  zip: $EXPECTED_SHA"
    php8.3 -v | head -1
    php8.3 vendor/bin/phpstan --version
    echo "--- phpstan.neon: $(grep -E '^\s*level:' phpstan.neon)"
    echo "--- analyse"
    php8.3 vendor/bin/phpstan analyse --no-progress --memory-limit=1G --error-format=table 2>&1
    echo "PHPSTAN_EXIT=$?"
  } 2>&1 | tee "$OUT/1_phpstan_level4.out"
  echo "$WORK" > "$OUT/work_path"
  echo "WORK=$WORK"
  ;;
root)
  [ "$(id -u)" -eq 0 ] || die "fase root: rode como root (wsl -u root)"
  WORK="${2:-}"; [ -n "$WORK" ] && [ -f "$WORK/sim79/app/core/sql_statements.php" ] || die "informe a pasta WORK da fase user"
  command -v mariadbd >/dev/null || [ -x /usr/sbin/mariadbd ] || die "mariadbd nao encontrado"
  OUT="$(dirname "$WORK")/fnctrl_integration_rev4_1_out"; mkdir -p "$OUT"
  cd "$WORK/sim79" || die "cd falhou"
  echo "--- 2. suite completa (PHP 8.3, root)"
  php8.3 bin/run-tests.php > "$OUT/2_run_tests_full.out" 2>&1; echo "SUITE_EXIT=$?" >> "$OUT/2_run_tests_full.out"
  tail -30 "$OUT/2_run_tests_full.out" | tee "$OUT/2_run_tests.out"
  echo "--- 3. teste MariaDB do Update Engine"
  php8.3 tests/v170_update_engine_mariadb_test.php > "$OUT/3_ue_mariadb_full.out" 2>&1; echo "UE_MARIADB_EXIT=$?" >> "$OUT/3_ue_mariadb_full.out"
  grep -v '^PASS' "$OUT/3_ue_mariadb_full.out" | tee "$OUT/3_ue_mariadb.out"
  echo "--- 4. executor B25 em MariaDB descartavel (round4.1)"
  php8.3 "$CHECK" "$WORK/sim79" > "$OUT/4_b25_mariadb_full.out" 2>&1; echo "B25_CHECK_EXIT=$?" >> "$OUT/4_b25_mariadb_full.out"
  grep -v '^PASS' "$OUT/4_b25_mariadb_full.out" | tee "$OUT/4_b25_mariadb.out"
  echo "--- 5. SQL dinamico em MariaDB descartavel (PREPARE/EXECUTE IMMEDIATE/013)"
  php8.3 "$DYN" "$WORK/sim79" > "$OUT/5_dynamic_sql_mariadb_full.out" 2>&1; echo "DYN_CHECK_EXIT=$?" >> "$OUT/5_dynamic_sql_mariadb_full.out"
  grep -v '^PASS' "$OUT/5_dynamic_sql_mariadb_full.out" | tee "$OUT/5_dynamic_sql_mariadb.out"
  chown -R --reference="$(dirname "$WORK")" "$OUT" 2>/dev/null || true
  echo "Pronto. Saidas em $OUT"
  ;;
*) die "uso: $0 user | root <WORK>" ;;
esac
