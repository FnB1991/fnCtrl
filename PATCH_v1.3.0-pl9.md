# fnControl v1.3.0-pl9 — PHPStan nível 4 (38 avisos corrigidos, 1 defeito real)

- **Version:** `1.3.0-pl9` · **Requires:** `1.3.0-pl8` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## Defeito real encontrado
**Histórico (`app/views/history.php`, `history_timeline_changes()`).** O `add_history()` grava valores simples como texto puro (`Printed`, `Cancelled`, `Loaded`, `Pending`), e o `json_decode()` desses textos devolve `null`. Por isso, o ramo que mostra a mudança de status do cancelamento e da reversão de carregamento nunca era executado. Correção:
- o texto puro é mantido quando o JSON não decodifica;
- o ramo de campos roda só quando algum dos lados é array;
- `$a`/`$b` são sempre arrays.

Agora aparecem "Status: Impresso → Cancelado" e "Status do carregamento: Carregado → Pendente". Teste novo: `v130pl9_history_scalar_changes_test.php` executa a função real; ele reprova na pl8 e passa na pl9.

## Limpeza (sem mudança de comportamento)
- **`customer_verification.php`:** 14 `??` em chaves que sempre existem (`$suggestion`, `$beforeVies`, `$notes`) foram removidos. `customer_nominatim_pause_remaining()` recebeu `@phpstan-impure`: a pausa pode começar durante o lote, e é isso que resolve o falso alarme de `index.php:94`.
- **`users.php`, aba de permissões:**
  - `save_matrix` já recusa quem não é admin no início, então as checagens repetidas de "não admin" dentro do laço foram removidas;
  - a matriz só é mostrada para admin, então `$locked` ficou só `$key==='admin'`.
- **`detail.php`:** removido o ramo de peso que nunca rodava; o peso já é mostrado mais abaixo.
- **`password.php`:** `elseif(!$totpEnabled&&is_array($setup))` → `elseif(!$totpEnabled)`.
- **`helpers.php`:**
  - o `if($prefix!=='')` desnecessário foi removido;
  - `array_key_exists('active',...)` sempre verdadeiro foi removido.
- **`migrations.php`:** removido o `if($statement!=='')`, já que o `array_filter` já tira os vazios.
- **`pdf.php`:**
  - a propriedade `$pageSize`, que nunca era lida, foi removida;
  - `($info['mime']??'')` → `$info['mime']`.
- **`totp.php`:** a mesma checagem com a ordem trocada, `is_link($path)||!is_file($path)` (a proteção contra symlink continua).
- **`new.php`:** `$f['font']` sem `??`.
- **`bin/fncontrol-protect-user.php`:** `$args[0]` sem `??` dentro do ramo com `count($args)===1`.
- **`bin/run-tests.php`:** `@param-out string $out`.

## Outros
- `phpstan.neon`: `level: 4`. O `CLAUDE.md` registra o nível 4, e o `v130pl8_phpstan_level_test.php` exige no mínimo 4.
- Novidades: uma entrada "corrigido" sobre o Histórico.
- PHPStan não roda no ambiente do Claude; a confirmação do nível 4 é o `composer test` no servidor.
- Suíte local: lint 173/173, testes 105/105.
