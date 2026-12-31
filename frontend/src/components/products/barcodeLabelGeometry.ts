/** Active user input must be explicitly valid; never clamp or silently coerce blank text. */
function decimalSetting(value: string | number, name: string, minimum: number, maximum: number): number {
  const raw = String(value).trim()
  const num = /^-?(?:\d+(?:\.\d+)?|\.\d+)$/.test(raw) ? Number(raw) : NaN
  if (!Number.isFinite(num) || num < minimum || num > maximum) throw new Error(`${name} must be between ${minimum} and ${maximum}.`)
  return num
}
export function parseBarcodeGeometry(left: string | number, top: string | number, scale: string | number) {
  return {marginLeftMm:decimalSetting(left,'Left margin (mm)',-5,10),marginTopMm:decimalSetting(top,'Top margin (mm)',-5,10),scaleFactor:decimalSetting(scale,'Scale Factor',0.7,1.3)}
}

/** Format the same posted price for both the preview and output, without numeric rounding drift. */
export function formatBarcodePrice(value: string): string {
  if (!/^-?\d+(?:\.\d+)?$/.test(value)) throw new Error('The selected product price is invalid.')
  const negative = value.startsWith('-')
  const [integer,fraction=''] = (negative ? value.slice(1) : value).split('.')
  const cents = BigInt(integer)*100n + BigInt((fraction+'00').slice(0,2)) + (Number(fraction[2]??'0')>=5 ? 1n : 0n)
  return `${negative && cents!==0n ? '-' : ''}${cents/100n}.${String(cents%100n).padStart(2,'0')}`
}
