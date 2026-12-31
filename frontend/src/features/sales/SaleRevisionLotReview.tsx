import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { fetchSaleRevisionLots } from '../../api/sales'
import { fetchProductLots, scaled, displayQuantity, type InventoryLotInput } from '../../api/productLots'
import { UiModal } from '../../components/ui/UiModal'
import { UiButton } from '../../components/ui/UiButton'
import { UiSkeleton } from '../../components/ui/UiSkeleton'
import type { SaleDraftLine } from '../../types/sales'
import { ReturnLotEditor } from './ReturnLotEditor'
import { useAuth } from '../auth/AuthProvider'
import '../../pages/ProductLots.css'

export type SaleRevisionLotChoice = {product_ulid:string;lot_inputs:InventoryLotInput}

export function SaleRevisionLotReview({saleUlid,lines,onClose,onApply}:{
  saleUlid:string;lines:SaleDraftLine[];onClose:()=>void;onApply:(choices:SaleRevisionLotChoice[])=>void
}) {
  const {session}=useAuth()
  const requirements=new Map<string,{name:string;quantity:bigint}>()
  for(const line of lines) {
    const old=requirements.get(line.product_ulid)
    requirements.set(line.product_ulid,{name:line.product_name,
      quantity:(old?.quantity??0n)+scaled(line.quantity)*scaled(line.conversion_factor??'1',8)/100000000n})
  }
  const products=[...requirements.keys()]
  const query=useQuery({
    queryKey:[session?.tenant.ulid,session?.warehouse.ulid,'sale-revision-lots',saleUlid,products],
    queryFn:async()=>({
      before:(await fetchSaleRevisionLots(saleUlid)).data,
      positions:await Promise.all(products.map(fetchProductLots)),
    }),staleTime:0,refetchOnMount:'always',
  })
  const [choices,setChoices]=useState<Record<string,InventoryLotInput>>({})
  const [editing,setEditing]=useState<string|null>(null)
  const active=query.data?.positions.filter(position=>position.active&&((requirements.get(position.product_ulid)?.quantity??0n)>0n))??[]
  const previous=query.data?.before.find(row=>row.product_ulid===editing)?.lot_inputs
  const required=editing?requirements.get(editing):undefined
  if(editing&&required) return <ReturnLotEditor productUlid={editing} productName={required.name}
    required={displayQuantity(required.quantity)} mode="existing" inventory revision previousRemoval={previous}
    warehouseUlid={session?.warehouse.ulid} value={choices[editing]??previous}
    onClose={()=>setEditing(null)} onApply={input=>{setChoices(old=>({...old,[editing]:input}));setEditing(null)}}/>
  const valid=!!query.data&&!query.isError&&!query.isFetching&&active.every(position=>{
    const input=choices[position.product_ulid]
    return input?.entries.reduce((sum,row)=>sum+scaled(row.quantity),0n)===requirements.get(position.product_ulid)?.quantity
  })
  return <UiModal title="Verify revised sale lots" size="lg" onClose={onClose}
    footer={<><UiButton label="Cancel" onClick={onClose}/><UiButton variant="success" label="Apply and amend" disabled={!valid}
      onClick={()=>onApply(active.map(position=>({product_ulid:position.product_ulid,lot_inputs:choices[position.product_ulid]})))}/></>}>
    <div className="lot-review">
      {query.isLoading?<UiSkeleton label="Checking original and current lot evidence"/>:query.isError?<p role="alert">Verified source lots could not be loaded. The sale cannot be revised through this screen.</p>:<>
        <p>Verify the complete corrected stock quantities, including free items, not just the difference. Formerly sold units can be restored to their exact original lots. Newly withdrawn expired stock is refused by the server.</p>
        {active.length===0&&<p>No activated lots need selection for the revised rows.</p>}
        {active.map(position=><div className="lot-grid-row" key={position.product_ulid}>
          <span>{requirements.get(position.product_ulid)?.name} · {displayQuantity(requirements.get(position.product_ulid)?.quantity??0n)} base units</span>
          <UiButton label={choices[position.product_ulid]?'Edit verified lots':'Verify lots'} onClick={()=>setEditing(position.product_ulid)}/>
        </div>)}
      </>}
    </div>
  </UiModal>
}
