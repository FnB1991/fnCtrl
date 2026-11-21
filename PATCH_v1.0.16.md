# fnControl v1.0.16 — Correções de cartões mobile e retorno do PDF

**Base obrigatória:** 1.0.15  
**Nova versão:** 1.0.16  
**Migrações:** nenhuma  
**Exclusões:** nenhuma

## Alterações
- `app/views/shipments.php`: cabeçalho em `<thead>` e registros em `<tbody>` para que o CSS de cartões abaixo de 900 px esconda corretamente os títulos.
- `app/views/dashboard.php`: estrutura semântica `<thead>`/`<tbody>` na tabela de envios recentes (sem mudar o layout desktop).
- `app/views/customers.php` e `app/views/carriers.php`: a mesma correção estrutural, pois essas tabelas também usam cartões responsivos.
- `public/assets/app.js`: em `pageshow` com `event.persisted === true`, reativa `[data-pdf-generate]`, restaura `dataset.originalLabel` e remove `aria-busy`.
- `VERSION`, `CHANGELOG.md` e checksums atualizados.

## Arquivos do patch
- `CHANGELOG.md`
- `CHECKSUMS.sha256`
- `PATCH_v1.0.16.md`
- `VERSION`
- `app/views/shipments.php`
- `app/views/dashboard.php`
- `app/views/customers.php`
- `app/views/carriers.php`
- `public/assets/app.js`

## Verificações executadas
- `php -l` nos PHP modificados e no restante do projeto.
- `node --check` no JS modificado.
- Chromium headless: fixtures com a mesma folha CSS e tabelas HTML em 390 px e 768 px, para Envios e Carregamento: `<thead>` oculto, células em grid com `data-label` e sem overflow horizontal da tabela.
- Chromium headless: evento `pageshow` com `persisted: true` restaurou texto, botão habilitado e removeu `aria-busy`.
- SHA-256 de todos os arquivos do manifest.

## Testes obrigatórios ainda pendentes no sistema real
Após instalar em homologação, abrir **Envios** e **Carregamento** com dados reais em 390 px e 768 px: confirmar ausência de cabeçalho e valores ao lado dos rótulos, inclusive formulários e textos longos. Testar também voltar da prévia do PDF com o botão Voltar. Testes headless foram realizados em fixtures estáticas; não houve acesso à aplicação autenticada, MariaDB ou ambiente de produção.

## Instalação
Pelo atualizador fnControl v1.0.15. `requires=1.0.15`, `migrations=[]`, `delete=[]`. Confirmar versão, integridade e funcionamento após aplicar. Fazer backup antes da atualização.
