import { useReportScope } from '../features/reports/reportScope'
import { UiDateRangePicker } from '../components/ui/UiDateRangePicker'
import { UiSkeleton } from '../components/ui/UiSkeleton'
import { Fragment, useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useLocation } from 'react-router-dom'
import { apiFetch } from '../api/client'
import { UiButton } from '../components/ui/UiButton'
import { ReportViewerToolbar } from '../components/reports/ReportViewerToolbar'
import { useWorkspace } from '../features/workspace/WorkspaceProvider'
import './TotalTurnoverReportPage.css'

type AccountType = { ulid: string; name: string }
type Row = { name: string; purchases: string; sales: string; sales_returns: string; net_sales: string; received: string; receivable: string }
type Result = { from: string; to: string; mode: string; rows: Row[]; totals: Omit<Row, 'name'> }
type Period = 'this_month' | 'previous_month' | 'today' | 'yesterday' | 'custom'
type TurnoverSelection = {
  from: string; to: string; above: string; period: Period; group: string; types: string[]
}
const selectionKey = (mode: string) => 'bluepos:total-turnover:' + mode
const readSelection = (owner: string | null, mode: string): TurnoverSelection | null => {
  try {
    if (!owner) return null
    const saved = sessionStorage.getItem(owner + ':' + selectionKey(mode))
    if (!saved) return null
    const parsed: unknown = JSON.parse(saved)
    if (!parsed || typeof parsed !== 'object') return null
    const value = parsed as Partial<TurnoverSelection>
    if (typeof value.from !== 'string' || typeof value.to !== 'string'
      || typeof value.above !== 'string' || typeof value.period !== 'string'
      || typeof value.group !== 'string' || !Array.isArray(value.types)
      || !value.types.every(id => typeof id === 'string')) return null
    return value as TurnoverSelection
  } catch {
    return null
  }
}
const dateString = (d: Date) => {
  const x = new Date(d.getTime() - d.getTimezoneOffset() * 60000)
  return x.toISOString().slice(0, 10)
}
const periodDates = (p: Period) => {
  const now = new Date()
  const y = now.getFullYear(), m = now.getMonth()
  if (p === 'today') return [dateString(now), dateString(now)]
  if (p === 'yesterday') { const d = new Date(y,m,now.getDate()-1); return [dateString(d),dateString(d)] }
  if (p === 'previous_month') return [dateString(new Date(y,m-1,1)),dateString(new Date(y,m,0))]
  return [dateString(new Date(y,m,1)),dateString(new Date(y,m+1,0))]
}
const fmt = (v: string) => {
  const negative = v.startsWith('-')
  const [w, f = ''] = (negative ? v.slice(1) : v).split('.')
  const fraction = f.slice(0,4).replace(/0+$/,'')
  return (negative ? '(' : '') + (w || '0').replace(/\B(?=(\d{3})+(?!\d))/g,',') + (fraction ? '.'+fraction : '') + (negative ? ')' : '')
}
const recoveryPercent = (movement: string, recovery: string) => {
  const units = (text: string) => {
    const negative = text.startsWith('-')
    const [whole, decimal = ''] = (negative ? text.slice(1) : text).split('.')
    const result = BigInt(whole || '0') * 10000n + BigInt((decimal + '0000').slice(0, 4))
    return negative ? -result : result
  }
  const denominator = units(movement)
  if (denominator === 0n) return '0%'
  const scaled = (units(recovery) * 10000n) / denominator
  const negative = scaled < 0n
  const abs = negative ? -scaled : scaled
  const fraction = String(abs % 100n).padStart(2, '0').replace(/0+$/, '')
  return (negative ? '-' : '') + String(abs / 100n) + (fraction ? '.' + fraction : '') + '%'
}
export function TotalTurnoverReportPage() {
  const { owner } = useReportScope()
  return <TotalTurnoverReportPageContent key={owner ?? 'unauthenticated'}/>
}

function TotalTurnoverReportPageContent() {
  const { session, scope, owner, ready } = useReportScope()
  const { openModule, closeActiveTab } = useWorkspace()
  const params = new URLSearchParams(useLocation().search)
  const preview = params.get('view') === 'preview'
  const periodFromUrl = (params.get('period') || 'this_month') as Period
  const [period,setPeriod] = useState<Period>(periodFromUrl)
  const [from,setFrom] = useState(params.get('from') || periodDates('this_month')[0])
  const [to,setTo] = useState(params.get('to') || periodDates('this_month')[1])
  const [above,setAbove] = useState(params.get('above') || '0')
  const mode = params.get('mode') || 'detailed'
  const [groups,setGroups] = useState<string[]>(params.get('types')?.split(',').filter(Boolean) || [])
  const [partyGroup,setPartyGroup] = useState(params.get('group') || 'accounts')
  const [search,setSearch] = useState('')
  const [zoom,setZoom] = useState(100)
  const paperRef = useRef<HTMLElement>(null)
  const typesQuery = useQuery({ queryKey:[...scope, 'total-turnover-types'],
    queryFn: ({ signal }) => apiFetch<{account_types:AccountType[]}>('/api/reports/accounting/total-turnover/options', { signal }),
    enabled:ready && (!preview)})
  // Keep filter selections out of the address bar. Each preview mode has its
  // own same-tab session snapshot so workspace switching and refresh are stable.
  const selection = preview ? readSelection(owner, mode) : null
  const previewQuery = new URLSearchParams()
  if (selection) {
    previewQuery.set('from', selection.from)
    previewQuery.set('to', selection.to)
    previewQuery.set('above', selection.above)
    previewQuery.set('mode', mode)
    previewQuery.set('period', selection.period)
    previewQuery.set('group', selection.group)
    selection.types.forEach((id, i) => previewQuery.set('account_type_ulids[' + i + ']', id))
  }
  const resultQuery = useQuery({
    queryKey: [...scope, 'total-turnover', mode, previewQuery.toString()],
    enabled: ready && (preview && Boolean(selection)),
    queryFn: ({ signal }) => apiFetch<Result>('/api/reports/accounting/total-turnover?' + previewQuery.toString(), { signal }),
  })
  const data = resultQuery.data
  const openPreview = (selectedMode: string) => {
    const snapshot: TurnoverSelection = {from, to, above, period, group: partyGroup, types: groups}
    if (owner) sessionStorage.setItem(owner + ':' + selectionKey(selectedMode), JSON.stringify(snapshot))
    openModule('/reports/accounts/total-turnover?view=preview&mode=' + selectedMode)
  }
  const exportFile = (kind:'txt'|'html'|'csv') => {
    if (!paperRef.current || !data) return
    const safe = (s:string)=>'"'+(/^\s*[=+@-]/.test(s)?"'":'')+s.replace(/"/g,'""')+'"'
    const txt=kind==='csv' ? '\uFEFF'+(mode==='simple' ? [['Party Name','Sales - Returns','Recovery','Recovery %age','Turnover','Receivable'], ...data.rows.map(x=>[x.name,x.sales_returns,x.received,recoveryPercent(x.sales_returns,x.received),'—',x.receivable])] : [['Party Name',...Array.from({length:6},()=>['Ltrs','Amount']).flat(),'Received','Recovery %age','Turnover','Receivable'], ...data.rows.map(x=>[x.name,...Array.from({length:12},()=>''),x.received,'Unavailable','',x.receivable])]).map(x=>x.map(safe).join(',')).join('\r\n') : kind==='html'? '<!doctype html><meta charset="utf-8">'+paperRef.current.innerHTML: paperRef.current.innerText
    const url=URL.createObjectURL(new Blob([txt],{type:kind==='csv'?'text/csv;charset=utf-8':kind==='html'?'text/html;charset=utf-8':'text/plain;charset=utf-8'}))
    const a=document.createElement('a');a.href=url;a.download='total-turnover.'+kind;a.click();URL.revokeObjectURL(url)
  }
  if(preview) return <section className="turnover-page turnover-preview special-report-view">
    <ReportViewerToolbar ready={Boolean(data)} busy={resultQuery.isFetching} search={search}
      onSearchChange={setSearch} onFind={()=>Array.from(paperRef.current?.querySelectorAll('td') || []).find(x=>x.textContent?.toLowerCase().includes(search.toLowerCase()))?.scrollIntoView({block:'center'})}
      zoom={zoom} onZoomChange={setZoom} onPrint={()=>window.print()}
      onCopy={()=>{return paperRef.current ? navigator.clipboard.writeText(paperRef.current.innerText) : false}}
      onExport={exportFile} onRefresh={()=>void resultQuery.refetch()}
      onEditOptions={()=>openModule('/reports/accounts/total-turnover')} onClose={closeActiveTab}/>
    {!selection && <p role="status">Report selection is not available in this browser session. Use Edit Options to select dates and filters, then open the preview again.</p>}
    {selection && resultQuery.isLoading && <UiSkeleton label="Loading turnover…"/>}
    {resultQuery.isError && <p role="alert">Unable to load turnover report.</p>}
    {data && <article ref={paperRef} className={`turnover-paper special-report-paper ${mode === 'detailed' ? 'turnover-paper--detailed special-report-wide' : ''}`} style={{zoom:zoom+'%'}}>
      <header><strong>{session?.tenant.name}</strong>
        <p>{session?.branch.code} / {session?.branch.name}</p><h1>PARTIES, PRODUCT WISE (RECEIVABLE &amp; PAYABLE SUMMARY WITH TURNOVER)</h1>
        <p>From {data.from} to {data.to}</p></header>
      {mode === 'simple' ? <table className="turnover-simple-table"><thead>
        <tr><th rowSpan={2}>PARTY NAME</th><th colSpan={3}>RECOVERY POSITION</th><th colSpan={2}>TOTAL</th></tr>
        <tr><th>Sales - Returns</th><th>Recovery</th><th>%age</th><th>Turnover</th><th>RECEIVABLE</th></tr>
      </thead><tbody>{data.rows.length === 0 && <tr><td colSpan={6}><p role="status">No matching parties for the selected branch, dates, group, account types and turnover threshold. Review the selection options and posted party-ledger activity.</p></td></tr>}{data.rows.map((r,i)=><tr key={i}><td>{r.name}</td>
        <td>{fmt(r.sales_returns)}</td><td>{fmt(r.received)}</td>
        <td>{recoveryPercent(r.sales_returns,r.received)}</td><td>—</td>
        <td>{fmt(r.receivable)}</td></tr>)}</tbody>
      {data.rows.length > 0 && <tfoot><tr><th>TOTAL</th><th>{fmt(data.totals.sales_returns)}</th>
        <th>{fmt(data.totals.received)}</th><th></th><th>—</th>
        <th>{fmt(data.totals.receivable)}</th></tr></tfoot>}</table>
      : <div className="turnover-detailed-scroll"><table className="turnover-detailed-table"><thead>
        <tr><th rowSpan={2}>PARTY NAME</th><th colSpan={2}>PURCHASES</th>
          {Array.from({length:5},(_,i)=><th key={i} colSpan={2}></th>)}
          <th colSpan={2}>RECOVERY POSITION</th><th colSpan={2}>TOTAL</th></tr>
        <tr>{Array.from({length:6},(_,i)=><Fragment key={i}><th>Ltrs</th><th>AMOUNT</th></Fragment>)}
          <th>Received</th><th>%age</th><th>Turnover</th><th>RECEIVABLE</th></tr></thead>
        <tbody>{data.rows.length === 0 && <tr><td colSpan={17}><p role="status">No matching parties for the selected branch, dates, group, account types and turnover threshold. Review the selection options and posted party-ledger activity.</p></td></tr>}{data.rows.map((r,i)=><tr key={i}><td>{r.name}</td>
          {Array.from({length:6},(_,j)=><Fragment key={j}><td>—</td><td>—</td></Fragment>)}
          <td>{fmt(r.received)}</td><td>Unavailable</td><td>—</td><td>{fmt(r.receivable)}</td></tr>)}</tbody>
        {data.rows.length > 0 && <tfoot><tr><th>TOTAL</th>
          {Array.from({length:12},(_,i)=><th key={i}>—</th>)}
          <th>{fmt(data.totals.received)}</th><th>Unavailable</th><th>—</th>
          <th>{fmt(data.totals.receivable)}</th></tr></tfoot>}
      </table></div>}
      <p className="turnover-disclaimer">In Simple Turn Over, Sales − Returns is signed posted party-ledger movement, and %age = Recovery ÷ that movement × 100 (0% if the movement is zero). Turnover filtering uses net posted sales or purchases on accounting dates, including amendments and reversals. Receivable is the signed debit minus credit closing balance (negative denotes payable/credit). Product pairs, detailed recovery percentage and Total Turnover are unavailable: six product-group assignments, litre conversion rules and the Total Turnover formula are not configured.</p>
    </article>}
  </section>
  const valid=!!from&&!!to&&from<=to&&/^\d{1,16}(\.\d{1,4})?$/.test(above)
  return <section className="turnover-page">
    <div className="turnover-panel"><h2>Selection Options</h2>
      <div className="turnover-grid">
        <fieldset className="turnover-period"><legend>Period</legend>
          {([['this_month','This Month'],['previous_month','Previous Month'],['today','Today'],['yesterday','Yesterday'],['custom','User Defined']] as const).map(([value,label])=><label key={value}>
            <input type="radio" checked={period===value} onChange={()=>{setPeriod(value);if(value!=='custom'){const [a,b]=periodDates(value);setFrom(a);setTo(b)}}}/>{label}</label>)}
        </fieldset>
        <div className="turnover-dates"><strong>Date Selection</strong>
          <label><span>Date range</span><UiDateRangePicker fromInputProps={{type:"date",value:from,onChange:e=>{setFrom(e.target.value);setPeriod('custom')}}} toInputProps={{type:"date",value:to,onChange:e=>{setTo(e.target.value);setPeriod('custom')}}}/></label>

          <label>Show Turnover above<input type="text" inputMode="decimal" value={above} onChange={e=>setAbove(e.target.value)}/></label>
        </div>
        <div><strong>Non Accounting Group Type</strong><div className="turnover-types"><label><input type="radio" checked={partyGroup==='accounts'} onChange={()=>setPartyGroup('accounts')}/>ACCOUNTS</label>
          <label><input type="radio" checked={partyGroup==='all'} onChange={()=>setPartyGroup('all')}/>ALL</label>
          <label><input type="radio" checked={partyGroup==='customers'} onChange={()=>setPartyGroup('customers')}/>CUSTOMERS</label>
          <label><input type="radio" checked={partyGroup==='vendors'} onChange={()=>setPartyGroup('vendors')}/>VENDORS</label>
          <label><input type="radio" disabled/>SALES MAN (pending mapping)</label></div></div>
        <div className="turnover-account-types"><strong>Account Type</strong><div className="turnover-types">
          {typesQuery.isLoading && <UiSkeleton label="Loading types…"/>}
          {typesQuery.isError && <p role="alert">Unable to load types.</p>}
          {(typesQuery.data?.account_types || []).map(t=><label key={t.ulid}><input type="checkbox" checked={groups.includes(t.ulid)} onChange={e=>setGroups(current=>e.target.checked?[...current,t.ulid]:current.filter(x=>x!==t.ulid))}/>{t.name}</label>)}
        </div></div>
      </div>
    </div>
    <div className="turnover-actions">
      <UiButton variant="info" label="Preview" disabled={!valid} onClick={()=>openPreview('detailed')}/>
      <UiButton variant="default" label="Simple Turn Over" disabled={!valid} onClick={()=>openPreview('simple')}/>
      <UiButton variant="default" label="Close" onClick={closeActiveTab}/>
    </div>
  </section>
}
