# fnControl 1.1.0

- **Requires:** 1.1.0-alpha6
- **Version:** 1.1.0
- **Patch type:** incremental
- **Database migrations:** none

## Included

### 1. Base visual system
- Added self-hosted Inter WOFF2 assets under `public/assets/fonts/`, including `Inter-Variable.woff2`, static weight faces for the standard UI weights and the complete SIL Open Font License.
- The variable face is locally assembled from the available Inter regular/bold masters; explicit static weight faces are included so the UI uses the intended weight at the common 100–900 stops.
- Removed the local-only Space Grotesk and JetBrains Mono declarations. Headings use Inter; SH identifiers use the system monospace stack.
- Added shared typography, control-height, radius and contrast tokens, tabular number styling, and the three button treatments: primary, secondary and danger.
- Applied the global accent link style. No font CDN or other external font request is used.

### 2. Screens
- Shipments filters now have visible labels in one grid and the requested SH/customer/CRN/PO placeholder.
- Rebuilt the shipment list as seven columns: SH/Rev, Customer/ISO, References, CMR and Loading status badges, Pallets/Quantity, Date and Actions. Planned carrier and gross weight remain available in the existing detail/history views and are no longer shown in the list.
- Shipment row actions are arranged on one line with Correct, Reprint and a More menu for History and Cancel.
- Dashboard pallet counts use localized singular/plural labels without the leading dot. A lone ranking card fills the row. The mobile chart displays the latest seven days.
- Label preview now shows only the SH value when available, including a manually typed SH; otherwise it shows the English text “SH manual required” in muted styling. The desktop preview is sticky above 1100 px. Removed the technical CMR positions note.
- Customer and Carrier edit/status actions use the shared button styles and mobile-sized targets.

### 3. Contrast
- Ctrl K uses `--muted-strong` and is hidden below 900 px.
- Small neutral UI text uses the stronger neutral token.

### 4. Mobile
- Replaced text-character navigation icons with the same SVG icon paths used by the sidebar.
- Mobile navigation uses five equal columns: Dashboard, New CMR, Shipments, Loading and More. Sign-out is not in the primary bar.
- More opens an upward sheet containing the remaining navigation items, language selector, Change password and Sign out last in red.
- Hid the topbar language links and Ctrl K badge below 900 px; search remains flexible. Language separators are vertical bars.
- Applied 44 px minimum touch targets for mobile links and controls.

### 5. Login
- Centered the login card vertically and horizontally.
- Sign in is full width; language links use the in-app vertical separator and 44 px targets.
- Login and Password labels use the shared 13 px semibold style.
- Added an accessible, translated Show/Hide password control with an eye SVG.

No business rules, SQL queries, permissions, CSRF handling, PDF generation or database schema were changed. The existing section 0 items from the visual audit were left intact.

## Testado aqui

- Re-extracted the supplied `fnControl_source_v1.1.0-alpha6.zip` into a clean baseline and ran `sha256sum -c CHECKSUMS.sha256`: **144/144 OK**. The baseline `VERSION` was `1.1.0-alpha6`.
- All PHP files pass `php -l`.
- `node --check public/assets/app.js`: passed.
- `public/assets/app.css` parsed with `tinycss2`: 482 rules, zero parse errors.
- `Inter-Variable.woff2` is a valid WOFF2 variable font with a `wght` axis declared from 100 to 900. The static Inter weight files and OFL license are included locally.
- EN/PT/NL translation key sets are identical. `tests/lang_keys_test.php` passes for every literal `t()` reference in `app/` and `public/`.
- `tests/final_visual_test.php`: 19/19 checks passed.
- All existing regression tests pass:
  - alpha2: 12 checks
  - alpha3: 26 checks
  - alpha4: 46 checks
  - alpha5: 35 checks
  - alpha6: 21 checks
  - client IP, dashboard translations, login throttle, language-key coverage and version sequence tests: passed.
- Static action audit: page-level search/filter controls are secondary; the only solid-red action is the final Confirm cancellation button. Loading Review/Confirm and the New Shipment submit branches are mutually exclusive in the UI.
- Mobile navigation markup contains four primary destinations plus More, SVG icon markup, and no sign-out form in the primary bar.
- No SQL migration was added.

### Critérios de aceite da seção 6

| # | Critério | Resultado |
|---:|---|---|
| 1 | Sem rolagem lateral em todas as telas, 390/768/1280 px | **Pendente em produção** |
| 2 | Envios em 1280 px cabe na área visível, com Ações visível | **Pendente em produção** |
| 3 | Campos e botões somente 36 ou 44 px | **Pendente em produção** |
| 4 | `document.fonts` confirma Inter carregada do próprio site | **Pendente em produção** |
| 5 | Nenhum link azul padrão do navegador | **Testado aqui** — regra global `a{color:var(--accent)}` |
| 6 | Uma ação primária por tela/janela; vermelho sólido só na confirmação final | **Pendente em produção** — auditoria estática passou; falta conferir a hierarquia visual no navegador |
| 7 | Barra inferior com cinco colunas iguais, SVG e sem Sair na barra | **Pendente em produção** — estrutura HTML/CSS verificada; falta conferir visualmente em dispositivo móvel |
| 8 | Todos os testes existentes passam, incluindo `lang_keys_test.php` | **Testado aqui** |
| 9 | Todos os arquivos do ZIP declarados no manifest | **Testado aqui** — verificação do ZIP antes da entrega |

## Pendente em produção

- Critérios **1–4**: fazer a conferência visual/autorizada no Chrome em 390, 768 e 1280 px. Em particular, confirmar a largura real da tabela Envios em 1280 px, as alturas computadas dos controles e `document.fonts.check('400 14px Inter')`.
- Critério **6**: conferir visualmente a hierarquia de botões em cada tela e janela, incluindo o fluxo sequencial Review/Confirm do Carregamento.
- Critério **7**: conferir a barra inferior e a folha Mais em um dispositivo móvel, incluindo safe-area e abertura/fechamento do bottom sheet.

O navegador de teste desta sessão bloqueou a navegação para os fixtures locais, portanto não foi possível afirmar uma validação visual real em browser. Os testes estáticos e de sintaxe foram executados; os itens acima devem ser confirmados após aplicar o patch sobre **1.1.0-alpha6**.

**Install target:** `1.1.0-alpha6` only. No database migration is required.
