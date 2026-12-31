import { useAuth } from '../auth/AuthProvider'

import { REPORT_SCOPE_QUERY_KEY } from './reportCacheLifecycle'
export { REPORT_SCOPE_QUERY_KEY } from './reportCacheLifecycle'

/** Query cache values depend on the active identity and stock location. */
export function useReportScope() {
  const { session } = useAuth()
  const scope = [REPORT_SCOPE_QUERY_KEY, session?.tenant.ulid, session?.branch.ulid, session?.warehouse.ulid, session?.membership.ulid] as const
  // Same tenant membership may reuse its selection when changing branch; the
  // actual report/picker data is always fetched within the full location scope.
  const owner = session ? JSON.stringify([session.tenant.ulid, session.membership.ulid]) : null
  return { session, scope, owner, ready: Boolean(session) }
}
