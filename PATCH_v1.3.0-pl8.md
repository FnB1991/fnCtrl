# fnControl v1.3.0-pl8 — PHPStan no nível 3

- **Version:** `1.3.0-pl8` · **Requires:** `1.3.0-pl7` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## O que muda
- `phpstan.neon`: `level: 1` → `level: 3`. Rodados no servidor sobre a pl7, os níveis 2 e 3 deram "No errors", então nenhum código precisou mudar.
- `CLAUDE.md`: registra o nível atual (3) e o próximo passo (nível 4, que hoje tem 38 avisos a corrigir antes de subir).
- Novo teste `v130pl8_phpstan_level_test.php`, que falha se o nível baixar de 3.
- Nada muda para quem usa o sistema.
