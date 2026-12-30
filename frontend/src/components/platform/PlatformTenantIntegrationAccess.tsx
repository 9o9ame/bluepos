import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { apiFetch } from '../../api/client'
import { usePlatformAuth } from '../../features/platform/PlatformAuthProvider'
import { usePlatformCan } from '../../features/platform/usePlatformCan'
import { UiButton } from '../ui/UiButton'
import { UiSkeleton } from '../ui/UiSkeleton'
import { UiModal } from '../ui/UiModal'

type Sender={entitled:boolean;globally_enabled:boolean;sender_configured:boolean;phone_number_id:string|null;business_account_id:string|null;verified_at:string|null;verification_current:boolean}
export function PlatformTenantIntegrationAccess({tenantUlid}:{tenantUlid:string}){
  const canView=usePlatformCan('platform.integrations.view')
  const canManage=usePlatformCan('platform.integrations.manage')
  const canEditTenant=usePlatformCan('platform.tenants.edit')
  const {withRecentMfa}=usePlatformAuth()
  const client=useQueryClient()
  const path='/api/platform/tenants/'+tenantUlid+'/integrations/whatsapp'
  const key=['platform','tenant',tenantUlid,'whatsapp-sender']
  const query=useQuery({queryKey:key,queryFn:()=>apiFetch<Sender>(path),enabled:canView})
  const [mode,setMode]=useState<'configure'|'clear'|null>(null)
  const [phone,setPhone]=useState('')
  const [business,setBusiness]=useState('')
  const [busy,setBusy]=useState(false)
  const [error,setError]=useState('')
  const configure=()=>{setPhone(query.data?.phone_number_id??'');setBusiness(query.data?.business_account_id??'');setMode('configure');setError('')}
  const submit=async()=>{
    setBusy(true);setError('')
    try{
      await withRecentMfa(()=>apiFetch<Sender>(path,mode==='clear'?{method:'DELETE'}:{method:'PUT',body:JSON.stringify({phone_number_id:phone,business_account_id:business})}))
      setMode(null);await client.invalidateQueries({queryKey:key})
    }catch{setError('Sender could not be verified or assigned. Check the provider configuration and number ownership.')}
    finally{setBusy(false)}
  }
  if(!canView)return <p role="alert">Integration access permission is required.</p>
  if(query.isLoading)return <UiSkeleton label="Loading tenant sender…"/>
  if(query.isError||!query.data)return <p role="alert">Could not load service access.</p>
  const sender=query.data
  return <section className="space-y-3 text-[12px]">
    <h2 className="text-[13px] font-semibold">Tenant Service Access</h2>
    <p>Use the existing Features tab for tenant overrides and Plans for included services. User access is controlled by tenant roles. Provider keys remain at platform level.</p>
    <div className="rounded border border-[var(--ui-border)] p-3 space-y-1">
      <h3 className="font-semibold">WhatsApp Business sender</h3>
      <p>Plan/override: {sender.entitled?'Allowed':'Not allowed'}</p>
      <p>Global provider: {sender.globally_enabled?'Enabled and verified':'Not enabled'}</p>
      <p>Tenant sender: {sender.sender_configured?(sender.verification_current?'Verified':'Requires re-verification'):'Not assigned'}</p>
      <p>Phone number ID: {sender.phone_number_id??'—'}</p>
      <p>Business account ID: {sender.business_account_id??'—'}</p>
      <p>Last verified: {sender.verified_at?new Date(sender.verified_at).toLocaleString():'—'}</p>
      {canManage&&canEditTenant&&<div className="flex gap-2">
        <UiButton variant="primary" disabled={!sender.globally_enabled} onClick={configure}>Assign / Verify Sender</UiButton>
        {sender.sender_configured&&<UiButton variant="warning" onClick={()=>setMode('clear')}>Unassign</UiButton>}
      </div>}
    </div>
    {mode&&<UiModal title={mode==='clear'?'Unassign WhatsApp Sender':'Verify Tenant WhatsApp Sender'} onClose={()=>!busy&&setMode(null)} footer={<>
      <UiButton disabled={busy} onClick={()=>setMode(null)}>Cancel</UiButton><UiButton variant={mode==='clear'?'warning':'primary'} disabled={busy||(mode==='configure'&&(!phone.trim()||!business.trim()))} onClick={()=>void submit()}>{mode==='clear'?'Unassign':'Verify and Assign'}</UiButton>
    </>}>
      {mode==='configure'?<div className="space-y-2 text-[12px]">
        <label className="block">Phone number ID <input className="desktop-input w-full" value={phone} onChange={e=>setPhone(e.target.value)}/></label>
        <label className="block">WhatsApp Business Account ID <input className="desktop-input w-full" value={business} onChange={e=>setBusiness(e.target.value)}/></label>
        <p>Only a number belonging to the specified business and accessible by the global provider can be assigned. A number cannot belong to multiple tenants.</p>
      </div>:<p>Unassigning immediately prevents this tenant from using the sender.</p>}
      {error&&<p role="alert" className="text-[var(--ui-danger)]">{error}</p>}
    </UiModal>}
  </section>
}
