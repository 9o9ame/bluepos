import { apiFetch } from './client'

export type LotIdentity = {
  batch_number: string | null
  expiry_date: string | null
  quantity: string
}
export type ProductLot = LotIdentity & { ulid: string; eligible: boolean }
export type LotSelection = { lot_ulid: string; quantity: string }
export type ProductLotPosition = {
  product_ulid: string
  warehouse_ulid: string
  active: boolean
  activation_enabled: boolean
  track_batch: boolean
  track_expiry: boolean
  quantity: string
  unclassified_quantity: string
  last_movement_ulid: string | null
  lots: ProductLot[]
}

export function fetchProductLots(productUlid: string) {
  return apiFetch<ProductLotPosition>(`/api/inventory/products/${productUlid}/lots`, { busy: 'none' })
}
export function fetchProductLotsForCount(productUlid: string) {
  return apiFetch<ProductLotPosition>(`/api/inventory/products/${productUlid}/lots?include_zero=1`, { busy: 'none' })
}
export function activateProductLots(productUlid: string, data: {
  expected_last_movement_ulid: string | null
  physical_count_verified: boolean
  reason: string
  lots: LotIdentity[]
}, idempotencyKey: string) {
  return apiFetch<{active: boolean; product_ulid: string}>(`/api/inventory/products/${productUlid}/lots/activate`, {
    method: 'POST', body: JSON.stringify(data), headers: {'Idempotency-Key': idempotencyKey},
  })
}

// Exact decimal arithmetic for suggestions; the server still revalidates
// every quantity and the authoritative conversion factor at post.
export function scaled(value: string, places = 6): bigint {
  if (!/^\d+(?:\.\d+)?$/.test(value)) return 0n
  const [whole, fraction = ''] = value.split('.')
  return BigInt(whole) * 10n ** BigInt(places) + BigInt((fraction + '0'.repeat(places)).slice(0, places))
}
export function displayQuantity(value: bigint): string {
  const digits = value.toString().padStart(7, '0')
  return digits.slice(0, -6) + '.' + digits.slice(-6)
}

export type ReturnLotEntry = { lot_ulid?: string; batch_number?: string | null; expiry_date?: string | null; quantity: string }
export type ReturnLotInput = { verified: true; entries: ReturnLotEntry[] }
export type ReturnableLot = LotIdentity & { lot_ulid: string }

export type InventoryLotInput = ReturnLotInput & { expected_last_movement_ulid?: string }


export type LotAudit = {
  status:'clean'|'drift'|'not_active'
  repairable:boolean
  product_ulid:string
  warehouse_ulid:string
  ledger_quantity:string
  movement_count:number
  lot_count:number
  corrected_lots?:number
  last_movement_ulid?:string
  fingerprint?:string
  changes:Array<{lot_ulid:string;batch_number:string|null;expiry_date:string|null;current_quantity:string|null;expected_quantity:string}>
}

export function auditProductLots(productUlid:string) {
  return apiFetch<LotAudit>(`/api/inventory/products/${productUlid}/lots/audit`,{busy:'none'})
}

export function repairProductLots(productUlid:string, expected_fingerprint:string, reason:string) {
  return apiFetch<LotAudit>(`/api/inventory/products/${productUlid}/lots/repair`,{method:'POST',body:JSON.stringify({expected_fingerprint,reason})})
}
