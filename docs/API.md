# fnCtrl integration API (v1)

Available from fnCtrl 2.8.0. The API lets a warehouse management system (WMS), ERP or order system send outbound
shipments to fnCtrl and follow their status. A shipment sent through the API is **not** printed automatically: it waits
in **Incoming orders** until an operator checks it in the New CMR form and prints the CMR. Printing creates the normal
fnCtrl shipment (SH number) and links it to the order.

```
WMS ──POST /v1/shipments──▶ Incoming orders ──operator prints──▶ shipment (SH) ──▶ loaded / cancelled
 ▲                                                                                       │
 └──────────────── webhook (signed) or GET /v1/shipments?updated_since= ◀───────────────┘
```

## Switching it on

1. Run database update 030 (General Settings › Database).
2. From fnCtrl 2.9.0 the licence must include the module **API & Webhooks** (`api`); without it the API answers as
   switched off and General Settings › API says so.
3. General Settings › API: tick **Switch the API on**.
4. Create a token. It is shown **once**; fnCtrl keeps only its SHA-256 fingerprint. Give it to the calling system and
   store it as a secret. Revoke it in the same screen; a revoked token is refused at once.
5. Optional: set a webhook address (https) and choose the events.

## Basics

| Item | Value |
| --- | --- |
| Base address | `https://<your fnCtrl address>/api/v1` (servers that do not send unknown paths to `index.php` can use `https://<address>/api.php?path=/v1/...`) |
| Transport | HTTPS only (behind a reverse proxy, `X-Forwarded-Proto: https` counts only from a trusted proxy, since 2.11.0) |
| Authentication | `Authorization: Bearer fnc_live_…` |
| Permissions (scopes) | `shipments:write` (create, cancel), `shipments:read` (read, list, CMR PDF), `shipments:read-all` (read every token's orders, see [Order isolation per token](#order-isolation-per-token)) |
| Format | JSON, UTF-8. Dates and times in UTC, ISO 8601 (`2026-12-08T10:15:00Z`) |
| Rate limit | 60 requests per minute per token (`429` with `Retry-After: 60`) |
| Body size | at most 64 KB |
| Errors | RFC 9457 `application/problem+json` (`type` is `about:blank`) with `status`, `code` and `detail` (and `errors` for `422`) |

The API shows only shipments that came in through the API. Shipments typed in fnCtrl by an operator are not visible.

### Order isolation per token

Since 2.11.0 every new token is **isolated**: it reads, lists, downloads the CMR PDF of and cancels only the orders it
sent itself. fnCtrl stores this as the scope `shipments:own`, added automatically when the token is created.

| Token | Read, list, CMR PDF | Cancel |
| --- | --- | --- |
| New token (scopes include `shipments:own`) | its own orders | its own orders |
| New token created with `shipments:read-all` (needs `shipments:read` too) | every API order | its own orders |
| Token created before 2.11.0 (neither `shipments:own` nor `shipments:read-all`) | every API order (unchanged) | every API order (unchanged) |

`shipments:read-all` is never granted implicitly: the administrator ticks it when the token is created. Existing tokens
keep their behaviour after the update; to isolate one, create a new token and revoke the old one.

An order of another token answers exactly like an order that does not exist (`404 not_found`, same text), so a token
cannot find out whether an order id or SH exists. The `Idempotency-Key` of `POST /v1/shipments` was already per token.

## Endpoints

### `GET /v1/ping`
Checks the token. `200 {"ok": true, "token": "WMS production", "scopes": [...], "version": "2.8.0"}`.

### `POST /v1/shipments` (scope `shipments:write`)
Sends one shipment. The header `Idempotency-Key` is **required** (1–100 characters: letters, digits, `. _ : -`). Send the
same key again when you retry: the same key with the same body returns the first order (`200`, header
`Idempotent-Replayed: true`); the same key with another body is `409 idempotency_key_reused`.

```json
{
  "external_ref": "SO-100234",
  "consignee": {
    "company": "Acme GmbH",
    "street": "Hauptstrasse 1",
    "postcode_city": "10115 Berlin",
    "country_iso": "DE",
    "email": "logistics@acme.example"
  },
  "pallets": 2,
  "cartons": 10,
  "gross_weight_kg": 350.5,
  "net_weight_kg": 320,
  "goods_description": "Computer parts",
  "references": [{"crn": "CRN-88812", "po": "PO-4410"}],
  "planned_carrier": "DSV",
  "planned_pickup_date": "2026-12-10",
  "planned_driver_name": "",
  "planned_truck_plate": "",
  "planned_trailer_plate": "",
  "instructions": ["Keep dry!"]
}
```

- `consignee.country` (a name) may be sent instead of `country_iso`. Either way it is stored as the full English name.
- `references`: up to 10, each an object `{crn, po}` or a plain string (the CRN). They follow the reference format of the
  installation, exactly as in the New CMR form.
- `planned_carrier` must be the name of an active carrier in fnCtrl (case is ignored), or left out.
- `consignee.email` is optional; when the customer has no e-mail address yet, it is kept for "Email CMR".
- The same checks as the New CMR form apply. A rejected request answers `422 validation_failed` with
  `errors: [{field, message}]`.

Answer `201`, header `Location: /api/v1/shipments/{id}`:

```json
{"id": 57, "sh": null, "status": "awaiting_print", "external_ref": "SO-100234", "references": [...],
 "consignee": {...}, "pallets": 2, "cartons": 10, "gross_weight_kg": 350.5, "planned_carrier": "DSV",
 "status_reason": null, "created_at": "...", "updated_at": "...", "customer_match": "existing"}
```

`customer_match` says whether fnCtrl already knows the consignee (`existing`) or will create it when the CMR is printed
(`new`).

### `GET /v1/shipments/{id or SH}` (scope `shipments:read`)
One order, by the `id` returned on creation or by its SH number once printed.

Statuses: `awaiting_print`, `rejected` (by an operator, `status_reason` says why), `cancelled`, `printed`, `loading`,
`loaded`. After printing the answer also has `sh`, `cmr_date`, `revision`, `printed_at`, `loaded_at`, `loaded_by`,
`truck_plate`, `cancelled_at`, `cancel_reason`. From 2.9.0 also `seal_number` (or `null`), `delivery_status`
(`not_delivered`, `delivered`, `delivered_with_reservations`, `refused`) and `delivered_at` (or `null`).

### `GET /v1/shipments?updated_since=2026-12-08T00:00:00Z&limit=50&after_id=0` (scope `shipments:read`)
Orders changed since a time, oldest id first, at most 100 per page. Use `next_after_id` from the answer for the next
page while `has_more` is true. Polling every few minutes is the alternative to the webhook. An isolated token (see
above) lists only its own orders. Since 2.11.0 a page is read with a fixed number of database queries, whatever its size;
the JSON of each order is the same as `GET /v1/shipments/{id}`.

### `POST /v1/shipments/{id or SH}/cancel` (scope `shipments:write`)
Body `{"reason": "Order withdrawn by customer"}` (3–500 characters). An order waiting in Incoming orders, or a printed
shipment that has not started loading, is cancelled. Anything else answers `409 not_cancellable`.

### `GET /v1/shipments/{id or SH}/cmr.pdf` (scope `shipments:read`)
The CMR of a printed shipment as a PDF with the full form, ready to print on plain paper.

## Webhook

When a webhook address is set, fnCtrl sends a `POST` with a JSON body for the chosen events:

| Event | When |
| --- | --- |
| `shipment.received` | an order was accepted by `POST /v1/shipments` |
| `shipment.printed` | an operator printed the CMR (the shipment now has an SH) |
| `shipment.corrected` | the shipment was corrected (new CMR revision or planned transport changed) |
| `shipment.loaded` | loading was confirmed |
| `shipment.loading_reverted` | a confirmed loading was undone |
| `shipment.cancelled` | the order or shipment was cancelled |
| `shipment.rejected` | an operator rejected the order in Incoming orders |
| `shipment.delivered` | proof of delivery recorded as delivered or delivered with reservations (2.9.0, licence module `pod`) |
| `shipment.refused` | proof of delivery recorded as refused (2.9.0, licence module `pod`) |
| `ping` | test event from General Settings › API |

```json
{"id": "6f1c…", "event": "shipment.loaded", "created_at": "2026-12-08T14:02:11Z", "data": { …same as GET… }}
```

Headers: `X-fnCtrl-Event`, `X-fnCtrl-Delivery` (delivery number), `X-fnCtrl-Signature: t=<unix time>,v1=<hex>`.

**Check the signature** before trusting a call: `v1` is HMAC-SHA256 of `"<t>.<raw body>"` with the signing secret shown
in General Settings › API. Reject calls whose `t` is more than 5 minutes old. Example (PHP):

```php
[$t, $v1] = [null, null];
foreach (explode(',', $_SERVER['HTTP_X_FNCTRL_SIGNATURE'] ?? '') as $part) {
    [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
    if ($k === 't') { $t = (int)$v; } elseif ($k === 'v1') { $v1 = $v; }
}
$body = file_get_contents('php://input');
$ok = $t && $v1 && abs(time() - $t) < 300 && hash_equals(hash_hmac('sha256', $t . '.' . $body, $secret), $v1);
```

Answer with any `2xx` within 5 seconds. Other answers and timeouts are retried after 1, 5, 15, 60, 180, 360 and 720
minutes (8 attempts), then the delivery is marked failed and written in History. Deliveries are sent right after the
change; retries are sent by the housekeeping task, so schedule `php bin/fncontrol-housekeeping.php --webhooks` every 5
minutes when you use the webhook. The address must be a public HTTPS server (no private or reserved network).

**Which addresses are accepted (2.11.0).** The request runs on the fnCtrl server, so the receiver must be a public
HTTPS server. fnCtrl resolves the host name once per delivery (A and AAAA records); if any address is not public, the
delivery is refused and retried like any other failure. The connection then goes to the address that was checked, with
the host name kept for SNI, the certificate check and the `Host` header, and without a proxy or redirect. A DNS answer
that changes between check and connection (DNS rebinding) therefore cannot point the request inside. Refused: IPv4
`0/8`, `10/8`, `100.64/10`, `127/8`, `169.254/16`, `172.16/12`, `192.0.0/24`, `192.0.2/24`, `192.88.99/24`, `192.168/16`,
`198.18/15`, `198.51.100/24`, `203.0.113/24`, `224/4`, `240/4`; IPv6 outside `2000::/3` (this covers `::1`, IPv4-mapped
and IPv4-compatible addresses, NAT64 `64:ff9b::/96`, `fc00::/7`, `fe80::/10`, multicast) and `2001::/23`, `2001:db8::/32`,
`2002::/16`, `3fff::/20`. An address typed as such an IP is refused when the settings are saved.
The same event can arrive more than once: use `id` to ignore repeats.

**Delivery guarantee (2.11.0): at least once.** Before sending, a worker claims the delivery with one atomic update that
reserves it for 10 minutes; only the worker that got the claim sends it, so the end of a web request and the cron task
never send the same delivery at the same moment. If the sending process stops after the claim (server restart, PHP
timeout), the delivery stays pending and is sent again by the next run once the 10 minutes have passed. A receiver
that answered `2xx` but whose answer was lost can therefore see the same `X-fnCtrl-Delivery` and `id` again.

## Errors

| Status | `code` | Meaning |
| --- | --- | --- |
| 400 | `idempotency_key_required`, `invalid_json`, `invalid_parameter` | the request is malformed |
| 401 | `invalid_token` | missing, unknown, expired or revoked token |
| 403 | `api_disabled`, `https_required`, `insufficient_scope` | switched off, plain HTTP, or the token lacks the permission |
| 404 | `not_found` | unknown order, or not sent through the API |
| 405 | `method_not_allowed` | |
| 409 | `idempotency_key_reused`, `not_cancellable` | |
| 413 | `too_large` | body over 64 KB |
| 415 | `json_required` | send `Content-Type: application/json` |
| 422 | `validation_failed`, `reason_required` | see `errors` |
| 429 | `rate_limited` | wait `Retry-After` seconds |
| 503 | `maintenance`, `not_installed` | try again later / run database update 030 |

## Security notes

- Tokens are random (190 bits), stored only as SHA-256, shown once, can expire (90 or 365 days, or never) and be revoked.
- Every request is checked for HTTPS, a valid token, its scope and the rate limit. No session or cookie is used.
- History records token creation and revocation, every order received, cancelled or rejected, and failed webhooks,
  with the user `api:<token name>`.
- The webhook secret is stored encrypted, like the 2FA secrets.
- Licensing: the API is not yet a separate licence module. It is off by default and switched on per installation.
