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
