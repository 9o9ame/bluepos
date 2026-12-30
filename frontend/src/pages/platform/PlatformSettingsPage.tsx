import { useQuery } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { usePlatformCan } from '../../features/platform/usePlatformCan'
import { UiButton } from '../../components/ui/UiButton'
import { PlatformAttendanceSettings } from '../../components/platform/PlatformAttendanceSettings'
import { PlatformServiceIntegrationsPage } from './PlatformServiceIntegrationsPage'
import { fetchPlatformSettings } from '../../api/platform'

export function PlatformSettingsPage() {
  const query = useQuery({ queryKey: ['platform', 'settings'], queryFn: fetchPlatformSettings })
  const data = query.data
  const [params,setParams]=useSearchParams()
  const tab=params.get('tab')??'general'
  const canIntegrations=usePlatformCan('platform.integrations.view')
  const canAttendance=usePlatformCan('platform.tenants.view')

  return (
    <section className="space-y-4">
      <h1 className="text-lg font-semibold">Platform Settings</h1>
      <p className="text-[12px] text-slate-600">
        Global BluePOS configuration. Personal password, MFA, and sessions are under My Account.
      </p>
      <div className="flex gap-2 flex-wrap">
        <UiButton variant={tab==='general'?'primary':'info'} onClick={()=>setParams({})}>General</UiButton>
        {canAttendance&&<UiButton variant={tab==='attendance'?'primary':'info'} onClick={()=>setParams({tab:'attendance'})}>Attendance Machine</UiButton>}
        {canIntegrations&&<UiButton variant={tab==='services'?'primary':'info'} onClick={()=>setParams({tab:'services'})}>Service Integrations</UiButton>}
      </div>
      {tab==='attendance'&&canAttendance&&<PlatformAttendanceSettings/>}
      {tab==='services'&&canIntegrations&&<PlatformServiceIntegrationsPage/>}
      {tab==='general'&&<div className="grid gap-3 md:grid-cols-2">
        <article className="rounded border border-slate-300 bg-white p-3 text-[12px]">
          <h2 className="font-semibold">General</h2>
          <p>{data?.general.product ?? 'BluePOS Platform'}</p>
        </article>
        <article className="rounded border border-slate-300 bg-white p-3 text-[12px]">
          <h2 className="font-semibold">MFA Policy</h2>
          <p>Required: {data?.security.mfa.required ? 'Yes' : 'No'}</p>
          <p>Current method: Email OTP</p>
          <p>TOTP: {data?.security.mfa.totp_enabled ? 'Enabled' : 'Not enabled'}</p>
          <p>Passkey: {data?.security.mfa.passkey_enabled ? 'Enabled' : 'Not enabled'}</p>
        </article>
        <article className="rounded border border-slate-300 bg-white p-3 text-[12px]">
          <h2 className="font-semibold">Session Policy</h2>
          <p>Recent MFA window: {data?.security.session.recent_mfa_minutes ?? 30} minutes</p>
        </article>
        <article className="rounded border border-slate-300 bg-white p-3 text-[12px]">
          <h2 className="font-semibold">Service configuration</h2>
          <p>Configure provider integrations and tenant attendance access using the settings tabs. Existing secrets are never displayed.</p>
        </article>
      </div>}
    </section>
  )
}
