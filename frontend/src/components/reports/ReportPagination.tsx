import { UiButton } from '../ui/UiButton'

/** Compact, shared preview pagination; distinct from the large selection-form actions. */
export function ReportPagination({ page, lastPage, busy, onPageChange }: {
  page: number
  lastPage: number
  busy: boolean
  onPageChange: (page: number) => void
}) {
  return <nav className="dba-pagination" aria-label="Report pages">
    <UiButton label="Previous" disabled={busy || page <= 1}
      onClick={() => onPageChange(Math.max(1, page - 1))}/>
    <span aria-live="polite">Page {page} / {lastPage}</span>
    <UiButton label="Next" disabled={busy || page >= lastPage}
      onClick={() => onPageChange(page + 1)}/>
  </nav>
}
