/** These presentation helpers preserve posted decimal strings and never change report calculations. */
export function formatJournalAmount(value: string): string {
  if (/^-?0(?:\.0+)?$/.test(value)) return '—'
  if (!/^-?\d+(?:\.\d+)?$/.test(value)) return value
  const [integer, fraction] = value.split('.')
  const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
  return fraction === undefined ? grouped : `${grouped}.${fraction}`
}

export type TopSpecialDisplayRow = {
  rank: number; description: string; qty: string; amount: string
  contact_person: string | null; cnic: string | null; contact: string | null
}
export type TopSpecialColumn = { key: keyof TopSpecialDisplayRow; label: string; numeric?: boolean }

/** Only the selected customer Format 1 report may render the returned contact fields. */
export function topSpecialShowsContacts(
  selection: {kind: string; format: string} | null,
  result: {kind: string; format: string} | undefined,
): boolean {
  return selection?.kind === 'customers' && selection.format === 'format1'
    && result?.kind === 'customers' && result.format === 'format1'
}

export function topSpecialColumns(showContacts: boolean): TopSpecialColumn[] {
  const columns: TopSpecialColumn[] = [{key:'rank',label:'Sr #'}, {key:'description',label:'DESCRIPTION'}]
  if (showContacts) columns.push({key:'contact_person',label:'Contact Person'}, {key:'cnic',label:'CNIC'}, {key:'contact',label:'Contact'})
  columns.push({key:'qty',label:'QTY',numeric:true}, {key:'amount',label:'AMOUNT',numeric:true})
  return columns
}

export function topSpecialCellValue(row: TopSpecialDisplayRow, column: TopSpecialColumn): string {
  const value = row[column.key]
  return value === null || value === '' ? '—' : String(value)
}
