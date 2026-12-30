import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { apiFetch } from '../../api/client'
import { usePlatformCan } from '../../features/platform/usePlatformCan'
import { usePlatformAuth } from '../../features/platform/PlatformAuthProvider'
import { PosDataGrid } from '../../components/desktop/PosDataGrid'
import { UiButton } from '../../components/ui/UiButton'
import { UiModal } from '../../components/ui/UiModal'
import { UiSelect } from '../../components/ui/UiSelect'
import { PlatformCaptchaVerification } from '../../components/platform/PlatformCaptchaVerification'
import { UiSkeleton } from '../../components/ui/UiSkeleton'

type Provider = {
  key: string
  label: string
  fields: Array<{ key: string; secret: boolean; optional?: boolean }>
  verification_supported: boolean
}
type Integration = {
  service: string
  name: string
  feature: string
  providers: Provider[]
  provider: string | null
  configured: boolean
  enabled: boolean
  verified_at: string | null
  updated_at: string | null
  configured_fields: string[]
  verification_passed?: boolean
}
const endpoint = '/api/platform/service-integrations'
const load = () => apiFetch<{ data: Integration[] }>(endpoint)
const status = (row: Integration) => !row.configured ? 'Not configured'
  : row.enabled && row.verified_at ? 'Enabled / verified'
    : row.verified_at ? 'Disabled / verified' : 'Saved / not verified'
const fieldLabel = (key: string) => key.split('_').map(w => w.length < 4 ? w.toUpperCase() : w[0].toUpperCase()+w.slice(1)).join(' ')

export function PlatformServiceIntegrationsPage() {
  const canView = usePlatformCan('platform.integrations.view')
  const canManage = usePlatformCan('platform.integrations.manage')
  const { withRecentMfa } = usePlatformAuth()
  const client = useQueryClient()
  const query = useQuery({ queryKey: ['platform','service-integrations'], queryFn: load, enabled: canView })
  const [captchaKey,setCaptchaKey]=useState<string|null>(null)
  const [editing,setEditing] = useState<Integration|null>(null)
  const [provider,setProvider] = useState('')
  const [values,setValues] = useState<Record<string,string>>({})
  const [busy,setBusy] = useState(false)
  const [notice,setNotice] = useState('')
  const [error,setError] = useState('')
  const active = editing?.providers.find(p => p.key===provider)
  const refresh = () => client.invalidateQueries({queryKey:['platform','service-integrations']})
  const close = () => { if(!busy){setEditing(null);setValues({})} }
  const configure = (row:Integration) => {
    setError('');setNotice('');setEditing(row);setProvider(row.provider??row.providers[0].key);setValues({})
  }
  const run = async (action:()=>Promise<Integration>, done:(result:Integration)=>string) => {
    setBusy(true);setError('');setNotice('')
    try {
      const result=await withRecentMfa(action)
      setNotice(done(result));await refresh()
      return true
    } catch {
      // Do not display any raw provider or validation response containing sensitive values.
      setError('Action could not be completed. Check the required fields, permission and verification status.')
      return false
    } finally {setBusy(false)}
  }
  const save = async () => {
    if(!editing || !active)return
    const key=editing.service
    const existing=editing.provider===provider ? editing.configured_fields : []
    if(active.fields.some(f=> !f.optional&&!values[f.key]?.trim()&&!existing.includes(f.key))){
      setError('Enter all required configuration fields.');return
    }
    const success=await run(()=>apiFetch<Integration>(endpoint+'/'+key,{
      method:'PUT',body:JSON.stringify({provider,credentials:values,enabled:false}),
    }),()=> 'Configuration saved securely. Test the connection before enabling.')
    // Secrets leave component state on completion, never query cache/localStorage.
    setValues({})
    if(success)setEditing(null)
  }
  const verify = async (row:Integration) => {
    if(row.service==='captcha'){
      setBusy(true);setError('')
      try{const challenge=await withRecentMfa(()=>apiFetch<{site_key:string}>(endpoint+'/captcha/challenge'));setCaptchaKey(challenge.site_key)}
      catch{setError('Could not start the reCAPTCHA connection test.')}
      finally{setBusy(false)}
      return
    }
    await run(()=>apiFetch<Integration>(endpoint+'/'+row.service+'/verify',{method:'POST'}),
      result=>result.verification_passed?'Provider connection verified. You may enable it.':'Connection failed; check provider credentials.')
  }
  const verifyCaptcha=async(response:string)=>{
    await run(()=>apiFetch<Integration>(endpoint+'/captcha/verify',{method:'POST',body:JSON.stringify({captcha_response:response})}),
      result=>result.verification_passed?'reCAPTCHA verified. You may enable it.':'Challenge verification failed. Check the site and secret key.')
    setCaptchaKey(null)
  }
  const toggle=(row:Integration)=>void run(()=>apiFetch<Integration>(endpoint+'/'+row.service+'/enabled',{
    method:'PATCH',body:JSON.stringify({enabled:!row.enabled}),
  }),result=>result.enabled?'Service configuration enabled. Tenant plan and user permissions still apply.':'Service disabled globally.')

  if(!canView)return <p role="alert">You do not have permission to view service integrations.</p>
  return <section className="space-y-3">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h1 className="text-lg font-semibold">Service Integrations</h1>
      <UiButton variant="info" onClick={()=>void query.refetch()} disabled={busy}>Refresh</UiButton>
    </div>
    <p className="text-[12px] text-[var(--ui-text-muted)]">Central, encrypted platform configuration. Assign features under Plans or Tenants; assign user access through tenant roles. Verification checks provider credentials, not completed business workflows.</p>
    {notice&&<p role="status" className="text-[12px] font-semibold">{notice}</p>}
    {error&&<p role="alert" className="text-[12px] text-[var(--ui-danger)]">{error}</p>}
    {query.isLoading&&<UiSkeleton label="Loading service integrations…"/>}
    {query.isError&&<p role="alert">Could not load service integrations.</p>}
    {query.data&&<PosDataGrid rows={query.data.data} rowKey={row=>row.service} columns={[
      {key:'service',header:'Service',render:row=>row.name},
      {key:'provider',header:'Provider',render:row=>row.providers.find(p=>p.key===row.provider)?.label??'—'},
      {key:'source',header:'Source',render:row=>row.configured?'Encrypted database':'—'},
      {key:'status',header:'Status',render:row=>status(row)},
      {key:'tested',header:'Last verified',render:row=>row.verified_at?new Date(row.verified_at).toLocaleString():'—'},
      {key:'actions',header:'Actions',render:row=>canManage?<div className="flex flex-wrap gap-1">
        <UiButton variant="info" disabled={busy} onClick={()=>configure(row)}>Configure</UiButton>
        {row.configured&&row.providers.find(p=>p.key===row.provider)?.verification_supported
          ? <UiButton variant="info" disabled={busy} onClick={()=>void verify(row)}>Test Connection</UiButton>
          : row.configured&&<span className="text-[var(--ui-text-muted)]">Adapter verification pending</span>}
        {row.configured&&<UiButton variant={row.enabled?'warning':'success'} disabled={busy||(!row.enabled&&!row.verified_at)} onClick={()=>toggle(row)}>{row.enabled?'Disable':'Enable'}</UiButton>}
      </div>:null},
    ]}/>}
    {captchaKey&&<PlatformCaptchaVerification siteKey={captchaKey} busy={busy} onClose={()=>!busy&&setCaptchaKey(null)} onSubmit={response=>void verifyCaptcha(response)}/>}
    {editing&&active&&<UiModal title={'Configure '+editing.name} size="lg" onClose={close} closeOnEscape={!busy} footer={<>
      <UiButton disabled={busy} onClick={close}>Cancel</UiButton>
      <UiButton variant="primary" disabled={busy} onClick={()=>void save()}>Save Disabled</UiButton>
    </>}>
      <div className="space-y-3 text-[12px]">
        <label className="block">Provider
          <UiSelect searchable={false} value={provider} options={editing.providers.map(p=>({value:p.key,label:p.label}))}
            onChange={v=>{setProvider(v);setValues({})}}/>
        </label>
        <p>Saved values are never displayed. Leave a configured field blank to retain it. Saving changes disables the service until verified again.</p>
        {active.fields.map(field=><label className="block" key={field.key}>{fieldLabel(field.key)}
          <input className="desktop-input w-full" type={field.secret?'password':'text'} autoComplete="off" spellCheck={false}
            placeholder={editing.provider===provider&&editing.configured_fields.includes(field.key)?'Configured (leave blank to retain)':field.optional?'Optional for connection test; required for AI requests':'Required'}
            value={values[field.key]??''} disabled={busy} onChange={e=>setValues(old=>({...old,[field.key]:e.target.value}))}/>
        </label>)}
        {!active.verification_supported&&<p>Credentials can be saved, but this adapter cannot be enabled until its connection validation is implemented.</p>}
        {error&&<p role="alert" className="text-[var(--ui-danger)]">{error}</p>}
      </div>
    </UiModal>}
  </section>
}
