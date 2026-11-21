# fnControl 1.1.1-pl4

**Requires:** 1.1.1-pl3  
**Scope:** Remove the visible keyboard shortcut keycap from the shared topbar.

## Changes

- Removed the `<kbd>Ctrl K</kbd>` node from the shared topbar HTML in `app/core/render.php`. The login page has no corresponding keycap markup.
- Removed CSS rules that existed only to style or hide that keycap, including responsive overrides.
- Changed the global search form/input to flex into the space remaining before the top actions.
- Kept `public/assets/app.js` unchanged. Its existing Ctrl/Cmd+K listener still focuses and selects `#global-search-input`.

## Validation

| Check | Result |
|---|---|
| Execute shared `page_header()` and `page_footer()` | Passed |
| Rendered `.topbar kbd` is absent | Passed |
| Ctrl+K focuses and selects the search input | Passed in Chromium |
| Meta+K focuses and selects the search input | Passed in Chromium |
| No horizontal overflow at 390 / 768 / 1280 px | Passed in Chromium |
| PHP lint and existing regression suite | Passed |
| ZIP manifest and file SHA-256 validation | Passed |

**Not changed:** database schema, SQL, permissions, business logic, login behavior, and keyboard shortcut implementation.

No database migration required.
