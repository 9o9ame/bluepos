import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { fetchProductLots, fetchProductLotsForCount, scaled, displayQuantity, type InventoryLotInput, type ReturnLotEntry, type ReturnableLot } from '../../api/productLots'
import { UiModal } from '../../components/ui/UiModal'
import { UiButton } from '../../components/ui/UiButton'
import { UiDatePicker } from '../../components/ui/UiDatePicker'
import { UiSkeleton } from '../../components/ui/UiSkeleton'
import { useAuth } from '../auth/AuthProvider'
import '../../pages/ProductLots.css'

export type ReturnLotEditorState = {
  key: string; productUlid: string; productName: string; required: string
  mode: 'source' | 'receipt' | 'existing' | 'count'; sourceLots?: ReturnableLot[]; value?: InventoryLotInput | null
  warehouseUlid?: string; inventory?: boolean; revision?: boolean; previousRemoval?: InventoryLotInput | null
}
const emptyRow = (): ReturnLotEntry => ({batch_number:'', expiry_date:'', quantity:''})
const validQty = (value:string) => /^\d+(?:\.\d{1,6})?$/.test(value) && scaled(value)>0n

export function ReturnLotEditor({productUlid,productName,required,mode,sourceLots,value,warehouseUlid,inventory,revision,previousRemoval,onApply,onClose}:Omit<ReturnLotEditorState,'key'> & {
  onApply: (input:InventoryLotInput)=>void; onClose:()=>void
}) {
  const {session}=useAuth()
  const query=useQuery({
    queryKey:[session?.tenant.ulid,session?.branch.ulid,session?.warehouse.ulid,'return-lots',productUlid,mode==='count'||!!revision],
    queryFn:()=>mode==='count'||revision?fetchProductLotsForCount(productUlid):fetchProductLots(productUlid),enabled:mode!=='source',staleTime:0,refetchOnMount:'always',
  })
  const [verified,setVerified]=useState(false)
  const [countMovement,setCountMovement]=useState<string|null>(null)
  const [rows,setRows]=useState<ReturnLotEntry[]>(mode==='count'?(value?.entries??[]).filter(r=>!r.lot_ulid):value?.entries.length?value.entries:[emptyRow()])
  const [quantities,setQuantities]=useState<Record<string,string>>(Object.fromEntries((value?.entries??[]).filter(r=>r.lot_ulid).map(r=>[r.lot_ulid!,r.quantity])))
  const data=query.data
  useEffect(()=>{
    if(mode!=='count'||!data?.last_movement_ulid||data.last_movement_ulid===countMovement)return
    const oldMovement=countMovement??value?.expected_last_movement_ulid
    if(oldMovement&&oldMovement!==data.last_movement_ulid){setRows([]);setQuantities({})}
    setVerified(false);setCountMovement(data.last_movement_ulid)
  },[mode,data?.last_movement_ulid,countMovement,value?.expected_last_movement_ulid])
  const scopeOK=mode==='source'||(data?.active && (!warehouseUlid||data.warehouse_ulid===warehouseUlid))
  const options=mode==='source'?(sourceLots??[]):(data?.lots??[]).map(l=>{
    const released=revision&&mode==='existing'?scaled(previousRemoval?.entries.find(row=>row.lot_ulid===l.ulid)?.quantity??'0'):0n
    return {...l,lot_ulid:l.ulid,quantity:displayQuantity(scaled(l.quantity)+released)}
  }).filter(l=>mode==='count'||scaled(l.quantity)>0n)
  const selections=options.filter(l=>mode==='count'||(quantities[l.lot_ulid]&&quantities[l.lot_ulid]!=='0')).map(l=>({lot_ulid:l.lot_ulid,quantity:quantities[l.lot_ulid]??''}))
  const entries:ReturnLotEntry[]=mode==='receipt'?rows:mode==='count'?[...selections,...rows]:selections
  const total=entries.reduce((sum,row)=>sum+scaled(row.quantity),0n)
  const validIdentity=(row:ReturnLotEntry)=>(!data?.track_batch||!!row.batch_number?.trim())&&(!data?.track_expiry||!!row.expiry_date)
  const valid=!!scopeOK && !query.isFetching && verified && total===scaled(required) &&
    (mode==='count'?!!data?.last_movement_ulid && countMovement===data.last_movement_ulid && selections.every(row=>/^\d+(?:\.\d{1,6})?$/.test(row.quantity)) && rows.every(row=>validQty(row.quantity)&&validIdentity(row)) :
      total>0n && entries.every(row=>validQty(row.quantity)) &&
      (mode==='receipt'?rows.every(validIdentity):entries.every(row=>scaled(row.quantity)<=scaled(options.find(lot=>lot.lot_ulid===row.lot_ulid)?.quantity??'0'))))
  const change=(index:number,patch:Partial<ReturnLotEntry>)=>setRows(previous=>previous.map((row,i)=>i===index?{...row,...patch}:row))
  return <UiModal title={(mode==='count'?'Physical lot count':revision?'Revised effective lots':inventory?'Inventory lots':'Return lots')+' · '+productName} size="lg" onClose={onClose}
    footer={<><UiButton label="Cancel" onClick={onClose}/><UiButton variant="info" label="Apply verified lots" disabled={!valid} onClick={()=>onApply({verified:true,...(mode==='count'&&data?.last_movement_ulid?{expected_last_movement_ulid:data.last_movement_ulid}:{}),entries:entries.map(row=>!row.lot_ulid?{batch_number:row.batch_number?.trim()||null,expiry_date:row.expiry_date||null,quantity:row.quantity}:row)})}/></>}>
    <div className="lot-review">
      <strong>Required: {required} base units</strong>
      {revision&&<p>Enter the complete corrected allocation, not just the difference. For removals, available includes the original units already withdrawn by this document; posting checks the actual signed correction.</p>}
      {mode!=='source'&&query.isLoading?<UiSkeleton label="Checking lot balances"/>:
      mode!=='source'&&query.isError?<p role="alert">Could not load lots. Reopen and try again.</p>:
      !scopeOK?<p role="status">Lot tracking is not active for this product in the selected warehouse. If needed, switch to the document warehouse before selecting lots.</p>:
      (mode==='receipt'||mode==='count')?<>
        <p>{mode==='count'?'Enter the actual count for EVERY existing lot, including an explicit zero for missing stock. Add a new batch only when physically discovered. If stock moved, refresh and recount.':inventory?'Enter the physically verified incoming batch and expiry.':'Enter the batch and expiry physically present on the returned units. Do not assume an original sale.'}</p>
        {mode==='count'&&options.map(lot=><div className="lot-grid-row" key={lot.lot_ulid}>
          <span>{lot.batch_number??'No batch label'} · {lot.expiry_date??'No expiry'} · {lot.quantity} system</span>
          <label>Counted quantity<input inputMode="decimal" value={quantities[lot.lot_ulid]??''} onChange={e=>setQuantities(previous=>({...previous,[lot.lot_ulid]:e.target.value}))}/></label>
        </div>)}
        {rows.map((row,index)=><div className="lot-grid-row" key={index}>
          {data?.track_batch&&<label>Batch<input value={row.batch_number??''} onChange={e=>change(index,{batch_number:e.target.value})}/></label>}
          {data?.track_expiry&&<label>Expiry<UiDatePicker value={row.expiry_date??''} onChange={e=>change(index,{expiry_date:e.target.value})}/></label>}
          <label>Base quantity<input inputMode="decimal" value={row.quantity} onChange={e=>change(index,{quantity:e.target.value})}/></label>
          <UiButton label="Remove" disabled={mode!=='count'&&rows.length===1} onClick={()=>setRows(previous=>previous.filter((_,i)=>i!==index))}/>
        </div>)}
        <UiButton label="Add batch" disabled={mode==='count'?rows.length+options.length>=500:rows.length>=100} onClick={()=>setRows(previous=>[...previous,emptyRow()])}/>
      </>:<>
        <p>{mode==='source'?'Match the physically returned units to their original sold lots. The remaining original quantity is shown; no allocation is guessed.':inventory?'Select actual units removed, including expired stock.':'Select physically picked units from the current warehouse lots. Expired lots may be returned to the supplier.'}</p>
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
