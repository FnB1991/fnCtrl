# fnControl 1.1.0-pl1 — correção urgente do Painel

Requires: 1.1.0 · Sem migrações.

## Problema
Na 1.1.0, o Painel (index.php?p=dashboard) e o redirecionamento após o login davam "An unexpected error occurred" (HTTP 500).

Causa: `app/views/dashboard.php` chamava `array_slice($chart,-7,true)`. O terceiro argumento é o tamanho (int|null); com `declare(strict_types=1)` o PHP 8.5 lança TypeError.

## Correção
`array_slice($chart,-7,null,true)` — últimos 7 dias, preservando as chaves.

## Testado aqui
- `php -l` OK.
- Painel executado com banco simulado: renderiza sem erro.
- CHECKSUMS da árvore completa OK; aplicado com o atualizador real sobre 1.1.0.
