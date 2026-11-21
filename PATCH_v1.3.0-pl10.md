# fnControl v1.3.0-pl10 — último aviso do PHPStan nível 4 (totp.php)

- **Version:** `1.3.0-pl10` · **Requires:** `1.3.0-pl9` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## O que muda
- **`app/core/totp.php`, `totp_encryption_key()`:** no servidor, o PHPStan nível 4 acusou "Left side of || is always false" na checagem final `is_link($path)||!is_file($path)`. Ele assume que o resultado da checagem de symlink da linha 39 não muda, mas o caminho pode ser trocado por um link entre as duas checagens, então as duas ficam. Antes da checagem final entra `clearstatcache(true,$path)`, para o PHP olhar o disco de novo e não usar resultado guardado, e uma anotação `@phpstan-ignore booleanOr.leftAlwaysFalse` explica o motivo.
- Teste novo: `v130pl10_totp_recheck_test.php`.
- Nada muda para quem usa o sistema.
