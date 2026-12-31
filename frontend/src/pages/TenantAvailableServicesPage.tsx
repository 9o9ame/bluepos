import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { apiFetch } from '../api/client'
import { useAuth } from '../features/auth/AuthProvider'
import { useCan } from '../features/auth/useCan'
import { useWorkspace } from '../features/workspace/WorkspaceProvider'
import { UiSkeleton } from '../components/ui/UiSkeleton'
import { UiButton } from '../components/ui/UiButton'

type Service={service:string;name:string;configured_and_allowed:boolean;can_manage?:boolean;daily_limit:number|null;used_today:number|null}
const SERVICE_HELP: Record<string,string> = {
  ai:'AI provider and model are configured by Super Admin. The text service is available to authorized BluePOS modules; a full interactive assistant, voice, and chat history are not yet available here.',
  email:'Included in every active subscription. SMTP configuration is managed centrally; authorized business workflows use the shared provider. Login and security email are separate.',
  sms:'Super Admin manages the SMS provider and sender. No API key is required from the tenant. Business-module SMS actions require their own permissions.',
  realtime:'When enabled, BluePOS uses the configured realtime provider automatically for supported notifications. No tenant setup is needed.',
  whatsapp:'Super Admin must verify and assign your own WhatsApp Business number to this tenant. Request sender assignment if the service is not ready; never enter the platform API key.',
  captcha:'Super Admin configures and verifies the site key. No tenant credentials are needed; supported verification workflows use the platform configuration.',
  attendance_machine:'Choose the correct branch, add your machine, test connection, map employee IDs, then sync attendance or configure Cloud Push. Machine credentials are entered in BluePOS, not the terminal.',
}
export function TenantAvailableServicesPage(){
  const {session,refreshSession}=useAuth()
  const {openModule}=useWorkspace()
  const canView=useCan('settings.view')
  const [busy,setBusy]=useState(false)
  const [error,setError]=useState('')
  const query=useQuery({queryKey:['tenant-services',session?.tenant.ulid,session?.membership.ulid],queryFn:()=>apiFetch<{data:Service[]}>('/api/settings/service-integrations'),enabled:canView})
  const refresh=async()=>{
    setBusy(true);setError('')
    try{await refreshSession();const result=await query.refetch();if(result.isError)throw new Error()}
    catch{setError('Unable to refresh your permissions or services. Please try again.')}
    finally{setBusy(false)}
  }
  if(!canView)return <p role="alert">You do not have permission to view settings.</p>
  return <section className="space-y-3">
    <div className="flex flex-wrap items-center justify-between gap-2"><h1 className="text-lg font-semibold">Available Services</h1><UiButton variant="info" disabled={busy} onClick={()=>void refresh()}>{busy?'Refreshing…':'Refresh access'}</UiButton></div>
    <p className="text-[12px] text-[var(--ui-text-muted)]">Services available to this tenant and your role. Use Refresh access after Super Admin updates your plan. API keys remain secure on the platform.</p>
    {error&&<p role="alert" className="text-[var(--ui-danger)]">{error}</p>}
    {query.isLoading&&<UiSkeleton label="Loading available services…"/>}
    {query.isError&&<p role="alert">Unable to load service status.</p>}
    {query.data&&<div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
      {query.data.data.map(row=><article key={row.service} className="min-w-0 rounded border border-[var(--ui-border)] bg-[var(--ui-surface)] p-3 space-y-2 text-[12px]">
        <h2 className="text-[14px] font-semibold">{row.name}</h2>
        <p className={row.configured_and_allowed?'text-[var(--ui-success)]':'text-[var(--ui-warning)]'}>{row.service==='attendance_machine'?'Allowed — tenant setup':row.configured_and_allowed?'Provider ready':'Awaiting platform setup'}</p>
        <p>{SERVICE_HELP[row.service]}</p>
        {row.daily_limit!==null&&row.daily_limit!==undefined&&<p className="text-[var(--ui-text-muted)]">Daily usage: {row.used_today??0} / {row.daily_limit} requests</p>}
        {row.service==='attendance_machine'&&<UiButton variant="primary" onClick={()=>openModule('/administration/attendance-machine')}>{row.can_manage?'Set up Attendance Machine':'View attendance'}</UiButton>}
      </article>)}
      {query.data.data.length===0&&<p>No services are currently allowed for your role. Contact your administrator.</p>}
    </div>}
  </section>
}
