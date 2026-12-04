# Retired browser tests (2.3.0)

These Chromium tests were written for screens that later releases replaced. They were never run in CI, and all eight
already failed on 2.2.3 (checked on 2026-12-04 against commit a85320d), so they test markup that no longer exists:

| Test | Why it no longer applies |
|---|---|
| `v123_chromium_browser_test.py`, `v124pl2_loading_mobile_browser_test.py` | Outbound no longer has the inline loading dialog (`.loading-open`); loading starts on the pallet scan page. |
| `v124_chromium_browser_test.py` | The Shipments row menu changed (`.shipment-more-menu`); `v126pl3_shipments_menu_browser_test.py` covers the current menu. |
| `v124pl1_mobile_browser_test.py` | Uses an old Outbound fixture; the live Outbound page has no horizontal overflow at 390 px (checked in 2.3.0). |
| `pl6_chromium_browser_test.py` | The correction dialog fixture message changed. |
| `admin_responsive_browser_test.py` | The Database page no longer has `#open-migration-confirm`. |
| `totp_chromium_browser_test.py` | The 2FA screens changed (remember-device and lockout). |
| `v126pl4_mobile_more_browser_test.py` | The More sheet layout changed (theme and language rows, 2.3.0 D4). |

They are kept for reference. Rewrite one against the current markup and move it back to `tests/` (and into
`tests/browser-tests.txt`) to run it in CI again.
