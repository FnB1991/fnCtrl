# fnControl 1.1.1-pl2 — Patch report

**Requires:** `1.1.1-pl1`  
**Version:** `1.1.1-pl2`  
**Database migrations:** none (`manifest.migrations` is an empty list)

## 1. Cache-busting de arquivos estáticos

**Testado aqui**
- Added the shared `asset_url(string $path)` helper; it appends the target file's own `filemtime`.
- Applied it to static assets referenced by `render.php`, `login.php`, the Users view, and the installer.
- Ran `grep -rn '?v=1"' app public` and `grep -rnE '\?v=[0-9]{1,3}"' app public`: both returned no matches.
- `pl2_cache_busting_test.php` passed; `render.php` header/footer and installer/login views were executed.

**Pendente em produção**
- Confirm the first normal browser load after deployment requests the new `admin-users.js` URL and that no Ctrl+Shift+R is needed.

## 2. Segurança: somente Admin altera funções

**Testado aqui**
- `save_matrix`, `create_role`, `rename_role`, and `delete_role` now call `user_is_admin_actor($me)` on the server.
- The matrix tab is hidden for non-Admin users, and a direct matrix query falls back to Users.
- An Operator with `admin.users` was used against all four actions; each was rejected with the translated Admin-only message.
- `admin_view_action_test.php`: 42/42 actions/views passed; the simulated PL1-to-PL2 installation verified all 179 full-tree checksums.

**Pendente em produção**
- Verify with an Operator account that has `admin.users`, including direct POST requests outside the UI.

## 3. Dashboard Top 5

**Testado aqui**
- Numeric columns use 96 px width, 12 px left padding, right alignment, and no wrapping; the previous duplicate 64 px rules were removed.
- Browser measurements confirmed each heading ends before the next column at 1280 px and 768 px in EN, PT, and NL.

**Pendente em produção**
- Confirm the live dashboard with the production data and the actual browser font stack.

## 4. Matriz: alinhamento das caixas

**Testado aqui**
- Role matrix cells are centered; checkboxes remain 18 px, Admin remains grey/disabled, and the first column remains sticky.
- Chromium verified checkbox centers align with their role-column cells at 390 px.

**Pendente em produção**
- Visual confirmation on the production browser/device mix.

## 5. Janela Editar usuário

**Testado aqui**
- Rebuilt the exceptions area as a semantic three-column table: Permission, Role default, This user.
- Both checkbox columns are 18 px; role defaults are disabled/grey and user exceptions retain the accent color.
- Tabs use `role=tab`, `aria-selected`, `role=tabpanel`, the active 2 px accent underline, and the muted inactive state.
- Both tabs have Cancel and Save; Restore defaults remains on the left of the Permissions footer.
- Browser test opened Edit, clicked the actual Save button, captured the browser-generated POST, and verified the target URL is `index.php?p=users`, method POST, action `edit_user`, and user ID `2`. The fetch response was a controlled fixture so the dialog stayed open for inspection; this specifically exercises the DOM-clobbering-sensitive browser submission path and is not a direct POST-only test.
- Server-side save and exception actions were also executed by the PDO-compatible action harness.

**Pendente em produção**
- Confirm a real user edit persists against MySQL and that validation errors remain visible in the open dialog.

## 6. Selo Personalized

**Testado aqui**
- Replaced the inline generic badge with a separate lilac pill, 11 px, with 6 px spacing and the existing translated `personalized` key.
- Rendered Users view verified the separate badge markup.

**Pendente em produção**
- Confirm the pill with real customized user-permission rows and all three language settings.

## 7. Página Usuários

**Testado aqui**
- Add User is now a top-right primary button and opens the shared dialog, with its create form loaded on demand.
- Show deleted remains aligned to the Existing users heading with spacing before the table.
- Added 16 px separation after User rules; controls use the shared 36/44 px sizes.
- Users page and dialog views were executed with simulated PDO. Browser checks covered 390, 768, and 1280 px with no page-level horizontal overflow.

**Pendente em produção**
- Confirm user creation, deleted-user filtering, and touch-target sizing on the production browser/device mix.

## 8. Preview da etiqueta

**Testado aqui**
- Confirmed the existing Create/Correct preview already displays `WEIGHT / PALLET (AVG)`, matching the PDF. No source change was needed for this item.
- `pl3_regression_test.php` passed the preview/PDF title assertion.

**Pendente em produção**
- Visual confirmation in Create and Correct with the production browser cache after deployment.

## Regressão e validação geral

**Testado aqui**
- PHP lint: all PHP files passed.
- JavaScript syntax: `node --check public/assets/admin-users.js` and `node --check public/assets/app.js` passed.
- `lang_keys_test.php`: EN/PT/NL identical key sets; 519 literal translation references valid.
- Existing PHP regression suite passed, including `admin_view_action_test.php` (42/42), `pl2_view_render_test.php` (6/6), cache-busting test, and version sequence.
- Playwright/Chromium: responsive checks at 390/768/1280 px, matrix alignment, edit dialog permissions layout, browser-click Save submission, and Top 5 heading non-overlap in EN/PT/NL at 1280/768 px.
- `page_header()` and `page_footer()` were executed and their local static asset URLs verified.
- No database migration was required.

**Pendente em produção**
- Real MySQL persistence and final live visual confirmation after installing the patch.

