# fnControl 1.1.1-pl1 — correção: salvar usuário / permissões / senha temporária

Requires: 1.1.1 · Sem migrações.

## Problema
Na janela "Editar usuário", Salvar (Dados ou Permissões) e "Gerar senha temporária" mostravam
`Unexpected token '<', "<!doctype "... is not valid JSON` e nada era salvo.

## Causa
`public/assets/admin-users.js` enviava para `form.action`. Como os formulários têm um campo
`<input name="action">`, `form.action` devolve esse campo (DOM clobbering) e o fetch ia para a URL
"[object HTMLInputElement]", que devolve a página do Painel em HTML.

## Correção
Usar `form.getAttribute("action")` (com `index.php?p=users` como reserva) nos dois fetch.

## Testado aqui
- `node --check` OK.
- O POST com os mesmos campos para `index.php?p=users` responde `{"ok":true,...}` em produção.
- Aplicado com o atualizador real sobre 1.1.1; CHECKSUMS completos OK.
