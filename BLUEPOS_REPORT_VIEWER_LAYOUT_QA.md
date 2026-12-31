# Populated DBA report preview and print correction

Scope: the shared Daily Business Activity / Daily Report Sheet family, **not**
the frozen specialized accounting or operational grid layouts.

- Screen: one workspace preview scroll owner for both axes, natural-height
  paper and intrinsic table widths, sticky compact toolbar/pager, and up to
  1680px paper width. The document viewport itself does not scroll horizontally.
- Explicit column roles distinguish dates, document IDs, codes and lot IDs
  (no wrapping), quantities/money/rates (right aligned, no truncation), and
  descriptions (bounded, wrap even for unusually long unbroken names). All
  roles describe fields, not their current string values. Numeric-looking
  tax IDs are rendered literally, not grouped as amounts. Export data, API
  contracts, permissions and posting logic remain unchanged.
- Print: DBA-only named A4 portrait/landscape pages, normal multi-page flow,
  repeated headers, visible exact identifiers and amounts for ordinary table
  widths, and wrapped cells instead of clipping for exceptionally wide grids.
  Print ignores screen zoom. Older report families' print rules are untouched.

## Reproduced and checked

Actual Chromium against the production frontend build and **synthetic API
fixtures** (not business/Alpha data): 24 populated entries per page, 48 in
the nested Day Book ledger, long unbroken names, invoice IDs, dates,
negative high-precision quantities, large values and unavailable amounts.

| Commission at 1366 × 768 | Before | After |
|---|---:|---:|
| First row height | 121 px | 50.25 px |
| Paper width | 1280 px | 1342 px |
| Paper client/scroll height | 483 / 3125 px | 1434 / 1434 px |
| First/last column | right edge clipped | all 12 columns visible |
| Scrolling | nested paper vertical | preview only |

Five populated report paths passed at each of 320, 375, 768, 1366 and 1920px,
light and dark (50 combinations): Salesman Commissions, Expiry Stock, FBR
Sales Register, Day Book with nested ledger, Product Profit/Loss. Assertions:
viewport width, natural paper height, key/amount cell roles, first and last
column reachability, toolbar and pager reachability, theme and row counts.
Commission paging and 75/125/150/175/200% zoom also passed. Real generated
PDFs for the final Commission/FBR/Expiry fixtures retain the last row and
rightmost amounts/status, repeat headers on multiple pages and have text
bounding boxes within the measured A4 pages. Baseline commission PDF omitted
the rightmost status column; final includes the full last invoice number,
amount and status. Final TypeScript, UI design, popup geometry, cache scope
checks and frontend build passed.

Remaining: user acceptance with real Alpha data, physical printer
alignment, other frozen report-family layout/reference comparison, and
unusually wide print variants not specifically fixture-verified. These
checks are not a claim of release readiness or accounting/FBR compliance.
No backend or schema change.
