# fnControl v1.2.7-pl23 — Acessibilidade (WCAG 2.2 AA / EAA)

- **Version:** `1.2.7-pl23` · **Requires:** `1.2.7-pl22` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT. Itens 2.1–2.11 da auditoria de UI.

| # | Item | O que mudou |
|---|------|-------------|
| 2.1 | Foco nos cartões do Painel | Contorno #087F8C (antes #35B8AD, contraste baixo no fundo claro). |
| 2.2 | Campos obrigatórios | JS marca com `*` (`aria-hidden`) o rótulo de todo campo `required`; formulários com 2+ obrigatórios ganham a dica "Campos com * são obrigatórios." no idioma da página. Atualiza quando um campo passa a ser obrigatório (ex.: PO da Amazon). Login fica de fora. |
| 2.3 | Erros nos campos | No evento `invalid`: `aria-invalid="true"`, mensagem "Erro: …" ao lado do campo, ligada por `aria-describedby`; some quando o campo fica válido. |
| 2.4 | Mensagens | `role="alert"` para erro, `role="status"` para as demais. |
| 2.5 | Atualização automática do Carregamento | Botão Pausar/Retomar (`aria-pressed`); a atualização também não roda enquanto o foco está dentro da tabela (WCAG 2.2.1/2.2.2). |
| 2.6 | Links de idioma | `lang`, `hreflang`, nome completo (`aria-label`) e `aria-current` no ativo — topo, menu Mais do celular, login e Privacidade (`app/core/lang_links.php`). Topo virou `<nav>` com rótulo. |
| 2.7 | Ícones | SVG do menu com `aria-hidden="true" focusable="false"`. |
| 2.8 | Gráfico do Painel | "Ver os dados em tabela" (`<details>` com tabela de 14 dias). |
| 2.9 | Tabelas e navegação | `<caption class="sr-only">` em Envios, Carregamento, Clientes, Transportadoras e Usuários; navegação principal com rótulo traduzido (antes "Mobile navigation" fixo em inglês). |
| 2.10 | Tamanho dos alvos | Mínimo 24 px; 44 px em telas de toque (`pointer:coarse`); links de idioma 32×32. |
| 2.11 | Movimento reduzido | `prefers-reduced-motion` desliga animações e transições. |

## Correções da revisão do ChatGPT (1ª rodada)
1. A mensagem de erro era inserida depois do `<label>`, virando uma célula própria do `.formgrid` e empurrando os campos seguintes. Agora fica **dentro** do label do campo (ou logo depois do campo, quando não há label envolvendo).
2. Uma resposta do auto-refresh que chegasse depois de o usuário pausar ou entrar na tabela pelo teclado ainda trocava as linhas. Agora `refreshLoadingTable()` confere de novo a pausa e o foco antes de `replaceChildren()` e descarta a resposta.

## Testes
- Novo `v127pl23_accessibility_test.php` (todos os itens + textos EN/PT/NL + JS válido).
- `v126pl4_contract_test.php` e `v127pl22_privacy_updates_test.php` aceitam os atributos vindos de `lang_link_attrs()`.
- Suíte: 91/91.
