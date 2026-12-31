import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { fetchProductLots, scaled, displayQuantity, type LotSelection } from '../../api/productLots'
import { UiButton } from '../../components/ui/UiButton'
import { UiSkeleton } from '../../components/ui/UiSkeleton'
import { useAuth } from '../auth/AuthProvider'
import type { SaleDraftLine } from '../../types/sales'
import '../../pages/ProductLots.css'

function LotLine({line,date,onApply}: {line:SaleDraftLine;date:string;onApply:(key:string,selection:LotSelection[])=>void}) {
  const {session}=useAuth()
  const query=useQuery({
    queryKey:[session?.tenant.ulid,session?.branch.ulid,session?.warehouse.ulid,'sale-lots',line.product_ulid],
    queryFn:()=>fetchProductLots(line.product_ulid),staleTime:0,refetchOnMount:'always',
  })
  const [quantities,setQuantities]=useState<Record<string,string>>({})
  const required=scaled(line.quantity)*scaled(line.conversion_factor??'1',8)/100000000n
  const data=query.data
  useEffect(()=>{
    if(!data?.active) return
    if(line.lot_selection?.length){setQuantities(Object.fromEntries(line.lot_selection.map(row=>[row.lot_ulid,row.quantity])));return}
    let left=required
    const next:Record<string,string>={}
    for(const lot of data.lots){
      if(!lot.eligible||(lot.expiry_date&&lot.expiry_date<date)||left<=0n)continue
      const available=scaled(lot.quantity)
      const take=left>available?available:left
      next[lot.ulid]=displayQuantity(take);left-=take
    }
    setQuantities(next)
  },[data,required,date,line.lot_selection])
  if(query.isLoading)return <UiSkeleton label={'Checking batches for '+line.product_name}/>
  if(query.isError)return <p role="alert">Unable to review lots for {line.product_name}. Refresh before selecting manually.</p>
  if(!data?.active)return null
  const eligible=data.lots.filter(lot=>lot.eligible&&(!lot.expiry_date||lot.expiry_date>=date))
  const selected=eligible.filter(lot=>scaled(quantities[lot.ulid]??'')>0n)
    .map(lot=>({lot_ulid:lot.ulid,quantity:quantities[lot.ulid]}))
  const valid=required>0n&&selected.reduce((sum,row)=>sum+scaled(row.quantity),0n)===required
    &&selected.every(row=>/^\d+(?:\.\d{1,6})?$/.test(row.quantity)
      &&scaled(row.quantity)<=scaled(eligible.find(lot=>lot.ulid===row.lot_ulid)?.quantity??'0'))
  return <div className="lot-review">
    <strong>{line.product_name} · {displayQuantity(required)} base units</strong>
    <span>{line.lot_selection?.length?'Manual selection saved (rechecked at posting).':'Suggested FEFO; adjust to match the physically picked stock.'}</span>
    {eligible.map(lot=><div className="lot-grid-row" key={lot.ulid}>
      <span>{lot.batch_number??'No batch label'} · {lot.expiry_date??'No expiry'} · {lot.quantity} available</span>
      <label>Selected quantity<input inputMode="decimal" value={quantities[lot.ulid]??''}
        onChange={e=>setQuantities(previous=>({...previous,[lot.ulid]:e.target.value}))}/></label>
    </div>)}
    {!valid&&<span role="status">Selected eligible base quantities must exactly equal the sale line.</span>}
    <UiButton variant="info" label="Apply selected lots" disabled={!valid} onClick={()=>onApply(line.line_key,selected)}/>
    <UiButton label="Reset and review FEFO suggestion" onClick={()=>onApply(line.line_key,[])}/>
  </div>
}
export function SaleLotReview({lines,date,onApply}:{lines:SaleDraftLine[];date:string;onApply:(key:string,selection:LotSelection[])=>void}){
  const flagged=lines.filter(line=>line.line_kind==='sale'&&(line.track_batch||line.track_expiry))
  const [open,setOpen]=useState(true)
  if(flagged.length===0)return null
  return <div className="lot-review">
    <UiButton label={open?'Hide lot review':'Review suggested / manual batches'} onClick={()=>setOpen(v=>!v)}/>
    {open&&<><p>Choose actual lots before posting. Apply the suggested or manually selected eligible amounts for each activated paid line; expired lots cannot sell. Held invoices do not reserve lots. Recheck manually picked stock after quantity changes.</p>
      {flagged.map(line=><LotLine key={line.line_key} line={line} date={date} onApply={onApply}/>)}</>}
  </div>
}
