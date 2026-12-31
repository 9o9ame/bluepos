import { UiSkeleton } from '../../components/ui/UiSkeleton'
import { UiButton } from '../../components/ui/UiButton'
import { PlanFeatureChecklist } from '../../components/platform/PlanFeatureChecklist'
import { useEffect, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useParams } from 'react-router-dom'
import { fetchFeatureCatalog, fetchPlatformPlan, syncPlanFeatures, syncPlanLimits } from '../../api/platform'
import { ApiClientError } from '../../api/client'
import { usePlatformAuth } from '../../features/platform/PlatformAuthProvider'
import { usePlatformCan } from '../../features/platform/usePlatformCan'

const LIMITS: Record<string,string> = {
  max_users:'Maximum users',max_branches:'Maximum branches',max_warehouses:'Maximum warehouses',max_devices:'Maximum POS devices',
  service_ai_daily:'AI requests per day',service_email_daily:'Emails per day',service_sms_daily:'SMS per day',service_whatsapp_daily:'WhatsApp messages per day',service_captcha_daily:'reCAPTCHA requests per day',
}

export function PlatformPlanEditorPage() {
  const { planUlid = '' } = useParams()
  const { withRecentMfa } = usePlatformAuth()
  const canEdit = usePlatformCan('platform.plans.edit')
  const client = useQueryClient()
  const planQuery = useQuery({ queryKey: ['platform', 'plan', planUlid], queryFn: () => fetchPlatformPlan(planUlid) })
  const catalogQuery = useQuery({ queryKey: ['platform', 'features'], queryFn: fetchFeatureCatalog })
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [features, setFeatures] = useState<Record<string, boolean>>({})
  const [limits, setLimits] = useState<Record<string, string>>({})
  const plan = planQuery.data
  const loadedPlan = useRef<string | null>(null)
  const limitInputs = (data: Record<string, number | null>) => Object.fromEntries(Object.entries(data).map(([k,v])=>[k,v===null?'':String(v)]))
  useEffect(() => {
    if (!plan || loadedPlan.current === plan.ulid) return
    loadedPlan.current = plan.ulid
    setFeatures(plan.features ?? {})
    setLimits(limitInputs(plan.limits ?? {}))
  },[plan])
  const mutation = useMutation({
    mutationFn: (section: 'features'|'limits') => withRecentMfa(() => section==='features'
      ? syncPlanFeatures(planUlid,features)
      : syncPlanLimits(planUlid,Object.fromEntries(Object.entries(limits).map(([k,v])=>[k,v===''?null:Number(v)])))),
    onSuccess: async (saved, section) => {
      // Do not reset the other form's unsaved edits on a refetch.
      if (section==='features'&&saved.features) setFeatures(saved.features)
      if (section==='limits'&&saved.limits) setLimits(limitInputs(saved.limits))
      setNotice(section==='features'?'Included features and services saved.':'Plan limits saved.')
      await Promise.all([client.invalidateQueries({queryKey:['platform','plan',planUlid]}),client.invalidateQueries({queryKey:['platform','plans']}),client.invalidateQueries({queryKey:['platform','tenant']})])
    },
  })
  async function save(section:'features'|'limits'){
    setError('');setNotice('')
    try{await mutation.mutateAsync(section)}catch(err){setError(err instanceof ApiClientError?err.message:'Unable to save plan settings.')}
  }
  if(planQuery.isError)return <p role="alert">Could not load this plan. <Link to="/platform/plans">Back to Plans</Link></p>
  if(!plan)return <UiSkeleton label="Loading plan…"/>
  return <section className="space-y-3">
    <div className="flex flex-wrap items-center justify-between gap-2"><h1 className="text-lg font-semibold">{plan.name} ({plan.code})</h1><Link to="/platform/plans">Back to Plans</Link></div>
    {notice&&<p role="status" className="text-[var(--ui-success)]">{notice}</p>}
    {error&&<p role="alert" className="text-[var(--ui-danger)]">{error}</p>}
    {catalogQuery.isError&&<p role="alert">Could not load the feature catalogue.</p>}
    {catalogQuery.isLoading&&<UiSkeleton label="Loading feature catalogue…"/>}
    {catalogQuery.data&&<><PlanFeatureChecklist catalog={catalogQuery.data.features} values={features} disabled={!canEdit||mutation.isPending} onChange={(key,enabled)=>setFeatures(old=>({...old,[key]:enabled}))}/>
      {canEdit&&<UiButton variant="primary" disabled={mutation.isPending} onClick={()=>void save('features')}>Save included features &amp; services</UiButton>}</>}
    <form className="rounded border border-[var(--ui-border)] bg-[var(--ui-surface)] p-3 space-y-3 text-[12px]" onSubmit={e=>{e.preventDefault();void save('limits')}}>
      <h2 className="font-semibold">Plan usage limits</h2>
      <p className="text-[var(--ui-text-muted)]">Blank resource limit = unlimited; blank service limit = safe default. Zero blocks the service calls.</p>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        {Object.entries(LIMITS).map(([key,label])=><label key={key}>{label}<input type="number" min="0" step="1" className="desktop-input w-full" disabled={!canEdit||mutation.isPending} value={limits[key]??''} onChange={e=>setLimits(old=>({...old,[key]:e.target.value}))}/></label>)}
      </div>
      {canEdit&&<UiButton variant="primary" type="submit" disabled={mutation.isPending}>Save limits</UiButton>}
    </form>
  </section>
}
