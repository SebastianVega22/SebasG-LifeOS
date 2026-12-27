import type { ReactNode } from 'react'
import { useI18n } from '../i18n'
import { errorClass, sectionCopyClass } from '../lib/styles'

export function PageHeader({
  eyebrow,
  title,
  description,
  actions,
}: {
  eyebrow: string
  title: string
  description: string
  actions?: ReactNode
}) {
  return (
    <header className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
      <div className="min-w-0">
        <p className="text-sm font-medium text-brand">{eyebrow}</p>
        <h1 className="mt-1 text-balance text-2xl font-semibold tracking-tight text-ink sm:text-3xl">
          {title}
        </h1>
        <p className="mt-2 max-w-2xl text-sm leading-6 text-muted">{description}</p>
      </div>
      {actions ? (
        <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">{actions}</div>
      ) : null}
    </header>
  )
}

export function Section({
  id,
  title,
  description,
  action,
  children,
  className = '',
}: {
  id?: string
  title: string
  description?: string
  action?: ReactNode
  children: ReactNode
  className?: string
}) {
  return (
    <section id={id} className={`min-w-0 scroll-mt-24 rounded-xl border border-line bg-surface ${className}`}>
      <div className="flex flex-wrap items-start justify-between gap-3 border-b border-line px-4 py-4 sm:px-6">
        <div className="min-w-0">
          <h2 className="text-base font-semibold tracking-tight text-ink sm:text-lg">{title}</h2>
          {description ? <p className={sectionCopyClass}>{description}</p> : null}
        </div>
        {action}
      </div>
      <div className="px-4 py-4 sm:px-6 sm:py-5">{children}</div>
    </section>
  )
}

type Tone = 'neutral' | 'brand' | 'accent' | 'danger' | 'success'

const badgeTones: Record<Tone, string> = {
  neutral: 'border-line bg-paper text-muted',
  brand: 'border-brand/20 bg-brand-soft text-brand',
  accent: 'border-accent/25 bg-accent-soft text-accent',
  danger: 'border-danger/20 bg-danger-soft text-danger',
  success: 'border-success/25 bg-success-soft text-success',
}

export function Badge({ tone = 'neutral', children }: { tone?: Tone; children: ReactNode }) {
  return (
    <span
      className={`inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium ${badgeTones[tone]}`}
    >
      {children}
    </span>
  )
}

export function Stat({
  label,
  value,
  hint,
  tone = 'neutral',
  className = '',
}: {
  label: string
  value: string
  hint?: string
  tone?: Tone
  className?: string
}) {
  const valueTone =
    tone === 'danger' ? 'text-danger' : tone === 'accent' ? 'text-accent' : 'text-ink'

  return (
    <div className={`min-w-0 rounded-xl border border-line bg-surface px-4 py-3.5 sm:px-5 sm:py-4 ${className}`}>
      <p className="text-[11px] font-medium leading-4 text-muted sm:text-xs">{label}</p>
      <p className={`mt-1.5 break-words text-lg font-semibold leading-tight tracking-tight tabular-nums sm:mt-2 sm:text-2xl ${valueTone}`}>
        {value}
      </p>
      {hint ? <p className="mt-1 text-[11px] leading-4 text-muted sm:text-xs sm:leading-5">{hint}</p> : null}
    </div>
  )
}

export function Progress({
  pct,
  tone = 'brand',
  label,
}: {
  pct: number
  tone?: 'brand' | 'accent' | 'danger'
  label?: string
}) {
  const { t } = useI18n()
  const clamped = Math.max(0, Math.min(100, pct))
  const bar = tone === 'danger' ? 'bg-danger' : tone === 'accent' ? 'bg-accent' : 'bg-brand'

  return (
    <div
      className="h-1.5 w-full overflow-hidden rounded-full bg-line"
      role="progressbar"
      aria-valuenow={Math.round(clamped)}
      aria-valuemin={0}
      aria-valuemax={100}
      aria-label={label ?? t('Progress')}
    >
      <div className={`h-full rounded-full ${bar}`} style={{ width: `${clamped}%` }} />
    </div>
  )
}

export function EmptyState({
  title,
  description,
  action,
}: {
  title: string
  description: string
  action?: ReactNode
}) {
  return (
    <div className="rounded-lg border border-dashed border-line-strong px-4 py-7 text-center sm:px-5 sm:py-8">
      <p className="text-sm font-medium text-ink">{title}</p>
      <p className="mx-auto mt-1 max-w-md text-sm leading-6 text-muted">{description}</p>
      {action ? <div className="mt-4 flex justify-center">{action}</div> : null}
    </div>
  )
}

export function ErrorNote({ message }: { message: string }) {
  return (
    <p role="alert" aria-live="polite" className={errorClass}>
      {message}
    </p>
  )
}
