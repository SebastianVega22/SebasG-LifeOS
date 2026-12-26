import { useQueries, useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { useI18n } from '../i18n'
import { api, getErrorMessage } from '../lib/api'
import {
  formatMoney,
  formatMonths,
  formatPercent,
  strategyDescriptions,
  strategyLabels,
  strategyOrder,
} from '../lib/format'
import type { DebtProjection, DebtStrategy, FinanceSummary } from '../lib/types'
import { Badge, ErrorNote, PageHeader, Progress, Section } from '../components/ui'
import { inputClass, labelClass } from '../lib/styles'

async function fetchProjection(strategy: DebtStrategy, attackPower: string): Promise<DebtProjection> {
  const response = await api.get<{ data: DebtProjection }>('/finance/debts/projection', {
    params: { strategy, attack_power: attackPower },
  })

  return response.data.data
}

async function fetchSummary(): Promise<FinanceSummary> {
  const response = await api.get<{ data: FinanceSummary }>('/finance/dashboard')
  return response.data.data
}

export function SimulatorPage() {
  const { t } = useI18n()
  const [attackPower, setAttackPower] = useState<string | null>(null)
  const [selected, setSelected] = useState<DebtStrategy | null>(null)

  const summaryQuery = useQuery({
    queryKey: ['finance', 'dashboard'],
    queryFn: fetchSummary,
  })

  useEffect(() => {
    if (attackPower === null && summaryQuery.data) {
      setAttackPower(summaryQuery.data.attack_power)
      setSelected(summaryQuery.data.strategy)
    }
  }, [attackPower, summaryQuery.data])

  const queries = useQueries({
    queries: strategyOrder.map((strategy) => ({
      queryKey: ['finance', 'projection', strategy, attackPower],
      queryFn: () => fetchProjection(strategy, attackPower ?? '0'),
      enabled: attackPower !== null,
    })),
  })

  const currency = summaryQuery.data?.currency ?? 'COP'
  const projections = strategyOrder.map((strategy, index) => ({
    strategy,
    data: queries[index]?.data,
    loading: queries[index]?.isLoading ?? false,
  }))

  const active = projections.find((item) => item.strategy === selected)?.data
  const anyError = queries.find((query) => query.isError)?.error

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow={t('Simulator')}
        title={t('Compare the five payoff methods.')}
        description={t(
          "Projection uses your active debts, minimum payments, the attack power you set and the minimum payments freed as debts are paid off. Interest compounds monthly from each debt's EA rate.",
        )}
      />

      {summaryQuery.isError ? <ErrorNote message={getErrorMessage(summaryQuery.error)} /> : null}
      {anyError ? <ErrorNote message={getErrorMessage(anyError)} /> : null}

      <section className="rounded-xl border border-line bg-surface p-4 sm:p-6">
        <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
          <div className="min-w-0">
            <label htmlFor="attack-power" className={labelClass}>
              {t('Extra monthly attack power')}
            </label>
            <input
              id="attack-power"
              type="number"
              min={0}
              step="1000"
              value={attackPower ?? ''}
              onChange={(event) => setAttackPower(event.target.value)}
              className={inputClass}
            />
            <p className="mt-1.5 text-xs leading-5 text-muted">
              {t(
                'Detected from your dashboard: {amount}. Change it to simulate a raise, a second income or a tighter month.',
                { amount: formatMoney(summaryQuery.data?.attack_power ?? '0', currency) },
              )}
            </p>
            <p className="mt-1 text-xs leading-5 text-muted">
              {t(
                'This is the extra amount you add on top of minimum payments. As debts are paid off, their minimum payments are automatically added to your attack pool each month.',
              )}
            </p>
          </div>
          <div className="text-left sm:text-right">
            <p className="text-xs font-medium text-muted">{t('Simulating')}</p>
            <p className="mt-1 text-lg font-semibold tabular-nums text-ink">
              {attackPower === null ? '—' : formatMoney(attackPower, currency)}
            </p>
            <p className="text-xs text-muted">{t('per month toward debt')}</p>
          </div>
        </div>
      </section>

      <div className="grid gap-3 min-[420px]:grid-cols-2 xl:grid-cols-5">
        {projections.map(({ strategy, data, loading }) => {
          const isSelected = strategy === selected
          return (
            <button
              key={strategy}
              type="button"
              onClick={() => setSelected(strategy)}
              aria-pressed={isSelected}
              className={`rounded-xl border p-4 text-left transition-colors focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15 ${
                isSelected
                  ? 'border-brand bg-brand-soft/60'
                  : 'border-line bg-surface hover:border-line-strong'
              }`}
            >
              <span className="block text-sm font-semibold text-ink">
                {strategyLabels[strategy]}
              </span>
              {data ? (
                <>
                  <span className="mt-2 block text-2xl font-semibold tabular-nums text-ink">
                    {formatMonths(data.months)}
                  </span>
                  <span className="mt-1 block text-xs text-muted">
                    {t('{amount} interest', {
                      amount: formatMoney(data.total_interest, currency),
                    })}
                  </span>
                  <span className="mt-0.5 block text-xs text-muted">
                    {t('{amount} total paid', {
                      amount: formatMoney(data.total_paid, currency),
                    })}
                  </span>
                </>
              ) : (
                <span className="mt-2 block text-sm text-muted">
                  {loading ? t('Calculating…') : t('No data')}
                </span>
              )}
              <span className="mt-2 block text-xs leading-5 text-muted">
                {strategyDescriptions[strategy]}
              </span>
            </button>
          )
        })}
      </div>

      {active ? (
        <div className="grid gap-6 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)]">
          <Section
            title={t('Payoff order · {strategy}', { strategy: strategyLabels[active.strategy] })}
            description={t('Order recomputed monthly as balances and freed minimums change.')}
            action={
              <Badge tone={active.paid_off ? 'success' : 'danger'}>
                {active.paid_off
                  ? t('Paid off in the horizon')
                  : t('Not paid off in horizon')}
              </Badge>
            }
          >
            {active.order.length === 0 ? (
              <p className="text-sm text-muted">{t('No active debts to project.')}</p>
            ) : (
              <ol className="space-y-3">
                {active.order.map((item, index) => {
                  const payoff = active.debts.find((debt) => debt.name === item.name)
                  const totalBalance = Number(
                    active.order.reduce((sum, orderItem) => sum + Number(orderItem.balance), 0),
                  )
                  const pct = totalBalance > 0 ? (Number(item.balance) / totalBalance) * 100 : 0

                  return (
                    <li
                      key={`${item.id ?? 'consolidated'}-${item.name}`}
                      className="rounded-lg border border-line px-4 py-3"
                    >
                      <div className="flex items-start justify-between gap-3">
                        <div className="min-w-0">
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="text-xs font-semibold text-muted">#{index + 1}</span>
                            <span className="truncate text-sm font-medium text-ink">
                              {item.name}
                            </span>
                            {item.is_informal ? (
                              <Badge tone="accent">{t('Informal')}</Badge>
                            ) : null}
                            {item.is_consolidated ? (
                              <Badge tone="brand">{t('Consolidated')}</Badge>
                            ) : null}
                          </div>
                          <p className="mt-1 text-xs text-muted">
                            {item.cash_flow_index !== null
                              ? t(
                                  '{balance} at {rate}% EA · min {min} · stress {stress}/5 · CFI {cfi}',
                                  {
                                    balance: formatMoney(item.balance, currency),
                                    rate: item.interest_rate_ea,
                                    min: formatMoney(item.min_payment, currency),
                                    stress: item.emotional_stress_level,
                                    cfi: item.cash_flow_index,
                                  },
                                )
                              : t(
                                  '{balance} at {rate}% EA · min {min} · stress {stress}/5',
                                  {
                                    balance: formatMoney(item.balance, currency),
                                    rate: item.interest_rate_ea,
                                    min: formatMoney(item.min_payment, currency),
                                    stress: item.emotional_stress_level,
                                  },
                                )}
                          </p>
                        </div>
                        <div className="shrink-0 text-right">
                          <p className="text-sm font-medium tabular-nums text-ink">
                            {payoff?.payoff_month
                              ? formatMonths(payoff.payoff_month)
                              : active.paid_off
                                ? t('Done')
                                : '—'}
                          </p>
                          {payoff ? (
                            <p className="text-xs text-muted">
                              {t('{amount} interest', {
                                amount: formatMoney(payoff.interest_paid, currency),
                              })}
                            </p>
                          ) : null}
                        </div>
                      </div>
                      <div className="mt-2">
                        <Progress
                          pct={pct}
                          label={t('{name} share of balance', { name: item.name })}
                        />
                      </div>
                    </li>
                  )
                })}
              </ol>
            )}
          </Section>

          <div className="space-y-6">
            <Section title={t('Headline')} description={t('Numbers for the selected method.')}>
              <dl className="grid grid-cols-1 gap-x-4 gap-y-4 min-[380px]:grid-cols-2 sm:gap-x-6">
                <div className="min-w-0">
                  <dt className="text-xs font-medium text-muted">{t('Time to freedom')}</dt>
                  <dd className="mt-1 break-words text-lg font-semibold tabular-nums text-ink sm:text-xl">
                    {formatMonths(active.months)}
                  </dd>
                </div>
                <div className="min-w-0">
                  <dt className="text-xs font-medium text-muted">{t('Total interest')}</dt>
                  <dd className="mt-1 break-words text-lg font-semibold tabular-nums text-ink sm:text-xl">
                    {formatMoney(active.total_interest, currency)}
                  </dd>
                </div>
                <div className="min-w-0">
                  <dt className="text-xs font-medium text-muted">{t('Total paid')}</dt>
                  <dd className="mt-1 break-words text-lg font-semibold tabular-nums text-ink sm:text-xl">
                    {formatMoney(active.total_paid, currency)}
                  </dd>
                </div>
                <div className="min-w-0">
                  <dt className="text-xs font-medium text-muted">{t('Remaining at horizon')}</dt>
                  <dd className="mt-1 break-words text-lg font-semibold tabular-nums text-ink sm:text-xl">
                    {formatMoney(active.remaining_balance, currency)}
                  </dd>
                </div>
              </dl>
            </Section>

            <Section
              title={t('Balance timeline')}
              description={t('Debt balance after each simulated month.')}
            >
              {active.timeline.length === 0 ? (
                <p className="text-sm text-muted">{t('No timeline to show.')}</p>
              ) : (
                <BalanceChart timeline={active.timeline} currency={currency} />
              )}
            </Section>

            <Section
              title={t('Liquidity released')}
              description={t(
                'Monthly attack power available as minimum payments are freed when debts are paid off.',
              )}
            >
              {active.timeline.length === 0 ? (
                <p className="text-sm text-muted">{t('No timeline to show.')}</p>
              ) : (
                <AttackPoolChart timeline={active.timeline} currency={currency} />
              )}
            </Section>
          </div>
        </div>
      ) : null}

      <p className="text-xs leading-5 text-muted">
        {t(
          'Every projection is computed in decimal arithmetic on the server; the browser only formats the strings it receives.',
        )}
      </p>
    </div>
  )
}

function BalanceChart({
  timeline,
  currency,
}: {
  timeline: DebtProjection['timeline']
  currency: string
}) {
  const { t } = useI18n()
  const sampled = sampleTimeline(timeline, 36)
  const max = Math.max(...sampled.map((point) => Number(point.total_balance)), 1)
  const lastMonth = timeline[timeline.length - 1]?.month

  return (
    <div>
      <div
        className="flex h-36 items-end gap-0.5"
        role="img"
        aria-label={t('Debt balance over time')}
      >
        {sampled.map((point) => {
          const height = Math.max(2, (Number(point.total_balance) / max) * 100)
          return (
            <div
              key={point.month}
              className="flex-1 rounded-t-sm bg-brand/80"
              style={{ height: `${height}%` }}
              title={t('Month {month}: {amount}', {
                month: point.month,
                amount: formatMoney(point.total_balance, currency),
              })}
            />
          )
        })}
      </div>
      <div className="mt-2 flex justify-between text-xs text-muted tabular-nums">
        <span>{t('Month {month}', { month: 1 })}</span>
        <span>
          {t('{percent} cleared', {
            percent: formatPercent(
              100 - Number((Number(sampled[sampled.length - 1]?.total_balance ?? 0) / max) * 100),
            ),
          })}
        </span>
        <span>{lastMonth !== undefined ? t('Month {month}', { month: lastMonth }) : null}</span>
      </div>
    </div>
  )
}

function AttackPoolChart({
  timeline,
  currency,
}: {
  timeline: DebtProjection['timeline']
  currency: string
}) {
  const { t } = useI18n()
  const sampled = sampleTimeline(timeline, 36)
  const hasPool = sampled.some((point) => Number(point.attack_pool) > 0)

  if (!hasPool) {
    return (
      <p className="text-sm text-muted">
        {t('No liquidity has been released yet. Add an attack amount or debts with minimum payments.')}
      </p>
    )
  }

  const max = Math.max(...sampled.map((point) => Number(point.attack_pool)), 1)
  const first = sampled[0]
  const last = sampled[sampled.length - 1]

  return (
    <div>
      <div
        className="flex h-36 items-end gap-0.5"
        role="img"
        aria-label={t('Attack power available over time')}
      >
        {sampled.map((point) => {
          const height = Math.max(2, (Number(point.attack_pool) / max) * 100)
          return (
            <div
              key={point.month}
              className="flex-1 rounded-t-sm bg-success/70"
              style={{ height: `${height}%` }}
              title={t('Month {month}: {pool} available · {freed} freed minimums', {
                month: point.month,
                pool: formatMoney(point.attack_pool, currency),
                freed: formatMoney(point.freed_minimums, currency),
              })}
            />
          )
        })}
      </div>
      <div className="mt-2 flex flex-wrap justify-between gap-2 text-xs text-muted tabular-nums">
        <span>
          {t('Month {month}: {amount}', {
            month: first?.month ?? 1,
            amount: formatMoney(first?.attack_pool ?? '0', currency),
          })}
        </span>
        <span>
          {t('Month {month}: {amount}', {
            month: last?.month ?? 1,
            amount: formatMoney(last?.attack_pool ?? '0', currency),
          })}
        </span>
      </div>
      <p className="mt-2 text-xs leading-5 text-muted">
        {t('Freed minimums at the end: {amount}', {
          amount: formatMoney(last?.freed_minimums ?? '0', currency),
        })}
      </p>
    </div>
  )
}

function sampleTimeline(
  timeline: DebtProjection['timeline'],
  limit: number,
): DebtProjection['timeline'] {
  if (timeline.length <= limit) return timeline

  const step = Math.ceil(timeline.length / limit)
  const sampled = timeline.filter((_, index) => index % step === 0)
  const last = timeline[timeline.length - 1]

  if (sampled[sampled.length - 1]?.month !== last.month) {
    sampled.push(last)
  }

  return sampled
}
