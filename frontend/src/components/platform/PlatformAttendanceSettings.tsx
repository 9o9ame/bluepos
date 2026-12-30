import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { fetchPlatformTenant, fetchPlatformTenants, upsertTenantFeature } from '../../api/platform'
import { apiFetch } from '../../api/client'
import { usePlatformCan } from '../../features/platform/usePlatformCan'
import { usePlatformAuth } from '../../features/platform/PlatformAuthProvider'
import { UiSelect } from '../ui/UiSelect'
import { UiButton } from '../ui/UiButton'
import { UiSkeleton } from '../ui/UiSkeleton'

export function PlatformAttendanceSettings() {
  const canView = usePlatformCan('platform.tenants.view')
  const canManage = usePlatformCan('platform.features.manage')
  const { withRecentMfa } = usePlatformAuth()
  const client = useQueryClient()
  const [page, setPage] = useState(1)
  const [tenant, setTenant] = useState('')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState('')
  const [error, setError] = useState('')
  const tenants = useQuery({ queryKey: ['platform','attendance-tenants',page], queryFn: () => fetchPlatformTenants(page), enabled: canView })
  const current = useQuery({ queryKey: ['platform','tenant',tenant], queryFn: () => fetchPlatformTenant(tenant), enabled: canView && !!tenant })
  const enabled = current.data?.entitlements?.features.includes('attendance_machine') ?? false
  const override = current.data?.feature_overrides?.find(row=>row.feature_key==='attendance_machine')
  const change = async (mode: 'allow'|'deny'|'plan') => {
    if (!tenant||!reason.trim()||!canManage)return
    setBusy(true);setError('');setNotice('')
    try{
      await withRecentMfa(()=>mode==='plan'?apiFetch('/api/platform/tenants/'+tenant+'/features/attendance_machine',{method:'DELETE',body:JSON.stringify({reason})}):upsertTenantFeature(tenant,'attendance_machine',mode==='allow',reason))
      await client.invalidateQueries({queryKey:['platform','tenant',tenant]})
      setNotice('Attendance Machine access updated. Tenant should refresh its session.');setReason('')
    }catch(e){setError(e instanceof Error?e.message:'Access update failed.')}
    finally{setBusy(false)}
  }
  if(!canView)return <p role="alert">You do not have permission to view tenants.</p>
  return <section className="space-y-3 text-[12px]">
    <h2 className="font-semibold text-[14px]">Attendance Machine — Tenant Access</h2>
    <p>Allow Attendance Machine for a tenant or let its subscription plan decide. Only permitted tenants and users can configure and manage their own machines. The platform never needs the tenant's machine password.</p>
    {tenants.isLoading&&<UiSkeleton label="Loading tenants…"/>}
    <div className="flex flex-wrap gap-2 items-end">
      <label className="block min-w-[240px]">Select tenant<UiSelect searchable value={tenant} onChange={v=>{setTenant(v);setNotice('');setReason('')}} options={[{value:'',label:'Select tenant'},...(tenants.data?.data??[]).map(t=>({value:t.ulid,label:t.name+' ('+t.code+')'}))]}/></label>
      <UiButton disabled={page<=1} onClick={()=>{setPage(p=>p-1);setTenant('')}}>Previous</UiButton>
      <span>Page {page}</span>
      <UiButton disabled={page>=(tenants.data?.meta?.last_page??1)} onClick={()=>{setPage(p=>p+1);setTenant('')}}>Next</UiButton>
    </div>
    {!!tenant&&current.isLoading&&<UiSkeleton label="Loading tenant permissions…"/>}
    {current.data&&<div className="border border-[var(--ui-border)] rounded p-3 space-y-2">
      <p><strong>{current.data.name}</strong> · Plan: {current.data.plan?.name??'No plan'}</p>
      <p>Effective access: <strong>{enabled?'Allowed':'Not allowed'}</strong> · {override?'Tenant override':'Subscription plan'}</p>
      {canManage&&<><label>Reason<input className="desktop-input w-full" value={reason} onChange={e=>setReason(e.target.value)}/></label>
        <div className="flex flex-wrap gap-2"><UiButton variant="primary" disabled={busy||!reason.trim()} onClick={()=>void change('allow')}>Allow Attendance Machine</UiButton><UiButton variant="warning" disabled={busy||!reason.trim()} onClick={()=>void change('deny')}>Disable for Tenant</UiButton><UiButton disabled={busy||!reason.trim()||!override} onClick={()=>void change('plan')}>Use Plan Access</UiButton></div></>}
    </div>}
    {notice&&<p role="status">{notice}</p>}{error&&<p role="alert">{error}</p>}
    <p>Cloud Push requires HTTPS and verified secret URL log redaction on the host. Tenant → Administration → Attendance Machine handles Add Device, Cloud Push Setup, Map Employees and local synchronization.</p>
  </section>
}
