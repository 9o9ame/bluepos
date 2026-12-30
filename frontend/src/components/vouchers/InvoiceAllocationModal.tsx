import { useEffect, useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { fetchInvoiceAllocationSuggestions, type InvoiceAllocation, type InvoiceAllocationCandidate } from '../../api/vouchers'
import { UiModal } from '../ui/UiModal'
import { UiButton } from '../ui/UiButton'
import { UiSkeleton } from '../ui/UiSkeleton'

const scaled = (value: string): bigint | null => {
  if (value === '') return 0n
  if (!/^\d{1,16}(?:\.\d{1,4})?$/.test(value)) return null
  const [whole, fraction = ''] = value.split('.')
  return BigInt(whole) * 10000n + BigInt(fraction.padEnd(4, '0'))
}
const decimal = (value: bigint) => {
  const abs = value < 0n ? -value : value
  return (value < 0n ? '-' : '') + String(abs / 10000n) + '.' + String(abs % 10000n).padStart(4, '0')
}

type Props = {
  accountUlid: string
  accountName: string
  type: 'receiving' | 'payment'
  date: string
  amount: string
  existing: InvoiceAllocation[]
  readOnly: boolean
  onClose: () => void
  onApply: (rows: InvoiceAllocation[]) => void
}

export function InvoiceAllocationModal({ accountUlid, accountName, type, date, amount, existing, readOnly, onClose, onApply }: Props) {
  const query = useQuery({
    queryKey: ['voucher-allocation-suggestions', accountUlid, type, date, amount],
    queryFn: () => fetchInvoiceAllocationSuggestions({account_ulid: accountUlid, type, entry_date: date, amount}),
    enabled: !readOnly,
    staleTime: 0,
  })
  const [values, setValues] = useState<Record<string,string>>(() => Object.fromEntries(existing.map(row => [row.invoice_ulid, row.amount])))
  const [initialized, setInitialized] = useState(existing.length > 0 || readOnly)
  useEffect(() => {
    if (!initialized && query.data) {
      setValues(Object.fromEntries(query.data.invoices.map(row => [row.invoice_ulid, row.suggested_amount === '0.0000' ? '' : row.suggested_amount])))
      setInitialized(true)
    }
  }, [initialized, query.data])
  const rows = useMemo<InvoiceAllocationCandidate[]>(() => {
    const suggestions = query.data?.invoices ?? []
    // Never silently discard a saved draft allocation that became stale.
    return [...suggestions, ...existing.filter(row => !suggestions.some(s => s.invoice_ulid === row.invoice_ulid)).map(row => ({
      invoice_ulid: row.invoice_ulid, document_number: row.document_number ?? row.invoice_ulid, invoice_date: null,
      due_date: null, outstanding: '0.0000', available: '0.0000', suggested_amount: '0.0000',
    }))]
  }, [existing, query.data])
  const total = Object.values(values).reduce((sum, value) => sum + (scaled(value) ?? 0n), 0n)
  const allowed = scaled(amount)
  const remainder = (allowed ?? 0n) - total
  const invalid = !initialized || allowed === null || remainder < 0n || rows.some(row => {
    const value = scaled(values[row.invoice_ulid] ?? '')
    return value === null || value > (scaled(row.available) ?? 0n)
  })
  const apply = () => onApply(rows.filter(row => (scaled(values[row.invoice_ulid] ?? '') ?? 0n) > 0n)
    .map(row => ({invoice_ulid: row.invoice_ulid, document_number: row.document_number, amount: decimal(scaled(values[row.invoice_ulid]) ?? 0n)})))
  const useSuggestion = () => setValues(Object.fromEntries((query.data?.invoices ?? []).map(row => [row.invoice_ulid, row.suggested_amount === '0.0000' ? '' : row.suggested_amount])))
  return <UiModal title="Invoice Allocation" ariaLabel="Invoice allocation" size="lg" onClose={onClose}
    footer={<>
      <UiButton variant="default" label={readOnly ? 'Close' : 'Cancel'} onClick={onClose}/>
      {!readOnly && <>
        <UiButton variant="default" label="Leave On Account" onClick={() => onApply([])}/>
        <UiButton variant="info" label="Apply Allocation" disabled={invalid || query.isFetching || query.isError} onClick={apply}/>
      </>}
    </>}>
    <p>{accountName} · {date} · Voucher amount {amount}</p>
    {readOnly ? <table className="voucher-line-grid"><thead><tr><th>Invoice</th><th>Allocated Amount</th></tr></thead><tbody>
      {existing.map(row => <tr key={row.invoice_ulid}><td>{row.document_number ?? row.invoice_ulid}</td><td>{row.amount}</td></tr>)}
    </tbody></table> : <>
      <p>FIFO suggests oldest posted invoices first. Edit any amount or leave the remainder on account. Posting rechecks each balance.</p>
      {query.isLoading && <UiSkeleton label="Loading open invoices…"/>}
      {query.isError && <p role="alert">Unable to load invoice balances. Retry or leave the amount on account.</p>}
      {!query.isLoading && !query.isError && <>
        <UiButton variant="info" label="Use FIFO Suggestion" onClick={useSuggestion}/>
        <table className="voucher-line-grid"><thead><tr><th>Invoice</th><th>Invoice Date</th><th>Due Date</th><th>Available</th><th>Allocate</th></tr></thead>
          <tbody>{rows.map(row => <tr key={row.invoice_ulid}>
            <td>{row.document_number}</td><td>{row.invoice_date ?? '—'}</td><td>{row.due_date ?? 'Unknown'}</td>
            <td>{row.available}</td><td><input className="desktop-input voucher-money" inputMode="decimal" aria-label={'Allocate '+row.document_number}
              value={values[row.invoice_ulid] ?? ''} onChange={e=>setValues(old=>({...old,[row.invoice_ulid]:e.target.value}))}/></td>
          </tr>)}
          {rows.length===0&&<tr><td colSpan={5}>No eligible posted invoices; use Leave On Account.</td></tr>}</tbody>
        </table>
        <p>Allocated: {decimal(total)} · Unallocated: {decimal(remainder)}</p>
        {invalid&&initialized&&<p role="alert">Check the invoice balances and amount. Allocations cannot exceed the voucher amount or verified outstanding balance.</p>}
      </>}
    </>}
  </UiModal>
}
