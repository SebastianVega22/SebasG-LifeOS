import { useQueries, useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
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
        eyebrow="Simulator"
        title="Compare the five payoff methods."
        description="Projection uses your active debts, minimum payments and the attack power you set below. Interest compounds monthly from each debt's EA rate."
      />

      {summaryQuery.isError ? <ErrorNote message={getErrorMessage(summaryQuery.error)} /> : null}
      {anyError ? <ErrorNote message={getErrorMessage(anyError)} /> : null}

      <section className="rounded-xl border border-line bg-surface p-5 sm:p-6">
        <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
          <div>
            <label htmlFor="attack-power" className={labelClass}>
              Extra monthly attack power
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
              Detected from your dashboard: {formatMoney(summaryQuery.data?.attack_power ?? '0', currency)}.
              Change it to simulate a raise, a second income or a tighter month.
            </p>
          </div>
          <div className="text-right">
            <p className="text-xs font-medium text-muted">Simulating</p>
            <p className="mt-1 text-lg font-semibold tabular-nums text-ink">
              {attackPower === null ? '—' : formatMoney(attackPower, currency)}
            </p>
            <p className="text-xs text-muted">per month toward debt</p>
          </div>
        </div>
      </section>

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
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
                    {formatMoney(data.total_interest, currency)} interest
                  </span>
                  <span className="mt-0.5 block text-xs text-muted">
                    {formatMoney(data.total_paid, currency)} total paid
                  </span>
                </>
              ) : (
                <span className="mt-2 block text-sm text-muted">
                  {loading ? 'Calculating…' : 'No data'}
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
            title={`Payoff order · ${strategyLabels[active.strategy]}`}
            description="Order recomputed monthly as balances and freed minimums change."
            action={
              <Badge tone={active.paid_off ? 'success' : 'danger'}>
                {active.paid_off ? 'Paid off in the horizon' : 'Not paid off in horizon'}
              </Badge>
            }
          >
            {active.order.length === 0 ? (
              <p className="text-sm text-muted">No active debts to project.</p>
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
                            {item.is_informal ? <Badge tone="accent">Informal</Badge> : null}
                            {item.is_consolidated ? (
                              <Badge tone="brand">Consolidated</Badge>
                            ) : null}
                          </div>
                          <p className="mt-1 text-xs text-muted">
                            {formatMoney(item.balance, currency)} at {item.interest_rate_ea}% EA · min{' '}
                            {formatMoney(item.min_payment, currency)} · stress{' '}
                            {item.emotional_stress_level}/5
                            {item.cash_flow_index !== null
                              ? ` · CFI ${item.cash_flow_index}`
                              : ''}
                          </p>
                        </div>
                        <div className="shrink-0 text-right">
                          <p className="text-sm font-medium tabular-nums text-ink">
                            {payoff?.payoff_month
                              ? formatMonths(payoff.payoff_month)
                              : active.paid_off
                                ? 'Done'
                                : '—'}
                          </p>
                          {payoff ? (
                            <p className="text-xs text-muted">
                              {formatMoney(payoff.interest_paid, currency)} interest
                            </p>
                          ) : null}
                        </div>
                      </div>
                      <div className="mt-2">
                        <Progress pct={pct} label={`${item.name} share of balance`} />
                      </div>
                    </li>
                  )
                })}
              </ol>
            )}
          </Section>

          <div className="space-y-6">
            <Section title="Headline" description="Numbers for the selected method.">
              <dl className="grid grid-cols-2 gap-x-6 gap-y-4">
                <div>
                  <dt className="text-xs font-medium text-muted">Time to freedom</dt>
                  <dd className="mt-1 text-xl font-semibold tabular-nums text-ink">
                    {formatMonths(active.months)}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs font-medium text-muted">Total interest</dt>
                  <dd className="mt-1 text-xl font-semibold tabular-nums text-ink">
                    {formatMoney(active.total_interest, currency)}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs font-medium text-muted">Total paid</dt>
                  <dd className="mt-1 text-xl font-semibold tabular-nums text-ink">
                    {formatMoney(active.total_paid, currency)}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs font-medium text-muted">Remaining at horizon</dt>
                  <dd className="mt-1 text-xl font-semibold tabular-nums text-ink">
                    {formatMoney(active.remaining_balance, currency)}
                  </dd>
                </div>
              </dl>
            </Section>

            <Section
              title="Balance timeline"
              description="Debt balance after each simulated month."
            >
              {active.timeline.length === 0 ? (
                <p className="text-sm text-muted">No timeline to show.</p>
              ) : (
                <BalanceChart timeline={active.timeline} currency={currency} />
              )}
            </Section>
          </div>
        </div>
      ) : null}

      <p className="text-xs leading-5 text-muted">
        Every projection is computed in decimal arithmetic on the server; the browser only formats the
        strings it receives.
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
  const sampled = sampleTimeline(timeline, 36)
  const max = Math.max(...sampled.map((point) => Number(point.total_balance)), 1)

  return (
    <div>
      <div className="flex h-36 items-end gap-0.5" role="img" aria-label="Debt balance over time">
        {sampled.map((point) => {
          const height = Math.max(2, (Number(point.total_balance) / max) * 100)
          return (
            <div
              key={point.month}
              className="flex-1 rounded-t-sm bg-brand/80"
              style={{ height: `${height}%` }}
              title={`Month ${point.month}: ${formatMoney(point.total_balance, currency)}`}
            />
          )
        })}
      </div>
      <div className="mt-2 flex justify-between text-xs text-muted tabular-nums">
        <span>Month 1</span>
        <span>{formatPercent(100 - Number((Number(sampled[sampled.length - 1]?.total_balance ?? 0) / max) * 100))} cleared</span>
        <span>Month {timeline[timeline.length - 1]?.month}</span>
      </div>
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
