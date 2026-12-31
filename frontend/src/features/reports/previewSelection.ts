/** Tenant-membership scoped preview selections stay out of browser history.
 * APIs must still validate RBAC, tenant and branch context. Legacy unscoped
 * snapshots are deliberately ignored rather than reused under a new identity. */
export function savePreviewSelection<T>(owner: string | null, key: string, selection: T): void {
  if (owner) sessionStorage.setItem('bluepos:report-selection:' + owner + ':' + key, JSON.stringify(selection))
}

export function readPreviewSelection<T>(owner: string | null, key: string): T | null {
  if (!owner) return null
  try {
    const value = sessionStorage.getItem('bluepos:report-selection:' + owner + ':' + key)
    return value ? JSON.parse(value) as T : null
  } catch {
    return null
  }
}
