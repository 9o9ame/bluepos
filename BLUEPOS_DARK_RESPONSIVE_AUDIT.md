# BluePOS dark mode and responsive regression audit

2026-12-30 — based on main b7da692.

## Corrected defects

- Shared Simple/Table Dropdown and multi-select: fixed portalled menu widths larger than the screen, wrong-side opening when neither side could fit the desktop menu, and forced minimum heights that clipped short viewports. Table column headings and rows scroll together without changing their desktop column definitions.
- Theme: solid accent controls use matching foreground ink in dark mode; selected dropdown rows and report options use readable theme surfaces. Fixed platform header/action contrast, and applied the same token to legacy POS, Definition, barcode and calendar states.
- Shared standard modals use the dynamic viewport and wrap footer actions. Dialog contents scroll inside the modal.
- Super Admin: narrow screens retain a compact vertical rail rather than a tall sidebar above the workspace. Navigation remains accessible by its name, account dropdown is bounded by the screen, and legacy data tables scroll independently of the main pane. Plans and permission controls wrap. Populated tenant detail status actions wrap on phones; tenant, platform-user and role editors use graduated one/two/four-column layouts.
- Purchase list filter fields, Product Tabular set-text control, Stock Taking toolbar, and Attendance mapping controls fit smaller viewports. Sales Invoice and other approved dense desktop layouts retain their intentional internal horizontal scroll, not an unapproved redesign.

## Verification

- Added five deterministic shared popup geometry regression cases to the existing `npm run ui:check`, including 320px narrow and short landscape viewport geometry.
- Actual Chromium component fixture at 320 × 568: table dropdown with a 720px requested minimum remains inside the viewport, table columns can scroll, option selection works, multi-select remains in the viewport, and a six-action modal footer wraps while form content scrolls.
- Browser route sweep uses isolated synthetic login and read-only/empty or unavailable API responses. It checks entry layout only; it does not establish that every real-data report, edit form, print dialog, and hardware interaction is accepted. Some data-dependent routes require a real authorized session. No production data or credentials used.
- Browser acceptance matrix: 320/375px phone, 768px tablet, 1366px desktop; Light/Dark/System, all six primary themes, Classic/Hybrid/Advanced, Compact/Comfortable, keyboard and touch. Verify populated lists, filter entry, dropdown selection, modal footers, dialogs, long names, viewports with mobile keyboard, report viewers/printing and actual devices in the local environment.
- No backend logic, database migration, financial posting, API permission, or production deployment changes.

Pre-deployment: complete the live authenticated acceptance matrix. Do not claim all populated states have been verified from the isolated fixtures.
