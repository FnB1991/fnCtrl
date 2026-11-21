# fnControl 1.2.6-pl3

- **Accessibility:** improve sidebar, mobile navigation, focus and form-field contrast; add translated skip-to-content links.
- **Shipment menus:** fix stacking by portaling the open menu to the page body; add keyboard focus/navigation and 400 ms mouse-leave closing.
- **OSM:** preserve typed house numbers when only the street is verified; store street-level verification as `osm-street`.
- **New CMR:** remove the optional save-customer checkbox and automatically create/link new customers in the shipment transaction, after address verification when enabled.
- **Corrections:** reuse an existing matching customer; update the same-SH automatically created customer only when no other shipments use it; otherwise create a new record.

No database migration. The CMR PDF generator and shipment snapshot construction are unchanged.
