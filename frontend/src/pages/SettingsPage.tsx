import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState, type FormEvent, type ChangeEvent } from 'react'
import { api, getErrorMessage } from '../lib/api'
import { cardClass, inputClass, labelClass, primaryButtonClass } from '../lib/styles'
import type { DebtStrategy, IncomeCycle, UserSettings } from '../lib/types'

const levelLabels = [
  'Level 1 — Routine base',
  'Level 2 — Medium discipline',
  'Level 3 — High effort',
  'Level 4 — Critical milestone',
]

async function fetchSettings(): Promise<UserSettings> {
  const response = await api.get<{ data: UserSettings }>('/settings')
  return response.data.data
}

export function SettingsPage() {
  const queryClient = useQueryClient()
  const [form, setForm] = useState<UserSettings | null>(null)

  const query = useQuery<UserSettings>({
    queryKey: ['settings'],
    queryFn: fetchSettings,
  })

  useEffect(() => {
    if (query.data) {
      setForm(query.data)
    }
  }, [query.data])

  const mutation = useMutation({
    mutationFn: async (payload: UserSettings) => {
      const response = await api.patch<{ data: UserSettings }>('/settings', payload)
      return response.data.data
    },
    onSuccess: (settings) => {
      setForm(settings)
      queryClient.setQueryData(['settings'], settings)
      queryClient.invalidateQueries({ queryKey: ['me'] })
    },
  })

  if (query.isLoading || !form) {
    return <p className="text-sm text-slate-400">Loading settings…</p>
  }

  if (query.isError) {
    return (
      <p className="rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-300">
        {getErrorMessage(query.error)}
      </p>
    )
  }

  function update<K extends keyof UserSettings>(key: K, value: UserSettings[K]) {
    setForm((current) => (current ? { ...current, [key]: value } : current))
  }

  function numberFrom(event: ChangeEvent<HTMLInputElement>): number {
    const value = Number(event.target.value)
    return Number.isFinite(value) ? value : 0
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (form) {
      mutation.mutate(form)
    }
  }

  return (
    <form onSubmit={handleSubmit} className="space-y-6">
      <header>
        <h1 className="text-2xl font-semibold tracking-tight">Settings</h1>
        <p className="mt-1 text-sm text-slate-400">
          Everything in LifeOS is configurable. These values drive the finance engine, the
          gamified calendar and the rewards store.
        </p>
      </header>

      <section className={cardClass}>
        <h2 className="text-sm font-semibold tracking-wide text-slate-300 uppercase">
          Money & income
        </h2>
        <div className="mt-4 grid gap-4 sm:grid-cols-3">
          <div>
            <label htmlFor="currency" className={labelClass}>
              Currency
            </label>
            <input
              id="currency"
              type="text"
              maxLength={3}
              required
              value={form.currency}
              onChange={(event) => update('currency', event.target.value.toUpperCase())}
              className={inputClass}
            />
          </div>

          <div>
            <label htmlFor="income_cycle" className={labelClass}>
              Income cycle
            </label>
            <select
              id="income_cycle"
              value={form.income_cycle}
              onChange={(event) => update('income_cycle', event.target.value as IncomeCycle)}
              className={inputClass}
            >
              <option value="monthly">Monthly</option>
              <option value="biweekly">Biweekly</option>
              <option value="weekly">Weekly</option>
            </select>
          </div>

          <div>
            <label htmlFor="pocket_budget" className={labelClass}>
              Pocket budget / month
            </label>
            <input
              id="pocket_budget"
              type="number"
              min={0}
              step="0.01"
              value={form.pocket_budget}
              onChange={(event) => update('pocket_budget', numberFrom(event))}
              className={inputClass}
            />
          </div>
        </div>
      </section>

      <section className={cardClass}>
        <h2 className="text-sm font-semibold tracking-wide text-slate-300 uppercase">
          Debt payoff
        </h2>
        <div className="mt-4 grid gap-4 sm:grid-cols-3">
          <div>
            <label htmlFor="debt_strategy" className={labelClass}>
              Strategy
            </label>
            <select
              id="debt_strategy"
              value={form.debt_strategy}
              onChange={(event) => update('debt_strategy', event.target.value as DebtStrategy)}
              className={inputClass}
            >
              <option value="snowball">Snowball — smallest balance first</option>
              <option value="avalanche">Avalanche — highest interest first</option>
            </select>
          </div>

          <div>
            <label htmlFor="extra_debt" className={labelClass}>
              Extra income → debt (%)
            </label>
            <input
              id="extra_debt"
              type="number"
              min={0}
              max={100}
              value={form.extra_income_rule.debt_pct}
              onChange={(event) =>
                update('extra_income_rule', {
                  ...form.extra_income_rule,
                  debt_pct: numberFrom(event),
                })
              }
              className={inputClass}
            />
          </div>

          <div>
            <label htmlFor="extra_leisure" className={labelClass}>
              Extra income → leisure (%)
            </label>
            <input
              id="extra_leisure"
              type="number"
              min={0}
              max={100}
              value={form.extra_income_rule.leisure_pct}
              onChange={(event) =>
                update('extra_income_rule', {
                  ...form.extra_income_rule,
                  leisure_pct: numberFrom(event),
                })
              }
              className={inputClass}
            />
          </div>
        </div>
      </section>

      <section className={cardClass}>
        <h2 className="text-sm font-semibold tracking-wide text-slate-300 uppercase">
          Points by difficulty
        </h2>
        <div className="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          {levelLabels.map((label, index) => (
            <div key={label}>
              <label htmlFor={`level-${index}`} className={labelClass}>
                {label}
              </label>
              <input
                id={`level-${index}`}
                type="number"
                min={0}
                max={10000}
                value={form.points_by_level[index] ?? 0}
                onChange={(event) => {
                  const next = [...form.points_by_level]
                  next[index] = numberFrom(event)
                  update('points_by_level', next)
                }}
                className={inputClass}
              />
            </div>
          ))}
        </div>
      </section>

      <section className={`${cardClass} grid gap-6 lg:grid-cols-2`}>
        <div>
          <h2 className="text-sm font-semibold tracking-wide text-slate-300 uppercase">
            Grace window
          </h2>
          <p className="mt-1 text-xs text-slate-500">
            Allow checking off yesterday&apos;s tasks until a configurable time.
          </p>
          <div className="mt-4 flex flex-wrap items-end gap-4">
            <label className="flex items-center gap-2 text-sm text-slate-300">
              <input
                type="checkbox"
                checked={form.grace_window.enabled}
                onChange={(event) =>
                  update('grace_window', {
                    ...form.grace_window,
                    enabled: event.target.checked,
                  })
                }
                className="h-4 w-4 rounded border-slate-600 bg-slate-950 text-indigo-500"
              />
              Enabled
            </label>

            <div>
              <label htmlFor="grace_until" className={labelClass}>
                Until
              </label>
              <input
                id="grace_until"
                type="time"
                value={form.grace_window.until}
                onChange={(event) =>
                  update('grace_window', { ...form.grace_window, until: event.target.value })
                }
                className={inputClass}
              />
            </div>
          </div>
        </div>

        <div>
          <h2 className="text-sm font-semibold tracking-wide text-slate-300 uppercase">Streaks</h2>
          <p className="mt-1 text-xs text-slate-500">
            Minimum daily completion keeps the streak alive and unlocks the multiplier.
          </p>
          <div className="mt-4 grid gap-4 sm:grid-cols-3">
            <div>
              <label htmlFor="streak_days" className={labelClass}>
                Days
              </label>
              <input
                id="streak_days"
                type="number"
                min={1}
                max={365}
                value={form.streak.days}
                onChange={(event) =>
                  update('streak', { ...form.streak, days: numberFrom(event) })
                }
                className={inputClass}
              />
            </div>

            <div>
              <label htmlFor="streak_pct" className={labelClass}>
                Min completion (%)
              </label>
              <input
                id="streak_pct"
                type="number"
                min={0}
                max={100}
                value={form.streak.min_completion_pct}
                onChange={(event) =>
                  update('streak', {
                    ...form.streak,
                    min_completion_pct: numberFrom(event),
                  })
                }
                className={inputClass}
              />
            </div>

            <div>
              <label htmlFor="streak_multiplier" className={labelClass}>
                Multiplier
              </label>
              <input
                id="streak_multiplier"
                type="number"
                min={1}
                max={5}
                step="0.1"
                value={form.streak.multiplier}
                onChange={(event) =>
                  update('streak', { ...form.streak, multiplier: numberFrom(event) })
                }
                className={inputClass}
              />
            </div>
          </div>
        </div>
      </section>

      {mutation.isError && (
        <p className="rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-300">
          {getErrorMessage(mutation.error)}
        </p>
      )}

      {mutation.isSuccess && (
        <p className="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-sm text-emerald-300">
          Settings saved.
        </p>
      )}

      <div className="max-w-xs">
        <button type="submit" disabled={mutation.isPending} className={primaryButtonClass}>
          {mutation.isPending ? 'Saving…' : 'Save settings'}
        </button>
      </div>
    </form>
  )
}
