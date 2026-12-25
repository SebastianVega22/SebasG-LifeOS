import { getLanguage, getLocale, translate } from '../i18n'
import type { DebtStrategy } from './types'

const moneyCache = new Map<string, Intl.NumberFormat>()

function moneyFormatter(currency: string): Intl.NumberFormat {
  const locale = getLocale()
  const cacheKey = `${locale}:${currency}`
  const cached = moneyCache.get(cacheKey)

  if (cached) return cached

  let formatter: Intl.NumberFormat

  try {
    formatter = new Intl.NumberFormat(locale, {
      style: 'currency',
      currency,
      maximumFractionDigits: 2,
    })
  } catch {
    formatter = new Intl.NumberFormat(locale, {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    })
  }

  moneyCache.set(cacheKey, formatter)
  return formatter
}

export function formatMoney(value: string | number, currency: string): string {
  const amount = typeof value === 'number' ? value : Number(value)

  if (!Number.isFinite(amount)) {
    return moneyFormatter(currency).format(0)
  }

  return moneyFormatter(currency).format(amount)
}

export function formatPoints(value: number): string {
  return new Intl.NumberFormat(getLocale()).format(value)
}

export function formatPercent(value: number): string {
  return `${new Intl.NumberFormat(getLocale(), { maximumFractionDigits: 1 }).format(value)}%`
}

export function formatMonths(months: number | null): string {
  if (months === null) return translate('Beyond the horizon')
  if (months === 1) return translate('1 month')

  return translate('{months} months', { months })
}

export function formatDate(value: string): string {
  return new Intl.DateTimeFormat(getLocale(), {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  }).format(new Date(`${value}T12:00:00`))
}

export function formatDateTime(value: string | null): string {
  if (!value) return translate('Just now')

  return new Intl.DateTimeFormat(getLocale(), {
    month: 'short',
    day: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
  }).format(new Date(value))
}

export function isoDate(date: Date): string {
  const year = date.getFullYear()
  const month = `${date.getMonth() + 1}`.padStart(2, '0')
  const day = `${date.getDate()}`.padStart(2, '0')

  return `${year}-${month}-${day}`
}

export function shiftDate(value: string, days: number): string {
  const date = new Date(`${value}T12:00:00`)
  date.setDate(date.getDate() + days)

  return isoDate(date)
}

export function weekdayLabel(day: number): string {
  const labels = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']

  return labels[day] ? translate(labels[day]) : ''
}

export function shortWeekday(day: number): string {
  const labels = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']

  return labels[day] ? translate(labels[day]) : ''
}

export function timeLabel(value: string | null): string {
  if (!value) return ''

  return value.slice(0, 5)
}

export function formatTime(value: string | null): string {
  return timeLabel(value)
}

export function strategyLabel(strategy: DebtStrategy): string {
  return translate(`strategy.${strategy}`)
}

export function strategyDescription(strategy: DebtStrategy): string {
  return translate(`strategy.${strategy}.desc`)
}

export function creditorLabel(creditor: string): string {
  return translate(`creditor.${creditor}`)
}

export function tierLabel(tier: string): string {
  return translate(`tier.${tier}`)
}

/**
 * Backwards-compatible dynamic maps. They resolve the active language on each
 * access so existing lookups keep working while components re-render.
 */
export const strategyLabels: Record<DebtStrategy, string> = new Proxy(
  {} as Record<DebtStrategy, string>,
  {
    get: (_target, property: string) => translate(`strategy.${property}`),
  },
)

export const strategyDescriptions: Record<DebtStrategy, string> = new Proxy(
  {} as Record<DebtStrategy, string>,
  {
    get: (_target, property: string) => translate(`strategy.${property}.desc`),
  },
)

export const strategyOrder: DebtStrategy[] = [
  'snowball',
  'avalanche',
  'tsunami',
  'cash_flow_index',
  'consolidation',
]

export const creditorLabels = new Proxy({} as Record<string, string>, {
  get: (_target, property: string) => creditorLabel(property),
})

export const tierLabels = new Proxy({} as Record<string, string>, {
  get: (_target, property: string) => tierLabel(property),
})

export { getLanguage }
