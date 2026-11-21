# fnControl v1.2.7-pl1 — Hotfix db_column_exists

- **Version:** 1.2.7-pl1 · **Requires:** 1.2.7 · **Migration:** nenhuma

## Problema (confirmado em produção, 18-11-2026)
`db_column_exists()` usava `SHOW COLUMNS FROM ... LIKE ?`. O MariaDB 11.8 com prepared statements nativos (`ATTR_EMULATE_PREPARES=false`) rejeita o placeholder com erro 1064, e a função engolia a exceção e respondia **false para toda coluna opcional**:
`vat_number`, `verified_at`, `verified_source`, `identity_key`, `printed_recorded_by`, `loaded_recorded_by`.

Efeitos: o VAT e o selo de verificado não eram gravados pelas telas; o "usuário responsável" (1.2.5) não era gravado no envio; e o `identity_key` da 1.2.7 nunca era preenchido.

## Correção
- Consulta em `information_schema.COLUMNS` com placeholders reais (`TABLE_SCHEMA = DATABASE()`).
- Fallback com `SHOW COLUMNS ... LIKE <valor quotado>`.
- Falhas agora vão para o error_log (não ficam silenciosas).

## Arquivos
`VERSION`, `app/core/helpers.php`, `tests/v127pl1_db_column_exists_test.php`, `PATCH_v1.2.7-pl1.md`.

## Testes
Suíte completa: 68/68. Teste novo: 6/6.
