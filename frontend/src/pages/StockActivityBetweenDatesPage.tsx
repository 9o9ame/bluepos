import { reportColumnClass, type ReportColumnRole } from '../features/reports/reportColumnRole'
import { REPORT_SCOPE_QUERY_KEY } from '../features/reports/reportScope'
import { useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { apiFetch } from '../api/client'
import { ReportPagination } from '../components/reports/ReportPagination'
import { ReportViewerToolbar } from '../components/reports/ReportViewerToolbar'
import { UiDateRangePicker } from '../components/ui/UiDateRangePicker'
import { UiButton } from '../components/ui/UiButton'
import { UiSelect } from '../components/ui/UiSelect'
import { UiSkeleton } from '../components/ui/UiSkeleton'
import { useWorkspace } from '../features/workspace/WorkspaceProvider'
import { useAuth } from '../features/auth/AuthProvider'
import './DailyBusinessActivityPage.css'
import './DailyReportSheets.css'

type Mode = 'quantity' | 'document_cost' | 'sales_stock'
type Activity = {
  product: { ulid: string; product_number: string; sku: string | null; name: string; category: string | null }
  opening: string; purchases: string; purchase_returns: string; sales: string
  sale_returns: string; other_movements: string; closing: string
  purchase_cost: string | null; purchase_return_cost: string | null
  sale_cost: string | null; sale_return_cost: string | null; closing_cost: string | null
  sale_value?: string | null; sale_return_value?: string | null; net_sale_value?: string | null
  purchase_value?: string | null; purchase_return_value?: string | null; net_purchase_value?: string | null
}
type DocumentRow = {
  movement_ulid: string
  occurred_at: string
  movement_type: string
  reference_type: string
  reference_ulid: string
  reference_line_ulid: string | null
  product: { ulid: string; product_number: string; sku: string | null; name: string }
  quantity: string
  movement_cost: string | null
  net_sales_impact?: string | null
  net_purchase_impact?: string | null
}
type DocumentReport = {
  data: DocumentRow[]
  meta: {
    view: 'documents'
    from_date: string; to_date: string
    warehouse: { ulid: string; name: string }
    current_page: number; last_page: number; total: number
    cost_basis: string; sales_value_basis?: string
  }
}
type Report = {
  data: Activity[]
  meta: {
    from_date: string; to_date: string
    warehouse: { ulid: string; name: string }
    current_page: number; last_page: number; total: number
    totals: Omit<Activity,'product'>
    category_totals: Array<{
      category_ulid: string | null; category: string; products: number
      opening: string; purchases: string; purchase_returns: string
      sales: string; sale_returns: string; other_movements: string; closing: string
    }>
    definition: string; cost_basis: string; sales_value_basis?: string
  }
}
const documentRoles: ReportColumnRole[] = ['key','key','key','key','text','amount','amount','amount','amount']
const summaryRoles = (index: number): ReportColumnRole => index < 2 ? 'text' : 'amount'
const documentColumns = ['Date','Reference Type','Document ULID','Movement Type',
  'Product','Signed Qty','Movement Cost','Net Purchase Line Impact','Net Sales Impact']
const documentCells = (row: DocumentRow) => [
  row.occurred_at.slice(0, 10),
  row.reference_type, row.reference_ulid, row.movement_type,
  (row.product.sku ?? row.product.product_number) + ' · ' + row.product.name,
  row.quantity, row.movement_cost ?? 'Restricted / Unavailable',
  row.movement_type.startsWith('purchase') ? row.net_purchase_impact ?? 'Restricted / Unavailable' : '—',
  row.movement_type.startsWith('sale') ? row.net_sales_impact ?? 'Restricted / Unavailable' : '—',
]
const dateLocal = () => {
  const d = new Date()
  return new Date(d.getTime()-d.getTimezoneOffset()*60000).toISOString().slice(0,10)
}
const fields = ['opening','purchases','purchase_returns','sales','sale_returns','other_movements','closing'] as const
const titlesByMode: Record<Mode, string[]> = {
  quantity: ['Product','Category','Opening','Purchases','P. Returns','Sales','S. Returns','Other','Closing'],
  document_cost: ['Product','Category','PSJ Qty','PSJ Stock Cost','PRJ Qty','PRJ Stock Cost',
    'SLJ Qty','SLJ Stock Cost','SRJ Qty','SRJ Stock Cost','Closing Qty','Closing Stock Cost'],
  sales_stock: ['Product','Category','Opening Qty','Purchases Qty','Purchase Line Value','P. Return Qty','Purchase Return Value','Net Purchase Line Value',
    'Sales Qty','Sales Value','S. Return Qty','Return Value','Net Sales Value','Other Qty','Closing Qty','Closing Stock Cost'],
}
const cells = (row: Activity, mode: Mode) => {
  const label = (row.product.sku ?? row.product.product_number) + ' · ' + row.product.name
  const base = [label, row.product.category ?? '']
  if (mode === 'document_cost') return [...base,
    row.purchases, row.purchase_cost ?? 'Unavailable',
    row.purchase_returns, row.purchase_return_cost ?? 'Unavailable',
    row.sales, row.sale_cost ?? 'Unavailable',
    row.sale_returns, row.sale_return_cost ?? 'Unavailable',
    row.closing, row.closing_cost ?? 'Unavailable']
  if (mode === 'sales_stock') return [...base,
    row.opening,row.purchases,row.purchase_value ?? 'Unavailable',row.purchase_returns,row.purchase_return_value ?? 'Unavailable',row.net_purchase_value ?? 'Unavailable',row.sales,row.sale_value ?? 'Unavailable',
    row.sale_returns,row.sale_return_value ?? 'Unavailable',row.net_sale_value ?? 'Unavailable',row.other_movements,row.closing,row.closing_cost ?? 'Unavailable']
  return [...base,...fields.map(field=>row[field])]
}
const salesStockTotalCells = (totals: Omit<Activity,'product'>): string[] => [
  'GRAND TOTAL (ALL MATCHING PRODUCTS)', '', totals.opening, totals.purchases, totals.purchase_value ?? 'Unavailable', totals.purchase_returns, totals.purchase_return_value ?? 'Unavailable', totals.net_purchase_value ?? 'Unavailable',
  totals.sales, totals.sale_value ?? 'Unavailable', totals.sale_returns, totals.sale_return_value ?? 'Unavailable',
  totals.net_sale_value ?? 'Unavailable', totals.other_movements, totals.closing, totals.closing_cost ?? 'Unavailable',
]
function csvCell(value:string) {
  return '"' + (/^\s*[=+\-@\t\r]/.test(value)?"'":'') + value.replace(/"/g,'""') + '"'
}
function download(format:'txt'|'html'|'csv', rows: string[][]) {
  const table = rows
  const value = format==='csv'?table.map(row=>row.map(csvCell).join(',')).join('\r\n')
    : format==='txt'?table.map(row=>row.join('\t')).join('\n')
      : '<!doctype html><meta charset="utf-8"><table><tbody>'+
        table.map(row=>'<tr>'+row.map(cell=>'<td>'+
          cell.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')+'</td>').join('')+'</tr>').join('')+
        '</tbody></table>'
  const url=URL.createObjectURL(new Blob([value],{type:'text/plain;charset=utf-8'}))
  const a=document.createElement('a')
  a.href=url
  a.download='stock-activity-current-page.'+format
  a.click()
  URL.revokeObjectURL(url)
}
export function StockActivityBetweenDatesPage() {
  const { session } = useAuth()
  const {closeActiveTab}=useWorkspace()
  const [mode,setMode]=useState<Mode>('quantity')
  const [from,setFrom]=useState(dateLocal())
  const [to,setTo]=useState(dateLocal())
  const [search,setSearch]=useState('')
  const [selectedSearch,setSelectedSearch]=useState('')
  const [page,setPage]=useState(1)
  const [preview,setPreview]=useState(false)
  const [zoom,setZoom]=useState(100)
  const paper=useRef<HTMLElement>(null)
  const query=useQuery({
    queryKey:[REPORT_SCOPE_QUERY_KEY,session?.tenant.ulid,session?.branch.ulid,session?.warehouse.ulid,session?.membership.ulid,'reports','stock-activity',mode,from,to,selectedSearch,page],
    queryFn: ({ signal }) => apiFetch<Report | DocumentReport>('/api/reports/products/stock-activity?'+new URLSearchParams({
      from_date:from,to_date:to,q:selectedSearch,page:String(page),per_page:'100',
      view:mode==='document_cost'?'documents':mode==='sales_stock'?'sales_stock':'summary',
      ...(mode==='document_cost'?{include_sales_values:'1'}:{}),
    }),{busy:'none',signal}),
    enabled:Boolean(session) && (preview&&!!from&&!!to&&from<=to),
  })
  const report=query.data
  const summary = report && 'category_totals' in report.meta ? report as Report : null
  const documentReport = report && 'view' in report.meta && report.meta.view === 'documents' ? report as DocumentReport : null
  if(!preview)return <section className="dba-page">
    <header><h1>Stock Activity Between Dates</h1><p>Posted stock movement reconciliation, by product.</p></header>
    <div className="dba-options">
      <label>Report Format
        <UiSelect searchable={false} value={mode} onChange={value=>setMode(value as Mode)}
          options={[{value:'quantity',label:'Stock Quantity Between Dates'},
            {value:'document_cost',label:'Document Wise Stock (Cost & Document Value)'},
            {value:'sales_stock',label:'Sales & Stock Statement'}]}/>
      </label>
      <label>Search Product / SKU <input value={search} maxLength={180} onChange={e=>setSearch(e.target.value)}/></label>
      <label>Date range
        <UiDateRangePicker
          fromInputProps={{type:'date',value:from,onChange:e=>setFrom(e.target.value)}}
          toInputProps={{type:'date',value:to,onChange:e=>setTo(e.target.value)}}/>
      </label>
    </div>
    <div className="dba-actions">
      <UiButton variant="default" label="Close" onClick={closeActiveTab}/>
      <UiButton variant="info" label="View Report" disabled={!from||!to||from>to}
        onClick={()=>{setSelectedSearch(search.trim());setPage(1);setPreview(true)}}/>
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
      onExport={format => download(format, mode === 'document_cost'
        ? [documentColumns, ...(documentReport?.data ?? []).map(documentCells)]
        : [titlesByMode[mode], ...(summary?.data ?? []).map(row=>cells(row,mode)),
          ...(mode==='sales_stock' && summary ? [salesStockTotalCells(summary.meta.totals)] : [])])}
      onRefresh={()=>void query.refetch()}
      onEditOptions={()=>setPreview(false)}
      onClose={closeActiveTab}/>
    {query.isLoading&&<UiSkeleton label="Loading stock activity…"/>}
    {query.isError&&<p role="alert">Stock activity could not be generated.</p>}
    {report&&<article className="dba-paper daily-report-sheet" ref={paper} style={{zoom:zoom+'%'}}>
      <header><h1>{mode === 'document_cost' ? 'DOCUMENT WISE STOCK (COST & DOCUMENT VALUE)' : mode === 'sales_stock'
        ? 'SALES AND STOCK STATEMENT' : 'STOCK ACTIVITY BETWEEN DATES'}</h1>
        <p>{report.meta.warehouse.name} · {report.meta.from_date} to {report.meta.to_date}</p>
        <p>{report.meta.total} {mode === 'document_cost' ? 'movement rows' : 'products'} · Page {report.meta.current_page} of {report.meta.last_page}</p>
      </header>
      {mode === 'document_cost' && documentReport && <table>
        <thead><tr>{documentColumns.map((title,i)=><th key={title} className={reportColumnClass(documentRoles[i])}>{title}</th>)}</tr></thead>
        <tbody>{documentReport.data.map(row=><tr key={row.movement_ulid}>
          {documentCells(row).map((value,i)=><td key={i} className={reportColumnClass(documentRoles[i])}>{value}</td>)}
        </tr>)}
          {documentReport.data.length===0&&<tr><td colSpan={documentColumns.length}>No posted movements.</td></tr>}
        </tbody>
      </table>}
      {mode !== 'document_cost' && summary && <table>
        <thead><tr>{titlesByMode[mode].map((title,i)=><th key={title} className={reportColumnClass(summaryRoles(i))}>{title}</th>)}</tr></thead>
        <tbody>{summary.data.map(row=><tr key={row.product.ulid}>
          {cells(row,mode).map((value,i)=><td key={i} className={reportColumnClass(summaryRoles(i))}>{value}</td>)}
        </tr>)}
          {summary.data.length===0&&<tr><td colSpan={titlesByMode[mode].length}>No posted movements.</td></tr>}
        </tbody>
        {mode==='sales_stock' && <tfoot><tr>{salesStockTotalCells(summary.meta.totals).map((value,i)=><td key={i} className={reportColumnClass(summaryRoles(i))}>{value}</td>)}</tr></tfoot>}
      </table>}
      {mode === 'quantity' && summary && <>
        <h2>Category Summary — All Matching Products</h2>
        <table>
          <thead><tr><th className="dba-text">Category</th><th className="dba-amount">Products</th>{fields.map(field=>
            <th className="dba-amount" key={field}>{field.replace(/_/g, ' ')}</th>)}</tr></thead>
          <tbody>{summary.meta.category_totals.map(category=>
            <tr key={category.category_ulid ?? 'unassigned'}>
              <td className="dba-text">{category.category}</td><td className="dba-amount">{category.products}</td>
              {fields.map(field=><td className="dba-amount" key={field}>{category[field]}</td>)}
            </tr>)}</tbody>
        </table>
      </>}
      {summary && <p>All matching products: {fields.map(field=><span key={field}>{field.replace(/_/g,' ')}: {summary.meta.totals[field]} · </span>)}</p>}
      <p>{summary?.meta.definition ?? 'Document-linked posted stock movements.'} {mode !== 'quantity' ? report.meta.cost_basis : ''} {mode==='sales_stock' ? summary?.meta.sales_value_basis : mode==='document_cost' ? documentReport?.meta.sales_value_basis : ''} Export contains current-page rows{mode==='sales_stock' ? ' and all-matching grand totals' : ''}.</p>
    </article>}
    {report&&<ReportPagination page={report.meta.current_page} lastPage={report.meta.last_page}
      busy={query.isFetching} onPageChange={setPage}/>}
  </section>
}
