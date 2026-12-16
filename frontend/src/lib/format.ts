import type { DebtStrategy } from './types'

const moneyCache = new Map<string, Intl.NumberFormat>()

function moneyFormatter(currency: string): Intl.NumberFormat {
  const cached = moneyCache.get(currency)

  if (cached) return cached

  let formatter: Intl.NumberFormat

  try {
    formatter = new Intl.NumberFormat('en-US', {
      style: 'currency',
      currency,
      maximumFractionDigits: 2,
    })
  } catch {
    formatter = new Intl.NumberFormat('en-US', {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    })
  }

  moneyCache.set(currency, formatter)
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
  return new Intl.NumberFormat('en-US').format(value)
}

export function formatPercent(value: number): string {
  return `${new Intl.NumberFormat('en-US', { maximumFractionDigits: 1 }).format(value)}%`
}

export function formatMonths(months: number | null): string {
  if (months === null) return 'Beyond the horizon'
  if (months === 1) return '1 month'

  return `${months} months`
}

export function formatDate(value: string): string {
  return new Intl.DateTimeFormat('en-US', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  }).format(new Date(`${value}T12:00:00`))
}

export function formatDateTime(value: string | null): string {
  if (!value) return 'Just now'

  return new Intl.DateTimeFormat('en-US', {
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

  return labels[day] ?? ''
}

export function shortWeekday(day: number): string {
  const labels = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']

  return labels[day] ?? ''
}

export function timeLabel(value: string | null): string {
  if (!value) return ''

  return value.slice(0, 5)
}

export function formatTime(value: string | null): string {
  return timeLabel(value)
}

export const strategyLabels: Record<DebtStrategy, string> = {
  snowball: 'Snowball',
  avalanche: 'Avalanche',
  tsunami: 'Tsunami',
  cash_flow_index: 'Cash-flow index',
  consolidation: 'Strategic consolidation',
}

export const strategyDescriptions: Record<DebtStrategy, string> = {
  snowball: 'Smallest balance first. Quick wins that free up minimum payments.',
  avalanche: 'Highest interest first. The cheapest path in total interest.',
  tsunami: 'Most stressful and informal debts first. Relief before math.',
  cash_flow_index: 'The debt that returns the most monthly cash per peso owed.',
  consolidation: 'Merges expensive debts into one cheaper obligation.',
}

export const strategyOrder: DebtStrategy[] = [
  'snowball',
  'avalanche',
  'tsunami',
  'cash_flow_index',
  'consolidation',
]

export const creditorLabels = {
  bank: 'Bank',
  neobank: 'Neobank',
  cooperative: 'Cooperative',
  family: 'Family',
  informal: 'Informal',
} as const

export const tierLabels = {
  small: 'Small',
  medium: 'Medium',
  major: 'Major',
} as const
