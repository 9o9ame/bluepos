import { useEffect, useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { fetchProducts, updateProduct } from '../api/catalog'
import { activateProductLots, auditProductLots, repairProductLots, fetchProductLots, scaled, displayQuantity, type LotIdentity } from '../api/productLots'
import { UiButton } from '../components/ui/UiButton'
import { UiDatePicker } from '../components/ui/UiDatePicker'
import { UiSelect } from '../components/ui/UiSelect'
import { UiSkeleton } from '../components/ui/UiSkeleton'
import { useAuth } from '../features/auth/AuthProvider'
import { useCan } from '../features/auth/useCan'
import { useFeedback } from '../feedback/FeedbackProvider'
import './ProductLots.css'

const emptyLot = (): LotIdentity => ({batch_number: null, expiry_date: null, quantity: ''})
export function ProductLotSetupPage() {
  const {session} = useAuth()
  const feedback=useFeedback()
  const canRepair=useCan('inventory.adjust')
  const [repairReason,setRepairReason]=useState('')
  const canEditProduct = useCan('products.edit')
  const [search,setSearch] = useState('')
  const [selected,setSelected] = useState('')
  const [rows,setRows] = useState<LotIdentity[]>([])
  const [verified,setVerified] = useState(false)
  const [reason,setReason] = useState('')
  const [trackBatch,setTrackBatch] = useState(false)
  const [trackExpiry,setTrackExpiry] = useState(false)
  const scope=[session?.tenant.ulid,session?.branch.ulid,session?.warehouse.ulid]
  const products=useQuery({queryKey:[...scope,'lot-setup-products',search], queryFn:()=>fetchProducts({q:search,per_page:50,active_only:true},{busy:'none'})})
  const position=useQuery({queryKey:[...scope,'lot-position',selected],queryFn:()=>fetchProductLots(selected),enabled:!!selected})
  const data=position.data
  const audit=useMutation({mutationFn:()=>auditProductLots(selected)})
  const repair=useMutation({
    mutationFn:()=>repairProductLots(selected,audit.data?.fingerprint??'',repairReason.trim()),
    onSuccess:result=>{feedback.success(`Rebuilt ${result.corrected_lots??0} lot projection rows.`);setRepairReason('');audit.mutate();void position.refetch()},
  })
  useEffect(()=>{setRows([]);setVerified(false);setReason('');setRepairReason('');audit.reset();repair.reset()},[selected,session?.warehouse.ulid])
  useEffect(()=>{setTrackBatch(Boolean(data?.track_batch));setTrackExpiry(Boolean(data?.track_expiry))},[data?.track_batch,data?.track_expiry])
  const [key,setKey]=useState(()=>crypto.randomUUID())
  const activation=useMutation({
    mutationFn:()=>activateProductLots(selected,{expected_last_movement_ulid:data?.last_movement_ulid??null,
      physical_count_verified:verified,reason:reason.trim(),lots:rows},key),
    onSuccess:()=>{void position.refetch();setKey(crypto.randomUUID());setRows([]);setVerified(false)},
  })
  const update=useMutation({
    mutationFn:()=>updateProduct(selected,{track_batch:trackBatch,track_expiry:trackExpiry}),
    onSuccess:()=>{void position.refetch();void products.refetch()},
  })
  const total=rows.reduce((sum,row)=>sum+scaled(row.quantity),0n)
  const canActivate=Boolean(data?.activation_enabled&&!data.active&&(data.track_batch||data.track_expiry)
    && verified&&reason.trim()&&total===scaled(data.quantity)
    && rows.every(row=>/^\d+(?:\.\d{1,6})?$/.test(row.quantity)&&scaled(row.quantity)>0n
      &&(!data.track_batch||row.batch_number?.trim())&&(!data.track_expiry||row.expiry_date)))
  const updateRow=(index:number,patch:Partial<LotIdentity>)=>setRows(previous=>previous.map((row,i)=>i===index?{...row,...patch}:row))
  return <section className="lot-setup-page">
    <header><h1>Batch & Expiry Setup</h1><p>Verify actual quantities in {session?.warehouse.name}. Historical purchases do not prove the stock remaining in each batch.</p></header>
    <label>Search product<input value={search} onChange={e=>setSearch(e.target.value)} /></label>
    <label>Product<UiSelect value={selected} options={(products.data?.data??[]).map(p=>({value:p.ulid,label:p.product_number+' — '+p.name}))}
      onChange={next=>{setSelected(next);setKey(crypto.randomUUID());activation.reset();update.reset()}}
      disabled={audit.isPending||repair.isPending}/></label>
    {position.isFetching&&<UiSkeleton label="Reading verified stock position…"/>}
    {position.isError&&<p role="alert">Unable to read this product's lot stock.</p>}
    {selected&&<div className="lot-card">
      <h2>Immutable ledger check</h2>
      <p>Read and verify the lot recording history independently of the displayed stock. Repair only replaces incorrect lot projection quantities or missing rows proven by immutable evidence; stock aggregate, cost, and journals are not changed.</p>
      <UiButton label={audit.isPending?'Checking ledger…':'Check lot ledger'} disabled={audit.isPending||repair.isPending} onClick={()=>{repair.reset();audit.mutate()}}/>
      {audit.isError&&<p role="alert">{audit.error instanceof Error?audit.error.message:'Immutable ledger verification failed. Repair is unavailable.'}</p>}
      {audit.data&&<>
        <p role="status">{audit.data.status==='clean'?'Ledger and projection agree.':audit.data.status==='not_active'?'No activated lot ledger in this warehouse.':`${audit.data.changes.length} projection rows differ from verified ledger evidence.`}</p>
        <p>{audit.data.movement_count} movements checked · {audit.data.lot_count} recorded lots · {audit.data.ledger_quantity} base units.</p>
        {audit.data.changes.map(row=><div className="lot-grid-row" key={row.lot_ulid}>
          <span>{row.batch_number??'No batch label'} · {row.expiry_date??'No expiry'}</span>
          <span>Current: {row.current_quantity??'Missing'}</span>
          <strong>Verified: {row.expected_quantity}</strong>
        </div>)}
        {audit.data.repairable&&canRepair&&<>
          <label>Repair reason<input maxLength={500} value={repairReason} onChange={e=>setRepairReason(e.target.value)}/></label>
          <UiButton variant="warning" label={repair.isPending?'Repairing…':'Repair verified lot projection'} disabled={repairReason.trim().length<4||repair.isPending||audit.isPending}
            onClick={async()=>{if(await feedback.confirm('Repair only the listed lot projection rows from checked immutable evidence? Original stock movements, aggregate value and journals will remain unchanged.')) repair.mutate()}}/>
        </>}
      </>}
      {repair.isError&&<p role="alert">{repair.error instanceof Error?repair.error.message:'Repair refused. Check the ledger again.'}</p>}
    </div>}
    {data&&<>
      <div className="lot-card"><p>Current stock: <strong>{data.quantity}</strong> base units. Unclassified: <strong>{data.unclassified_quantity}</strong>.</p><UiButton label="Refresh stock" disabled={position.isFetching} onClick={()=>void position.refetch()}/>
        {data.active?<p>Tracking active in this warehouse.</p>:<p>Not activated in this warehouse.</p>}
        {!data.activation_enabled&&!data.active&&<p role="status">New lot activation is on hold until the remaining lot workflows are accepted. Existing stock behavior is unchanged.</p>}
        {!data.active&&data.activation_enabled&&canEditProduct&&<>
          <label><input type="checkbox" checked={trackBatch} onChange={e=>setTrackBatch(e.target.checked)}/> Require batch number on purchases</label>
          <label><input type="checkbox" checked={trackExpiry} onChange={e=>setTrackExpiry(e.target.checked)}/> Require expiry date on purchases</label>
          <p>These product fields apply across warehouses. Tracking activation itself applies only to this warehouse.</p>
          <UiButton label="Save product tracking fields" disabled={update.isPending||(!trackBatch&&!trackExpiry)} onClick={()=>update.mutate()}/>
          {update.isError&&<p role="alert">{update.error instanceof Error?update.error.message:'Could not save tracking fields.'}</p>}
        </>}
      </div>
      {data.active?<div className="lot-card"><h2>Verified lots</h2>{data.lots.length===0?<p>No remaining lot stock.</p>:data.lots.map(lot=><div className="lot-grid-row" key={lot.ulid}>
        <span>{lot.batch_number??'No batch label'}</span><span>{lot.expiry_date??'No expiry'}</span>
        <strong>{lot.quantity}</strong><span>{lot.eligible?'Available':'Expired'}</span></div>)}</div>:
      data.activation_enabled&&(data.track_batch||data.track_expiry)&&<div className="lot-card">
        <h2>Verified physical count</h2><p>Enter actual batches, expiry dates and base-unit quantities, not purchase history. The total must equal existing on-hand stock.</p>
        {rows.map((row,index)=><div className="lot-grid-row" key={index}>
          <label>Batch number<input value={row.batch_number??''} maxLength={100} onChange={e=>updateRow(index,{batch_number:e.target.value||null})}/></label>
          <label>Expiry date<UiDatePicker type="date" value={row.expiry_date??''} onChange={e=>updateRow(index,{expiry_date:e.target.value||null})}/></label>
          <label>Base quantity<input inputMode="decimal" value={row.quantity} onChange={e=>updateRow(index,{quantity:e.target.value})}/></label>
          <UiButton variant="danger" label="Remove" onClick={()=>setRows(current=>current.filter((_,i)=>i!==index))}/>
        </div>)}
        <UiButton label="Add physical lot" disabled={rows.length>=250} onClick={()=>setRows(current=>[...current,emptyLot()])}/>
        <p>Total entered: {displayQuantity(total)} / {data.quantity}</p>
        <label>Verification reason<input maxLength={500} value={reason} onChange={e=>setReason(e.target.value)}/></label>
        <label><input type="checkbox" checked={verified} onChange={e=>setVerified(e.target.checked)}/> I physically verified these quantities and expiry labels.</label>
        <UiButton variant="warning" label={activation.isPending?'Activating…':'Activate verified lot tracking'}
          disabled={!canActivate||activation.isPending||position.isFetching} onClick={()=>activation.mutate()}/>
        {activation.isError&&<p role="alert">{activation.error instanceof Error?activation.error.message:'Could not activate lot tracking.'}</p>}
      </div>}
    </>}
  </section>
}
