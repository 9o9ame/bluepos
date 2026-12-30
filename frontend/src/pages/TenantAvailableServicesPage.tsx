import { useQuery } from '@tanstack/react-query'
import { apiFetch } from '../api/client'
import { useAuth } from '../features/auth/AuthProvider'
import { useCan } from '../features/auth/useCan'
import { UiSkeleton } from '../components/ui/UiSkeleton'
import { UiButton } from '../components/ui/UiButton'
import { PosDataGrid } from '../components/desktop/PosDataGrid'
type Service={service:string;name:string;configured_and_allowed:boolean}
export function TenantAvailableServicesPage(){
  const {session}=useAuth()
  const canView=useCan('settings.view')
  const query=useQuery({queryKey:['tenant-services',session?.tenant.ulid,session?.membership.ulid],queryFn:()=>apiFetch<{data:Service[]}>('/api/settings/service-integrations'),enabled:canView})
  if(!canView)return <p role="alert">You do not have permission to view settings.</p>
  return <section className="space-y-3">
    <div className="flex flex-wrap items-center justify-between gap-2"><h1 className="text-lg font-semibold">Available Services</h1><UiButton variant="info" onClick={()=>void query.refetch()}>Refresh</UiButton></div>
    <p className="text-[12px] text-[var(--ui-text-muted)]">Only services allowed by your plan or tenant override and your user permissions are shown. The platform administrator manages providers, API credentials and activation.</p>
    {query.isLoading&&<UiSkeleton label="Loading available services…"/>}
    {query.isError&&<p role="alert">Unable to load service status.</p>}
    {query.data&&<PosDataGrid rows={query.data.data} rowKey={row=>row.service} columns={[
      {key:'name',header:'Service',render:row=>row.name},
      {key:'status',header:'Status',render:row=>row.configured_and_allowed?'Verified and allowed':'Awaiting platform configuration'},
    ]}/>}
  </section>
}
