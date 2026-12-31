/** Semantic presentation roles, never inferred from display strings or their formatting. */
export type ReportColumnRole = 'key' | 'amount' | 'text'

export function reportColumnClass(role: ReportColumnRole = 'text'): string {
  return 'dba-' + role
}
