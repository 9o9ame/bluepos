import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { fetchBranches, switchBranch } from '../../api/branches'
import { ApiClientError } from '../../api/client'
import type { AuthSession } from '../../types/auth'
import { cancelReportRequests, markReportsStaleAfterBranchChange, REPORT_SCOPE_QUERY_KEY } from '../../features/reports/reportCacheLifecycle'
import { UiSelect } from '../ui/UiSelect'

type BranchSwitcherProps = {
  session: AuthSession
}

export function BranchSwitcher({ session }: BranchSwitcherProps) {
  const queryClient = useQueryClient()
  const branchesQuery = useQuery({
    queryKey: ['branches'],
    queryFn: fetchBranches,
  })

  const switchMutation = useMutation({
    mutationFn: switchBranch,
    // Cancel before changing the server-side branch. An in-flight request must
    // not populate an old-location cache key with data from the new session.
    onMutate: async () => {
      await cancelReportRequests(queryClient)
    },
    onSuccess: (nextSession) => {
      queryClient.setQueryData(['auth', 'me'], nextSession)
      // Invalidation would normally refetch active queries synchronously,
      // before React commits the new session. Only mark reports stale. Their
      // new location key will fetch on render; all other queries keep their
      // existing automatic invalidation behavior.
      void markReportsStaleAfterBranchChange(queryClient)
      void queryClient.invalidateQueries({ predicate: (query) => query.queryKey[0] !== 'auth' && query.queryKey[0] !== REPORT_SCOPE_QUERY_KEY })
    },
    onError: () => {
      void queryClient.invalidateQueries({ queryKey: [REPORT_SCOPE_QUERY_KEY] })
    },
  })

  const branches = branchesQuery.data ?? [session.branch]
  const error = switchMutation.error instanceof ApiClientError ? switchMutation.error.message : null

  return (
    <label className="titlebar-meta">
      <span>Branch</span>
      <UiSelect
        triggerClassName="titlebar-select"
        aria-label="Active branch"
        value={session.branch.ulid}
        options={branches.map((branch) => ({
          value: branch.ulid,
          label: `${branch.code} — ${branch.name}`,
        }))}
        disabled={branchesQuery.isLoading || switchMutation.isPending}
        onChange={(next) => {
          if (next !== session.branch.ulid) {
            void switchMutation.mutateAsync(next)
          }
        }}
      />
      {error ? <span className="text-red-700">{error}</span> : null}
    </label>
  )
}
