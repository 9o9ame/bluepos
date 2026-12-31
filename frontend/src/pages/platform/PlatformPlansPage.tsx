import { FormEvent, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useNavigate } from 'react-router-dom'
import { createPlatformPlan, fetchFeatureCatalog, fetchPlatformPlans } from '../../api/platform'
import { ApiClientError } from '../../api/client'
import { usePlatformAuth } from '../../features/platform/PlatformAuthProvider'
import { usePlatformCan } from '../../features/platform/usePlatformCan'
import { UiButton } from '../../components/ui/UiButton'
import { UiModal } from '../../components/ui/UiModal'
import { UiSkeleton } from '../../components/ui/UiSkeleton'
import { PosDataGrid } from '../../components/desktop/PosDataGrid'
import { PlanFeatureChecklist, isServiceFeature } from '../../components/platform/PlanFeatureChecklist'

export function PlatformPlansPage() {
  const queryClient = useQueryClient()
  const navigate = useNavigate()
  const { withRecentMfa } = usePlatformAuth()
  const canCreate = usePlatformCan('platform.plans.create')
  const query = useQuery({ queryKey: ['platform', 'plans'], queryFn: fetchPlatformPlans })
  const catalog = useQuery({ queryKey: ['platform', 'features'], queryFn: fetchFeatureCatalog })
  const [open, setOpen] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [code, setCode] = useState('')
  const [name, setName] = useState('')
  const [features, setFeatures] = useState<Record<string, boolean>>({})
  const createMutation = useMutation({
    mutationFn: () => withRecentMfa(() => createPlatformPlan({ code: code.trim(), name: name.trim(), features })),
    onSuccess: async (plan) => {
      await queryClient.invalidateQueries({ queryKey: ['platform', 'plans'] })
      setOpen(false)
      navigate('/platform/plans/' + plan.ulid)
    },
  })
  const showCreate = () => { setCode(''); setName(''); setFeatures({}); setError(null); setOpen(true) }
  async function onCreate(event: FormEvent) {
    event.preventDefault()
    setError(null)
    if (!code.trim() || !name.trim() || !catalog.data) return
    try { await createMutation.mutateAsync() }
    catch (err) { setError(err instanceof ApiClientError ? err.message : 'Unable to create plan.') }
  }
  return (
    <section className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h1 className="text-lg font-semibold">Plans</h1>
        {canCreate && <UiButton variant="primary" onClick={showCreate}>Create Plan</UiButton>}
      </div>
      <p className="text-[12px] text-[var(--ui-text-muted)]">Set the modules and services included in each subscription. To grant an exception, open Tenants → select tenant → Services.</p>
      {query.isLoading && <UiSkeleton label="Loading plans…"/>}
      {query.isError && <p role="alert">Could not load plans.</p>}
      {query.data && <PosDataGrid rows={query.data} rowKey={plan => plan.ulid} columns={[
        {key:'code',header:'Code',render:plan => <Link className="font-semibold" to={'/platform/plans/'+plan.ulid}>{plan.code}</Link>},
        {key:'name',header:'Name',render:plan=>plan.name},
        {key:'services',header:'Included services',render:plan=>(catalog.data?.features??[]).filter(f=>isServiceFeature(f)&&(f.always_included||plan.features?.[f.key])).map(f=>f.name).join(', ')||'Email / SMTP'},
        {key:'status',header:'Status',render:plan=>plan.status},
        {key:'action',header:'Actions',render:plan=><UiButton variant="info" onClick={()=>navigate('/platform/plans/'+plan.ulid)}>View / Edit</UiButton>},
      ]}/>}
      {open && <UiModal title="Create subscription plan" size="xl" onClose={()=>!createMutation.isPending&&setOpen(false)} closeOnEscape={!createMutation.isPending}
        footer={<><UiButton disabled={createMutation.isPending} onClick={()=>setOpen(false)}>Cancel</UiButton><UiButton type="submit" form="platform-create-plan" variant="primary" disabled={createMutation.isPending||!catalog.data||!code.trim()||!name.trim()}>{createMutation.isPending?'Creating…':'Create Plan'}</UiButton></>}>
        <form id="platform-create-plan" onSubmit={onCreate} className="space-y-3 text-[12px]">
          <div className="grid gap-3 sm:grid-cols-2">
            <label>Plan Code <input className="desktop-input w-full" maxLength={40} value={code} onChange={e=>setCode(e.target.value)} required placeholder="e.g. RETAIL_PLUS"/></label>
            <label>Plan Name <input className="desktop-input w-full" maxLength={120} value={name} onChange={e=>setName(e.target.value)} required placeholder="e.g. Retail Plus"/></label>
          </div>
          {catalog.isLoading&&<UiSkeleton label="Loading plan features…"/>}
          {catalog.isError&&<p role="alert">Could not load features. Plan creation requires the feature catalogue.</p>}
          {catalog.data&&<PlanFeatureChecklist catalog={catalog.data.features} values={features} disabled={createMutation.isPending} onChange={(key,enabled)=>setFeatures(old=>({...old,[key]:enabled}))}/>}
          {error&&<p role="alert" className="text-[var(--ui-danger)]">{error}</p>}
        </form>
      </UiModal>}
    </section>
  )
}
