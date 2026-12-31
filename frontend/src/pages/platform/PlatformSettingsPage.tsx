import { useQuery } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { usePlatformCan } from '../../features/platform/usePlatformCan'
import { UiButton } from '../../components/ui/UiButton'
import { PlatformAppearanceSettings } from '../../features/platform/PlatformAppearanceSettings'
import { PlatformServiceIntegrationsPage } from './PlatformServiceIntegrationsPage'
import { fetchPlatformSettings } from '../../api/platform'

export function PlatformSettingsPage() {
  const canGeneral = usePlatformCan('platform.settings.view')
  const query = useQuery({ queryKey: ['platform', 'settings'], queryFn: fetchPlatformSettings, enabled: canGeneral })
  const data = query.data
  const [params,setParams]=useSearchParams()
  const requestedTab=params.get('tab')
  const canIntegrations=usePlatformCan('platform.integrations.view')
  const canTenants=usePlatformCan('platform.tenants.view')
  const canPlans=usePlatformCan('platform.plans.view')
  const tab=requestedTab==='appearance'?'appearance':requestedTab==='services'||!canGeneral?'services':'general'

  return (
    <section className="space-y-4">
      <h1 className="text-lg font-semibold">Platform Settings</h1>
      <p className="text-[12px] text-slate-600">
        Global BluePOS configuration. Personal password, MFA, and sessions are under My Account.
      </p>
      <div className="flex gap-2 flex-wrap">
        {canGeneral&&<UiButton variant={tab==='general'?'primary':'info'} onClick={()=>setParams({})}>General</UiButton>}
        <UiButton variant={tab==='appearance'?'primary':'info'} onClick={()=>setParams({tab:'appearance'})}>Theme &amp; Appearance</UiButton>
        {canIntegrations&&<UiButton variant={tab==='services'?'primary':'info'} onClick={()=>setParams({tab:'services'})}>Service Integrations</UiButton>}
      </div>
      {requestedTab==='attendance'&&<p className="text-[var(--ui-text-muted)] text-[12px]">Attendance Machine access is now managed in Plans and in each tenant's Services tab.</p>}
      {tab==='appearance'&&<PlatformAppearanceSettings/>}
      {tab==='services'&&canIntegrations&&<PlatformServiceIntegrationsPage/>}
      {tab!=='appearance'&&!canGeneral&&!canIntegrations&&<p role="alert">You do not have permission to view platform settings.</p>}
      {tab==='general'&&canGeneral&&<div className="grid gap-3 md:grid-cols-2">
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
          <p>Configure provider credentials in Service Integrations. Choose included services when creating a plan, or grant a tenant an exception in its Services tab. Email / SMTP is always included.</p>
          <div className="mt-3 flex flex-wrap gap-2">
            {canIntegrations&&<UiButton variant="primary" onClick={()=>setParams({tab:'services'})}>Configure services</UiButton>}
            {canPlans&&<Link className="ui-button is-info" to="/platform/plans">Manage plans</Link>}
            {canTenants&&<Link className="ui-button is-info" to="/platform/tenants">Manage tenant access</Link>}
          </div>
        </article>
      </div>}
    </section>
  )
}
