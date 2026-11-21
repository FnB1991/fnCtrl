# fnControl v1.4.0-pl4 — Formato das referências aprendido com 3 exemplos

- **Version:** `1.4.0-pl4` · **Requires:** `1.4.0-pl3` · **Migration:** nenhuma (configuração `ref_config` na tabela `settings`)
- Autor: Claude. Revisão: ChatGPT.

## Por quê
O código só conhecia um formato de referência: AAMM + "NNR" + número, que é o da primeira instalação. O número do envio era montado a partir dele. Um cliente com outro padrão só conseguia criar envios no modo manual.

## Para instalações existentes: nada muda
Sem a configuração `ref_config`, que é o caso de toda instalação anterior à pl4, `ref_config()` devolve exatamente o comportamento antigo (`ref_config_legacy()`):
- "é uma referência principal" = `^\d{4}NNR\d+$`;
- "primeira referência válida" = `^\d{2}(0[1-9]|1[0-2])NNR\d+$`;
- SH = prefixo + AAMM + número;
- referências adicionais aceitas.

Provado contra as expressões antigas: 0 diferenças em 120 mil referências (40 mil no teste automático, mais 80 mil na verificação manual).

## O que entra
- **`app/core/references.php`** (novo, carregado pelo bootstrap e pelo instalador):
  - `ref_infer()` aprende o formato com **3 exemplos**:
    - compara os exemplos já normalizados (maiúsculas, sem espaço, `-`, `_`, `.`, `/`), bloco a bloco: letras e números;
    - letras iguais nos três viram texto fixo;
    - o primeiro bloco de números que começa com AAMM plausível (ano entre o atual −5 e +1, mês 01–12) vira **data**;
    - o último número vira o **contador**, com folga de +2 dígitos para crescer;
    - recusa exemplos com formatos diferentes ou com símbolos (mensagens em en/pt/nl).
  - `ref_regex()` gera uma expressão que funciona igual no PHP e no JavaScript, com os grupos `yy`, `mm` e `num`.
  - `ref_match()`, `sh_from_reference()` e `ref_describe()` (o formato em palavras, por exemplo "ano e mês (AAMM) + "NNR" + número de 6 a 8 dígitos").
  - `sh_sequence_next($pdo, '-')`: modo sequencial, **NLaamm-0001**, no mesmo contador mensal da numeração manual (`NLaammM0001`), então os números nunca se repetem. Só roda dentro da transação do envio.
  - Configuração JSON: `mode` (reference/sequential), `segments`, `extra`, `examples`. Um valor inválido volta ao formato legado.
- **Envio (`shipments.php`):**
  - referência principal = segue o formato;
  - com `extra=false`, uma referência fora do formato é recusada, com o formato e um exemplo na mensagem;
  - modo reference: SH da primeira referência; se a primeira estiver errada, aparece uma mensagem e o sistema não quebra;
  - modo sequential: o SH é numerado no `save_shipment()`, depois do `GET_LOCK`;
  - um SH manual digitado não pode imitar um número sequencial.
- **Novo CMR:** dica com o formato esperado acima das referências. A prévia do número no JavaScript usa a configuração (`data-ref-regex`, `data-ref-mode`, `data-sh-sequential-preview`), e não há mais regra fixa no script.
- **Assistente de primeiro acesso: 4 passos**, com **Referências** como passo 2:
  - 3 exemplos;
  - a pergunta "vocês usam referências adicionais, como PO ou outras?";
  - **Analisar** mostra o formato reconhecido e as duas formas de numerar, com o exemplo real (`2611NNR370011 → NL2611370011` ou `NL2611-0001`) e um campo para testar outra referência (✓/✗);
  - **Salvar** aprende de novo no servidor, sem confiar no que o navegador manda;
  - **Não temos formato fixo** = referências livres e numeração sequencial;
  - funciona sem JavaScript.
- **Página "Formato das referências" (`p=references`, admin):** o mesmo formulário, para mudar depois. Configurações mostra o resumo e o botão "Alterar formato". A mudança fica no Histórico ("Reference format changed").
- **Instalador:** uma instalação nova começa com referências livres e numeração sequencial até o assistente aprender o formato. A demonstração usa o formato "DEMO + número", e os 4 envios de exemplo saem com numeração automática.
- 47 textos novos e 3 atualizados em en/pt/nl. As mensagens de referência inválida e de formato do SH agora mostram o formato e um exemplo.

## Correção da revisão (ChatGPT)
- **Formato aceito na análise, mas ignorado depois:** exemplos com mais de 12 blocos (`A1A1A1A1A1A1A1`) passavam no `ref_infer()`, eram salvos e depois recusados pelo `ref_config()`, que voltava em silêncio ao formato legado. Agora:
  - `ref_infer()` só responde `ok` se o formato passar no mesmo `ref_segments_valid()` usado pelo `ref_config()`; senão mostra `ref_err_complex` ("formato complexo demais…", em en/pt/nl);
  - `ref_config_save()` também recusa um formato inválido.
- **Achado meu, do mesmo tipo:** a folga de +2 dígitos do contador agora para em 40, o limite aceito. Um número de 39 ou 40 dígitos geraria máximo 41/42 e cairia no mesmo problema.

## Testes
- Novo `v140pl4_references_test.php` (38 checagens, banco SQLite real):
  - equivalência com o legado em 40 mil referências;
  - descoberta do formato em vários casos, incluindo mais de 12 blocos (recusado) e contador de 40 dígitos (válido);
  - tudo o que a análise aceita passa na checagem do `ref_config()`, e o que é salvo é lido de volta sem cair no legado;
  - validação de envio em cada modo (legado, sequencial com e sem referências adicionais, reference com formato próprio, livre);
  - configuração quebrada volta ao legado;
  - numeração sequencial no banco, compartilhando o contador com a manual;
  - recusa fora da transação;
  - formulário: analisar não salva, salvar exige a resposta, um formato sem data sempre é salvo como sequencial, a mudança vai para o histórico;
  - a mesma expressão rodando no Node;
  - telas e textos.
- Ajustados:
  - `pl2_view_render_test.php` e `pl6_view_render_test.php` carregam `references.php`;
  - `v140pl1_installer_test.php`: demonstração com numeração automática e instalação nova com referências livres.
- Prévia do formulário no Chrome (site de testes, só na tela): exemplos lado a lado, formato reconhecido em destaque, botões alinhados.
- `composer test` local: lint 186/186, testes 112/112.

## Teste no site de testes (antes da produção)
1. Instalar a pl4 em `testefnctrl.fnsolutions.online` (página Atualizações de lá) e rodar o `composer test` como `fnsolutions-testefnctrl`.
2. **Configurações → Formato das referências:**
   - testar `2611NNR370011`, `2611NNR370012`, `2612NNR380001` → "AAMM + NNR + número", SH `NL2611370011`;
   - testar `PO-12345`, `PO-12346`, `PO-20001` → sequencial.
3. **Novo CMR** com cada formato: conferir a dica, a prévia do número e o envio salvo (`NL2611370011` ou `NLaamm-0001`).
4. Só depois instalar no cmr. Lá nada muda, porque não existe `ref_config`.
