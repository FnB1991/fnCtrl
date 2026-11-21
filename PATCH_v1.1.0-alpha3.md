# fnControl v1.1.0-alpha3

- Previous version: `1.1.0-alpha2`
- New version: `1.1.0-alpha3`
- Requires: `1.1.0-alpha2`
- Database migrations: none.

## Included

- Shipments list actions use exactly four shared native `<dialog>` elements: Correct, Reprint, Cancel and History.
- No per-row dialogs, iframes or preloaded action content remain in the Shipments list.
- History is fetched only when its dialog is opened. The partial endpoint returns only the history table and requires `history.view`.
- Correction form is fetched only when its dialog is opened. The partial endpoint returns the form only, preserves authentication, `shipments.correct` permission and CSRF validation, and omits the app menu, header, footer and session-timer scripts.
- Correction is submitted asynchronously. A successful correction closes the dialog and reloads the list with a success message; validation errors replace the form content and keep the dialog open with the error visible.
- Cancel and Reprint are submitted asynchronously with server-side permission checks and reason validation (3–500 characters). Success closes the dialog and reloads the list with a flash message; validation errors remain visible in the open dialog.
- Reprint keeps the approved CMR / Labels / Both choice and reason in shipment history, and opens the requested print page separately.
- Cancel continues to use `cancel_shipment()`.
- Removed the inline loading form from the Shipments list; loading remains in the Loading screen.
- Updates history table is contained in a horizontally scrollable wrapper to avoid expanding the page at 390/768 px.
- Dashboard ranking headings read Top 5 customers / Top 5 carriers; the period remains the translated “Last 3 months” subtitle (EN/PT/NL).
- Goods field label uses `t('goods')` (Goods / Mercadoria / Goederen).
- CMR preview background settings section and validation messages use EN/PT/NL translations.
- Default CMR preview SVG uses a non-uniform form layout rather than 24 equal grid cells, and text is reduced to fit field width.
- Preview Box 13 follows PDF logic: the first instruction line appears once in the Keep dry field, remaining lines occupy extra instruction lines.
- Added static regression tests and ZIP/manifest SHA-256 validation.

## Changed files

- `VERSION`
- `CHANGELOG.md`
- `CHECKSUMS.sha256`
- `PATCH_v1.1.0-alpha3.md`
- `manifest.json`
- `app/views/shipments.php`
- `app/views/new.php`
- `app/views/history.php`
- `app/views/settings.php`
- `app/views/system-update.php`
- `app/core/shipments.php`
- `public/assets/app.css`
- `lang/en.php`
- `lang/pt.php`
- `lang/nl.php`
- `tests/alpha3_static_test.php`
- `tests/manifest_zip_test.py`

## Testado aqui

- `sha256sum -c CHECKSUMS.sha256` da base alpha2 original: **0 diferenças**.
- PHP syntax check: **54 arquivos PHP, 0 erros**.
- `node --check public/assets/app.js`: passou.
- Testes PHP da alpha2: `alpha2_static_test.php`, `client_ip_test.php`, `login_throttle_unit_test.php`, `dashboard_translations_test.php` e `version_sequence_test.php`: todos passaram.
- `alpha3_static_test.php`: **26 verificações passaram**, incluindo quatro diálogos compartilhados, ausência de iframe, carregamento sob demanda, permissões, CSRF, validação de motivos e atualização da lista.
- Teste do pacote: todos os arquivos do ZIP (exceto `manifest.json`) declarados no `manifest.files`, sem divergência SHA-256.
- Verificação de arquivos proibidos e da sequência `version_compare()`.

## Pendente em produção

1. Instalar pelo atualizador real sobre `1.1.0-alpha2`, com backup do banco e dos arquivos.
   - Esperado: atualização aceita; nenhuma migração SQL pendente; versão exibida como `1.1.0-alpha3`.
2. Abrir Envios com pelo menos 50 registros e inspecionar DevTools → Network.
   - Esperado: ao abrir a lista, apenas um documento HTML principal; nenhuma requisição para correção ou histórico até clicar no respectivo botão.
3. Testar Histórico e Corrigir em diferentes envios e usuários.
   - Esperado: conteúdo parcial sem menu/topo/rodapé/timer; usuário sem permissão recebe bloqueio do servidor; CSRF inválido é rejeitado.
4. Testar correção válida e inválida, cancelamento válido e inválido e reimpressão CMR / Labels / Both.
   - Esperado: sucesso fecha a janela e recarrega a lista com mensagem; erro mantém a janela aberta e mostra a validação.
5. Testar Escape, botão Fechar, clique no backdrop e janela de correção em tela cheia em 1280, 768 e 390 px.
   - Esperado: diálogos fecham corretamente; `document.documentElement.scrollWidth === document.documentElement.clientWidth` em todas as telas.
6. Comparar o preview CMR com o formulário físico e o PDF gerado.
   - Esperado: alinhamento e conteúdo conferidos na instalação real; a posição exata continua sujeita à calibração do formulário.

## Instalação

Instalar `fnControl_patch_v1.1.0-alpha3.zip` pelo atualizador enquanto a aplicação estiver em `1.1.0-alpha2`. Fazer backup antes da instalação. Não há migração de banco nesta versão.
