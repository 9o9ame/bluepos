import { test } from 'node:test'
import assert from 'node:assert/strict'
import { QueryClient, QueryObserver } from '@tanstack/react-query'
import { cancelReportRequests, markReportsStaleAfterBranchChange, REPORT_SCOPE_QUERY_KEY } from '../src/features/reports/reportCacheLifecycle.ts'
import { readPreviewSelection, savePreviewSelection } from '../src/features/reports/previewSelection.ts'

const key = (branch) => [REPORT_SCOPE_QUERY_KEY, 'tenant', branch, 'warehouse-'+branch, 'member', 'report']
const tick = () => new Promise(resolve => setTimeout(resolve, 10))

test('branch transition cancels old requests, marks old data stale without refetch, and keeps own cached values', async () => {
  const client = new QueryClient({defaultOptions:{queries:{retry:false, staleTime:Infinity}}})
  let branch = 'A', requestCount = 0, release
  let delayed = false, aborted = false
  const queryFn = async ({signal}) => {
    const requested = branch
    requestCount++
    if (delayed) {
      signal.addEventListener('abort', () => { aborted = true }, {once:true})
      await new Promise(resolve => {release = resolve})
    }
    return requested
  }
  const observer = new QueryObserver(client,{queryKey:key('A'),queryFn})
  const unsubscribe=observer.subscribe(()=>{})
  try {
    await tick()
    assert.equal(client.getQueryData(key('A')),'A')
    delayed=true
    void observer.refetch()
    await tick()
    assert.equal(requestCount,2)
    await cancelReportRequests(client)
    assert.equal(aborted,true)
    branch='B'
    await markReportsStaleAfterBranchChange(client)
    // A report observer is still mounted when branch mutation resolves.
    // Invalidate must NOT start another request with old A's cache key.
    await tick()
    assert.equal(requestCount,2)
    assert.equal(client.getQueryState(key('A')).isInvalidated,true)
    release(); delayed=false
    observer.setOptions({queryKey:key('B'),queryFn})
    await tick()
    assert.equal(client.getQueryData(key('A')),'A')
    assert.equal(client.getQueryData(key('B')),'B')
    branch='A'
    await cancelReportRequests(client)
    await markReportsStaleAfterBranchChange(client)
    observer.setOptions({queryKey:key('A'),queryFn})
    await tick()
    assert.equal(observer.getCurrentResult().data,'A')
    assert.equal(client.getQueryData(key('B')),'B')
  } finally { unsubscribe(); client.clear() }
})

test('preview selection stored by tenant membership, never read from a different user or legacy unscoped snapshot', () => {
  const storage = new Map()
  globalThis.sessionStorage = { setItem:(key,value)=>storage.set(key,value), getItem:key=>storage.get(key)??null }
  try {
    const a=JSON.stringify(['tenant-a','membership-a'])
    const b=JSON.stringify(['tenant-a','membership-b'])
    const c=JSON.stringify(['tenant-b','membership-a'])
    const selection={date:'2026-12-31', account_type_ulids:['account-a']}
    savePreviewSelection(a,'balance-sheet',selection)
    assert.deepEqual(readPreviewSelection(a,'balance-sheet'),selection)
    assert.equal(readPreviewSelection(b,'balance-sheet'),null)
    assert.equal(readPreviewSelection(c,'balance-sheet'),null)
    assert.equal(readPreviewSelection(null,'balance-sheet'),null)
    sessionStorage.setItem('bluepos:report-selection:legacy',JSON.stringify(selection))
    assert.equal(readPreviewSelection(a,'legacy'),null)
  } finally { delete globalThis.sessionStorage }
})
