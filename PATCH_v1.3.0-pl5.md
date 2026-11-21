# fnControl v1.3.0-pl5 — Revisão de design no celular, tablet e computador

- **Version:** `1.3.0-pl5` · **Requires:** `1.3.0-pl4` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT. Pedido do usuário depois do teste no iPhone ("busque outros problemas de design em todas as telas").

## Como foi revisado
Todas as telas abertas no navegador em molduras de 390 px (iPhone) e 768 px (tablet), além do computador; verificação automática de elementos fora da tela e conferência visual de cada uma. Cada correção foi testada no navegador (CSS injetado só no navegador, sem mudar o servidor) antes de entrar no pacote.

## Corrigido
| Tela | Problema | Correção |
|---|---|---|
| Ler paletes (celular) | Caixa "Etiqueta danificada" empurrada para a direita, Adicionar sozinho embaixo (regra da pl3 `align-items:flex-end` numa coluna) | Campo e botão com largura total |
| Ler paletes | Asterisco vermelho solto antes da caixa "Carregar mesmo assim" | Sem `*` em caixas de marcar (checkbox/rádio) |
| Cartões no celular (Carregamento, Envios, Clientes, Transportadoras, Usuários) | Um cartão sim, outro não, tinha uma caixa cinza dentro (cor de linha alternada da tabela) | Fundo das células transparente nos cartões |
| Envios (celular) | País e "Rev" caíam embaixo do rótulo, na coluna da esquerda | Ficam na coluna do valor; espaçamento compacto |
| Usuários (celular) | Rótulo grudado no valor ("Loginfelipe.barroso") e "Último acesso" saindo do cartão | Rótulo em cima do valor; texto quebra dentro do cartão |
| Checar clientes (celular) | Tabela de 7 colunas rolando para o lado, linhas enormes | Cartões |
| Página do envio (celular) | Referências, paletes e histórico rolando para o lado; palavras partidas | Tabelas cabem na tela; datas numa linha; sem quebrar no meio da palavra |
| Tablet (761–899 px) | Sem menu lateral e sem logo no topo | Logo no topo, com texto azul-escuro (a barra é clara nessa largura; branco só até 760 px, onde a barra é azul) |
| Novidades | Texto começava em posições diferentes conforme o selo (Novo / Melhoria / Correção) | Selos com a mesma largura |
| Novidades | Ainda dizia "Ler paletes abre a câmera" | "Iniciar abre a câmera" |

## Sem problema encontrado
Painel, Novo CMR, Carregamento (botão Iniciar), Configurações, Ajustes de página, Histórico, Trocar senha, Imprimir, Privacidade, Banco de dados; no computador, as telas já revisadas na pl3.

## Correção da revisão do ChatGPT (1ª rodada)
- O logo do tablet usava texto branco sobre a barra clara: agora usa `var(--brand-navy)`.

## Testes
- Novo `v130pl5_design_pass_test.php`.
