import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { apiFetch } from '../../api/client'
import { usePlatformCan } from '../../features/platform/usePlatformCan'
import { usePlatformAuth } from '../../features/platform/PlatformAuthProvider'
import { UiButton } from '../../components/ui/UiButton'
import { UiModal } from '../../components/ui/UiModal'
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
type Operation = 'save' | 'verify' | 'toggle'

const endpoint = '/api/platform/service-integrations'
const queryKey = ['platform', 'service-integrations']
const load = () => apiFetch<{ data: Integration[] }>(endpoint)
const panel = 'rounded-[var(--panel-radius)] border border-[var(--ui-border)] bg-[var(--ui-surface)] p-3'
const muted = 'text-[var(--ui-text-muted)]'
const description: Record<string, string> = {
  ai: 'Connect a text AI model using OpenAI, Groq or Google Gemini.',
  email: 'Configure the platform email sender using authenticated SMTP with TLS.',
  sms: 'Connect your Twilio account for authorized SMS delivery.',
  realtime: 'Connect Pusher for live notifications without continuous polling.',
  whatsapp: 'Connect Meta Cloud API. Assign and verify each tenant’s own sender separately.',
  captcha: 'Configure Google reCAPTCHA to verify manual browser challenges.',
}
const fieldLabels: Record<string, string> = {
  api_key: 'API key', model: 'Model ID', account_sid: 'Account SID',
  api_version: 'Graph API version', phone_number_id: 'Phone number ID',
  business_account_id: 'WhatsApp Business Account ID',
  app_id: 'App ID', app_key: 'App key', app_secret: 'App secret',
  from_address: 'Sender email address', from_name: 'Sender name',
  from_number: 'Sender phone number',
}
const fieldHelp: Record<string, string> = {
  host: 'Use the public SMTP hostname, not an IP address or URL.',
  port: '587 with TLS or 465 with SSL.',
  encryption: 'Enter tls for port 587 or ssl for port 465.',
  account_sid: 'Your Twilio Account SID begins with AC.',
  from_number: 'Include the country code, e.g. +923001234567.',
  cluster: 'Enter the cluster shown in your Pusher app settings.',
  api_version: 'Use an active version from your Meta app, including the v prefix.',
  phone_number_id: 'Numeric ID from Meta, not the phone number itself.',
  business_account_id: 'Numeric WABA ID from Meta Business settings.',
  site_key: 'Use a reCAPTCHA key registered for the current website hostname.',
  secret_key: 'Use the matching secret for that site key.',
}
const providerDescription: Record<string, string> = {
  openai: 'OpenAI API platform',
  groq: 'GroqCloud',
  gemini: 'Google AI Studio',
}
const modelMissing = (row: Integration) => row.service === 'ai' && !row.configured_fields.includes('model')
const status = (row: Integration) => !row.configured ? 'Not configured'
  : row.enabled && row.verified_at ? (modelMissing(row) ? 'Enabled · model needed' : 'Enabled')
    : row.verified_at ? 'Verified · disabled' : 'Not yet verified'
const statusTone = (row: Integration) => row.enabled && row.verified_at && !modelMissing(row)
  ? 'text-[var(--ui-success)]'
  : row.configured ? 'text-[var(--ui-warning)]' : muted
const fieldLabel = (key: string) => fieldLabels[key] ?? key.split('_').map(w => w[0].toUpperCase() + w.slice(1)).join(' ')

export function PlatformServiceIntegrationsPage() {
  const canView = usePlatformCan('platform.integrations.view')
  const canManage = usePlatformCan('platform.integrations.manage')
  const { withRecentMfa } = usePlatformAuth()
  const client = useQueryClient()
  const query = useQuery({ queryKey, queryFn: load, enabled: canView })
  const [captchaKey, setCaptchaKey] = useState<string | null>(null)
  const [editing, setEditing] = useState<Integration | null>(null)
  const [provider, setProvider] = useState('')
  const [values, setValues] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState<Operation | null>(null)
  const [notice, setNotice] = useState('')
  const [error, setError] = useState('')
  const active = editing?.providers.find(p => p.key === provider)
  const dirty = !!editing && (!editing.configured || editing.provider !== provider || Object.values(values).some(v => v.trim()))
  const existing = editing?.provider === provider ? editing.configured_fields : []
  const saved = !!editing?.configured && !dirty
  const verified = saved && !!editing?.verified_at
  const enabled = verified && !!editing?.enabled
  const close = () => { if (!busy) { setEditing(null); setValues({}); setError(''); setNotice('') } }
  const configure = (row: Integration) => {
    setError(''); setNotice(''); setEditing(row); setProvider(row.provider ?? row.providers[0].key); setValues({})
  }
  const run = async (operation: Operation, action: () => Promise<Integration>, done: (result: Integration) => void) => {
    setBusy(operation); setError(''); setNotice('')
    try {
      const result = await withRecentMfa(action)
      // The API response contains only safe status metadata and names of configured fields.
      setEditing(result)
      client.setQueryData<{ data: Integration[] }>(queryKey, current => current
        ? { data: current.data.map(row => row.service === result.service ? result : row) } : current)
      done(result)
      void client.invalidateQueries({ queryKey })
    } catch {
      // Never echo raw provider or validation responses: these may contain secrets.
      setError(operation === 'save'
        ? 'Could not save. Check the field formats, required values and your permission.'
        : operation === 'verify'
          ? 'Could not test the connection. Check your network, configuration and permission.'
          : 'Could not change service status. Check the verification status and your permission.')
    } finally { setBusy(null) }
  }
  const save = async () => {
    if (!editing || !active || !dirty) return
    const missing = active.fields.filter(f => !f.optional && !values[f.key]?.trim() && !existing.includes(f.key))
    if (missing.length) { setError('Enter: ' + missing.map(f => fieldLabel(f.key)).join(', ') + '.'); return }
    if (editing.service === 'ai' && values.model?.trim() && !/^[A-Za-z0-9_.:/-]{1,200}$/.test(values.model.trim())) {
      setError('Enter a valid provider model ID.'); return
    }
    await run('save', () => apiFetch<Integration>(endpoint + '/' + editing.service, {
      method: 'PUT', body: JSON.stringify({ provider, credentials: values, enabled: false }),
    }), () => setNotice('Configuration saved securely. Next, test the provider connection.'))
    // Clear submitted credential values from component state even if the save fails.
    setValues({})
  }
  const onVerification = (result: Integration) => {
    if (!result.verification_passed) setError('Connection failed. Check the provider credentials, model or account settings and try again.')
    else if (modelMissing(result)) setNotice('Credentials verified. Add and verify a model ID before enabling AI text.')
    else setNotice(result.enabled ? 'Connection verified. The service remains enabled.' : 'Provider connection verified. You can now enable the service.')
  }
  const verify = async () => {
    if (!editing || !saved || !active?.verification_supported) return
    if (editing.service === 'captcha') {
      setBusy('verify'); setError(''); setNotice('')
      try {
        const challenge = await withRecentMfa(() => apiFetch<{ site_key: string }>(endpoint + '/captcha/challenge'))
        setCaptchaKey(challenge.site_key)
      } catch { setError('Could not start the reCAPTCHA connection test.') }
      finally { setBusy(null) }
      return
    }
    await run('verify', () => apiFetch<Integration>(endpoint + '/' + editing.service + '/verify', { method: 'POST' }), onVerification)
  }
  const verifyCaptcha = async (response: string) => {
    await run('verify', () => apiFetch<Integration>(endpoint + '/captcha/verify', {
      method: 'POST', body: JSON.stringify({ captcha_response: response }),
    }), onVerification)
    setCaptchaKey(null)
  }
  const toggle = async () => {
    if (!editing || !saved || (!editing.enabled && (!verified || modelMissing(editing)))) return
    await run('toggle', () => apiFetch<Integration>(endpoint + '/' + editing.service + '/enabled', {
      method: 'PATCH', body: JSON.stringify({ enabled: !editing.enabled }),
    }), result => setNotice(result.enabled ? 'Service enabled. Access is controlled by the tenant’s plan and permissions.' : 'Service disabled globally.'))
  }

  if (!canView) return <p role="alert">You do not have permission to view service integrations.</p>
  return <section className="space-y-3">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <div>
        <h2 className="text-lg font-semibold">Service Integrations</h2>
        <p className={'text-[12px] ' + muted}>Configure your provider accounts once, then assign access to tenants.</p>
      </div>
      <UiButton variant="info" onClick={() => void query.refetch()} disabled={!!busy || query.isFetching}>Refresh</UiButton>
    </div>
    <div className={panel + ' text-[12px]'}>
      <h3 className="font-semibold">How to set up a service</h3>
      <ol className="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-4">
        {['Choose provider and save credentials', 'Test the connection', 'Enable the verified service', 'Set plan access or tenant override'].map((step, i) =>
          <li key={step} className="flex items-baseline gap-2"><strong className="text-[var(--ui-accent-strong)]">{i + 1}.</strong>{step}</li>)}
      </ol>
      <p className={'mt-2 ' + muted}>Provider keys are encrypted and never visible to tenants. Email/SMTP is platform-managed. Tenant-specific sender or device setup is separate.</p>
    </div>
    {query.isLoading && <UiSkeleton label="Loading service integrations…"/>}
    {query.isError && <p role="alert">Could not load service integrations.</p>}
    {query.data && <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
      {query.data.data.map(row => <article key={row.service} className={panel + ' flex min-w-0 flex-col gap-2 text-[12px]'}>
        <header className="flex flex-wrap items-baseline justify-between gap-2">
          <h3 className="text-[14px] font-semibold">{row.name}</h3>
          <span className={statusTone(row) + ' font-semibold'}>{status(row)}</span>
        </header>
        <p className={muted}>{description[row.service]}</p>
        <dl className="grid grid-cols-[auto,minmax(0,1fr)] gap-x-3 gap-y-1">
          <dt className={muted}>Provider</dt><dd>{row.providers.find(p => p.key === row.provider)?.label ?? 'Not selected'}</dd>
          <dt className={muted}>Last verified</dt><dd>{row.verified_at ? new Date(row.verified_at).toLocaleString() : '—'}</dd>
          <dt className={muted}>Storage</dt><dd>{row.configured ? 'Encrypted database' : 'Not saved'}</dd>
        </dl>
        {canManage && <div className="mt-auto flex flex-wrap justify-end gap-2">
          <UiButton variant={row.configured ? 'info' : 'primary'} disabled={!!busy} onClick={() => configure(row)}>
            {row.configured ? 'Manage' : 'Configure'} {row.name}
          </UiButton>
        </div>}
      </article>)}
    </div>}
    {captchaKey && <PlatformCaptchaVerification siteKey={captchaKey} busy={!!busy}
      onClose={() => !busy && setCaptchaKey(null)} onSubmit={response => void verifyCaptcha(response)}/>}
    {editing && active && !captchaKey && <UiModal title={editing.name + ' Setup'} size="lg" onClose={close} closeOnEscape={!busy} footer={<>
      {notice && <p role="status" className="w-full text-[12px] font-semibold text-[var(--ui-success)]">{notice}</p>}
      {error && <p role="alert" className="w-full text-[12px] text-[var(--ui-danger)]">{error}</p>}
      <UiButton variant="info" disabled={!!busy} onClick={close}>Close</UiButton>
      {dirty && <UiButton variant="success" disabled={!!busy} onClick={() => void save()}>{busy === 'save' ? 'Saving…' : editing.enabled ? 'Save changes & disable' : 'Save Configuration'}</UiButton>}
      {saved && active.verification_supported && <UiButton variant="info" disabled={!!busy} onClick={() => void verify()}>{busy === 'verify' ? 'Testing…' : verified ? 'Retest Connection' : 'Test Connection'}</UiButton>}
      {saved && (editing.enabled || (verified && !modelMissing(editing))) && <UiButton variant={editing.enabled ? 'danger' : 'success'} disabled={!!busy} onClick={() => void toggle()}>
        {busy === 'toggle' ? 'Updating…' : editing.enabled ? 'Disable Service' : 'Enable Service'}
      </UiButton>}
    </>}>
      <div className="space-y-3 text-[12px]">
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
          {[['1. Configuration', saved, 'Credentials saved', 'Enter provider details'], ['2. Connection', verified, 'Verified', 'Test after saving'], ['3. Activation', enabled && !modelMissing(editing), 'Enabled', 'Enable after testing']].map(([label, done, yes, no]) =>
            <div key={String(label)} className={panel}>
              <h3 className="font-semibold">{label}</h3>
              <p className={done ? 'text-[var(--ui-success)]' : muted}>{done ? yes : no}</p>
            </div>)}
        </div>
        <section className={panel + ' space-y-2'}>
          <div className="flex flex-wrap justify-between gap-2">
            <h3 className="font-semibold">General</h3>
            <span className={statusTone(editing) + ' font-semibold'}>{dirty && editing.configured ? 'Unsaved changes' : status(editing)}</span>
          </div>
          <p className={muted}>{description[editing.service]}</p>
          {editing.service === 'ai' && <dl className="grid grid-cols-[auto,minmax(0,1fr)] gap-x-3 gap-y-1">
            <dt className={muted}>Provider mode</dt><dd>Live provider (server-side)</dd>
            <dt className={muted}>Capability</dt><dd>Configured-model text requests</dd>
          </dl>}
          {editing.verified_at && <p className={muted}>Last verified: {new Date(editing.verified_at).toLocaleString()}</p>}
        </section>
        <section className={panel + ' space-y-3'}>
          <h3 className="font-semibold">Provider configuration</h3>
          {editing.providers.length > 1 ? <fieldset disabled={!!busy} className="min-w-0">
            <legend className="mb-1 font-semibold">Choose provider</legend>
            <div className="grid gap-2 sm:grid-cols-3">
              {editing.providers.map(p => <label key={p.key} className="flex min-w-0 cursor-pointer items-start gap-2 rounded-[var(--control-radius)] border p-2"
                style={{ borderColor: p.key === provider ? 'var(--ui-accent)' : 'var(--ui-border)', background: p.key === provider ? 'var(--ui-accent-soft)' : 'var(--ui-surface-subtle)' }}>
                <input type="radio" name="integration-provider" value={p.key} checked={p.key === provider}
                  className="mt-0.5 shrink-0 accent-[var(--ui-accent)]" onChange={() => { setProvider(p.key); setValues({}); setError(''); setNotice('') }}/>
                <span className="min-w-0"><strong className="block">{p.label}</strong>{providerDescription[p.key] && <span className={muted}>{providerDescription[p.key]}</span>}</span>
              </label>)}
            </div>
          </fieldset> : <p>Provider: <strong>{active.label}</strong></p>}
          <div className="grid gap-3 sm:grid-cols-2">
            {active.fields.map(field => {
              const configured = existing.includes(field.key)
              const help = field.key === 'model'
                ? 'Copy the exact model ID from your provider console. Required to enable AI text; optional for a credentials-only test.'
                : fieldHelp[field.key]
              return <label className="block min-w-0" key={provider + ':' + field.key}>
                <span className="font-semibold">{field.key === 'api_key' || field.key === 'model' ? active.label + ' ' : ''}{fieldLabel(field.key)}{!field.optional && !configured && ' *'}</span>
                <input className="desktop-input mt-1 w-full min-w-0" type={field.secret ? 'password' : 'text'}
                  autoComplete="off" spellCheck={false}
                  placeholder={configured ? 'Saved (leave blank to retain)' : field.optional ? 'Enter model ID' : 'Enter ' + fieldLabel(field.key)}
                  value={values[field.key] ?? ''} disabled={!!busy}
                  onChange={e => { setValues(old => ({ ...old, [field.key]: e.target.value })); setError(''); setNotice('') }}/>
                {help && <span className={'mt-1 block ' + muted}>{help}</span>}
              </label>
            })}
          </div>
          <p className={muted}>Saved values never appear in the browser. Enter a new value only to replace it. Changing the provider requires its own credentials. Retesting an enabled service may disable it if verification fails.</p>
          {dirty && editing.enabled && <p className="text-[var(--ui-warning)] font-semibold">Saving will disable the current service globally until you verify and enable it again.</p>}
          {!active.verification_supported && <p>Credentials may be saved, but connection testing is not supported for this adapter.</p>}
        </section>
        {editing.service === 'ai' && <section className={panel + ' space-y-1'}>
          <h3 className="font-semibold">Usage and access</h3>
          <p>Set the AI daily tenant limit in Plans or tenant limit overrides. The default is 100 attempts/day per tenant and up to 50 per user; failed provider attempts also count.</p>
          <p>Connection testing checks model availability without generating AI content. Voice, assistant identity, knowledge and chat-history tools are not part of the current BluePOS text adapter.</p>
        </section>}
      </div>
    </UiModal>}
  </section>
}
