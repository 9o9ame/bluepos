import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { fetchProductLots, scaled, displayQuantity, type ReturnLotInput, type ReturnLotEntry, type ReturnableLot } from '../../api/productLots'
import { UiModal } from '../../components/ui/UiModal'
import { UiButton } from '../../components/ui/UiButton'
import { UiDatePicker } from '../../components/ui/UiDatePicker'
import { UiSkeleton } from '../../components/ui/UiSkeleton'
import { useAuth } from '../auth/AuthProvider'
import '../../pages/ProductLots.css'

export type ReturnLotEditorState = {
  key: string; productUlid: string; productName: string; required: string
  mode: 'source' | 'receipt' | 'existing'; sourceLots?: ReturnableLot[]; value?: ReturnLotInput | null
  warehouseUlid?: string
}
const emptyRow = (): ReturnLotEntry => ({batch_number:'', expiry_date:'', quantity:''})
const validQty = (value:string) => /^\d+(?:\.\d{1,6})?$/.test(value) && scaled(value)>0n

export function ReturnLotEditor({productUlid,productName,required,mode,sourceLots,value,warehouseUlid,onApply,onClose}:Omit<ReturnLotEditorState,'key'> & {
  onApply: (input:ReturnLotInput)=>void; onClose:()=>void
}) {
  const {session}=useAuth()
  const query=useQuery({
    queryKey:[session?.tenant.ulid,session?.branch.ulid,session?.warehouse.ulid,'return-lots',productUlid],
    queryFn:()=>fetchProductLots(productUlid),enabled:mode!=='source',staleTime:0,refetchOnMount:'always',
  })
  const [verified,setVerified]=useState(false)
  const [rows,setRows]=useState<ReturnLotEntry[]>(value?.entries.length?value.entries:[emptyRow()])
  const [quantities,setQuantities]=useState<Record<string,string>>(Object.fromEntries((value?.entries??[]).filter(r=>r.lot_ulid).map(r=>[r.lot_ulid!,r.quantity])))
  const data=query.data
  const scopeOK=mode==='source'||(data?.active && (!warehouseUlid||data.warehouse_ulid===warehouseUlid))
  const options=mode==='source'?(sourceLots??[]):(data?.lots??[]).filter(l=>scaled(l.quantity)>0n).map(l=>({...l,lot_ulid:l.ulid}))
  const entries:ReturnLotEntry[]=mode==='receipt'?rows:options.filter(l=>quantities[l.lot_ulid]&&quantities[l.lot_ulid]!=='0').map(l=>({lot_ulid:l.lot_ulid,quantity:quantities[l.lot_ulid]}))
  const total=entries.reduce((sum,row)=>sum+scaled(row.quantity),0n)
  const valid=!!scopeOK && verified && total===scaled(required) && total>0n && entries.every(row=>validQty(row.quantity)) &&
    (mode==='receipt'?rows.every(row=>(!data?.track_batch||!!row.batch_number?.trim())&&(!data?.track_expiry||!!row.expiry_date)):
      entries.every(row=>scaled(row.quantity)<=scaled(options.find(l=>l.lot_ulid===row.lot_ulid)?.quantity??'0')))
  const change=(index:number,patch:Partial<ReturnLotEntry>)=>setRows(previous=>previous.map((row,i)=>i===index?{...row,...patch}:row))
  return <UiModal title={'Return lots · '+productName} size="lg" onClose={onClose}
    footer={<><UiButton label="Cancel" onClick={onClose}/><UiButton variant="info" label="Apply verified lots" disabled={!valid} onClick={()=>onApply({verified:true,entries:entries.map(row=>mode==='receipt'?{batch_number:row.batch_number?.trim()||null,expiry_date:row.expiry_date||null,quantity:row.quantity}:row)})}/></>}>
    <div className="lot-review">
      <strong>Required: {required} base units</strong>
      {mode!=='source'&&query.isLoading?<UiSkeleton label="Checking lot balances"/>:
      mode!=='source'&&query.isError?<p role="alert">Could not load lots. Reopen and try again.</p>:
      !scopeOK?<p role="status">Lot tracking is not active for this product in the selected warehouse. If needed, switch to the document warehouse before selecting lots.</p>:
      mode==='receipt'?<>
        <p>Enter the batch and expiry physically present on the returned units. Do not assume an original sale.</p>
        {rows.map((row,index)=><div className="lot-grid-row" key={index}>
          {data?.track_batch&&<label>Batch<input value={row.batch_number??''} onChange={e=>change(index,{batch_number:e.target.value})}/></label>}
          {data?.track_expiry&&<label>Expiry<UiDatePicker value={row.expiry_date??''} onChange={e=>change(index,{expiry_date:e.target.value})}/></label>}
          <label>Base quantity<input inputMode="decimal" value={row.quantity} onChange={e=>change(index,{quantity:e.target.value})}/></label>
          <UiButton label="Remove" disabled={rows.length===1} onClick={()=>setRows(previous=>previous.filter((_,i)=>i!==index))}/>
        </div>)}
        <UiButton label="Add batch" disabled={rows.length>=100} onClick={()=>setRows(previous=>[...previous,emptyRow()])}/>
      </>:<>
        <p>{mode==='source'?'Match the physically returned units to their original sold lots. The remaining original quantity is shown; no allocation is guessed.':'Select physically picked units from the current warehouse lots. Expired lots may be returned to the supplier.'}</p>
        {options.length===0&&<p role="status">No verified lot quantities are available.</p>}
        {options.map(lot=><div className="lot-grid-row" key={lot.lot_ulid}>
          <span>{lot.batch_number??'No batch label'} · {lot.expiry_date??'No expiry'} · {lot.quantity} available</span>
          <label>Base quantity<input inputMode="decimal" value={quantities[lot.lot_ulid]??''}
            onChange={e=>setQuantities(previous=>({...previous,[lot.lot_ulid]:e.target.value}))}/></label>
        </div>)}
      </>}
      <span>Selected: {displayQuantity(total)} / {required}</span>
      <label><input type="checkbox" checked={verified} onChange={e=>setVerified(e.target.checked)}/> I have physically verified these lots and quantities.</label>
    </div>
  </UiModal>
}
