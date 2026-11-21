# fnControl v1.3.0-pl7 — Ajustes de tela: envio, Checar clientes (admins) e Usuários

- **Version:** `1.3.0-pl7` · **Requires:** `1.3.0-pl6` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## O que muda
- **Página do envio (`detail.php`):** saiu o botão **Iniciar**; o carregamento começa só pela página Carregamento. Imprimir CMR, Imprimir etiquetas e Corrigir ficam à esquerda, e o motivo do cancelamento com o botão **Cancelar** ficam à direita, na mesma linha (`.detail-actions-row`). No celular (≤700 px), tudo fica empilhado.
- **Checar clientes, somente admins:**
  - saiu do menu lateral e do menu "Mais" do celular; o acesso fica pelo botão na página **Clientes**;
  - o botão e o contador "{n} na checagem" aparecem só para quem tem o papel `admin`;
  - `p=customers-review` responde 403 para quem não é admin, mesmo com a permissão `customers.review`;
  - também ficaram só para admin: o botão **Desfazer** de alterações automáticas no Histórico, que envia para a revisão, e o endpoint `customers-verify-batch`, que devolve 403 em JSON.
  - A permissão `customers.review` em Funções e permissões passa a não ter efeito para quem não é admin.
- **Usuários:** as colunas de ação agora têm largura fixa (88 px + 88 px, alinhadas à direita). O **Editar** fica sempre no mesmo lugar, com ou sem **Excluir** na linha. Antes, cada linha montava sua própria grade com largura `max-content`.
- **Novidades:** uma entrada nova sobre a página do envio.

## Testes
- Novo `v130pl7_layout_admin_review_test.php`, com 13 checagens.
- Ajustados à nova regra: `v127pl10_mobile_review_nav_test.php` (o menu não tem mais Checar clientes), `v127pl25_visual_texts_test.php` (sem ícone de menu próprio), `v130pl3_loading_flow_test.php` (a página do envio não tem entrada de carregamento) e `v130pl5_design_pass_test.php` (o bloco pl5 precisa vir depois dos blocos pl1–pl4, não ser o último).
- Prévia no navegador: alinhamento de Usuários medido (Editar em x=1892 em todas as linhas) e linha de ações do envio conferida.
- `composer test`: lint 170/170, testes 102/102, ALL OK.
