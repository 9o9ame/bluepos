import type { Product, ProductBarcode } from '../../types/catalog'

export type RangeMode = 'product_number' | 'sku'
export type PrintQueueLine = { id: string; product: Product; barcodeUlid: string; quantity: number }
export const MAX_PRODUCT_LABELS = 999
export const MAX_BATCH_LABELS = 5000

export function activeBarcodes(product: Product): ProductBarcode[] {
  return (product.barcodes ?? []).filter(barcode => barcode.is_active && barcode.barcode.trim() !== '')
}
export function queueId(productUlid: string, barcodeUlid: string): string {
  return `${productUlid}:${barcodeUlid}`
}
export function selectedBarcode(line: PrintQueueLine | null): ProductBarcode | null {
  return line ? activeBarcodes(line.product).find(barcode => barcode.ulid === line.barcodeUlid) ?? null : null
}
export function parseLabelQuantity(value: string | number): number {
  const raw = String(value).trim()
  const number = /^\d+$/.test(raw) ? Number(raw) : NaN
  if (!Number.isSafeInteger(number) || number < 1 || number > MAX_PRODUCT_LABELS) {
    throw new Error('Label quantity must be a whole number between 1 and 999.')
  }
  return number
}
export function queueTotal(queue: readonly PrintQueueLine[]): number {
  return queue.reduce((sum, line) => sum + line.quantity, 0)
}
export function validateLabelCounts(rows: readonly {productKey:string; productName:string; quantity:number}[]): void {
  const productTotals = new Map<string, number>()
  let total = 0
  for (const row of rows) {
    const quantity = parseLabelQuantity(row.quantity)
    const productTotal = (productTotals.get(row.productKey) ?? 0) + quantity
    if (productTotal > MAX_PRODUCT_LABELS) throw new Error(`${row.productName}: at most 999 labels are allowed per product, including sub-barcodes. No changes were made.`)
    productTotals.set(row.productKey, productTotal)
    total += quantity
  }
  if (total > MAX_BATCH_LABELS) throw new Error('At most 5,000 labels are allowed in the queue. No changes were made.')
}
export function validateQueue(queue: readonly PrintQueueLine[]): void {
  validateLabelCounts(queue.map(line => ({productKey:line.product.ulid,productName:line.product.name,quantity:line.quantity})))
}

/** Strict base-ten product-number ranges (no stripping non-digits or coercing invalid input). */
export function filterBarcodeProducts(products: readonly Product[], mode: RangeMode, fromInput: string, toInput: string): Product[] {
  const from = fromInput.trim(), to = toInput.trim()
  if (!from && !to) return [...products]
  if (mode === 'product_number') {
    if ((from && !/^\d+$/.test(from)) || (to && !/^\d+$/.test(to))) {
      throw new Error('Product # range must contain digits only. Use Code / SKU for alphanumeric ranges.')
    }
    const low = from ? BigInt(from) : null, high = to ? BigInt(to) : null
    if (low !== null && high !== null && low > high) throw new Error('From Product # must not exceed To Product #.')
    return products.filter(product => {
      const raw = product.product_number.trim()
      if (!/^\d+$/.test(raw)) return false
      const value = BigInt(raw)
      return (low === null || value >= low) && (high === null || value <= high)
    })
  }
  const low = from.toUpperCase(), high = to.toUpperCase()
  if (low && high && low > high) throw new Error('From Code / SKU must not exceed To Code / SKU.')
  return products.filter(product => {
    const value = (product.sku ?? '').trim().toUpperCase()
    return Boolean(value) && (!low || value >= low) && (!high || value <= high)
  })
}

/** Stage all rows and validate limits before returning anything; callers never partially mutate the queue. */
export function addProductsToQueue(current: readonly PrintQueueLine[], products: readonly Product[], quantity: number, options: {includeSubBarcodes:boolean;addWithExisting:boolean}): {queue:PrintQueueLine[]; selectedId:string|null} {
  const qty = parseLabelQuantity(quantity)
  if (!products.length) throw new Error('No products match the selected criteria.')
  const missing = products.filter(product => activeBarcodes(product).length === 0)
  if (missing.length) {
    const names = missing.slice(0, 3).map(product => `${product.product_number} (${product.name})`).join(', ')
    throw new Error(`No active barcode for ${names}${missing.length > 3 ? ` and ${missing.length - 3} more` : ''}. No products were added.`)
  }
  const next = [...current]
  let selectedId: string | null = null
  for (const product of products) {
    const barcodes = activeBarcodes(product)
    const chosen = options.includeSubBarcodes ? barcodes : [barcodes.find(row => row.is_primary) ?? barcodes[0]]
    for (const barcode of chosen) {
      const id = queueId(product.ulid, barcode.ulid)
      if (!selectedId) selectedId = id
      const index = next.findIndex(row => row.id === id)
      if (index >= 0) {
        if (options.addWithExisting) next[index] = {...next[index],quantity:next[index].quantity+qty}
      } else next.push({id,product,barcodeUlid:barcode.ulid,quantity:qty})
    }
  }
  validateQueue(next)
  return {queue:next,selectedId}
}
export function updateQueueQuantity(current: readonly PrintQueueLine[], id: string, value: string | number): PrintQueueLine[] {
  const quantity = parseLabelQuantity(value)
  const next = current.map(line => line.id === id ? {...line,quantity} : line)
  validateQueue(next)
  return next
}
