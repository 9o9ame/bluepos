import { apiFetch, ApiClientError, ensureCsrfCookie } from './client'
import { apiBusy } from '../feedback/apiBusy'
import { readCookie } from '../utils/cookies'

export type PartyTypeApi = 'vendor' | 'customer' | 'account' | 'salesman'
export type PartyBusinessType = 'vendor' | 'customer' | 'account' | 'salesman'

export type PartyAccountType = {
  ulid: string
  name: string
}

export type PartyBankAccount = {
  ulid: string
  bank_name: string
  branch_name: string | null
  branch_code: string | null
  city: string | null
  account_number: string | null
  sort_order: number
}

export type Party = {
  ulid: string
  party_type: PartyTypeApi
  identity_ulid?: string
  party_types?: PartyBusinessType[]
  vendor_ulid?: string | null
  customer_ulid?: string | null
  account_ulid?: string | null
  vendor_account_type_ulid?: string | null
  customer_account_type_ulid?: string | null
  account_account_type_ulid?: string | null
  code: string
  name: string
  deals_in: string | null
  contact_person: string | null
  mobile: string | null
  mobile_secondary: string | null
  phone: string | null
  phone_secondary: string | null
  email: string | null
  address: string | null
  billing_address: string | null
  is_active: boolean
  area: string | null
  invoice_restricted: boolean
  credit_limit_amount: string
  credit_limit_days: number
  add_percent: string
  cnic: string | null
  ntn: string | null
  stn: string | null
  formulas: string | null
  account_type_ulid: string | null
  account_type: PartyAccountType | null
  license_number: string | null
  license_issued_on: string | null
  license_type: string | null
  license_expires_on: string | null
  ignore_warranty: boolean
  print_license: boolean
  rf_id: string | null
  store_allowed: string | null
  image_url: string | null
}

export type PartyListFilter = 'all' | 'vendor' | 'customer' | 'account' | 'salesman'

export type LegacyPartyType = 'vendor' | 'customer' | 'account'

export type PartyPayload = {
  party_type: LegacyPartyType
  code: string
  name: string
  account_type_ulid: string
  deals_in?: string | null
  contact_person?: string | null
  mobile?: string | null
  mobile_secondary?: string | null
  phone?: string | null
  phone_secondary?: string | null
  email?: string | null
  address?: string | null
  billing_address?: string | null
  area?: string | null
  invoice_restricted?: boolean
  credit_limit_amount?: string
  credit_limit_days?: number
  add_percent?: string
  cnic?: string | null
  ntn?: string | null
  stn?: string | null
  formulas?: string | null
  is_active?: boolean
  license_number?: string | null
  license_issued_on?: string | null
  license_type?: string | null
  license_expires_on?: string | null
  ignore_warranty?: boolean
  print_license?: boolean
  rf_id?: string | null
  store_allowed?: string | null
}

export type PartyProfilePayload = {
  party_types: PartyBusinessType[]
  primary_type: PartyBusinessType
  name: string
  vendor_account_type_ulid?: string | null
  customer_account_type_ulid?: string | null
  account_account_type_ulid?: string | null
  deals_in?: string | null
  contact_person?: string | null
  mobile?: string | null
  mobile_secondary?: string | null
  phone?: string | null
  phone_secondary?: string | null
  email?: string | null
  address?: string | null
  billing_address?: string | null
  area?: string | null
  invoice_restricted?: boolean
  credit_limit_amount?: string
  credit_limit_days?: number
  add_percent?: string
  cnic?: string | null
  ntn?: string | null
  stn?: string | null
  formulas?: string | null
  is_active?: boolean
  license_number?: string | null
  license_issued_on?: string | null
  license_type?: string | null
  license_expires_on?: string | null
  ignore_warranty?: boolean
  print_license?: boolean
  rf_id?: string | null
  store_allowed?: string | null
}

export type PartyBankPayload = {
  bank_name: string
  branch_name?: string | null
  branch_code?: string | null
  city?: string | null
  account_number?: string | null
  sort_order?: number
}

export function fetchParties(type: PartyListFilter = 'all', options?: { expiredLicense?: boolean; signal?: AbortSignal }) {
  const params = new URLSearchParams()
  params.set('type', type && type !== 'all' ? type : 'all')
  if (options?.expiredLicense) params.set('expired_license', '1')
  return apiFetch<{ data: Party[] }>(`/api/parties?${params.toString()}`, { signal: options?.signal }).then((res) => res.data)
}

export function fetchPartyProfiles(type: 'all' | PartyBusinessType = 'all', signal?: AbortSignal) {
  const params = new URLSearchParams({ type })
  return apiFetch<{ data: Party[] }>(`/api/party-profiles?${params.toString()}`, { signal }).then((res) => res.data)
}

export function fetchPartyProfile(identityUlid: string) {
  return apiFetch<Party>(`/api/party-profiles/${identityUlid}`)
}

export function createPartyProfile(payload: PartyProfilePayload) {
  return apiFetch<Party>('/api/party-profiles', {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

export function updatePartyProfile(identityUlid: string, payload: PartyProfilePayload) {
  return apiFetch<Party>(`/api/party-profiles/${identityUlid}`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  })
}

export function fetchParty(ulid: string, type: PartyTypeApi) {
  return apiFetch<Party>(`/api/parties/${ulid}?type=${encodeURIComponent(type)}`)
}

export function createParty(payload: PartyPayload) {
  return apiFetch<Party>('/api/parties', {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

export function updateParty(ulid: string, payload: Partial<PartyPayload> & { party_type: LegacyPartyType }) {
  return apiFetch<Party>(`/api/parties/${ulid}`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  })
}

async function partyImageFetch(ulid: string, type: PartyTypeApi, body: FormData): Promise<Party> {
  await ensureCsrfCookie()
  apiBusy.begin('block')
  try {
    const headers = new Headers()
    const xsrfToken = readCookie('XSRF-TOKEN')
    if (xsrfToken) {
      headers.set('X-XSRF-TOKEN', xsrfToken)
    }

    const response = await fetch(
      `/api/parties/${ulid}/image?type=${encodeURIComponent(type)}`,
      {
        method: 'POST',
        credentials: 'include',
        headers,
        body,
      },
    )

    const payload = (await response.json().catch(() => null)) as
      | Party
      | { message?: string; errors?: Record<string, string[]>; error?: { message?: string } }
      | null

    if (!response.ok) {
      const validationMessage =
        payload && 'errors' in payload && payload.errors
          ? Object.values(payload.errors).flat()[0]
          : null
      const message =
        validationMessage ||
        (payload && 'error' in payload ? payload.error?.message : null) ||
        (payload && 'message' in payload ? payload.message : null) ||
        'Unable to upload party image.'
      throw new ApiClientError('UPLOAD_FAILED', message ?? 'Unable to upload party image.', response.status)
    }

    return payload as Party
  } finally {
    apiBusy.end('block')
  }
}

export function uploadPartyImage(ulid: string, type: PartyTypeApi, image: File): Promise<Party> {
  const body = new FormData()
  body.append('image', image)
  return partyImageFetch(ulid, type, body)
}

export function deletePartyImage(ulid: string, type: PartyTypeApi): Promise<Party> {
  return apiFetch<Party>(`/api/parties/${ulid}/image?type=${encodeURIComponent(type)}`, {
    method: 'DELETE',
  })
}

export function deactivateParty(ulid: string, type: PartyTypeApi) {
  return apiFetch<{ ok: boolean; archived: boolean }>(
    `/api/parties/${ulid}?type=${encodeURIComponent(type)}`,
    { method: 'DELETE' },
  )
}

export function fetchPartyBankAccounts(partyUlid: string, type: PartyTypeApi) {
  return apiFetch<PartyBankAccount[]>(
    `/api/parties/${partyUlid}/bank-accounts?type=${encodeURIComponent(type)}`,
  )
}

export function createPartyBankAccount(partyUlid: string, type: PartyTypeApi, payload: PartyBankPayload) {
  return apiFetch<PartyBankAccount>(
    `/api/parties/${partyUlid}/bank-accounts?type=${encodeURIComponent(type)}`,
    { method: 'POST', body: JSON.stringify(payload) },
  )
}

export function updatePartyBankAccount(
  partyUlid: string,
  type: PartyTypeApi,
  bankUlid: string,
  payload: Partial<PartyBankPayload>,
) {
  return apiFetch<PartyBankAccount>(
    `/api/parties/${partyUlid}/bank-accounts/${bankUlid}?type=${encodeURIComponent(type)}`,
    { method: 'PATCH', body: JSON.stringify(payload) },
  )
}

export function deletePartyBankAccount(partyUlid: string, type: PartyTypeApi, bankUlid: string) {
  return apiFetch<{ ok: boolean; deleted: boolean }>(
    `/api/parties/${partyUlid}/bank-accounts/${bankUlid}?type=${encodeURIComponent(type)}`,
    { method: 'DELETE' },
  )
}

export type PartyOpeningBalance = {
  ulid: string
  status: 'draft' | 'posted'
  opening_date: string
  narration: string | null
  debit: string
  credit: string
  balance: string
  closing: string
  leaf_account_ulid: string | null
  sales_person: string | null
  posted_at: string | null
}

export type PartyOpeningPayload = {
  opening_date: string
  narration?: string | null
  debit: string
  credit: string
}

export function fetchPartyOpeningBalances(partyUlid: string, type: PartyTypeApi) {
  return apiFetch<{ data: PartyOpeningBalance[]; leaf_account_ulid: string }>(
    `/api/parties/${partyUlid}/opening-balances?type=${encodeURIComponent(type)}`,
  ).then((res) => res.data)
}

export function createPartyOpeningBalance(partyUlid: string, type: PartyTypeApi, payload: PartyOpeningPayload) {
  return apiFetch<PartyOpeningBalance>(
    `/api/parties/${partyUlid}/opening-balances?type=${encodeURIComponent(type)}`,
    { method: 'POST', body: JSON.stringify(payload) },
  )
}

export function updatePartyOpeningBalance(
  partyUlid: string,
  type: PartyTypeApi,
  openingUlid: string,
  payload: Partial<PartyOpeningPayload>,
) {
  return apiFetch<PartyOpeningBalance>(
    `/api/parties/${partyUlid}/opening-balances/${openingUlid}?type=${encodeURIComponent(type)}`,
    { method: 'PATCH', body: JSON.stringify(payload) },
  )
}

export function deletePartyOpeningBalance(partyUlid: string, type: PartyTypeApi, openingUlid: string) {
  return apiFetch<{ ok: boolean; deleted: boolean }>(
    `/api/parties/${partyUlid}/opening-balances/${openingUlid}?type=${encodeURIComponent(type)}`,
    { method: 'DELETE' },
  )
}

export function postPartyOpeningBalance(partyUlid: string, type: PartyTypeApi, openingUlid: string) {
  return apiFetch<PartyOpeningBalance>(
    `/api/parties/${partyUlid}/opening-balances/${openingUlid}/post?type=${encodeURIComponent(type)}`,
    { method: 'POST', body: JSON.stringify({}) },
  )
}

export type PartyLedgerRow = {
  line_ulid: string
  trans_no: string
  date: string
  doc: string
  book_number: string | null
  remarks: string | null
  line_description: string | null
  entry_description: string | null
  salesman_name: string | null
  sale_price_type: string | null
  group_key: string | null
  group_label: string | null
  subgroup_balance: string | null
  debit: string
  credit: string
  balance: string
}

export type PartyLedger = {
  account: {
    ulid: string
    code: string
    name: string
    address: string | null
    area: string | null
  }
  rows: PartyLedgerRow[]
  filter_options: Record<string, Array<{ value: string; label: string }>>
  group_totals: Array<{
    key: string
    label: string
    debit: string
    credit: string
  }>
  totals: {
    debit: string
    credit: string
    closing_balance: string
  }
  pagination: {
    page: number
    per_page: number
    total: number
    last_page: number
  }
  carry_forward: string
}

export type PartyLedgerOptions = {
  date_from?: string
  date_to?: string
  include_opening_balance?: boolean
  document_types?: string[]
  group_by?: string
  filter_by?: string
  only_for?: string
  sale_mode?: 'wholesale' | 'non_wholesale'
  per_page?: number
}

export type PartyLedgerBalanceItem = {
  type: Exclude<PartyTypeApi, 'salesman'>
  ulid: string
}

export async function fetchPartyLedgerBalances(items: PartyLedgerBalanceItem[], signal?: AbortSignal) {
  const balances: Record<string, string> = {}

  for (let offset = 0; offset < items.length; offset += 250) {
    signal?.throwIfAborted()
    const chunk = items.slice(offset, offset + 250)
    const response = await apiFetch<{ balances: Record<string, string> }>('/api/parties/ledger-balances', {
      method: 'POST', signal,
      body: JSON.stringify({ items: chunk }),
    })
    Object.assign(balances, response.balances)
  }

  return balances
}

export async function fetchPartyLedgerAll(
  partyUlid: string,
  type: PartyTypeApi,
  options?: PartyLedgerOptions,
  signal?: AbortSignal,
): Promise<PartyLedger> {
  const first = await fetchPartyLedger(partyUlid, type, 1, {
    ...options,
    per_page: 100,
  }, signal)
  signal?.throwIfAborted()

  if (first.pagination.last_page <= 1) {
    return first
  }

  const remaining = await Promise.all(
    Array.from({ length: first.pagination.last_page - 1 }, (_, index) =>
      fetchPartyLedger(partyUlid, type, index + 2, {
        ...options,
        per_page: 100,
      }, signal),
    ),
  )

  return {
    ...first,
    rows: [
      ...first.rows,
      ...remaining.flatMap((page) => page.rows),
    ],
    pagination: {
      ...first.pagination,
      page: 1,
      per_page: first.pagination.total,
      last_page: 1,
    },
  }
}

export function fetchPartyLedger(
  partyUlid: string,
  type: PartyTypeApi,
  page = 1,
  options?: PartyLedgerOptions,
  signal?: AbortSignal,
) {
  const qs = new URLSearchParams({
    type,
    page: String(page),
    per_page: String(options?.per_page ?? 100),
  })
  if (options?.date_from) qs.set('date_from', options.date_from)
  if (options?.date_to) qs.set('date_to', options.date_to)
  if (options?.include_opening_balance !== undefined) {
    qs.set('include_opening_balance', options.include_opening_balance ? '1' : '0')
  }
  for (const documentType of options?.document_types ?? []) {
    qs.append('document_types[]', documentType)
  }
  if (options?.group_by) qs.set('group_by', options.group_by)
  if (options?.filter_by) qs.set('filter_by', options.filter_by)
  if (options?.only_for) qs.set('only_for', options.only_for)
  if (options?.sale_mode) qs.set('sale_mode', options.sale_mode)
  return apiFetch<PartyLedger>(`/api/parties/${partyUlid}/ledger?${qs.toString()}`, { signal })
}

export function ensurePartyLeafAccount(partyUlid: string, type: PartyTypeApi) {
  return apiFetch<{ status: string; leaf_account_ulid: string; message: string }>(
    `/api/parties/${partyUlid}/ensure-leaf-account?type=${encodeURIComponent(type)}`,
    { method: 'POST', body: JSON.stringify({}) },
  )
}

export type PartyBulkRowPatch = {
  ulid: string
  party_type: PartyTypeApi
  is_active?: boolean
  invoice_restricted?: boolean
  area?: string | null
  account_type_ulid?: string | null
  credit_limit_amount?: string
  credit_limit_days?: number
}

export function bulkUpdateParties(rows: PartyBulkRowPatch[]) {
  return apiFetch<{ updated: number; data: Party[] }>('/api/parties/bulk', {
    method: 'PATCH',
    body: JSON.stringify({ rows }),
  })
}

export async function downloadPartyExcelTemplate() {
  await ensureCsrfCookie()
  const headers = new Headers({
    Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'X-Requested-With': 'XMLHttpRequest',
  })
  const xsrf = readCookie('XSRF-TOKEN')
  if (xsrf) headers.set('X-XSRF-TOKEN', xsrf)
  const response = await fetch(`${import.meta.env.VITE_API_URL ?? ''}/api/parties/excel-template`, {
    method: 'GET',
    credentials: 'include',
    headers,
  })
  if (!response.ok) {
    throw new ApiClientError('DOWNLOAD_FAILED', 'Unable to download Excel template.', response.status)
  }
  const blob = await response.blob()
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = 'bluepos-parties-template.xlsx'
  a.click()
  URL.revokeObjectURL(url)
}

export type PartyExcelPreview = {
  valid: Array<{ row: number; action: string; errors: string[]; data: Record<string, unknown> }>
  invalid: Array<{ row: number; action: string; errors: string[]; data: Record<string, unknown> }>
  warnings: string[]
}

async function postPartySpreadsheet(path: string, file: File, extra?: Record<string, string>) {
  await ensureCsrfCookie()
  const form = new FormData()
  form.append('file', file)
  if (extra) {
    for (const [k, v] of Object.entries(extra)) form.append(k, v)
  }
  const headers = new Headers({
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  })
  const xsrf = readCookie('XSRF-TOKEN')
  if (xsrf) headers.set('X-XSRF-TOKEN', xsrf)
  const response = await fetch(`${import.meta.env.VITE_API_URL ?? ''}${path}`, {
    method: 'POST',
    credentials: 'include',
    headers,
    body: form,
  })
  const payload = (await response.json().catch(() => ({}))) as {
    error?: { key?: string; message?: string; fields?: Record<string, string[]> }
  } & Record<string, unknown>
  if (!response.ok) {
    throw new ApiClientError(
      payload.error?.key ?? 'REQUEST_FAILED',
      payload.error?.message ?? 'Request failed',
      response.status,
      payload.error?.fields,
      payload,
    )
  }
  return payload
}

export function previewPartyExcel(file: File) {
  return postPartySpreadsheet('/api/parties/excel/preview', file) as Promise<PartyExcelPreview>
}

export function importPartyExcel(file: File) {
  return postPartySpreadsheet('/api/parties/excel/import', file, { confirm: '1' }) as Promise<{
    created: number
    updated: number
    data: unknown[]
  }>
}
