# fnControl v1.3.0-pl6 — Endereço da transportadora na caixa 16 do CMR (opcional)

- **Version:** `1.3.0-pl6` · **Requires:** `1.3.0-pl5` · **Migration:** `022_carrier_address.sql`
- Autor: Claude. Revisão: ChatGPT.

## Por quê
A Convenção CMR (art. 6(1)(c)) pede nome **e endereço** do transportador. Até aqui a caixa 16 só tinha o nome.

## O que muda
- **Banco:** `carriers.street`, `carriers.postcode_city`, `carriers.country` (`VARCHAR`, `NOT NULL DEFAULT ''`, `ADD COLUMN IF NOT EXISTS`). Instalação nova: já no `schema.sql`.
- **Transportadoras:** três campos novos no formulário, todos **opcionais** (marcados "(opcional)", sem `required`); só o nome é obrigatório, agora conferido também no servidor. O endereço aparece embaixo do nome na lista. Exportar/importar CSV leva as colunas `street`, `postcode_city`, `country` (CSV antigo sem essas colunas continua funcionando e não apaga endereços; CSV com só parte das colunas atualiza só as colunas presentes, as outras ficam como estavam).
- **CMR (PDF):** caixa 16 = nome + rua + CEP/cidade + país da transportadora planejada (`cmr_carrier_address_fields()`). Sem endereço cadastrado, sem transportadora definida ou antes da migração: sai só o nome, como antes. Posições novas em `cmr_field_positions_mm.csv` (113,6 mm; 46,0 / 49,8 / 53,6 mm), conferidas sobre a imagem do formulário: cabem dentro da caixa 16.
- **Novo CMR, prévia do CMR:** mostra o endereço ao escolher a transportadora planejada.
- A calibração (escala/deslocamento) vale também para essas linhas.

## Testes
- Novo `v130pl6_carrier_address_test.php` (busca do endereço com/sem endereço, transportadora desconhecida, antes da migração; migração idempotente e não obrigatória; posições dentro da caixa 16; formulário sem `required`; CSV; PDF e prévia).
- Suíte: tests: 101/101.

## Correções da revisão (ChatGPT)
- **Importação de CSV parcial:** antes, bastava a coluna `street` no CSV para gravar as três colunas de endereço, apagando `postcode_city` e `country` quando faltavam. A importação agora fica em `carrier_csv_import()` (`app/core/helpers.php`), que monta o `INSERT … ON DUPLICATE KEY UPDATE` só com as colunas de endereço presentes no cabeçalho. `carriers.php` chama essa função, e a auditoria por linha continua igual.
- **Teste real:** o novo `v130pl6_carrier_csv_import_test.php` executa `carrier_csv_import()` num banco SQLite em memória e confere no banco:
  - CSV parcial: `street` muda, CEP/cidade e país ficam;
  - CSV antigo, sem colunas de endereço;
  - CSV completo, com transportadora nova e limite de 150 caracteres;
  - banco antes da migração;
  - linha incompleta.
  Ele dá SKIP se não houver `pdo_sqlite`. Conferido: com o erro antigo colocado de volta, o teste reprova.
