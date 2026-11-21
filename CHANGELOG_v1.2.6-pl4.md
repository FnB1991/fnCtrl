# fnControl 1.2.6-pl4

- Fix: shipment action menus no longer flash at the top-left corner while opening or closing; the portal is revealed only after its final position is calculated.
- Fix: Customers verification and editing return to the same filtered page and the exact customer row, with a temporary highlight.
- Fix: a valid OpenStreetMap “no result” response is treated as a normal outcome and is not recorded as a technical failure; transport, HTTP and invalid-JSON failures remain logged.
- Improve: the mobile More menu uses left-aligned 48 px rows, consistent icons and separators, plus an equal-size EN/PT/NL segmented language selector.
- Fix: move optional customer VAT into the New CMR Recipient section, simplify the Responsible section, and preserve VAT when a CMR correction does not submit that field.
- Fix: an expired-session URL language parameter no longer overrides the user's saved language after login.
- No database migration. CMR PDF generation and shipment snapshots remain unchanged.
