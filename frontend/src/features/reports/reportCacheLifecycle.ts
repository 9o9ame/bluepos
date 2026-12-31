import type { QueryClient } from '@tanstack/react-query'

/** Report data must be isolated from the old location during a branch switch. */
export const REPORT_SCOPE_QUERY_KEY = 'report-scope'

export function cancelReportRequests(client: QueryClient) {
  return client.cancelQueries({ queryKey: [REPORT_SCOPE_QUERY_KEY] })
}

export function markReportsStaleAfterBranchChange(client: QueryClient) {
  return client.invalidateQueries({ queryKey: [REPORT_SCOPE_QUERY_KEY], refetchType: 'none' })
}
