# fnControl v1.2.6 — Incremental patch

**Requires:** `1.2.5` installed  
**Version:** `1.2.6`  
**Migration:** `020_page_setup_customer_check.sql`  
**Type:** incremental patch; only changed/new files plus release metadata.

## 1. Summary

- Added the **Page setup** page, replacing the old Label test menu item. CMR calibration/positioning and label settings now live in separate tabs. Existing setting keys are preserved.
- Kept Settings focused on sender/company details and system configuration, including the online customer verification switch.
- Reworked the Database page: a clean green Updated state when no migration is pending, technical details collapsed by default, and a confirmation dialog for pending migrations. The confirmation checkbox is validated server-side; JavaScript remains in `public/assets/update-database.js`.
- Improved the Updates history with localized status pills, Amsterdam-local dates (`dd-mm-yyyy HH:mm`), friendly backup/migration details, and grouping of a matching `started` + final status event.
- Added optional customer VAT and online suggestions from OpenStreetMap Nominatim (address) and EU VIES (VAT identity). Suggestions are never forced; the user can accept, keep the entered values, or edit. CSV import does not call either service.
- Added a user-facing **What’s new** page in EN/PT/NL and a footer on logged-in pages and login.
- Improved Customers/Carriers actions, CMR responsible-field placement, shipment detail typography/user names, and language-aware weight formatting. The CMR PDF generation itself was not changed.

## 2. Migration 020

Full SQL included in the package:

```sql
ALTER TABLE customers ADD COLUMN IF NOT EXISTS vat_number VARCHAR(20) NULL AFTER country_iso;
ALTER TABLE customers ADD COLUMN IF NOT EXISTS verified_at DATETIME NULL AFTER vat_number;
ALTER TABLE customers ADD COLUMN IF NOT EXISTS verified_source VARCHAR(20) NULL AFTER verified_at;
INSERT IGNORE INTO role_permissions(role_key,perm,allowed) SELECT role_key,'admin.page_setup',allowed FROM role_permissions WHERE perm='admin.label_test';
INSERT IGNORE INTO user_permissions(user_id,perm,allowed) SELECT user_id,'admin.page_setup',allowed FROM user_permissions WHERE perm='admin.label_test';
```

- No standalone `SELECT` statement is used. The two `INSERT IGNORE ... SELECT` statements are intentional and permitted by the migration runner.
- The three column additions use `IF NOT EXISTS`; permission copies use `INSERT IGNORE`. Re-running the migration is safe.
- `admin.page_setup` inherits existing role/user grants from `admin.label_test`. The old permission is no longer shown in the permission matrix. Admin receives the permission by default; Operator does not, because it is an `admin.*` permission.
- There is no customer-data backfill in 020.
- New code checks `db_column_exists()` before reading/writing optional customer verification columns or the recorded-by columns. If 020 fails, customer and shipment screens continue to work without those columns; VAT/verification metadata cannot be persisted until the migration succeeds.

**Production note:** the migration has not been run against the production database as part of this build. Apply the patch with the normal updater/backup procedure, then confirm that migration 020 is marked applied.

## 3. Customer verification behavior

### Nominatim

- Uses structured `street`, `postalcode`, `city`, and `countrycodes` parameters.
- Sends `User-Agent: fnControl/1.2.6 (cmr.fnsolutions.online)`.
- Uses a shared lock and timestamp at `storage/verification/nominatim.rate` to enforce at most one request per second across the application filesystem.
- Request timeout is 5 seconds. The suggestion is assembled from road + house number, postcode, city/town/village and country code. GB postcodes are uppercased; NL and FR/DE postcode-city order is retained.
- Company names are never inferred from OSM.

### VIES

- Uses `GET /vies/rest-api/ms/{CC}/vat/{number}` with a 5-second timeout.
- A valid VAT response may suggest the registered company name and address. If VIES returns no registered name/address, the user sees the “VAT valid” message only.
- GB VAT is not sent to VIES; XI is still allowed.

### Save flow and privacy

- Customer form save, individual **Verify** action, and New CMR with “Save this address as customer” use the same verification service.
- The user chooses **Use suggestion**, **Keep mine**, or **Edit** when differences are found. Service failure/no result never blocks saving.
- Successful online verification records `verified_at` and `verified_source` (`osm`, `vies`, or `osm+vies`). Keeping manually records `verified_source='manual'` and leaves `verified_at` NULL. An unavailable service leaves `verified_at` NULL.
- Only public company/address/VAT data is sent. No user, shipment, or shipment reference is included in requests.
- CSV import/export supports optional `vat_number`; older CSVs without that column still import. CSV import never triggers online checks.
- Failures are written to history as `Customer verification failed`, with only the service name and generic failure detail; response bodies are not logged.
- Tests use an injected HTTP mock. No live Nominatim or VIES requests were made by the test suite.

## 4. Database, Updates and UI details

- Database: green **Updated** card + database/table/migration/version summary + backup button + collapsed Technical details when no migration is pending. Pending migrations show an orange status and file list; the confirmation dialog contains the acknowledgement checkbox and Confirm and update button. The server rejects a migration request unless both confirmation values are present.
- Updates: statuses `applied`, `started`, `failed`, and `rolled back` are translated and shown as pills. ISO timestamps are rendered in Europe/Amsterdam time. Matching `started` and final events for the same version transition within one hour are combined. Backup and migration paths are replaced by friendly text while the complete original detail remains in `title`.
- Page setup keeps the existing CMR/label setting keys. Saving one tab saves only that tab and returns to it. `p=label-test` redirects to `p=page-setup&tab=label`.
- The footer text is `fnControl v1.2.6 · What’s new · Developed by FNB · © [current year] FNB` (localized in PT/NL).
- The CMR PDF generator was not changed. The Top 5 customers card continues to use shipment snapshots; old snapshot names with comma spacing are expected and intentionally remain unchanged.

## 5. New/updated EN / PT / NL text

The following table lists every new translation key in this patch and the updated rollback text. Existing CMR/label field labels reused by Page setup are not repeated here.

| Key | EN | PT | NL |
|---|---|---|---|
| `admin_page_setup`, `perm_admin_page_setup` | Page setup | Ajustes de página | Pagina-instellingen |
| `whats_new` | What’s new | Novidades | Wat is nieuw |
| `developed_by_fnb` | Developed by FNB | Desenvolvido por FNB | Ontwikkeld door FNB |
| `installed` | Installed | Instalada | Geïnstalleerd |
| `changelog_new` | New | Novo | Nieuw |
| `changelog_improved` | Improvement | Melhoria | Verbetering |
| `changelog_fixed` | Fix | Correção | Oplossing |
| `calibration_help` | Print the calibration PDF on a blank form, measure the difference and adjust offset / scale. | Imprima o PDF de calibração no formulário em branco, meça a diferença e ajuste deslocamento/escala. | Druk de kalibratie-PDF af op een leeg formulier, meet het verschil en pas verschuiving/schaal aan. |
| `download_calibration_pdf` | Download calibration PDF | Baixar PDF de calibração | Kalibratie-PDF downloaden |
| `label_size_qr_info` | Label size: 152 × 102 mm · QR error correction: level M | Tamanho da etiqueta: 152 × 102 mm · QR nível M | Labelgrootte: 152 × 102 mm · QR-niveau M |
| `responsible_section` | 04 · Responsible | 04 · Responsável | 04 · Verantwoordelijke |
| `verify_customers_online` | Verify customers online | Verificar clientes online | Klanten online verifiëren |
| `verification_service_status` | Online verification: {status} | Verificação online: {status} | Online verificatie: {status} |
| `available`, `unavailable` | available / unavailable | disponível / indisponível | beschikbaar / niet beschikbaar |
| `vat_number` | VAT | VAT | VAT |
| `customer_vat_optional` | VAT (optional; used when saving this address as a customer) | VAT (opcional; usado ao salvar este endereço como cliente) | VAT (optioneel; gebruikt wanneer dit adres als klant wordt opgeslagen) |
| `verify` | Verify | Verificar | Verifiëren |
| `customer_verify_review` | Review customer suggestions | Revisar sugestões para o cliente | Klantsuggesties beoordelen |
| `customer_verify_choose` | Compare the entered details with the information found. Choose a suggestion or keep your details. | Compare os dados digitados com as informações encontradas. Escolha uma sugestão ou mantenha seus dados. | Vergelijk de ingevoerde gegevens met de gevonden informatie. Kies een suggestie of behoud uw gegevens. |
| `customer_typed`, `customer_found` | Entered / Found | Digitado / Encontrado | Ingevoerd / Gevonden |
| `customer_use_suggestion` | Use suggestion | Usar sugestão | Suggestie gebruiken |
| `customer_keep_mine` | Keep mine | Manter o meu | Mijn gegevens behouden |
| `customer_edit` | Edit | Editar | Bewerken |
| `customer_verify_disabled` | Online customer verification is disabled. | A verificação online de clientes está desativada. | Online klantverificatie is uitgeschakeld. |
| `customer_verify_unavailable` | Could not verify now. The customer can still be saved. | Não foi possível verificar agora. O cliente ainda pode ser salvo. | Verifiëren is nu niet mogelijk. De klant kan toch worden opgeslagen. |
| `customer_verify_no_result` | No address result was found. | Nenhum endereço foi encontrado. | Geen adresresultaat gevonden. |
| `customer_vat_gb_unavailable` | VAT verification is unavailable for GB. Address verification can still be used. | A verificação de VAT não está disponível para GB. A verificação do endereço ainda pode ser usada. | VAT-verificatie is niet beschikbaar voor GB. Adresverificatie blijft mogelijk. |
| `customer_vat_invalid` | The VAT number is not valid. | O número de VAT não é válido. | Het VAT-nummer is ongeldig. |
| `customer_vat_valid` | VAT number is valid. The service did not return a registered name or address. | VAT válido. O serviço não retornou nome ou endereço registrado. | VAT-nummer is geldig. De dienst heeft geen geregistreerde naam of adres teruggegeven. |
| `customer_verified` | Customer verified. | Cliente verificado. | Klant geverifieerd. |
| `history_verification_osm_failed` | OpenStreetMap request failed | Falha na consulta ao OpenStreetMap | OpenStreetMap-verzoek mislukt |
| `history_verification_vies_failed` | VIES request failed | Falha na consulta ao VIES | VIES-verzoek mislukt |
| `history_verification_transport_failed` | Online verification transport unavailable | Transporte de verificação online indisponível | Transport voor online verificatie niet beschikbaar |
| `customer_verify_transport_missing` | Online verification is unavailable because neither cURL nor URL streams are available in PHP. | A verificação online está indisponível porque o PHP não oferece cURL nem streams de URL. | Online verificatie is niet beschikbaar omdat PHP geen cURL of URL-streams biedt. |
| `event_customer_verification_failed` | Customer verification failed | Falha na verificação do cliente | Klantverificatie mislukt |
| `database_updated` | Updated | Atualizado | Bijgewerkt |
| `database_summary` | Database {name} · {tables} tables · {migrations} migrations applied · version {version} | Banco {name} · {tables} tabelas · {migrations} migrações aplicadas · versão {version} | Database {name} · {tables} tabellen · {migrations} migraties toegepast · versie {version} |
| `database_technical_details` | Technical details | Detalhes técnicos | Technische details |
| `database_pending_count` | {count} migration(s) pending | {count} migração(ões) pendente(s) | {count} migratie(s) in afwachting |
| `database_update_button` | Update database… | Atualizar banco de dados… | Database bijwerken… |
| `confirm_and_update` | Confirm and update | Confirmar e atualizar | Bevestigen en bijwerken |
| `database_last_error` | Last migration error: {error} | Erro na última migração: {error} | Fout bij laatste migratie: {error} |
| `update_status_applied`, `update_status_started`, `update_status_failed`, `update_status_rolled_back` | Applied / Started / Failed / Reverted | Aplicada / Iniciada / Falhou / Revertida | Toegepast / Gestart / Mislukt / Teruggedraaid |
| `update_backup_created`, `update_migration_label` | Backup created / Migration: {file} | Backup criado / Migração: {file} | Back-up gemaakt / Migratie: {file} |
| `edit_short`, `deactivate_short`, `activate_short` | Edit / Deactivate / Activate | Editar / Desativar / Ativar | Bewerken / Deactiveren / Activeren |
| `date_not_recorded` | Date not recorded | Data não registrada | Datum niet geregistreerd |
| `session_max_hours` | Maximum session duration (hours) | Duração máxima da sessão (horas) | Maximale sessieduur (uren) |
| `rollback_intro` (updated) | Restores the files and version from the previous backup. Database migrations are not reverted. | Restaura os arquivos e a versão do backup anterior. As migrações do banco de dados não são revertidas. | Herstelt de bestanden en versie van de vorige back-up. Databasemigraties worden niet teruggedraaid. |

### History events translated in this patch

- `Customer verification failed` → EN “Customer verification failed” · PT “Falha na verificação do cliente” · NL “Klantverificatie mislukt”.
- The existing `System update started`, `System update applied`, and `Loading registered` translations were already present from the preceding release and remain covered by the event-map regression test.

## 6. Full “Novidades” page content in Portuguese

The page is ordered newest to oldest. “Data não registrada” is shown for older release notes whose source PATCH/CHANGELOG files did not record a release date; dates were not invented.

### 1.2.6 — 18-11-2026 · Instalada

- **Novo:** Uma área própria de Ajustes de página reúne alinhamento do CMR, calibração e configurações de etiquetas.
- **Novo:** Endereços e dados de VAT dos clientes podem ser verificados online, com sugestões que você pode aceitar ou continuar editando.
- **Novo:** A nova página Novidades reúne as melhorias das versões do fnControl.
- **Melhoria:** O estado do banco de dados e o histórico de atualizações ficaram mais fáceis de entender.
- **Melhoria:** Os detalhes dos envios mostram os responsáveis pelo nome e formatam os pesos conforme o idioma selecionado.

### 1.2.5 — 18-11-2026

- **Melhoria:** Administradores podem definir quem é responsável pela criação do envio e pelo registro do carregamento.
- **Correção:** Envios carregados não podem mais ser corrigidos.
- **Melhoria:** As telas de clientes, transportadoras e envios receberam melhorias de layout e histórico.

### 1.2.4 — Data não registrada

- **Melhoria:** As listas de envios ganharam paginação e ações mais claras.
- **Correção:** A entrada do horário de carregamento e os layouts das tabelas no celular foram corrigidos.

### 1.2.3 — Data não registrada

- **Novo:** O carregamento registra a data e o horário reais da operação.
- **Melhoria:** Os cartões do painel levam às listas e aos filtros correspondentes.

### 1.2.2 — Data não registrada

- **Melhoria:** O posicionamento do CMR, o peso e a prévia do envio foram aprimorados.

### 1.2.1 — Data não registrada

- **Melhoria:** A formatação dos endereços dos clientes e as permissões de exportação CSV foram aprimoradas.

### 1.2.0 — Data não registrada

- **Novo:** O fluxo do armazém ganhou controles mais claros para envios e paletes.

### 1.1.2 — Data não registrada

- **Novo:** A autenticação em duas etapas ajuda a proteger as contas dos usuários.

### 1.1.1 — Data não registrada

- **Novo:** A administração de usuários inclui papéis, permissões e controles de conta.
- **Melhoria:** Backups, ferramentas do banco de dados e atualizações pelo navegador foram aprimorados.

### 1.1.0 — Data não registrada

- **Novo:** Um painel renovado e telas adaptadas ao celular deixam o trabalho diário do armazém mais claro.
- **Melhoria:** A gestão de clientes, o histórico de envios e o fluxo de etiquetas com QR foram aprimorados.

### Versões 1.0.x — Data não registrada

- **Novo:** As primeiras versões trouxeram geração de CMR e etiquetas de paletes com QR, SH manual e fluxo de carregamento.
- **Melhoria:** Histórico, auditoria, backups, atualizações pelo navegador e melhorias de uso no armazém foram adicionados e aprimorados.

## 7. Tests and validation

- PHP lint: all application/view/language/test PHP files passed.
- PHP regression suite: **54/54 test files passed**.
- JavaScript syntax: all `public/assets/*.js` files passed `node --check`.
- CSP static test: no inline event attributes or `javascript:` in required PHP sources.
- Chromium regression tests passed:
  - Dashboard/Loading/CMR interaction and CSP smoke test at 390/768/1280 px.
  - v1.2.4 shipment action menus: 60/60 visible and clickable at 1280/1366/1920 px.
  - v1.2.4-pl1 mobile tables at 390 px.
  - v1.2.4-pl2 Loading mobile rows and 1280 px desktop carrier alignment.
  - Customers/Carriers action alignment at 1280/1568 px and mobile 390 px.
  - v1.2.6 Dashboard customer alignment (>300 px at 1280 px) and mobile page setup/verification panels at 390 px.
- Customer verification tests mock HTTP and cover timeout, address differences, invalid VAT, GB no-VIES behavior, the 1 request/second Nominatim throttle, disabling verification, and non-blocking save behavior.
- Migration contract test confirms the three idempotent column additions, two `INSERT IGNORE ... SELECT` permission copies, and absence of standalone SELECT/destructive statements.
- No production database or live Nominatim/VIES request was used during tests.

## 8. Expected behavior retained

Top 5 customers continues to use the customer name stored in each shipment snapshot. Therefore older shipments may still show names such as a customer name with old spacing (e.g. `Example SARL ,Branch`); this is expected and intentionally not rewritten by v1.2.6.

## 9. Package contract

- `requires`: `1.2.5`
- `version`: `1.2.6`
- `migrations`: `020_page_setup_customer_check.sql`
- Incremental only; manifest declares every ZIP payload file and SHA-256. `manifest.json` itself is excluded from its own hash list because it cannot contain a stable self-hash.
- No `config.php`, `storage/`, `install.lock`, or `public/install/`.
