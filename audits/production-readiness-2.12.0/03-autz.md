# 03 — Authorization matrix (fnCtrl 2.12.0, commit 1382fd72c8dfc311bce74d32a9eb91291c5484f5)

## Method

* **VERIFIED (live HTTP)**: every route was requested on the audit harness (see 00-base.txt, "Harness deviations") by five
  personas: anonymous, `view1` (system role Viewer), `mgr1` (custom role `usermgr` = `dashboard.view` + `admin.users`),
  `op1` (system role Operator), `admin` (system role Admin). Script: `evidence/authz_probe.py`; raw output:
  `evidence/03-authz-probe.json`. Each POST carried a valid CSRF token of that persona, so a 403 below is the
  permission check, not the CSRF check.
* Route inventory = `fn_page_routes()` (app/core/routes.php:14-46, 29 routes + 1 alias), `fn_endpoints()`
  (app/core/endpoints.php:18-35, 14), `fn_guarded_endpoints()` (app/core/endpoints.php:41-61, 16), every POST action name
  found in app/actions/*.php, the public entry scripts in public/, and the REST API (app/core/api.php:286-363).
* POST bodies use non-existent targets (`NOPE-0000`, id `999999`) so an allowed persona does not change data. Allowed
  = any answer other than 403/login (a validation error or a redirect back to the page means the request passed the
  permission check). 12 admin POSTs were **NOT RUN** (they would overwrite harness settings, run migrations, toggle
  maintenance or roll back an update); for those the "Admin" cell is `NOT-RUN` and the decision is taken from code only.
* Legend: `LOGIN` = 302 to login.php; `DENY-403` = server answered 403 "You do not have permission"; `REDIR->x` =
  302 to the page (action accepted or refused with a flash message); `405` = method not allowed; `NOT-RUN` see above.
* The roles' effective permissions come from the database (`role_permissions`, migration defaults) plus
  `permission_default()` (app/core/auth.php:487-518) and `permission_dependencies()` (app/core/auth.php:520-559),
  evaluated by `can()` (app/core/auth.php:675-722) and enforced by `require_perm()` (app/core/auth.php:832-848).
  Custom roles and per-user overrides change the result for real installations: the matrix is valid for the default
  role matrix shipped by the migrations.

## Matrix — web application (115 route/action probes × 5 personas)

| # | Method | Route (query) | Anonymous | Viewer | User manager (custom) | Operator | Admin | Where the server decides |
|---|---|---|---|---|---|---|---|---|
| 1 | GET | `dashboard` (`p=dashboard`) | LOGIN | 200 text/html | 200 text/html | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:17 dashboard.view; app/views/dashboard.php require_perm('dashboard.view') |
| 2 | GET | `setup` (`p=setup`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | app/core/routes.php:18 null -> app/pages/setup.php:13 require_perm('admin.settings') |
| 3 | GET | `references` (`p=references`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | app/core/routes.php:19 null -> app/pages/references.php:7 require_perm('admin.settings') |
| 4 | GET | `license` (`p=license`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:20 admin.settings |
| 5 | GET | `email-settings` (`p=email-settings`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:21 admin.settings; view re-check |
| 6 | GET | `api-settings` (`p=api-settings`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:22 admin.settings; view re-check |
| 7 | GET | `incoming-orders` (`p=incoming-orders`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:23 shipments.create; view re-check |
| 8 | GET | `shipment-templates` (`p=shipment-templates`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:24 shipments.templates; view re-check |
| 9 | GET | `new` (`p=new`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:25 shipments.create |
| 10 | GET | `new&edit` (`p=new&edit=NL2612-0002`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:79-81 (edit -> shipments.correct) |
| 11 | GET | `shipments` (`p=shipments`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:26 shipments.view |
| 12 | GET | `shipments&export` (`p=shipments&export=csv`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/csv | app/views/shipments.php:108 require_perm('shipments.export') |
| 13 | GET | `view(alias)` (`p=view`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | app/core/routes.php:64 alias -> shipments; public/index.php:82-84 require_perm(fn_route_permission) |
| 14 | GET | `detail` (`p=detail&sh=NL2612-0002`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:27 shipments.view |
| 15 | GET | `loading` (`p=loading`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:28 loading.view; view re-check |
| 16 | GET | `loading-scan` (`p=loading-scan&sh=NL2612-0002`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:29 loading.confirm; view re-check |
| 17 | GET | `print-docs` (`p=print-docs&sh=NL2612-0002`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:30 shipments.print; view re-check |
| 18 | GET | `customers` (`p=customers`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:31 customers.view |
| 19 | GET | `customers&export` (`p=customers&export=csv`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/csv | app/pages/customers.php:33 require_perm('customers.export') |
| 20 | GET | `customers-review` (`p=customers-review`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission) customers.view (app/core/routes.php:32) + Admin-role check app/pages/customers-review.php:7 |
| 21 | GET | `carriers` (`p=carriers`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:33 carriers.view |
| 22 | GET | `carriers&export` (`p=carriers&export=csv`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/csv | app/pages/carriers.php:20 require_perm('carriers.export') |
| 23 | GET | `users` (`p=users`) | LOGIN | DENY-403 | 200 text/html | DENY-403 | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:34 admin.users |
| 24 | GET | `settings` (`p=settings`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:72-77 + public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:35 admin.settings |
| 25 | GET | `history` (`p=history`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:36 history.view; view re-check |
| 26 | GET | `reports` (`p=reports`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:67-70 licence analytics + public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:37 reports.view |
| 27 | GET | `reports&export` (`p=reports&export=csv`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/csv | app/views/reports.php:27 require_perm('reports.export') |
| 28 | GET | `password` (`p=password`) | LOGIN | 200 text/html | 200 text/html | 200 text/html | 200 text/html | app/core/routes.php:38 null -> app/pages/password.php:6 require_login() (own account only) |
| 29 | GET | `update-database` (`p=update-database`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:39 admin.database |
| 30 | GET | `system-update` (`p=system-update`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:40 admin.updates |
| 31 | GET | `integrity` (`p=integrity`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:41 admin.integrity; view re-check |
| 32 | GET | `system-health` (`p=system-health`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:42 admin.integrity; view re-check |
| 33 | GET | `page-setup` (`p=page-setup`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission); app/core/routes.php:43 admin.page_setup |
| 34 | GET | `changelog` (`p=changelog`) | LOGIN | 200 text/html | 200 text/html | 200 text/html | 200 text/html | app/core/routes.php:44 null -> app/views/changelog.php:3 require_login() |
| 35 | GET | `search` (`p=search&q=NL2612-0002`) | LOGIN | 200 text/html | 200 text/html | REDIR->index.php?p=detail&sh=NL2612-0002 | REDIR->index.php?p=detail&sh=NL2612-0002 | app/core/routes.php:45 null -> app/views/search.php:4 require_login(); sections gated by can() at :15/:41/:51 |
| 36 | GET | `unknown-route` (`p=does-not-exist`) | 404 text/html | 404 text/html | 404 text/html | 404 text/html | 404 text/html | public/index.php:60-63 404 |
| 37 | GET | `label-test` (`p=label-test`) | LOGIN | REDIR->index.php?p=page-setup&tab=label | REDIR->index.php?p=page-setup&tab=label | REDIR->index.php?p=page-setup&tab=label | REDIR->index.php?p=page-setup&tab=label | app/core/endpoints.php:80 require_login() then redirect to page-setup (403 there for non-admin.page_setup) |
| 38 | GET | `user-dialog` (`p=user-dialog&id=2`) | LOGIN | DENY-403 | 200 text/html | DENY-403 | 200 text/html | app/core/endpoints.php:86 require_perm('admin.users'); app/views/user-dialog.php:33 Admin-target guard |
| 39 | GET | `session-status` (`p=session-status`) | LOGIN | 200 application/json | 200 application/json | 200 application/json | 200 application/json | app/core/endpoints.php:144 require_login() |
| 40 | GET | `country-iso` (`p=country-iso&country=NL`) | LOGIN | DENY-403 | DENY-403 | 200 application/json | 200 application/json | app/core/endpoints.php:160-162 any of customers.view/shipments.create/admin.settings/carriers.view |
| 41 | GET | `loading-data` (`p=loading-data`) | LOGIN | DENY-403 | DENY-403 | 200 application/json | 200 application/json | app/core/endpoints.php:171 require_perm('loading.view') |
| 42 | GET | `csrf-token` (`p=csrf-token`) | LOGIN | 200 application/json | 200 application/json | 200 application/json | 200 application/json | app/core/endpoints.php:189 require_login() |
| 43 | GET | `print-cmr` (`p=print-cmr&sh=NL2612-0002`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=print-docs&sh=NL2612-0002&only=cmr&first=&auto=1 | REDIR->index.php?p=print-docs&sh=NL2612-0002&only=cmr&first=&auto=1 | app/core/endpoints.php:439 require_perm('shipments.print') |
| 44 | GET | `print-labels` (`p=print-labels&sh=NL2612-0002`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=print-docs&sh=NL2612-0002&only=labels&first=&aut | REDIR->index.php?p=print-docs&sh=NL2612-0002&only=labels&first=&aut | app/core/endpoints.php:439 require_perm('shipments.print') |
| 45 | GET | `both` (`p=both&sh=NL2612-0002`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=print-docs&sh=NL2612-0002&only=&first=&auto=1 | REDIR->index.php?p=print-docs&sh=NL2612-0002&only=&first=&auto=1 | app/core/endpoints.php:439 require_perm('shipments.print') |
| 46 | GET | `pdf-cmr` (`p=pdf-cmr&sh=NL2612-0002`) | LOGIN | DENY-403 | DENY-403 | 200 application/pdf | 200 application/pdf | app/core/endpoints.php:445 require_perm('shipments.print') |
| 47 | GET | `pdf-cmr-multi` (`p=pdf-cmr-multi&sh=NL2612-0002,NL2612-0001`) | LOGIN | DENY-403 | DENY-403 | 200 application/pdf | 200 application/pdf | app/core/endpoints.php:496 require_perm('shipments.print') |
| 48 | GET | `shipment-file` (`p=shipment-file&id=1`) | LOGIN | DENY-403 | DENY-403 | 200 image/png | 200 image/png | app/core/endpoints.php:452 require_perm('shipments.view') (no per-object check: single-tenant, see IDOR) |
| 49 | GET | `pod-signature` (`p=pod-signature&id=1`) | LOGIN | DENY-403 | DENY-403 | 200 image/png | 200 image/png | app/core/endpoints.php:465 require_perm('shipments.view') |
| 50 | GET | `pdf-pod` (`p=pdf-pod&sh=NL2612-0001`) | LOGIN | DENY-403 | DENY-403 | 200 application/pdf | 200 application/pdf | app/core/endpoints.php:482 require_perm('shipments.view') |
| 51 | GET | `pdf-labels` (`p=pdf-labels&sh=NL2612-0002`) | LOGIN | DENY-403 | DENY-403 | 200 application/pdf | 200 application/pdf | app/core/endpoints.php:514-518 licence labels + require_perm('shipments.print') |
| 52 | GET | `calibration` (`p=calibration`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 application/pdf | app/core/endpoints.php:526 require_perm('admin.page_setup') |
| 53 | GET | `pdf-label-test` (`p=pdf-label-test`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 application/pdf | app/core/endpoints.php:530-533 licence labels + require_perm('admin.page_setup') |
| 54 | GET | `label-test-pdf` (`p=label-test-pdf`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 application/pdf | app/core/endpoints.php:530-533 |
| 55 | GET | `api-customers` (`p=api-customers&q=Ex`) | LOGIN | DENY-403 | DENY-403 | 200 application/json | 200 application/json | app/core/endpoints.php:578 require_perm('customers.view') |
| 56 | GET | `GET print-event` (`p=print-event`) | 405 text/html | 405 text/html | 405 text/html | 405 text/html | 405 text/html | app/core/endpoints.php:92 require_post() (405) |
| 57 | GET | `GET keepalive` (`p=keepalive`) | 405 text/html | 405 text/html | 405 text/html | 405 text/html | 405 text/html | app/core/endpoints.php:113 require_post() |
| 58 | GET | `GET loading-scan-api` (`p=loading-scan-api`) | 405 text/html | 405 text/html | 405 text/html | 405 text/html | 405 text/html | app/core/endpoints.php:204 require_post() |
| 59 | GET | `GET download-backup` (`p=download-backup&file=x`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 405 text/html | app/core/endpoints.php:544 require_perm('admin.database') then require_post() |
| 60 | POST | `print-event` (`p=print-event`) | LOGIN | DENY-403 | DENY-403 | 200 application/json | 200 application/json | app/core/endpoints.php:92-94 require_post+csrf_check+require_perm('shipments.print') |
| 61 | POST | `keepalive` (`p=keepalive`) | LOGIN | 200 application/json | 200 application/json | 200 application/json | 200 application/json | app/core/endpoints.php:113-115 require_login() |
| 62 | POST | `language-save` (`p=language-save`) | LOGIN | 422 application/json | 422 application/json | 422 application/json | 422 application/json | app/core/endpoints.php:125-127 require_login(); own user only (UPDATE ... WHERE id=current user) |
| 63 | POST | `loading-scan-api` (`p=loading-scan-api`) | LOGIN | DENY-403 | DENY-403 | 409 application/json | 409 application/json | app/core/endpoints.php:205-206 require_perm('loading.confirm'); manual entry downgraded without loading.manual_entry :210-213 |
| 64 | POST | `loading-scan-reset` (`p=loading-scan-reset`) | LOGIN | DENY-403 | DENY-403 | 422 application/json | 422 application/json | app/core/endpoints.php:253 require_perm('loading.confirm') |
| 65 | POST | `loading-save` (`p=loading-save`) | LOGIN | DENY-403 | DENY-403 | 422 application/json | 422 application/json | app/core/endpoints.php:310 require_perm('loading.confirm') |
| 66 | POST | `loading-save-batch` (`p=loading-save-batch`) | LOGIN | DENY-403 | DENY-403 | 422 application/json | 422 application/json | app/core/endpoints.php:376 require_perm('loading.confirm') |
| 67 | POST | `customers-verify-batch` (`p=customers-verify-batch`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 200 application/json | app/core/endpoints.php:396 require_perm(FN_ADMIN_ROLE_ONLY) |
| 68 | POST | `pdf-cmr-multi POST` (`p=pdf-cmr-multi`) | LOGIN | DENY-403 | DENY-403 | 404 text/plain | 404 text/plain | app/core/endpoints.php:496-499 require_perm('shipments.print') + csrf_check |
| 69 | POST | `download-backup` (`p=download-backup`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | 404 text/html | app/core/endpoints.php:544-551 require_perm('admin.database') + role==='admin' + password re-check :561-566 |
| 70 | POST | `api-customer-match` (`p=api-customer-match`) | LOGIN | DENY-403 | DENY-403 | 200 application/json | 200 application/json | app/core/endpoints.php:596-601 any of shipments.create/shipments.correct/customers.edit |
| 71 | POST | `api-customer-verify` (`p=api-customer-verify`) | LOGIN | DENY-403 | DENY-403 | 200 application/json | 200 application/json | app/core/endpoints.php:596-601 any of shipments.create/shipments.correct/customers.edit |
| 72 | POST | `detail:loaded` (`p=detail&sh=NOPE-0000`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=detail&sh= | REDIR->index.php?p=detail&sh= | app/actions/detail.php:12 require_perm('loading.confirm') |
| 73 | POST | `detail:cancel` (`p=detail&sh=NOPE-0000`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=detail&sh= | REDIR->index.php?p=detail&sh= | app/actions/detail.php:15 require_perm('shipments.cancel') |
| 74 | POST | `detail:email_cmr` (`p=detail&sh=NOPE-0000`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | REDIR->index.php?p=detail&sh= | app/actions/detail.php:18 require_perm('shipments.email') |
| 75 | POST | `detail:add_loading_photos` (`p=detail&sh=NOPE-0000`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=detail&sh= | REDIR->index.php?p=detail&sh= | app/actions/detail.php:28 require_perm('loading.confirm') |
| 76 | POST | `detail:record_pod` (`p=detail&sh=NOPE-0000`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=detail&sh= | REDIR->index.php?p=detail&sh= | app/actions/detail.php:36 require_perm('shipments.pod') |
| 77 | POST | `detail:save_template` (`p=detail&sh=NOPE-0000`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=detail&sh= | REDIR->index.php?p=detail&sh= | app/actions/detail.php:44 require_perm('shipments.templates') |
| 78 | POST | `detail:revert` (`p=detail&sh=NOPE-0000`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=detail&sh= | REDIR->index.php?p=detail&sh= | app/actions/detail.php:49 require_perm('loading.confirm') |
| 79 | POST | `shipments:reprint` (`p=shipments`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=shipments | REDIR->index.php?p=shipments | app/actions/shipments.php:14 require_perm('shipments.print') |
| 80 | POST | `shipments:cancel` (`p=shipments`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=shipments | REDIR->index.php?p=shipments | app/actions/shipments.php:36 require_perm('shipments.cancel') |
| 81 | POST | `shipments:revert` (`p=shipments`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=shipments | REDIR->index.php?p=shipments | app/actions/shipments.php:42 require_perm('loading.confirm') |
| 82 | POST | `shipments:loaded` (`p=shipments`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=shipments | REDIR->index.php?p=shipments | app/actions/shipments.php:45 require_perm('loading.confirm') |
| 83 | POST | `new (create)` (`p=new`) | LOGIN | DENY-403 | DENY-403 | 200 text/html | 200 text/html | public/index.php:82-84 require_perm(fn_route_permission) shipments.create; domain re-check domain_require() in app/core/shipments.php |
| 84 | POST | `new&edit (correct)` (`p=new&edit=NOPE-0000`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=shipments | REDIR->index.php?p=shipments | public/index.php:79-81 shipments.correct |
| 85 | POST | `incoming-orders:reject` (`p=incoming-orders`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=incoming-orders | REDIR->index.php?p=incoming-orders | public/index.php:82-84 require_perm(fn_route_permission) shipments.create |
| 86 | POST | `shipment-templates:delete` (`p=shipment-templates`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=shipment-templates | REDIR->index.php?p=shipment-templates | public/index.php:82-84 require_perm(fn_route_permission) shipments.templates |
| 87 | POST | `customers:toggle` (`p=customers`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=customers&q=&active=1&page=1#customer-999999 | REDIR->index.php?p=customers&q=&active=1&page=1#customer-999999 | app/actions/customers.php:14 require_perm('customers.edit') |
| 88 | POST | `customers:import_cancel` (`p=customers`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=customers&q=&active=1&page=1 | REDIR->index.php?p=customers&q=&active=1&page=1 | app/actions/customers.php:14 require_perm('customers.edit') |
| 89 | POST | `customers-review:resolve` (`p=customers-review`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | REDIR->index.php?p=customers-review | app/actions/customers-review.php:8 require_perm(FN_ADMIN_ROLE_ONLY) |
| 90 | POST | `customers-review:merge_confirm` (`p=customers-review`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | REDIR->index.php?p=customers-review | app/actions/customers-review.php:8,66 require_perm(FN_ADMIN_ROLE_ONLY) |
| 91 | POST | `carriers:toggle` (`p=carriers`) | LOGIN | DENY-403 | DENY-403 | REDIR->index.php?p=carriers&q=&active=&page=1#carrier-999999 | REDIR->index.php?p=carriers&q=&active=&page=1#carrier-999999 | app/actions/carriers.php:14 require_perm('carriers.edit') |
| 92 | POST | `reports:save_filter` (`p=reports`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | REDIR->index.php?p=reports | public/index.php:67-70 + app/actions/reports.php:17 require_perm('reports.view') |
| 93 | POST | `reports:delete_filter` (`p=reports`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | REDIR->index.php?p=reports | app/actions/reports.php:25 require_perm('reports.view'); scoped by user_id (app/core/reports.php:310) |
| 94 | POST | `users:add` (`p=users`) | LOGIN | DENY-403 | REDIR->index.php?p=users | DENY-403 | REDIR->index.php?p=users | public/index.php:82-84 require_perm(fn_route_permission) admin.users; app/pages/users.php:38-45 role guard |
| 95 | POST | `users:edit_user` (`p=users`) | LOGIN | DENY-403 | REDIR->index.php?p=users | DENY-403 | REDIR->index.php?p=users | public/index.php:82-84 require_perm(fn_route_permission) admin.users; app/pages/users.php:23-33 target guard |
| 96 | POST | `users:save_user_permissions` (`p=users`) | LOGIN | DENY-403 | REDIR->index.php?p=users | DENY-403 | REDIR->index.php?p=users | public/index.php:82-84 require_perm(fn_route_permission) admin.users; target guard; admin.* skipped for non-admin actor app/actions/users.php:160-166 |
| 97 | POST | `users:temporary_password` (`p=users`) | LOGIN | DENY-403 | 422 application/json | DENY-403 | 422 application/json | public/index.php:82-84 require_perm(fn_route_permission) admin.users; target guard app/actions/users.php:195 |
| 98 | POST | `users:delete_user` (`p=users`) | LOGIN | DENY-403 | REDIR->index.php?p=users | DENY-403 | REDIR->index.php?p=users | public/index.php:82-84 require_perm(fn_route_permission) admin.users; target guard app/actions/users.php:213 |
| 99 | POST | `users:save_matrix` (`p=users`) | LOGIN | DENY-403 | REDIR->index.php?p=users | DENY-403 | NOT-RUN | app/actions/users.php:235 Admin role only (user_is_admin_actor) |
| 100 | POST | `users:create_role` (`p=users`) | LOGIN | DENY-403 | REDIR->index.php?p=users | DENY-403 | REDIR->index.php?p=users | app/actions/users.php:268 Admin role only |
| 101 | POST | `users:delete_role` (`p=users`) | LOGIN | DENY-403 | REDIR->index.php?p=users | DENY-403 | REDIR->index.php?p=users | app/actions/users.php:311 Admin role only |
| 102 | POST | `users:unblock_ip` (`p=users`) | LOGIN | DENY-403 | REDIR->index.php?p=users | DENY-403 | REDIR->index.php?p=users | app/actions/users.php:332 Admin role only |
| 103 | POST | `settings (save)` (`p=settings`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | NOT-RUN | public/index.php:82-84 require_perm(fn_route_permission) admin.settings |
| 104 | POST | `email-settings:test` (`p=email-settings`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | NOT-RUN | public/index.php:82-84 require_perm(fn_route_permission) admin.settings |
| 105 | POST | `api-settings:revoke_token` (`p=api-settings`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | REDIR->index.php?p=api-settings | public/index.php:82-84 require_perm(fn_route_permission) admin.settings |
| 106 | POST | `license:check` (`p=license`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | NOT-RUN | public/index.php:82-84 require_perm(fn_route_permission) admin.settings |
| 107 | POST | `page-setup (save)` (`p=page-setup`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | NOT-RUN | public/index.php:82-84 require_perm(fn_route_permission) admin.page_setup |
| 108 | POST | `setup:skip` (`p=setup`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | NOT-RUN | app/pages/setup.php:13 require_perm('admin.settings') (route null) |
| 109 | POST | `references (save)` (`p=references`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | NOT-RUN | app/pages/references.php:7 require_perm('admin.settings') (route null) |
| 110 | POST | `update-database:migrate` (`p=update-database`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | NOT-RUN | public/index.php:82-84 require_perm(fn_route_permission) admin.database |
| 111 | POST | `update-database:backup` (`p=update-database`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | NOT-RUN | public/index.php:82-84 require_perm(fn_route_permission) admin.database |
| 112 | POST | `system-update:rollback` (`p=system-update`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | NOT-RUN | public/index.php:82-84 require_perm(fn_route_permission) admin.updates |
| 113 | POST | `system-update:manual_maintenance_toggle` (`p=system-update`) | LOGIN | DENY-403 | DENY-403 | DENY-403 | NOT-RUN | public/index.php:82-84 require_perm(fn_route_permission) admin.updates |
| 114 | POST | `password:totp_remove_all` (`p=password`) | LOGIN | REDIR->index.php?p=password | REDIR->index.php?p=password | REDIR->index.php?p=password | NOT-RUN | app/pages/password.php:6 require_login(); own account only (WHERE user_id = current user) |

### Public entry scripts (anonymous, live)

| Script | Anonymous result | Where decided |
|---|---|---|
| `login.php` | 200 | public by design |
| `logout.php` GET | 405 | public/logout.php:5 require_post() |
| `logout.php` POST without token | 419 | public/logout.php:6 csrf_check() |
| `password-link.php`, `?forgot=1` | 302 (e-mail feature off in harness) | public/password-link.php; token looked up by SHA-256 hash (app/core/password_links.php:46-53) |
| `pod.php?sh=NL2612-0001&t=<wrong>` | 200 page with "link invalid", no shipment data | public/pod.php:24 pod_token_valid() = HMAC-SHA256 truncated to 128 bits, hash_equals (app/core/pod.php:59-66) |
| `privacy.php` | 200 | public by design |
| `health.php` | 200 `{"status":"ok"}` only | public/health.php (no version/data) |
| `image.php?name=x.png` | 404 | public/image.php:11-21: basename + `[A-Za-z0-9._-]` + only files in storage/uploads with MIME png/jpeg/svg; **no authentication by design** (logo) |
| `api.php`, `/api/v1/ping` without token | 401 problem+json | app/core/api.php:297-300 |

### Matrix — REST API tokens (live, `evidence/03-api-token-isolation.txt`)

Tokens created through Settings › API by the admin. Token A and B = `shipments:write shipments:read` (the server adds
`shipments:own`, app/core/api.php:64-66); C = `shipments:read shipments:read-all`; D = `shipments:read` (+own).

| Request | A (owner) | B (other own token) | C (read-all) | D (read only) | Where decided |
|---|---|---|---|---|---|
| `POST /v1/shipments` | 201 | (not run) | (not run) | 403 insufficient_scope | api.php:314-316 |
| `GET /v1/shipments/1` (A's order) | 200 | **404** | 200 | **404** | api.php:327-333 + api_find() owner filter api.php:558, 571 |
| `POST /v1/shipments/1/cancel` | 200 | **404** | 403 insufficient_scope | 403 insufficient_scope | api.php:335-337, api_cancel() owner limit forWrite api.php:691 |
| `GET /v1/shipments` (list) | 1 item | 0 items | 1 item | — | api_list_orders(owner) api.php:318-320 |
| `GET /v1/shipments/NL2612-0002` (created in the UI, not via API) | — | — | 404 | — | api_find() returns only shipments with an api_inbound row, api.php:574-575 |
| invalid token | 401 | | | | api.php:297-300 |
| Session cookie on API answer | none (`Set-Cookie` absent) | | | | public/api.php:9 FNCONTROL_NO_SESSION |

## Findings

### Routes that depend only on hiding the button in the front end
**None found (VERIFIED for the 115 probes above).** Every persona that should not have a permission received a
server-side 403 or a redirect to login. Specifically checked UI-hidden capabilities:

| Capability hidden in the UI | Server enforcement | Evidence |
|---|---|---|
| Export CSV buttons (shipments/customers/carriers/reports) | require_perm('*.export') app/views/shipments.php:108, app/pages/customers.php:33, app/pages/carriers.php:20, app/views/reports.php:27 | rows `*&export`: Operator DENY-403 |
| "Responsible"/"Loaded by" user picker | requested user ignored without the permission: resolve_shipment_responsible() app/core/helpers.php:74-90, used at app/core/shipments.php:537, :984 | code only (NOT exercised live) |
| Manual typing of a pallet code | downgraded to camera (signed token required) without loading.manual_entry: app/core/endpoints.php:210-213 | code only |
| Role matrix / roles / unblock IP for a non-admin user manager | user_is_admin_actor() app/actions/users.php:235, 268, 291, 311, 332 | evidence/03-escalation-probe.txt |
| Admin.* permissions in a non-admin manager's per-user editor | skipped server-side app/actions/users.php:160-166 | DB check after the probe: op2 received no admin.* row |

### Routes without a server check
**None among the probed routes (VERIFIED).** Five page routes have **no route-level permission** (`null` in
app/core/routes.php:18, 19, 38, 44, 45: setup, references, password, changelog, search) and rely on a check inside
app/pages or app/views. All five were confirmed live: setup/references 403 for non-admins; password, changelog and
search need only a session by design, and search shows only sections the user may see (Viewer search for an SH or a
customer name returned no data: evidence/03-idor-extra.txt). This is a single-layer check (no defence in depth):
**rating LOW** — a future refactor that stops loading app/pages/setup.php or app/pages/references.php before the
view would open those pages to every signed-in user.

### A-01 (MEDIUM, design) — a non-admin "user manager" effectively holds every non-admin permission
VERIFIED live (evidence/03-escalation-probe.txt, DB rows listed there): a user with `admin.users` but not the Admin
role (custom role `usermgr`) is correctly refused admin roles, admin.* permissions, the role matrix, admin accounts
and self-elevation. But the same user **can**:
1. grant any non-admin permission to any non-admin user — including `reports.export`, `shipments.email`,
   `customers.export`, `shipments.export` (probe: op2 received reports.view/reports.export/shipments.email);
2. generate a temporary password for any non-admin user and receives it in clear in the JSON answer
   (app/actions/users.php:184-202; probe: `password_returned=yes`), i.e. take over that account;
3. create a new non-admin user with a password they choose (app/actions/users.php:17-57) and then grant it (1).
So `admin.users` (non-admin) = all customer, shipment, report and export data. Nothing in the UI says so. Whether this
is acceptable is an owner decision; it is not a bypass of the admin boundary.

### A-02 (INFO, design) — no object-level ownership (single-tenant)
There is no warehouse/tenant column (`grep -rli "warehouse_id\|tenant" app sql` returns nothing). Every object is
global to the installation; authorization is per permission, not per owner. Consequences, VERIFIED or read in code:

| id parameter | Validated against requester? | Evidence |
|---|---|---|
| `sh` (detail, print, pdf-*, loading-*, new&edit, actions) | No owner concept; permission only. Unknown SH → 404/redirect | probes; get_shipment() |
| `shipment-file&id`, `pod-signature&id` | No; any `shipments.view` user reads any photo/signature (op1 read a file uploaded by admin: 200). Path from DB, `..` refused, app/core/shipment_files.php:209-211, app/core/endpoints.php:471 | evidence/03-idor-extra.txt |
| `user-dialog&id`, users actions `id` | Yes: admin targets refused for non-admins (app/views/user-dialog.php:33; app/pages/users.php:23-33); self-changes of role/permissions refused | evidence/03-idor-extra.txt, 03-escalation-probe.txt |
| `reports` `filter_id` | Yes: `WHERE user_id=? AND id=?` app/core/reports.php:282, 303, 310 | code |
| `password` `device_id` (trusted devices) | Yes: `WHERE id=? AND user_id=?` app/actions/password.php:93-99 | code |
| `language-save` | own user only (`WHERE id=current user`) app/core/endpoints.php:136 | code |
| `shipment-templates` `template_id` | No: any `shipments.templates` user deletes any template (app/core/shipment_templates.php:89-96; `created_by` is stored but not checked) | code |
| `customers`/`carriers` `id`, `incoming-orders` `id` | No owner concept; permission only | code |
| `api-settings` `token_id` | Admin settings only | probe |
| REST API order id / SH | Yes, per token (`shipments:own`), see API matrix | evidence/03-api-token-isolation.txt |
| `pod.php` `sh` + `t` | Yes: HMAC token per SH | app/core/pod.php:59-66 |

### A-03 (LOW) — licence module gates not exercised
The harness runs on the 3-day trial, which enables every module. The licence-only refusals (`analytics`, `labels`,
`pod`, `api`, `verification`, read-only mode) were **NOT VERIFIED live**; code paths: public/index.php:67-70,
app/core/endpoints.php:514-518, 530-533, 398-404, app/core/license.php:289 license_perm_allowed(), app/core/api.php:365-389.

## NOT VERIFIED / not covered
* Custom roles other than `usermgr`, and per-user overrides other than those in the escalation probe.
* Behaviour behind Cloudflare/CloudPanel (client IP, X-Forwarded-Proto) — harness had no proxy.
* The 12 admin POSTs marked NOT-RUN (decision read from code).
* Every sub-action of the Settings tabs and of page-setup (covered only by the route permission check).
* Production configuration (role matrix in the production database may differ from defaults).
