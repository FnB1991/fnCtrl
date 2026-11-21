# fnControl v1.3.0-pl2 — Melhorias pedidas no uso: referências, impressão direta, Checar clientes, duplicados

- **Version:** `1.3.0-pl2` · **Requires:** `1.3.0-pl1` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## 1. Referências no Novo CMR
- Saiu o número solto ("1.") ao lado do campo. A primeira se chama **Referência**, as seguintes **Referência 02**, **03**… (renumera ao apagar).
- **+ Adicionar** já preenche com a referência anterior +1 nos dígitos do final, mantendo os zeros (`2611NNR3790011` → `…0012`, `…0099` → `…0100`; sem dígitos no final copia igual). Fica selecionada para editar ou apagar. O PO não é copiado (decisão do usuário).

## 2. Envios: data cortada
- "Carregado em: 19-11-2026 14:40" passava por baixo da coluna de ações (`white-space:nowrap`). Agora o rótulo quebra a linha e a data fica inteira. Conferido no navegador em produção.

## 3. Um botão só: Criar CMR, com impressão direta
- O Novo CMR tem **Criar CMR** (na correção, **Salvar e imprimir**) no lugar de Gerar CMR / Gerar etiquetas / Gerar ambos.
- Depois de salvar abre `p=print-docs`: CMR primeiro e etiquetas depois. Cada PDF carrega num frame invisível e abre **direto a janela de impressão** (`contentWindow.print()`), sem nova aba. O primeiro já abre sozinho; o segundo fica destacado para um clique (duas impressoras: HP A4 e Zebra). Cada passo tem **Abrir PDF** como plano B.
- O histórico "CMR PDF prepared / Labels generated" continua (via `print-event` com `ajax=1`).
- Reimprimir (menu "…" e detalhes do envio) abre a mesma página, só com o documento escolhido, na mesma aba. `print-cmr`, `print-labels` e `both` redirecionam para ela (favoritos continuam funcionando).

## 4. Clientes duplicados
- Em Checar clientes, cada duplicado suspeito tem dois botões claros: **Juntar, manter #12 Empresa A** e **Juntar, manter #34 Empresa B** (antes: selects escondidos que sempre juntavam no mesmo sentido). Abre a prévia que já existia e só junta depois de confirmar. Precisa de `customers.merge`.

## 5. Nome
- "Customer review / Revisão de clientes / Klantbeoordeling" → **Check customers / Checar clientes / Klanten controleren** (menu, botão da página Clientes e título).

## 6. Verificação online (Configurações)
- Selo com bolinha: **verde Disponível**, **laranja Pausada por X min** (o serviço de mapas pediu para esperar) e **vermelho Indisponível** (servidor sem HTTP).

## Testes
- Novo `v130pl2_dock_improvements_test.php` (inclui 7 casos do +1 executados no Node). `v126_page_setup_changelog_test.php` segue o botão novo.
- Não testado aqui: a janela de impressão de verdade (abrir o diálogo trava a automação do navegador). Testar no primeiro uso; se o navegador não abrir, usar "Abrir PDF" e me avisar.
- Suíte: 96/96.
