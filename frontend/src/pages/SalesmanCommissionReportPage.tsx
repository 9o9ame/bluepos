import { reportColumnClass, type ReportColumnRole } from '../features/reports/reportColumnRole'
import { REPORT_SCOPE_QUERY_KEY } from '../features/reports/reportScope'
import { useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { apiFetch } from '../api/client'
import { ReportPagination } from '../components/reports/ReportPagination'
import { ReportViewerToolbar } from '../components/reports/ReportViewerToolbar'
import { UiDateRangePicker } from '../components/ui/UiDateRangePicker'
import { UiSelect } from '../components/ui/UiSelect'
import { UiButton } from '../components/ui/UiButton'
import { UiSkeleton } from '../components/ui/UiSkeleton'
import { useWorkspace } from '../features/workspace/WorkspaceProvider'
import { useAuth } from '../features/auth/AuthProvider'
import './DailyBusinessActivityPage.css'
import './DailyReportSheets.css'
import './SalesmanCommissionReportPage.css'
import { SalesmanCommissionRatesDialog } from './SalesmanCommissionRatesDialog'

type CommissionRow = {
  document_ulid:string;line_ulid:string|null;document_number:string;document_type:string;date:string;revision_number:number
  salesman:{ulid:string|null;name:string|null}|null
  customer:string|null
  product:{ulid:string;product_number:string|null;name:string|null}
  base_quantity:string
  line_amount_ex_tax_before_invoice_discount:string|null
  net_sale_amount:string|null
  cost_amount:string|null
  commission_percent:string|null
  commission_per_base_unit:string|null
  commission_amount:string|null
  commission_unavailable_reason:string|null
}
type Result={data:CommissionRow[];meta:{
  from_date:string;to_date:string;warehouse:{ulid:string;name:string}
  total:number;current_page:number;last_page:number;per_page:number
  commission_calculation_available:boolean;limitations:string[]
  selected_salesman_ulid:string|null;excluded_unlinked_returns:number
  totals:{base_quantity:string;net_sale_amount:string|null;commission_amount:string|null;known_net_sale_amount:string;known_commission_amount:string;unavailable_net_lines:number;unavailable_commission_lines:number}
}}
const dateLocal=()=>{const d=new Date();return new Date(d.getTime()-d.getTimezoneOffset()*60000).toISOString().slice(0,10)}
const columnRoles: ReportColumnRole[] = ['key','key','key','text','text','key','text','amount','amount','amount','amount','text']
const headers=['Sale #','Date','Type','Salesman','Customer','Product #','Product','Sale Qty',
  'Net Sale (Ex Tax)','Rate %','Commission','Status']
const cells=(row:CommissionRow)=>[
  row.document_number,row.date,row.revision_number ? row.document_type+' #'+row.revision_number : row.document_type,row.salesman?.name??'—',row.customer??'—',
  row.product.product_number??'',row.product.name??'',row.base_quantity,
  row.net_sale_amount??'Unavailable',row.commission_percent??'Unconfigured',
  row.commission_amount??'Unavailable',row.commission_unavailable_reason??'Calculated',
]
const html=(s:string)=>s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;')
const csv=(s:string)=>'"'+(/^\s*[=+\-@\t\r]/.test(s)?"'":'')+s.replace(/"/g,'""')+'"'
function download(kind:'csv'|'txt'|'html',report:Result){
  const totals=report.meta.totals
  const all=[headers,...report.data.map(cells),['ALL MATCHING ROWS (not just this page)','','','','','','',totals.base_quantity,totals.net_sale_amount??'Unavailable','',totals.commission_amount??'Unavailable',totals.unavailable_commission_lines+' unavailable commission lines; known subtotal '+totals.known_commission_amount]]
  const data=kind==='csv'?all.map(row=>row.map(csv).join(',')).join('\r\n')
    :kind==='txt'?all.map(row=>row.join('\t')).join('\n')
      :'<!doctype html><meta charset="utf-8"><table><tbody>'+
       all.map(row=>'<tr>'+row.map(value=>'<td>'+html(value)+'</td>').join('')+'</tr>').join('')+'</tbody></table>'
  const url=URL.createObjectURL(new Blob([data],{type:'text/plain;charset=utf-8'}))
  const anchor=document.createElement('a');anchor.href=url;anchor.download='salesman-sales-register-page.'+kind
  anchor.click();URL.revokeObjectURL(url)
}
export function SalesmanCommissionReportPage(){
  const {session}=useAuth()
  const {closeActiveTab}=useWorkspace()
  const [from,setFrom]=useState(dateLocal())
  const [to,setTo]=useState(dateLocal())
  const [page,setPage]=useState(1)
  const [salesman,setSalesman]=useState('')
  const [preview,setPreview]=useState(false)
  const [configure,setConfigure]=useState(false)
  const canConfigure=!!session?.permissions.includes('settings.financial')&&!!session?.permissions.includes('reports.accounting')
  const [search,setSearch]=useState('')
  const [zoom,setZoom]=useState(100)
  const paper=useRef<HTMLElement>(null)
  const options=useQuery({
    queryKey:[REPORT_SCOPE_QUERY_KEY,session?.tenant.ulid,session?.branch.ulid,session?.warehouse.ulid,session?.membership.ulid,'salesman-commission-options'],
    queryFn: ({ signal }) => apiFetch<{data:{ulid:string;name:string;code:string}[]}>('/api/reports/sales/salesman-commission/options',{busy:'none',signal}),
    enabled:Boolean(session) && (!!session&&!preview),
  })
  const query=useQuery({
    queryKey:[REPORT_SCOPE_QUERY_KEY,session?.tenant.ulid,session?.branch.ulid,session?.warehouse.ulid,session?.membership.ulid,
      'reports','salesman-commission',from,to,page,salesman],
    queryFn: ({ signal }) => apiFetch<Result>('/api/reports/sales/salesman-commission?'+new URLSearchParams({
      from_date:from,to_date:to,page:String(page),per_page:'100',...(salesman?{salesman_ulid:salesman}:{}),
    }),{busy:'none',signal}),
    enabled:Boolean(session) && (preview&&Boolean(from&&to&&from<=to)),
  })
  const report=query.data
  if(!preview)return <section className="dba-page">
    <header><h1>Salesman Commissions</h1>
      <p>Commission on posted net sales after discounts, less actual linked returns. Report only.</p></header>
    <div className="dba-options">
      <label>Selection
        <UiDateRangePicker
          fromInputProps={{type:'date',value:from,onChange:e=>setFrom(e.target.value)}}
          toInputProps={{type:'date',value:to,onChange:e=>setTo(e.target.value)}}/>
      </label>
      <label htmlFor="commission-report-salesman">Salesman</label>
      <UiSelect id="commission-report-salesman" aria-label="Filter salesman" value={salesman}
        options={[{value:'',label:'All salesmen'},...(options.data?.data??[]).map(row=>({value:row.ulid,label:row.name+' · '+row.code}))]}
        disabled={options.isLoading} onChange={setSalesman}/>
      {options.isError&&<p role="alert">Unable to load salesman choices. All salesmen can still be viewed.</p>}
    </div>
    {canConfigure&&<UiButton label="Configure Rates" variant="primary" onClick={()=>setConfigure(true)}/>}
    {configure&&canConfigure&&session&&<SalesmanCommissionRatesDialog key={[session.tenant.ulid,session.branch.ulid,session.warehouse.ulid,session.membership.ulid].join(':')} onClose={()=>setConfigure(false)}/>}
    <div className="dba-actions">
      <UiButton variant="default" label="Close" onClick={closeActiveTab}/>
      <UiButton variant="info" label="View" disabled={!from||!to||from>to}
        onClick={()=>{setPage(1);setPreview(true)}}/>
    </div>
  </section>
  return <section className="dba-page dba-preview">
    <ReportViewerToolbar ready={!!report} busy={query.isFetching}
      search={search} onSearchChange={setSearch}
      onFind={()=>{const needle=search.trim().toLowerCase();if(needle)Array.from(paper.current?.querySelectorAll('td')??[])
        .find(td=>td.textContent?.toLowerCase().includes(needle))?.scrollIntoView({block:'center'})}}
      zoom={zoom} onZoomChange={setZoom}
      onPrint={()=>window.print()}
      onCopy={async()=>{if(paper.current)await navigator.clipboard.writeText(paper.current.innerText)}}
      onExport={kind=>{if(report)download(kind,report)}}
      onRefresh={()=>void query.refetch()}
      onEditOptions={()=>setPreview(false)}
      onClose={closeActiveTab}/>
    {query.isLoading&&<UiSkeleton label="Loading assigned sales…"/>}
    {query.isError&&<p role="alert">Unable to load salesman sales. Limit date range to 31 days.</p>}
    {report&&<article className="dba-paper daily-report-sheet" ref={paper} style={{zoom:zoom+'%'}}>
      <header><h1>SALESMAN COMMISSIONS</h1>
        <p>{report.meta.warehouse.name} · {report.meta.from_date} to {report.meta.to_date}</p>
        <p>{report.meta.total} posted source lines · Page {report.meta.current_page} / {report.meta.last_page}</p>
      </header>
      <table><thead><tr>{headers.map((title,i)=><th key={title} className={reportColumnClass(columnRoles[i])}>{title}</th>)}</tr></thead>
        <tbody>{report.data.map((row,index)=><tr key={row.document_ulid+':'+row.revision_number+':'+(row.line_ulid??String(index))}>
          {cells(row).map((cell,j)=><td key={j} className={reportColumnClass(columnRoles[j])}>{cell}</td>)}
        </tr>)}
          {report.data.length===0&&<tr><td colSpan={headers.length}>No assigned posted sales matched.</td></tr>}</tbody>
      </table>
      <div className="commission-totals">
        <p><strong>All matching posted rows:</strong> Signed Qty: {report.meta.totals.base_quantity} · Net Sale (Ex Tax): {report.meta.totals.net_sale_amount??'Unavailable'} · Commission: {report.meta.totals.commission_amount??'Unavailable'}</p>
        {report.meta.totals.unavailable_commission_lines>0&&<p role="status">Known commission subtotal: {report.meta.totals.known_commission_amount} · {report.meta.totals.unavailable_commission_lines} row(s) unavailable. The complete total is unknown.</p>}
        {report.meta.totals.unavailable_net_lines>0&&<p>Known net sales subtotal: {report.meta.totals.known_net_sale_amount} · {report.meta.totals.unavailable_net_lines} unverified row(s).</p>}
        {report.meta.excluded_unlinked_returns>0&&<p>{report.meta.excluded_unlinked_returns} unlinked return posting/revision(s) excluded.</p>}
      </div>
      {report.meta.limitations.map(note=><p key={note}>{note}</p>)}
    </article>}
    {report&&<ReportPagination page={report.meta.current_page} lastPage={report.meta.last_page}
      busy={query.isFetching} onPageChange={setPage}/>}
  </section>
}
