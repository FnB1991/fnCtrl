# PATCH fnControl v1.2.2

- **Versão:** 1.2.2
- **Requires:** 1.2.1
- **Base:** pacote `fnControl_v1.2.1.zip` (versão instalada em produção)
- **Escopo:** ajustes de impressão e prévia do CMR; normalização do endereço ao salvar cliente pelo formulário de envio
- **Migrations:** nenhuma
- **Configurações:** nenhuma alteração; `cmr_scale_y = 1.000` permanece intacto

## 1. CMR — resumo, peso e mercadoria

- O peso bruto deixa de aparecer no resumo. O valor continua impresso exclusivamente na caixa 11, no formato `616.32 kg`.
- `g_l3` passa a exibir `Goods:` na linha do resumo.
- `g_desc` passa para a mesma linha, à direita de `Goods:`, com Arial bold 9pt e alinhamento à esquerda.
- `g_v3` e `g_u3` deixam de ser usados e foram removidos dos CSVs de posições.
- O peso líquido manual (`g_l4`, `g_v4`, `g_u4`) permanece na linha y=134.5 mm e só aparece quando informado.

### Campo: posição antiga → nova

| Campo | Posição antiga (x, y, largura) | Posição nova (x, y, largura) | Alteração |
|---|---:|---:|---|
| `g_l3` | 21.1, 130.6, 36.1 mm | 21.1, 130.6, 36.1 mm | `Gross Weight` → `Goods:`; Arial 9pt |
| `g_v3` | 57.2, 130.6, 14.1 mm | Removido | Peso bruto não aparece no resumo |
| `g_u3` | 72.3, 130.6, 20.1 mm | Removido | Unidade do peso bruto removida do resumo |
| `g_desc` | 21.1, 177.4, 88.3 mm | 57.2, 130.6, 88.0 mm | Arial bold 10pt → Arial bold 9pt |
| `g_u1` | 72.3, 122.6, 20.1 mm | Sem alteração | `Pallet` para 1; `Pallets` nos demais casos |

## 2. Caixa 21 — local e data de emissão

| Campo | Posição antiga (x, y, largura) | Posição nova (x, y, largura) | Alinhamento novo |
|---|---:|---:|---|
| `e_city` | 44.3, 253.3, 18.0 mm | 45.0, 245.5, 14.0 mm | Esquerda |
| `e_date` | 69.3, 253.3, 30.0 mm | 69.3, 245.5, 30.0 mm | Esquerda |

O local fica após o texto pré-impresso “Etablie à / Opgemaakt te / Ausgefertigt in” e antes de “le / de”. A data fica depois de “le / de”.

## 3. Caixa 23 — Name / TruckNr. / Date

| Campo | Posição antiga (x, y) | Posição nova (x, y) |
|---|---:|---:|
| `y_name` | 83.0, 264.9 mm | 83.0, 263.0 mm |
| `y_truck` | 83.0, 272.8 mm | 83.0, 270.0 mm |
| `y_date` | 83.0, 280.7 mm | 83.0, 277.0 mm |

## 4. Prévia do Novo CMR

A prévia usa os mesmos novos valores de posição dos campos do PDF, inclusive para instalações que ainda tenham coordenadas antigas na tabela `cmr_fields`. Os campos legados `g_v3` e `g_u3` são omitidos da prévia. O rótulo `Pallet` / `Pallets` acompanha a quantidade tanto no PDF quanto na prévia.

A prévia mantém a descrição da mercadoria e a unidade visual de Arial bold 9pt. Não foram alteradas as configurações de calibração.

## 5. Correção herdada da 1.2.1 — cliente salvo pelo formulário de envio

Quando “Salvar cliente” estiver marcado, os valores enviados ao `INSERT INTO customers` passam por `normalize_address_commas()` em `street` e `postcode_city`.

A normalização é aplicada somente aos valores gravados na tabela `customers`. O `customer_snapshot` e o endereço gravado no envio permanecem exatamente como enviados no formulário.

## 6. Decisões preservadas

- Caixa 14 permanece em branco.
- Caixa 5 mantém “See details in attached Packing List”.
- Caixa 22 mantém o endereço do remetente como carimbo, nas posições existentes.
- Caixa 4 mantém as posições existentes e a calibração `cmr_scale_y = 1.000`.
- Cópias permanecem em 1 (jogo de 4 vias com carbono).
- Não foram adicionadas migrations, tabelas, telas de cleanup ou mecanismo de undo.

## 7. Regra obrigatória para migrations futuras

O updater executa `run_pending_migrations()` com o arquivo `migrations.php` antigo, já carregado na memória. Portanto, uma rotina PHP pós-migration adicionada no mesmo patch não será executada durante a instalação desse patch.

A partir desta versão:
- Toda correção de dados associada a uma migration deve ser implementada em SQL dentro do próprio arquivo `.sql`; alternativamente, deve ser documentada no PATCH como comando manual de execução.
- Nunca usar `SELECT` em arquivo `.sql` de migration, pois o runner executa os comandos com `PDO::exec()`.
- Quando não houver alteração de dados/DDL e for necessário um SQL inofensivo, usar `DO 1;`.
- A migration 016 da 1.2.1 foi corrigida para `DO 1;`. A rotina de normalização dos 23 clientes foi executada manualmente em produção; a 1.2.2 não repete esse backfill.

## 8. Testado aqui

- `php -l`: 92 arquivos PHP sem erros.
- `node --check`: 6 arquivos JavaScript sem erros.
- `tests/cmr_v122_regression_test.php`: todos os 16 checks passaram, incluindo os endereços `Rd.,X` → `Rd., X` e a preservação do snapshot original.
- `tests/version_sequence_test.php`: PASS, incluindo `1.2.2 > 1.2.1`.
- `tests/pl2_view_render_test.php`: 8/8 views executadas; a prévia foi renderizada com campos CMR legados e conferida com as novas posições.
- PDF do CMR gerado com fixture real do `MiniPDF` para 1 e 2 paletes. A extração de texto confirmou `Pallet` / `Pallets`, `Goods:`, `Computer Parts`, ausência de `Gross Weight` e `Kgs` no resumo e peso `616.32 kg` na caixa 11. A conferência de coordenadas confirmou a linha Goods e os campos de emissão da caixa 21.
- Chromium: prévia executada em 1280, 768 e 390 px, sem rolagem horizontal e sem erros de console; a pluralização foi exercitada interativamente.
- Suíte PHP: 40 de 41 testes passaram. O único teste que não concluiu foi `pl120_2_refs_uppercase_test.php`, porque este ambiente não tem a extensão `mbstring`; as duas verificações estáticas desse teste passaram.
- Suíte Python: 5/5 testes aplicáveis passaram; a validação específica do ZIP é executada após o empacotamento.
- `CHECKSUMS.sha256` regenerado segundo o scanner de integridade do sistema. O manifest declara todos os arquivos do pacote, cada um com SHA-256; `manifest.json` é a única exceção.

## 9. Pendente em produção

- Imprimir um CMR no formulário real pré-impresso AVC-2002 e conferir fisicamente as caixas 11, 21, 22 e 23 e o resumo.
- Confirmar a posição do texto `Goods:` e da descrição da mercadoria no papel real.
- Conferir a prévia no navegador da instalação atual e validar que corresponde ao PDF.
- Confirmar que `cmr_scale_y` continua em 1.000 (não é alterado pelo patch).
- Validar a gravação de um novo cliente pelo formulário com `Rd.,X`, confirmando `Rd., X` em `customers` e `Rd.,X` preservado no snapshot do envio.
- Repetir a validação visual em 1280, 768 e 390 px e confirmar zero erros de console e zero violações CSP no Chromium.
