import { useReportScope } from '../features/reports/reportScope'
import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { apiFetch } from '../api/client'
import { UiButton } from '../components/ui/UiButton'
import { UiModal } from '../components/ui/UiModal'
import { UiSelect } from '../components/ui/UiSelect'
import { UiSkeleton } from '../components/ui/UiSkeleton'
import { useFeedback } from '../feedback/FeedbackProvider'

type Rate = {
  ulid: string
  name: string
  code: string
  commission_percent: string | null
}
type Rates = {data: Rate[]}

const endpoint = '/api/reports/sales/salesman-commission/rates'

export function SalesmanCommissionRatesDialog({onClose}: {onClose: () => void}) {
  const {scope, ready} = useReportScope()
  const queryClient = useQueryClient()
  const feedback = useFeedback()
  const [salesman, setSalesman] = useState('')
  const [rate, setRate] = useState('')
  const queryKey = [...scope, 'salesman-commission-rates']
  const query = useQuery({
    queryKey,
    queryFn: ({signal}) => apiFetch<Rates>(endpoint, {busy: 'none', signal}),
    enabled: ready,
    staleTime: 0,
  })
  const selected = query.data?.data.find(row => row.ulid === salesman)
  const valid = rate.trim() === '' || (/^\d{1,3}(\.\d{1,8})?$/.test(rate.trim()) && Number(rate) <= 100)
  const mutation = useMutation({
    mutationFn: ({ulid, percent}: {ulid: string; percent: string | null}) =>
      apiFetch<{data: Rate}>(endpoint + '/' + encodeURIComponent(ulid), {
        method: 'PATCH', body: JSON.stringify({commission_percent: percent}), busy: 'none',
      }),
    onSuccess: ({data}) => {
      queryClient.setQueryData<Rates>(queryKey, old => ({
        data: (old?.data ?? []).map(row => row.ulid === data.ulid ? data : row),
      }))
      setRate(data.commission_percent ?? '')
      feedback.success('Commission rate saved for future posted sales.')
    },
    onError: error => feedback.fromApiError(error, 'Unable to save commission rate.'),
  })
  return <UiModal title="Configure Salesman Commission Rates" size="md"
    onClose={() => { if (!mutation.isPending) onClose() }} closeOnEscape={!mutation.isPending}
    footer={<>
      <UiButton label="Close" disabled={mutation.isPending} onClick={onClose}/>
      <UiButton label={mutation.isPending ? 'Saving…' : 'Save Rate'} variant="success"
        disabled={!selected || !valid || mutation.isPending || query.isFetching || query.isError || rate.trim() === (selected?.commission_percent ?? '')}
        onClick={() => mutation.mutate({ulid: salesman, percent: rate.trim() || null})}/>
    </>}>
    <div className="commission-rate-form">
      <p>Set a percentage of posted net sales, after discounts and excluding tax. The rate applies to future posted sales only.</p>
      {query.isLoading ? <UiSkeleton label="Loading salesmen…"/> : query.isError ?
        <div role="alert">Unable to load salesman rates. <UiButton label="Retry" onClick={() => void query.refetch()}/></div> :
        <>
          <label htmlFor="commission-salesman">Salesman</label>
          <UiSelect id="commission-salesman" aria-label="Salesman" value={salesman}
            placeholder="Select salesman" disabled={mutation.isPending}
            options={(query.data?.data ?? []).map(row => ({
              value: row.ulid, label: row.name + ' · ' + row.code,
            }))}
            onChange={value => {
              setSalesman(value)
              setRate(query.data?.data.find(row => row.ulid === value)?.commission_percent ?? '')
            }}/>
          {query.data?.data.length === 0 && <p>No active salesmen. Add a salesman in Parties first.</p>}
          <label htmlFor="commission-percent">Commission percentage (%)</label>
          <input id="commission-percent" type="text" inputMode="decimal"
            value={rate} onChange={event => setRate(event.target.value)}
            disabled={!selected || mutation.isPending} aria-invalid={!valid}
            aria-describedby="commission-percent-help" placeholder="e.g. 2.5"/>
          <p id="commission-percent-help">Enter 0 to 100 (up to 8 decimal places). Leave blank to mark future rates unconfigured; 0 means an explicit zero commission.</p>
          {!valid && <p role="alert">Enter a valid percentage between 0 and 100.</p>}
          {selected && <p>Current rate: {selected.commission_percent === null ? 'Unconfigured' : selected.commission_percent + '%'}</p>}
        </>}
    </div>
  </UiModal>
}
