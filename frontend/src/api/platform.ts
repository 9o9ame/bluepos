import { apiFetch, resetCsrf } from './client'
import type { AppearancePreferences } from '../types/auth'

export type TenantImportResult = {
  ulid: string
  format: string
  replayed: boolean
  status: 'processing' | 'completed'
  attention_required?: boolean
  worker_message?: string | null
  processed: number
  total: number
  created: number
  updated: number
  reused: number
  skipped: number
  failed: number
  stock: { posted: number; skipped: number; zero: number }
  warnings: Array<{ source_row: number; code: string; name: string; message: string }>
  ignored_fields: string[]
}

export function fetchTenantImportWarehouses(tenantUlid: string) {
  return apiFetch<Array<{ ulid: string; name: string; branch_name: string | null }>>(
    `/api/platform/tenants/${tenantUlid}/import-warehouses`,
  )
}

export function startTenantImport(tenantUlid: string, file: File, warehouseUlid: string) {
  const body = new FormData()
  body.append('file', file)
  if (warehouseUlid) body.append('warehouse_ulid', warehouseUlid)
  return apiFetch<TenantImportResult>(`/api/platform/tenants/${tenantUlid}/imports/async`, {
    method: 'POST', body, busy: 'none',
  })
}

export function fetchActiveTenantImport(tenantUlid: string) {
  return apiFetch<TenantImportResult | null>(
    `/api/platform/tenants/${tenantUlid}/imports/active`, { busy: 'none' },
  )
}

export function fetchTenantImportProgress(tenantUlid: string, importUlid: string) {
  return apiFetch<TenantImportResult>(
    `/api/platform/tenants/${tenantUlid}/imports/${importUlid}`, { busy: 'none' },
  )
}

export function importTenantWorkbook(tenantUlid: string, file: File, warehouseUlid: string) {
  const body = new FormData()
  body.append('file', file)
  if (warehouseUlid) body.append('warehouse_ulid', warehouseUlid)
  return apiFetch<TenantImportResult>(`/api/platform/tenants/${tenantUlid}/imports`, {
    method: 'POST', body, busy: 'none',
  })
}
import type {
  Paginated,
  PlatformAuditEvent,
  PlatformDashboard,
  PlatformDevice,
  PlatformPermission,
  PlatformPlan,
  PlatformRole,
  PlatformSession,
  PlatformSettings,
  PlatformTenant,
  PlatformUser,
} from '../types/platform'

export type PlatformLoginInput = {
  location_latitude: number
  location_longitude: number
  location_accuracy: number
  email: string
  password: string
  remember: boolean
}

export type PlatformMfaInput = {
  location_latitude: number
  location_longitude: number
  location_accuracy: number
  challenge_ulid: string
  code: string
  trust_device?: boolean
}

export function platformResendMfa(challengeUlid: string): Promise<void> {
  return apiFetch<void>('/api/platform/auth/mfa/resend', {
    method: 'POST',
    body: JSON.stringify({ challenge_ulid: challengeUlid }),
  })
}

export function fetchPlatformMe(signal?: AbortSignal): Promise<PlatformUser> {
  return apiFetch<PlatformUser>('/api/platform/auth/me', { signal })
}

export function platformLogin(input: PlatformLoginInput): Promise<PlatformUser> {
  return apiFetch<PlatformUser>('/api/platform/auth/login', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}

export function platformVerifyMfa(input: PlatformMfaInput): Promise<PlatformUser> {
  return apiFetch<PlatformUser>('/api/platform/auth/mfa/verify', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}

export function platformConfirmMfa(input: Pick<PlatformMfaInput, 'challenge_ulid' | 'code'>): Promise<PlatformUser> {
  return apiFetch<PlatformUser>('/api/platform/auth/mfa/confirm', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}

export async function platformLogout(): Promise<void> {
  await apiFetch<{ ok: boolean }>('/api/platform/auth/logout', { method: 'POST' })
  resetCsrf()
}

export function platformForgotPassword(email: string): Promise<{ ok: boolean; message: string }> {
  return apiFetch<{ ok: boolean; message: string }>('/api/platform/auth/forgot-password', {
    method: 'POST',
    body: JSON.stringify({ email }),
  })
}

export function platformResetPassword(input: {
  email: string
  token: string
  password: string
  password_confirmation: string
}): Promise<{ ok: boolean }> {
  return apiFetch<{ ok: boolean }>('/api/platform/auth/reset-password', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}

export function platformChangePassword(input: {
  current_password: string
  password: string
  password_confirmation: string
}): Promise<{ ok: boolean }> {
  return apiFetch<{ ok: boolean }>('/api/platform/auth/change-password', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}

export function fetchPlatformDashboard(): Promise<PlatformDashboard> {
  return apiFetch<PlatformDashboard>('/api/platform/dashboard')
}

export function fetchPlatformTenants(page = 1): Promise<Paginated<PlatformTenant>> {
  return apiFetch<Paginated<PlatformTenant>>(`/api/platform/tenants?page=${page}`)
}

export type PlatformDeviceActivity = {
  pagination: { events: { page: number; last_page: number; total: number }; sessions: { page: number; last_page: number; total: number } }
  events: Array<{
    ulid: string
    event: string
    reason: string | null
    tenant: { ulid: string; code: string; name: string } | null
    membership: { ulid: string; username: string } | null
    device: { ulid: string; name: string } | null
    ip_address: string | null
    user_agent: string | null
    occurred_at: string | null
  }>
  sessions: Array<{
    ulid: string
    tenant: { ulid: string; code: string; name: string } | null
    membership: { ulid: string; username: string; roles: Array<{code:string;name:string}> } | null
    device: { ulid: string; name: string } | null
    ip_address: string | null
    last_seen_at: string | null
    revoked_at: string | null
  }>
}

export type PlatformActivityFilters = { tenant_code?: string; username?: string; event?: string; ip_address?: string; since?: string; until?: string; event_page?: number; session_page?: number }

export function fetchPlatformDeviceActivity(filters: PlatformActivityFilters = {}): Promise<PlatformDeviceActivity> {
  const query = new URLSearchParams()
  if (filters.tenant_code) query.set('tenant_code', filters.tenant_code)
  if (filters.username && filters.tenant_code) query.set('username', filters.username)
  if (filters.event) query.set('event', filters.event)
  if (filters.ip_address) query.set('ip_address', filters.ip_address)
  if (filters.since) query.set('since', filters.since)
  if (filters.until) query.set('until', filters.until)
  if (filters.event_page) query.set('event_page', String(filters.event_page))
  if (filters.session_page) query.set('session_page', String(filters.session_page))
  return apiFetch<PlatformDeviceActivity>(`/api/platform/security/device-activity${query.size ? `?${query.toString()}` : ''}`)
}

export type PlatformTenantDevice = {
  ulid: string
  name: string
  type: string
  status: 'pending' | 'active' | 'revoked' | 'disabled'
  registered_at: string | null
  last_seen_at: string | null
  employee_approvals: { pending: number; approved: number; rejected: number }
}

export type PlatformTenantActivity = {
  sessions: Array<{ulid:string;membership:{ulid:string;username:string;roles:Array<{code:string;name:string}>}|null;device:{ulid:string;name:string}|null;ip_address:string|null;user_agent:string|null;last_seen_at:string|null;revoked_at:string|null}>
  events: Array<{ulid:string;event:string;membership:{ulid:string;username:string}|null;device:{ulid:string;name:string}|null;ip_address:string|null;user_agent:string|null;occurred_at:string|null}>
}
export function fetchPlatformTenantActivity(tenantUlid:string):Promise<PlatformTenantActivity> {
  return apiFetch<PlatformTenantActivity>(`/api/platform/tenants/${tenantUlid}/login-activity`)
}

export type PlatformTenantAccessRequest = {
  ulid: string
  status: 'pending' | 'approved' | 'rejected'
  created_at: string | null
  reviewed_at: string | null
  reviewer_user_ulid: string | null
  reviewer_name: string | null
  role_names: string[]
  request_ip: string | null
  request_user_agent: string | null
  request_latitude_approx: string | null
  request_longitude_approx: string | null
  membership_ulid: string
  username: string
  device_ulid: string
  device_name: string
}

export type PlatformTenantLocation = {
  ulid: string
  membership_ulid: string
  username: string
  device_ulid: string | null
  device_name: string | null
  latitude_approx: string
  longitude_approx: string
  accuracy_meters: number
  country: string | null
  region: string | null
  city: string | null
  observed_at: string
}

export function fetchPlatformTenantDevices(tenantUlid: string, filters: { status?: string; ip_address?: string; page?: number } = {}): Promise<{ devices: PlatformTenantDevice[]; locations: PlatformTenantLocation[]; access_requests: PlatformTenantAccessRequest[]; approval_pagination: { page: number; last_page: number; total: number } }> {
  const query = new URLSearchParams()
  if (filters.status && filters.status !== 'all') query.set('status', filters.status)
  if (filters.ip_address) query.set('ip_address', filters.ip_address)
  if (filters.page) query.set('page', String(filters.page))
  return apiFetch<{ devices: PlatformTenantDevice[]; locations: PlatformTenantLocation[]; access_requests: PlatformTenantAccessRequest[]; approval_pagination: { page: number; last_page: number; total: number } }>(`/api/platform/tenants/${tenantUlid}/devices${query.size ? `?${query.toString()}` : ''}`)
}

export function fetchPlatformTenant(ulid: string): Promise<PlatformTenant> {
  return apiFetch<PlatformTenant>(`/api/platform/tenants/${ulid}`)
}

export function createPlatformTenant(input: Record<string, unknown>): Promise<PlatformTenant> {
  return apiFetch<PlatformTenant>('/api/platform/tenants', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}

export function updatePlatformTenant(ulid: string, input: Record<string, unknown>): Promise<PlatformTenant> {
  return apiFetch<PlatformTenant>(`/api/platform/tenants/${ulid}`, {
    method: 'PATCH',
    body: JSON.stringify(input),
  })
}

export function deletePlatformTenant(ulid: string, reason?: string): Promise<PlatformTenant> {
  return apiFetch<PlatformTenant>(`/api/platform/tenants/${ulid}`, {
    method: 'DELETE',
    body: JSON.stringify({ reason }),
  })
}

export function suspendPlatformTenant(ulid: string, reason: string): Promise<PlatformTenant> {
  return apiFetch<PlatformTenant>(`/api/platform/tenants/${ulid}/suspend`, {
    method: 'POST',
    body: JSON.stringify({ reason }),
  })
}

export function activatePlatformTenant(ulid: string): Promise<PlatformTenant> {
  return apiFetch<PlatformTenant>(`/api/platform/tenants/${ulid}/activate`, { method: 'POST' })
}

export function seedPlatformTenantReferenceCoa(ulid: string) {
  return apiFetch<{
    ok: boolean
    tenant_ulid: string
    tenant_code: string
    main_heads: number
    sub_heads: number
    account_types: number
    accounts_created: number
  }>(`/api/platform/tenants/${ulid}/seed-reference-coa`, { method: 'POST' })
}

export function assignPlatformSubscription(
  tenantUlid: string,
  input: { plan_ulid: string; status: string },
): Promise<unknown> {
  return apiFetch(`/api/platform/tenants/${tenantUlid}/subscription`, {
    method: 'PUT',
    body: JSON.stringify(input),
  })
}

export function upsertTenantFeature(
  tenantUlid: string,
  featureKey: string,
  enabled: boolean,
  reason: string,
): Promise<unknown> {
  return apiFetch(`/api/platform/tenants/${tenantUlid}/features/${featureKey}`, {
    method: 'PUT',
    body: JSON.stringify({ enabled, reason }),
  })
}

export function clearTenantFeature(tenantUlid: string, featureKey: string, reason: string): Promise<unknown> {
  return apiFetch(`/api/platform/tenants/${tenantUlid}/features/${featureKey}`, {
    method: 'DELETE', body: JSON.stringify({ reason }),
  })
}

export function upsertTenantLimit(
  tenantUlid: string,
  limitKey: string,
  value: number | null,
  reason: string,
): Promise<{ warning?: string | null }> {
  return apiFetch(`/api/platform/tenants/${tenantUlid}/limits/${limitKey}`, {
    method: 'PUT',
    body: JSON.stringify({ value, reason }),
  })
}

export function fetchPlatformPlans(): Promise<PlatformPlan[]> {
  return apiFetch<PlatformPlan[]>('/api/platform/plans')
}

export function fetchPlatformPlan(ulid: string): Promise<PlatformPlan> {
  return apiFetch<PlatformPlan>(`/api/platform/plans/${ulid}`)
}

export function createPlatformPlan(input: { code: string; name: string; description?: string; features?: Record<string, boolean> }): Promise<PlatformPlan> {
  return apiFetch<PlatformPlan>('/api/platform/plans', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}

export function updatePlatformPlan(ulid: string, input: Record<string, unknown>): Promise<PlatformPlan> {
  return apiFetch<PlatformPlan>(`/api/platform/plans/${ulid}`, {
    method: 'PATCH',
    body: JSON.stringify(input),
  })
}

export function syncPlanFeatures(ulid: string, features: Record<string, boolean>): Promise<PlatformPlan> {
  return apiFetch<PlatformPlan>(`/api/platform/plans/${ulid}/features`, {
    method: 'PUT',
    body: JSON.stringify({ features }),
  })
}

export function syncPlanLimits(ulid: string, limits: Record<string, number | null>): Promise<PlatformPlan> {
  return apiFetch<PlatformPlan>(`/api/platform/plans/${ulid}/limits`, {
    method: 'PUT',
    body: JSON.stringify({ limits }),
  })
}

export function fetchFeatureCatalog(): Promise<{
  features: Array<{ key: string; name: string; module: string; description: string | null; always_included?: boolean }>
}> {
  return apiFetch('/api/platform/features')
}

export function fetchPlatformAudit(page = 1): Promise<Paginated<PlatformAuditEvent>> {
  return apiFetch<Paginated<PlatformAuditEvent>>(`/api/platform/security/audit?page=${page}`)
}

export function fetchPlatformUsers(): Promise<PlatformUser[]> {
  return apiFetch<PlatformUser[]>('/api/platform/users')
}

export function fetchPlatformUser(ulid: string): Promise<PlatformUser> {
  return apiFetch<PlatformUser>(`/api/platform/users/${ulid}`)
}

export function createPlatformUser(input: {
  name: string
  email: string
  password?: string
  must_change_password?: boolean
  status?: string
  role_ulids?: string[]
  reason?: string
}): Promise<PlatformUser> {
  return apiFetch('/api/platform/users', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}

export function updatePlatformUser(ulid: string, input: Record<string, unknown>): Promise<PlatformUser> {
  return apiFetch(`/api/platform/users/${ulid}`, {
    method: 'PATCH',
    body: JSON.stringify(input),
  })
}

export function syncPlatformUserRoles(
  ulid: string,
  roleUlids: string[],
  reason?: string,
): Promise<PlatformUser> {
  return apiFetch(`/api/platform/users/${ulid}/roles`, {
    method: 'PUT',
    body: JSON.stringify({ role_ulids: roleUlids, reason }),
  })
}

export function activatePlatformUser(ulid: string): Promise<PlatformUser> {
  return apiFetch(`/api/platform/users/${ulid}/activate`, { method: 'POST' })
}

export function deactivatePlatformUser(ulid: string): Promise<PlatformUser> {
  return apiFetch(`/api/platform/users/${ulid}/deactivate`, { method: 'POST' })
}

export function resetPlatformUserPassword(ulid: string): Promise<PlatformUser> {
  return apiFetch(`/api/platform/users/${ulid}/reset-password`, { method: 'POST' })
}

export function forceLogoutPlatformUser(ulid: string): Promise<PlatformUser> {
  return apiFetch(`/api/platform/users/${ulid}/force-logout`, { method: 'POST' })
}

export function fetchPlatformRoles(): Promise<PlatformRole[]> {
  return apiFetch<PlatformRole[]>('/api/platform/roles')
}

export function fetchPlatformRole(ulid: string): Promise<PlatformRole> {
  return apiFetch<PlatformRole>(`/api/platform/roles/${ulid}`)
}

export function createPlatformRole(input: {
  code: string
  name: string
  description?: string
}): Promise<PlatformRole> {
  return apiFetch('/api/platform/roles', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}

export function updatePlatformRole(ulid: string, input: Record<string, unknown>): Promise<PlatformRole> {
  return apiFetch(`/api/platform/roles/${ulid}`, {
    method: 'PATCH',
    body: JSON.stringify(input),
  })
}

export function deletePlatformRole(ulid: string): Promise<{ ok: boolean }> {
  return apiFetch(`/api/platform/roles/${ulid}`, { method: 'DELETE' })
}

export function syncPlatformRolePermissions(ulid: string, permissions: string[]): Promise<PlatformRole> {
  return apiFetch(`/api/platform/roles/${ulid}/permissions`, {
    method: 'PUT',
    body: JSON.stringify({ permissions }),
  })
}

export function fetchPlatformPermissions(query?: { q?: string; module?: string }): Promise<PlatformPermission[]> {
  const params = new URLSearchParams()
  if (query?.q) {
    params.set('q', query.q)
  }
  if (query?.module) {
    params.set('module', query.module)
  }
  const suffix = params.size > 0 ? `?${params.toString()}` : ''
  return apiFetch<PlatformPermission[]>(`/api/platform/permissions${suffix}`)
}

export function fetchPlatformSettings(): Promise<PlatformSettings> {
  return apiFetch<PlatformSettings>('/api/platform/settings')
}

export function updatePlatformProfile(input: {
  name?: string
  email?: string
  current_password?: string
}): Promise<PlatformUser> {
  return apiFetch('/api/platform/auth/profile', {
    method: 'PATCH',
    body: JSON.stringify(input),
  })
}

export function updatePlatformAppearance(input: AppearancePreferences): Promise<{ appearance: AppearancePreferences }> {
  return apiFetch('/api/platform/auth/appearance', { method: 'PATCH', body: JSON.stringify(input), busy: 'none' })
}

export function fetchPlatformSessions(): Promise<PlatformSession[]> {
  return apiFetch<PlatformSession[]>('/api/platform/auth/sessions')
}

export function revokePlatformSession(ulid: string): Promise<{ ok: boolean }> {
  return apiFetch(`/api/platform/auth/sessions/${ulid}`, { method: 'DELETE' })
}

export function revokeOtherPlatformSessions(): Promise<{ ok: boolean }> {
  return apiFetch('/api/platform/auth/sessions/others', { method: 'DELETE' })
}

export function fetchPlatformDevices(): Promise<PlatformDevice[]> {
  return apiFetch<PlatformDevice[]>('/api/platform/auth/devices')
}

export function revokePlatformDevice(ulid: string): Promise<{ ok: boolean }> {
  return apiFetch(`/api/platform/auth/devices/${ulid}`, { method: 'DELETE' })
}

export function resetTenantAdmin(
  tenantUlid: string,
  membershipUlid?: string,
): Promise<{
  membership_ulid: string
  username: string
  must_change_password: boolean
  temporary_password: string
}> {
  return apiFetch(`/api/platform/tenants/${tenantUlid}/admins/reset`, {
    method: 'POST',
    body: JSON.stringify(membershipUlid ? { membership_ulid: membershipUlid } : {}),
  })
}

export function forceLogoutTenantAdmin(tenantUlid: string, membershipUlid: string): Promise<{ ok: boolean }> {
  return apiFetch(`/api/platform/tenants/${tenantUlid}/admins/${membershipUlid}/force-logout`, {
    method: 'POST',
  })
}

export function deactivateTenantAdmin(tenantUlid: string, membershipUlid: string): Promise<{ ok: boolean }> {
  return apiFetch(`/api/platform/tenants/${tenantUlid}/admins/${membershipUlid}/deactivate`, {
    method: 'POST',
  })
}
