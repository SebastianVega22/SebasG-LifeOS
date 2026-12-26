import { useQuery } from '@tanstack/react-query'
import { useI18n } from '../i18n'
import { api, getErrorMessage } from '../lib/api'
import { formatMoney, formatPercent } from '../lib/format'

interface Recommendation {
  code: string
  severity: 'danger' | 'warning' | 'info' | 'positive'
  data: Record<string, string | number | null>
}

interface RecommendationReport {
  currency: string
  generated_at: string
  metrics: Record<string, string | number>
  recommendations: Recommendation[]
}

const severityStyles: Record<Recommendation['severity'], string> = {
  danger: 'border-danger/25 bg-danger-soft text-danger',
  warning: 'border-accent/25 bg-accent-soft text-accent',
  info: 'border-line bg-paper text-ink-soft',
  positive: 'border-success/25 bg-success-soft text-success',
}

function text(value: unknown): string {
  return value === null || value === undefined ? '—' : String(value)
}

function number(value: unknown): number {
  const parsed = Number(value)
  return Number.isFinite(parsed) ? parsed : 0
}

async function fetchRecommendations(): Promise<RecommendationReport> {
  const response = await api.get<{ data: RecommendationReport }>('/finance/recommendations')
  return response.data.data
}

export function FinanceRecommendations() {
  const { t } = useI18n()

  const query = useQuery({
    queryKey: ['finance', 'recommendations'],
    queryFn: fetchRecommendations,
  })

  if (query.isLoading) {
    return (
      <section className="rounded-xl border border-line bg-surface px-4 py-4 text-sm text-muted sm:px-6">
        {t('Loading recommendations…')}
      </section>
    )
  }

  if (query.isError || !query.data) {
    return (
      <p role="alert" className="rounded-lg border border-danger/25 bg-danger-soft px-3.5 py-3 text-sm text-danger">
        {getErrorMessage(query.error)}
      </p>
    )
  }

  const report = query.data
  const currency = report.currency

  function renderRecommendation(recommendation: Recommendation) {
    const data = recommendation.data

    switch (recommendation.code) {
      case 'negative_cash_flow':
        return {
          title: t('Negative cash flow this month'),
          description: t(
            'Your income is {income}, fixed expenses are {fixed} and minimum payments are {minimum}. This month is short by {shortfall}.',
            {
              income: formatMoney(text(data.monthly_income), currency),
              fixed: formatMoney(text(data.fixed_expenses), currency),
              minimum: formatMoney(text(data.minimum_payments), currency),
              shortfall: formatMoney(text(data.shortfall), currency),
            },
          ),
        }
      case 'no_monthly_income':
        return {
          title: t('No income recorded this month'),
          description: t(
            'Register your salary or income movements so the report reflects your real capacity.',
          ),
        }
      case 'low_liquidity':
        return {
          title: t('Low liquidity for upcoming payments'),
          description: t(
            'You have {liquidity} available and {minimums} in minimum payments. Build a buffer before adding new obligations.',
            {
              liquidity: formatMoney(text(data.liquidity), currency),
              minimums: formatMoney(text(data.minimum_payments), currency),
            },
          ),
        }
      case 'highest_rate_debt':
        return {
          title: t('Prioritize {name}', { name: text(data.name) }),
          description: t(
            '{name} has the highest rate ({rate}% EA) with a balance of {balance}. Extra payments here save the most interest.',
            {
              name: text(data.name),
              rate: text(data.rate),
              balance: formatMoney(text(data.balance), currency),
            },
          ),
        }
      case 'credit_card_utilization':
        return {
          title: t('{name} uses {pct}% of its limit', {
            name: text(data.name),
            pct: number(data.utilization_pct).toFixed(1),
          }),
          description: t('Balance {balance} of {limit}. Available credit: {available}.', {
            balance: formatMoney(text(data.balance), currency),
            limit: formatMoney(text(data.limit), currency),
            available: formatMoney(text(data.available), currency),
          }),
        }
      case 'paycheck_pressure':
        return {
          title: t('Paycheck {number} (day {day}) is overloaded', {
            number: text(data.paycheck),
            day: text(data.payday),
          }),
          description: t(
            'Payments assigned to this paycheck total {total}, above your estimated {income} by {overage}. Move or split some payments.',
            {
              total: formatMoney(text(data.total), currency),
              income: formatMoney(text(data.income_per_paycheck), currency),
              overage: formatMoney(text(data.overage), currency),
            },
          ),
        }
      case 'budget_alert':
        return {
          title: t('{name} reached its alert', { name: text(data.name) }),
          description: t('Spent {spent} of {limit} ({pct}%).', {
            spent: formatMoney(text(data.spent), currency),
            limit: formatMoney(text(data.limit), currency),
            pct: formatPercent(number(data.used_pct)),
          }),
        }
      case 'debt_free':
        return {
          title: t('No active debts'),
          description: t(
            'You have no active debts right now. Keep routing your surplus to savings or investments.',
          ),
        }
      case 'surplus_capacity':
        return {
          title: t('You have {amount} available to save or invest', {
            amount: formatMoney(text(data.amount), currency),
          }),
          description: t(
            'After fixed expenses, minimum payments and your pocket budget, you can allocate up to {amount} without breaking the month.',
            { amount: formatMoney(text(data.amount), currency) },
          ),
        }
      case 'positive_cash_flow':
        return {
          title: t('Positive cash flow: {amount}', {
            amount: formatMoney(text(data.amount), currency),
          }),
          description: t(
            'Your income covers fixed expenses and minimum payments this month.',
          ),
        }
      case 'investment_portfolio':
        return {
          title: t('Investment portfolio: {current}', {
            current: formatMoney(text(data.current_value), currency),
          }),
          description: t(
            'Projected annual return of {annual} ({pct}% net) on {count} investment(s).',
            {
              annual: formatMoney(text(data.annual_return_amount), currency),
              pct: number(data.annual_return_pct).toFixed(2),
              count: number(data.count),
            },
          ),
        }
      default:
        return { title: recommendation.code, description: '' }
    }
  }

  return (
    <section className="min-w-0 rounded-xl border border-line bg-surface">
      <div className="border-b border-line px-4 py-4 sm:px-6">
        <h2 className="text-base font-semibold tracking-tight text-ink sm:text-lg">
          {t('Recommendations')}
        </h2>
        <p className="mt-1 max-w-3xl text-sm leading-6 text-muted">
          {t(
            'Live guidance based on your current balances, budgets, debts and investments.',
          )}
        </p>
      </div>

      <div className="px-4 py-4 sm:px-6 sm:py-5">
        {report.recommendations.length === 0 ? (
          <p className="text-sm text-muted">{t('No recommendations right now.')}</p>
        ) : (
          <ul className="grid gap-3 sm:grid-cols-2">
            {report.recommendations.map((recommendation, index) => {
              const copy = renderRecommendation(recommendation)
              return (
                <li
                  key={`${recommendation.code}-${index}`}
                  className={`rounded-lg border px-3.5 py-3 ${severityStyles[recommendation.severity] ?? severityStyles.info}`}
                >
                  <p className="text-sm font-semibold">{copy.title}</p>
                  {copy.description ? (
                    <p className="mt-1 text-xs leading-5 opacity-90">{copy.description}</p>
                  ) : null}
                </li>
              )
            })}
          </ul>
        )}
      </div>
    </section>
  )
}
