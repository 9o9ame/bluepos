import { type fetchFeatureCatalog } from '../../api/platform'

export type PlanFeature = Awaited<ReturnType<typeof fetchFeatureCatalog>>['features'][number]

export const isServiceFeature = (feature: PlanFeature) => feature.module === 'integrations' || feature.key === 'attendance_machine'

export function PlanFeatureChecklist({ catalog, values, onChange, disabled = false }: {
  catalog: PlanFeature[]
  values: Record<string, boolean>
  onChange: (key: string, enabled: boolean) => void
  disabled?: boolean
}) {
  const services = catalog.filter(isServiceFeature)
  const modules = catalog.filter(feature => !isServiceFeature(feature))
  const group = (title: string, rows: PlanFeature[], description: string) =>
    <fieldset className="min-w-0 rounded border border-[var(--ui-border)] bg-[var(--ui-surface)] p-3">
      <legend className="px-1 font-semibold">{title}</legend>
      <p className="mb-3 text-[var(--ui-text-muted)]">{description}</p>
      <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
        {rows.map(feature => <label key={feature.key} className="flex min-w-0 items-start gap-2 rounded border border-[var(--ui-border)] bg-[var(--ui-surface-subtle)] p-2">
          <input className="mt-0.5 shrink-0" type="checkbox" checked={feature.always_included || !!values[feature.key]}
            disabled={disabled || feature.always_included} onChange={event => onChange(feature.key, event.target.checked)} />
          <span className="min-w-0"><span className="font-semibold">{feature.name}</span>
            {feature.always_included && <span className="block text-[var(--ui-success)]">Always included</span>}
            {feature.description && <span className="block text-[var(--ui-text-muted)]">{feature.description}</span>}
          </span>
        </label>)}
      </div>
    </fieldset>
  return <div className="space-y-3 text-[12px]">
    {group('Included services', services, 'Choose the services tenants on this plan can use. Email / SMTP is included automatically. Provider activation and user permissions still apply.')}
    {group('Business modules', modules, 'Choose the business modules included in the subscription.')}
  </div>
}
