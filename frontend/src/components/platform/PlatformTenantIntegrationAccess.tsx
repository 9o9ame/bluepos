import { useState } from 'react'
import { Link } from 'react-router-dom'
import { clearTenantFeature, upsertTenantFeature } from '../../api/platform'
import type { PlatformTenant } from '../../types/platform'
import { isServiceFeature, type PlanFeature } from './PlanFeatureChecklist'
import { PosDataGrid } from '../desktop/PosDataGrid'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { apiFetch } from '../../api/client'
import { usePlatformAuth } from '../../features/platform/PlatformAuthProvider'
import { usePlatformCan } from '../../features/platform/usePlatformCan'
import { UiButton } from '../ui/UiButton'
import { UiSkeleton } from '../ui/UiSkeleton'
import { UiModal } from '../ui/UiModal'

type Sender={entitled:boolean;globally_enabled:boolean;sender_configured:boolean;phone_number_id:string|null;business_account_id:string|null;verified_at:string|null;verification_current:boolean}
function WhatsAppSender({tenantUlid}:{tenantUlid:string}){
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
  if(!canView)return null
  if(query.isLoading)return <UiSkeleton label="Loading tenant sender…"/>
  if(query.isError||!query.data)return <p role="alert">Could not load service access.</p>
  const sender=query.data
  return <section className="space-y-3 text-[12px]">

    <div className="rounded border border-[var(--ui-border)] p-3 space-y-1">
      <h3 className="font-semibold">WhatsApp Business sender</h3>
      <p>Plan/override: {sender.entitled?'Allowed':'Not allowed'}</p>
      <p>Global provider: {sender.globally_enabled?'Enabled and verified':'Not enabled'}</p>
      <p>Tenant sender: {sender.sender_configured?(sender.verification_current?'Verified':'Requires re-verification'):'Not assigned'}</p>
      <p>Phone number ID: {sender.phone_number_id??'—'}</p>
      <p>Business account ID: {sender.business_account_id??'—'}</p>
      <p>Last verified: {sender.verified_at?new Date(sender.verified_at).toLocaleString():'—'}</p>
      {canManage&&canEditTenant&&<div className="flex flex-wrap gap-2">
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

export function PlatformTenantIntegrationAccess({tenant,catalog,catalogError}:{tenant:PlatformTenant;catalog?:PlanFeature[];catalogError:boolean}){
  const canManage=usePlatformCan('platform.features.manage')
  const canIntegrations=usePlatformCan('platform.integrations.view')
  const {withRecentMfa}=usePlatformAuth()
  const client=useQueryClient()
  const [selected,setSelected]=useState<PlanFeature|null>(null)
  const [mode,setMode]=useState<'plan'|'allow'|'deny'>('plan')
  const [reason,setReason]=useState('')
  const [busy,setBusy]=useState(false)
  const [error,setError]=useState('')
  const [notice,setNotice]=useState('')
  const override=(feature:PlanFeature)=>tenant.feature_overrides?.find(row=>row.feature_key===feature.key)
  const edit=(feature:PlanFeature)=>{
    const current=override(feature)
    setSelected(feature);setMode(current?(current.enabled?'allow':'deny'):'plan');setReason('');setError('');setNotice('')
  }
  const save=async()=>{
    if(!selected||reason.trim().length<3||busy||!canManage)return
    setBusy(true);setError('')
    try{
      await withRecentMfa(()=>mode==='plan'?clearTenantFeature(tenant.ulid,selected.key,reason.trim()):upsertTenantFeature(tenant.ulid,selected.key,mode==='allow',reason.trim()))
      await client.invalidateQueries({queryKey:['platform','tenant',tenant.ulid]})
      setNotice(selected.name+' access saved. The tenant can refresh Available Services to apply the latest permissions.');setSelected(null)
    }catch(e){setError(e instanceof Error?e.message:'Could not save service access.')}
    finally{setBusy(false)}
  }
  return <section className="space-y-3 text-[12px]">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h2 className="text-[14px] font-semibold">Included services &amp; tenant overrides</h2>
      <div className="flex flex-wrap gap-2">
        {tenant.plan&&<Link className="ui-button is-info" to={'/platform/plans/'+tenant.plan.ulid}>View plan</Link>}
        {canIntegrations&&<Link className="ui-button is-info" to="/platform/settings?tab=services">Provider settings</Link>}
      </div>
    </div>
    <p className="text-[var(--ui-text-muted)]">Plan: {tenant.plan?.name??'No plan'}. Allow or disable an individual service here without changing the plan. Use Plan restores the default. Email / SMTP is included for all active tenants; global provider activation and role permissions still apply.</p>
    {notice&&<p role="status" className="text-[var(--ui-success)]">{notice}</p>}
    {catalogError&&<p role="alert">Could not load the service catalogue.</p>}
    {!catalog&&!catalogError&&<UiSkeleton label="Loading service access…"/>}
    {catalog&&<PosDataGrid rows={catalog.filter(isServiceFeature)} rowKey={f=>f.key} columns={[
      {key:'name',header:'Service',render:f=>f.name},
      {key:'status',header:'Effective tenant access',render:f=>tenant.entitlements?.features.includes(f.key)?<span className="text-[var(--ui-success)]">Allowed</span>:'Not allowed'},
      {key:'source',header:'Access source',render:f=>f.always_included?'Always included':override(f)?(override(f)?.enabled?'Tenant: Allow':'Tenant: Disable'):'Plan default'},
      {key:'action',header:'Actions',render:f=>f.always_included?'Included automatically':canManage?<UiButton variant="info" onClick={()=>edit(f)}>Edit access</UiButton>:null},
    ]}/>}
    <div className="rounded border border-[var(--ui-border)] bg-[var(--ui-surface)] p-3">
      <strong>Tenant setup</strong>
      <p>Attendance Machine: tenant signs in → Administration → Attendance Machine. Add Device, Test Connection, Map Employee, then sync or configure Cloud Push.</p>
      <p>Other services: tenant signs in → Administration → Available Services. Provider keys remain in Super Admin and are never disclosed to tenants.</p>
    </div>
    <WhatsAppSender tenantUlid={tenant.ulid}/>
    {selected&&<UiModal title={'Edit access — '+selected.name} onClose={()=>!busy&&setSelected(null)} closeOnEscape={!busy} footer={<>
      <UiButton disabled={busy} onClick={()=>setSelected(null)}>Cancel</UiButton>
      <UiButton variant="primary" disabled={busy||reason.trim().length<3} onClick={()=>void save()}>{busy?'Saving…':'Save access'}</UiButton></>}>
      <div className="space-y-3 text-[12px]">
        <p>Tenant: {tenant.name} · Plan: {tenant.plan?.name??'None'}</p>
        <fieldset className="space-y-2">
          <legend className="font-semibold">Access rule</legend>
          {([['plan','Use Plan — follow the subscription'],['allow','Allow — enable for this tenant'],['deny','Disable — block for this tenant']] as const).map(([value,label])=><label key={value} className="flex items-center gap-2"><input name="access-rule" type="radio" checked={mode===value} onChange={()=>setMode(value)} disabled={busy}/>{label}</label>)}
        </fieldset>
        <label className="block">Reason for change (required)<input className="desktop-input w-full" maxLength={500} placeholder="e.g. Attendance add-on approved" value={reason} onChange={e=>setReason(e.target.value)} disabled={busy}/></label>
        {error&&<p role="alert" className="text-[var(--ui-danger)]">{error}</p>}
      </div>
    </UiModal>}
  </section>
}
