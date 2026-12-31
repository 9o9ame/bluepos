import { reportColumnClass, type ReportColumnRole } from '../features/reports/reportColumnRole'
import { REPORT_SCOPE_QUERY_KEY } from '../features/reports/reportScope'
import { useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { apiFetch } from '../api/client'
import { ReportPagination } from '../components/reports/ReportPagination'
import { ReportViewerToolbar } from '../components/reports/ReportViewerToolbar'
import { UiButton } from '../components/ui/UiButton'
import { UiSelect } from '../components/ui/UiSelect'
import { UiSkeleton } from '../components/ui/UiSkeleton'
import { useWorkspace } from '../features/workspace/WorkspaceProvider'
import { useAuth } from '../features/auth/AuthProvider'
import './DailyBusinessActivityPage.css'
import './DailyReportSheets.css'

type ExpiryLotRow = {
  ulid:string
  product:{ulid:string;name:string;product_number:string}
  batch_number:string|null
  expiry_date:string
  remaining_quantity:string
  expired:boolean
}
type Result = {
  data:ExpiryLotRow[]
  meta:{report_date:string;current_page:number;last_page:number;total:number;warehouse_ulid:string;limitation:string}
}
const columnRoles: ReportColumnRole[] = ['key','key','key','text','amount','key']
const headings=['Expiry Date','Batch #','Product #','Product','Remaining Base Quantity','Status']
const cells=(row:ExpiryLotRow)=>[row.expiry_date,row.batch_number??'—',row.product.product_number,row.product.name,row.remaining_quantity,row.expired?'Expired':'Not expired']
const escape=(s:string)=>s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;')
function exportPage(format:'csv'|'txt'|'html',rows:ExpiryLotRow[]){
  const records=[headings,...rows.map(cells)]
  const csv=(s:string)=>'"'+(/^\s*[=+\-@\t\r]/.test(s)?"'":'')+s.replace(/"/g,'""')+'"'
  const text=format==='csv'?records.map(row=>row.map(csv).join(',')).join('\r\n')
    :format==='txt'?records.map(row=>row.join('\t')).join('\n')
    :'<!doctype html><meta charset="utf-8"><table><tbody>'+records.map(row=>'<tr>'+row.map(v=>'<td>'+escape(v)+'</td>').join('')+'</tr>').join('')+'</tbody></table>'
  const url=URL.createObjectURL(new Blob([text],{type:format==='html'?'text/html;charset=utf-8':format==='csv'?'text/csv;charset=utf-8':'text/plain;charset=utf-8'}))
  const link=document.createElement('a');link.href=url;link.download='expiry-stock-current-page.'+format;link.click();URL.revokeObjectURL(url)
}
export function ExpiryStockReportPage(){
  const {session}=useAuth()
  const {closeActiveTab}=useWorkspace()
  const [horizon,setHorizon]=useState('30')
  const [expired,setExpired]=useState(true)
  const [search,setSearch]=useState('')
  const [filter,setFilter]=useState('')
  const [page,setPage]=useState(1)
  const [preview,setPreview]=useState(false)
  const [zoom,setZoom]=useState(100)
  const paper=useRef<HTMLElement>(null)
  const query=useQuery({
    queryKey:[REPORT_SCOPE_QUERY_KEY,session?.tenant.ulid,session?.branch.ulid,session?.warehouse.ulid,session?.membership.ulid,'reports','expiry-stock',horizon,expired,filter,page],
    queryFn: ({ signal }) => apiFetch<Result>('/api/reports/products/expiry-stock?'+new URLSearchParams({horizon_days:horizon,include_expired:expired?'1':'0',q:filter,page:String(page),per_page:'100'}),{busy:'none',signal}),
    enabled:Boolean(session) && (preview),
  })
  const result=query.data
  if(!preview)return <section className="dba-page">
    <header><h1>Expiry Stock</h1><p>Current positive remaining quantity in activated, physically verified expiry lots only. Unclassified legacy stock is excluded.</p></header>
    <div className="dba-select-card"><div className="dba-dates">
      <label>Lookahead<UiSelect searchable={false} value={horizon} options={[7,15,30,60,90,365,7300].map(v=>({value:String(v),label:v===7300?'20 years':v+' days'}))} onChange={setHorizon}/></label>
      <label>Product / Batch<input value={search} maxLength={180} onChange={e=>setSearch(e.target.value)}/></label>
      <label><input type="checkbox" checked={expired} onChange={e=>setExpired(e.target.checked)}/> Include expired stock</label>
    </div></div>
    <div className="dba-actions"><UiButton label="Close" onClick={closeActiveTab}/><UiButton variant="info" label="View Report" onClick={()=>{setFilter(search.trim());setPage(1);setPreview(true)}}/></div>
  </section>
  return <section className="dba-page dba-preview">
    <ReportViewerToolbar ready={Boolean(result)} busy={query.isFetching} search={search} onSearchChange={setSearch}
      onFind={()=>{const term=search.trim().toLowerCase();if(term)Array.from(paper.current?.querySelectorAll('td')??[]).find(cell=>cell.textContent?.toLowerCase().includes(term))?.scrollIntoView({block:'center'})}}
      zoom={zoom} onZoomChange={setZoom} onPrint={()=>window.print()} onCopy={async()=>{if(paper.current)await navigator.clipboard.writeText(paper.current.innerText)}}
      onExport={format=>exportPage(format,result?.data??[])} onRefresh={()=>void query.refetch()} onEditOptions={()=>setPreview(false)} onClose={closeActiveTab}/>
    {query.isLoading&&<UiSkeleton label="Loading verified expiry stock…"/>}
    {query.isError&&<p role="alert">{query.error instanceof Error?query.error.message:'Unable to generate expiry stock.'}</p>}
    {result&&<article className="dba-paper daily-report-sheet" ref={paper} style={{zoom:zoom+'%'}}>
      <header><h1>EXPIRY STOCK — CURRENT REMAINING QUANTITY</h1><p>{session?.warehouse.name} · {result.meta.report_date} · Next {horizon} days</p>
        <p>{result.meta.total} matching lots · Page {result.meta.current_page} of {result.meta.last_page}</p></header>
      <table><thead><tr>{headings.map((h,i)=><th key={h} className={reportColumnClass(columnRoles[i])}>{h}</th>)}</tr></thead><tbody>
      {result.data.map(row=><tr key={row.ulid}>{cells(row).map((value,i)=><td key={i} className={reportColumnClass(columnRoles[i])}>{value}</td>)}</tr>)}
      {result.data.length===0&&<tr><td colSpan={headings.length}>No verified expiry lots matched. Historical purchases are not counted as remaining stock.</td></tr>}
      </tbody></table><p>{result.meta.limitation} Export contains current page only.</p>
    </article>}
    {result&&<ReportPagination page={result.meta.current_page} lastPage={result.meta.last_page}
      busy={query.isFetching} onPageChange={setPage}/>}
  </section>
}
