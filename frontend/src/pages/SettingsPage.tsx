import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState, type ChangeEvent, type FormEvent, type ReactNode } from 'react'
import { useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { api, getErrorMessage } from '../lib/api'
import { useI18n } from '../i18n'
import { strategyDescriptions, strategyLabels, strategyOrder } from '../lib/format'
import {
  errorClass,
  helperClass,
  inputClass,
  labelClass,
  panelClass,
  primaryButtonClass,
  sectionCopyClass,
  sectionHeadingClass,
  successClass,
} from '../lib/styles'
import type { DebtStrategy, IncomeCycle, UserSettings } from '../lib/types'

const levelLabels = [
  'Level 1 · Routine base',
  'Level 2 · Medium discipline',
  'Level 3 · High effort',
  'Level 4 · Critical milestone',
]

async function fetchSettings(): Promise<UserSettings> {
  const response = await api.get<{ data: UserSettings }>('/settings')
  return response.data.data
}

interface SectionProps {
  title: string
  description: string
  children: ReactNode
}

function Section({ title, description, children }: SectionProps) {
  return (
    <section className={panelClass}>
      <div className="border-b border-line px-4 py-4 sm:px-6">
        <h2 className={sectionHeadingClass}>{title}</h2>
        <p className={sectionCopyClass}>{description}</p>
      </div>
      <div className="px-4 py-4 sm:px-6 sm:py-5">{children}</div>
    </section>
  )
}

export function SettingsPage() {
  const { t } = useI18n()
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
      queryClient.invalidateQueries({ queryKey: ['finance'] })
    },
  })

  if (query.isLoading || !form) {
    return <p className="text-sm text-muted">{t('Loading settings…')}</p>
  }

  if (query.isError) {
    return (
      <p role="alert" aria-live="polite" className={errorClass}>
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

  function updatePayday(index: number, value: number) {
    setForm((current) => {
      if (!current) return current
      const next = [...(current.paydays ?? [])]
      next[0] = next[0] ?? 15
      next[1] = next[1] ?? 30
      next[index] = Math.max(1, Math.min(31, Number.isFinite(value) ? Math.trunc(value) : 1))
      return { ...current, paydays: next }
    })
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (form) {
      mutation.mutate(form)
    }
  }

  return (
    <form onSubmit={handleSubmit} className="space-y-6">
      <header className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-sm font-medium text-brand">{t('Settings')}</p>
          <h1 className="mt-1 text-balance text-2xl font-semibold tracking-tight text-ink sm:text-3xl">
            {t('Your rules, in one place.')}
          </h1>
          <p className="mt-2 max-w-2xl text-sm leading-6 text-muted">
            {t(
              'These values drive the finance engine, the gamified calendar and the rewards store. Change them whenever your reality changes.',
            )}
          </p>
        </div>
      </header>

      <Section
        title={t('Money & income')}
        description={t('The baseline VeyraLife uses to read your cash flow.')}
      >
        <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <label htmlFor="occupation" className={labelClass}>
              {t('Occupation')}
            </label>
            <input
              id="occupation"
              type="text"
              maxLength={255}
              value={form.occupation ?? ''}
              onChange={(event) => update('occupation', event.target.value)}
              className={inputClass}
              placeholder={t('Software engineer')}
            />
            <p className={helperClass}>{t('What you do for a living.')}</p>
          </div>

          <div>
            <label htmlFor="currency" className={labelClass}>
              {t('Currency')}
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
            <p className={helperClass}>{t('Three-letter ISO code.')}</p>
          </div>

          <div>
            <label htmlFor="income_cycle" className={labelClass}>
              {t('Income cycle')}
            </label>
            <select
              id="income_cycle"
              value={form.income_cycle}
              onChange={(event) => {
                const cycle = event.target.value as IncomeCycle
                setForm((current) =>
                  current
                    ? {
                        ...current,
                        income_cycle: cycle,
                        paydays:
                          cycle === 'biweekly'
                            ? current.paydays && current.paydays.length >= 2
                              ? current.paydays
                              : [15, 30]
                            : [],
                      }
                    : current,
                )
              }}
              className={inputClass}
            >
              <option value="monthly">{t('Monthly')}</option>
              <option value="biweekly">{t('Biweekly')}</option>
              <option value="weekly">{t('Weekly')}</option>
            </select>
            <p className={helperClass}>{t('How often income lands.')}</p>
            {form.income_cycle === 'biweekly' ? (
              <div className="mt-3 space-y-2">
                <div className="grid grid-cols-2 gap-2">
                  <div>
                    <label htmlFor="payday_first" className={`${labelClass} text-xs`}>
                      {t('First payday')}
                    </label>
                    <input
                      id="payday_first"
                      type="number"
                      min={1}
                      max={31}
                      value={form.paydays?.[0] ?? 15}
                      onChange={(event) => updatePayday(0, Number(event.target.value))}
                      className={inputClass}
                    />
                  </div>
                  <div>
                    <label htmlFor="payday_second" className={`${labelClass} text-xs`}>
                      {t('Second payday')}
                    </label>
                    <input
                      id="payday_second"
                      type="number"
                      min={1}
                      max={31}
                      value={form.paydays?.[1] ?? 30}
                      onChange={(event) => updatePayday(1, Number(event.target.value))}
                      className={inputClass}
                    />
                  </div>
                </div>
                <p className={helperClass}>{t('Days of the month when you receive each paycheck.')}</p>
              </div>
            ) : null}
          </div>

          <div>
            <label htmlFor="pocket_budget" className={labelClass}>
              {t('Pocket budget / month')}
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
            <p className={helperClass}>{t('Personal spending cap.')}</p>
          </div>
        </div>
      </Section>

      <Section
        title={t('Debt payoff')}
        description={t(
          'The active method, how windfalls are split and the parameters behind the consolidation engine.',
        )}
      >
        <div className="grid gap-5 sm:grid-cols-3">
          <div>
            <label htmlFor="debt_strategy" className={labelClass}>
              {t('Strategy')}
            </label>
            <select
              id="debt_strategy"
              value={form.debt_strategy}
              onChange={(event) => update('debt_strategy', event.target.value as DebtStrategy)}
              className={inputClass}
            >
              {strategyOrder.map((strategy) => (
                <option key={strategy} value={strategy}>
                  {strategyLabels[strategy]}
                </option>
              ))}
            </select>
            <p className={helperClass}>{strategyDescriptions[form.debt_strategy]}</p>
          </div>

          <div>
            <label htmlFor="extra_debt" className={labelClass}>
              {t('Extra income to debt (%)')}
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
            <p className={helperClass}>{t('Share of windfalls to debt.')}</p>
          </div>

          <div>
            <label htmlFor="extra_leisure" className={labelClass}>
              {t('Extra income to leisure (%)')}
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
            <p className={helperClass}>{t('Share of windfalls to leisure.')}</p>
          </div>
        </div>

        <div className="mt-7 border-t border-line pt-6">
          <h3 className="text-sm font-semibold text-ink">{t('Consolidation engine')}</h3>
          <p className="mt-1 text-xs leading-5 text-muted">
            {t(
              'Strategic consolidation only merges debts above the threshold. With a single expensive debt it falls back to avalanche ordering.',
            )}
          </p>
          <div className="mt-4 grid gap-5 sm:grid-cols-3">
            <div>
              <label htmlFor="consolidation_threshold" className={labelClass}>
                {t('Threshold rate EA (%)')}
              </label>
              <input
                id="consolidation_threshold"
                type="number"
                min={0}
                max={100}
                step="0.1"
                value={form.debt_engine.consolidation_threshold_ea}
                onChange={(event) =>
                  update('debt_engine', {
                    ...form.debt_engine,
                    consolidation_threshold_ea: numberFrom(event),
                  })
                }
                className={inputClass}
              />
              <p className={helperClass}>{t('Debts above this rate are grouped.')}</p>
            </div>
            <div>
              <label htmlFor="consolidation_rate" className={labelClass}>
                {t('Consolidated rate EA (%)')}
              </label>
              <input
                id="consolidation_rate"
                type="number"
                min={0}
                max={100}
                step="0.1"
                value={form.debt_engine.consolidation_rate_ea}
                onChange={(event) =>
                  update('debt_engine', {
                    ...form.debt_engine,
                    consolidation_rate_ea: numberFrom(event),
                  })
                }
                className={inputClass}
              />
              <p className={helperClass}>{t('Rate applied to the merged balance.')}</p>
            </div>
            <div>
              <label htmlFor="max_projection_months" className={labelClass}>
                {t('Projection horizon (months)')}
              </label>
              <input
                id="max_projection_months"
                type="number"
                min={1}
                max={1200}
                value={form.debt_engine.max_projection_months}
                onChange={(event) =>
                  update('debt_engine', {
                    ...form.debt_engine,
                    max_projection_months: numberFrom(event),
                  })
                }
                className={inputClass}
              />
              <p className={helperClass}>{t('Cap for every simulation.')}</p>
            </div>
          </div>
        </div>
      </Section>

      <Section
        title={t('Points by difficulty')}
        description={t('Points awarded for each task level. Keep the ladder meaningful.')}
      >
        <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
          {levelLabels.map((label, index) => (
            <div key={label}>
              <label htmlFor={`level-${index}`} className={labelClass}>
                {t(label)}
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
      </Section>

      <Section
        title={t('Discipline')}
        description={t('The check-in window and the streak rules that protect your progress.')}
      >
        <div className="grid gap-8 lg:grid-cols-2">
          <div>
            <h3 className="text-sm font-semibold text-ink">{t('Grace window')}</h3>
            <p className="mt-1 text-xs leading-5 text-muted">
              {t("Allow checking off yesterday's tasks until a configurable time.")}
            </p>
            <div className="mt-4 grid gap-4 sm:grid-cols-2">
              <div>
                <span className={labelClass}>{t('Late check-in')}</span>
                <label className="flex items-center gap-2.5 rounded-lg border border-line bg-surface px-3.5 py-2.5 text-sm text-ink-soft">
                  <input
                    type="checkbox"
                    checked={form.grace_window.enabled}
                    onChange={(event) =>
                      update('grace_window', {
                        ...form.grace_window,
                        enabled: event.target.checked,
                      })
                    }
                    className="h-4 w-4 rounded border-line-strong accent-brand"
                  />
                  {t('Enabled')}
                </label>
              </div>

              <div>
                <label htmlFor="grace_until" className={labelClass}>
                  {t('Until')}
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

          <div className="lg:border-l lg:border-line lg:pl-8">
            <h3 className="text-sm font-semibold text-ink">{t('Streaks')}</h3>
            <p className="mt-1 text-xs leading-5 text-muted">
              {t('Minimum daily completion keeps the streak alive and unlocks the multiplier.')}
            </p>
            <div className="mt-4 grid gap-5 sm:grid-cols-3">
              <div>
                <label htmlFor="streak_days" className={labelClass}>
                  {t('Days')}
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
                  {t('Min completion (%)')}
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
                  {t('Multiplier')}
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
        </div>
      </Section>

      {form.vehicle && (
        <Section
          title="VeyraLife Auto"
          description="Umbrales del semáforo de mantenimiento, alertas legales, llantas y checklist antes de viajar. Todo el módulo VeyraLife Auto lee estos valores."
        >
          <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
            <div>
              <label htmlFor="vehicle_volume_unit" className={labelClass}>
                Unidad de volumen por defecto
              </label>
              <select
                id="vehicle_volume_unit"
                value={form.vehicle.default_volume_unit}
                onChange={(event) =>
                  update('vehicle', {
                    ...form.vehicle!,
                    default_volume_unit: event.target.value as 'gal' | 'l',
                  })
                }
                className={inputClass}
              >
                <option value="gal">Galones (gal)</option>
                <option value="l">Litros (L)</option>
              </select>
              <p className={helperClass}>Se usa al crear vehículos nuevos.</p>
            </div>
            <div>
              <label htmlFor="vehicle_near_km_pct" className={labelClass}>
                Semáforo: % de km para “próximo”
              </label>
              <input
                id="vehicle_near_km_pct"
                type="number"
                min={0}
                max={50}
                step="0.5"
                value={form.vehicle.near_km_pct}
                onChange={(event) =>
                  update('vehicle', { ...form.vehicle!, near_km_pct: numberFrom(event) })
                }
                className={inputClass}
              />
              <p className={helperClass}>Amarillo cuando falta menos de este % del intervalo.</p>
            </div>
            <div>
              <label htmlFor="vehicle_near_days" className={labelClass}>
                Semáforo: días para “próximo”
              </label>
              <input
                id="vehicle_near_days"
                type="number"
                min={0}
                max={365}
                value={form.vehicle.near_days}
                onChange={(event) =>
                  update('vehicle', { ...form.vehicle!, near_days: numberFrom(event) })
                }
                className={inputClass}
              />
              <p className={helperClass}>Amarillo cuando faltan estos días o menos.</p>
            </div>
            <div>
              <label htmlFor="vehicle_anomaly" className={labelClass}>
                Anomalía de consumo (%)
              </label>
              <input
                id="vehicle_anomaly"
                type="number"
                min={1}
                max={100}
                value={form.vehicle.consumption_anomaly_pct}
                onChange={(event) =>
                  update('vehicle', {
                    ...form.vehicle!,
                    consumption_anomaly_pct: numberFrom(event),
                  })
                }
                className={inputClass}
              />
              <p className={helperClass}>Caída de rendimiento que dispara alerta.</p>
            </div>
            <div>
              <label htmlFor="vehicle_doc_days" className={labelClass}>
                Avisos legales (días antes)
              </label>
              <input
                id="vehicle_doc_days"
                type="text"
                value={form.vehicle.document_warning_days.join(', ')}
                onChange={(event) =>
                  update('vehicle', {
                    ...form.vehicle!,
                    document_warning_days: event.target.value
                      .split(',')
                      .map((part) => Number(part.trim()))
                      .filter((value) => Number.isInteger(value) && value >= 0 && value <= 365),
                  })
                }
                className={inputClass}
                placeholder="30, 15, 7"
              />
              <p className={helperClass}>Separados por coma. Ej. 30, 15, 7.</p>
            </div>
            <div>
              <label htmlFor="vehicle_odometer_reminder" className={labelClass}>
                Recordatorio de odómetro (días)
              </label>
              <input
                id="vehicle_odometer_reminder"
                type="number"
                min={1}
                max={90}
                value={form.vehicle.odometer_reminder_days}
                onChange={(event) =>
                  update('vehicle', {
                    ...form.vehicle!,
                    odometer_reminder_days: numberFrom(event),
                  })
                }
                className={inputClass}
              />
              <p className={helperClass}>Días sin registros antes de avisar.</p>
            </div>
            <div>
              <label htmlFor="vehicle_rotation_km" className={labelClass}>
                Rotación de llantas (km)
              </label>
              <input
                id="vehicle_rotation_km"
                type="number"
                min={100}
                max={200000}
                value={form.vehicle.tire_rotation_km}
                onChange={(event) =>
                  update('vehicle', {
                    ...form.vehicle!,
                    tire_rotation_km: numberFrom(event),
                  })
                }
                className={inputClass}
              />
              <p className={helperClass}>Intervalo para el recordatorio de rotación.</p>
            </div>
            <div>
              <label htmlFor="vehicle_checklist_oil" className={labelClass}>
                Checklist: km para revisar aceite
              </label>
              <input
                id="vehicle_checklist_oil"
                type="number"
                min={100}
                max={100000}
                value={form.vehicle.checklist_oil_km}
                onChange={(event) =>
                  update('vehicle', {
                    ...form.vehicle!,
                    checklist_oil_km: numberFrom(event),
                  })
                }
                className={inputClass}
              />
              <p className={helperClass}>Se usa si no hay regla de aceite con intervalo en km.</p>
            </div>
            <div className="sm:col-span-2 lg:col-span-4">
              <label htmlFor="vehicle_checklist_items" className={labelClass}>
                Revisión visual “Antes de viajar” (una por línea)
              </label>
              <textarea
                id="vehicle_checklist_items"
                rows={4}
                value={form.vehicle.checklist_items.join('\n')}
                onChange={(event) =>
                  update('vehicle', {
                    ...form.vehicle!,
                    checklist_items: event.target.value
                      .split('\n')
                      .map((line) => line.trim())
                      .filter((line) => line !== ''),
                  })
                }
                className={inputClass}
              />
              <p className={helperClass}>
                Lista dinámica de puntos manuales que se marcan antes de salir a carretera.
              </p>
            </div>
          </div>
        </Section>
      )}

      {mutation.isError && (
        <p role="alert" aria-live="polite" className={errorClass}>
          {getErrorMessage(mutation.error)}
        </p>
      )}

      {mutation.isSuccess && (
        <p role="status" aria-live="polite" className={successClass}>
          {t('Settings saved.')}
        </p>
      )}

      <PrivacyAccountSection />

      <div className="sticky bottom-0 z-10 -mx-4 border-t border-line bg-paper/95 px-4 pb-[max(0.75rem,env(safe-area-inset-bottom))] pt-3 backdrop-blur sm:-mx-6 sm:px-6 lg:-mx-10 lg:px-10">
        <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
          <p className="text-xs leading-5 text-muted">
            {t('Changes apply the next time your plan is recalculated.')}
          </p>
          <button
            type="submit"
            disabled={mutation.isPending}
            className={`${primaryButtonClass} w-full sm:w-auto`}
          >
            {mutation.isPending ? t('Saving…') : t('Save settings')}
          </button>
        </div>
      </div>
    </form>
  )
}

function PrivacyAccountSection() {
  const { t } = useI18n()
  const { deleteAccount } = useAuth()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const [password, setPassword] = useState('')
  const [confirmed, setConfirmed] = useState(false)

  const mutation = useMutation({
    mutationFn: () => deleteAccount({ password, confirm_delete: true }),
    onSuccess: () => {
      setOpen(false)
      navigate('/login', { replace: true })
    },
  })

  function closeModal() {
    if (mutation.isPending) return
    setOpen(false)
    setPassword('')
    setConfirmed(false)
    mutation.reset()
  }

  return (
    <>
      <Section
        title={t('Privacy & account')}
        description={t('Manage your privacy, legal documents and account deletion.')}
      >
        <div className="flex flex-wrap items-center gap-3">
          <button
            type="button"
            className="inline-flex min-h-11 items-center justify-center rounded-lg border border-danger/40 bg-danger-soft px-4 py-2.5 text-sm font-semibold text-danger transition-colors hover:bg-danger/10 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-danger/20"
            onClick={() => setOpen(true)}
          >
            {t('Delete account')}
          </button>
          <a
            href="/privacidad"
            target="_blank"
            rel="noopener noreferrer"
            className="text-sm font-medium text-brand hover:underline"
          >
            {t('Privacy Policy')}
          </a>
          <a
            href="/terminos"
            target="_blank"
            rel="noopener noreferrer"
            className="text-sm font-medium text-brand hover:underline"
          >
            {t('Terms and Conditions')}
          </a>
        </div>
      </Section>

      {open ? (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
          role="dialog"
          aria-modal="true"
          aria-labelledby="delete-account-title"
          onKeyDown={(event) => {
            if (event.key === 'Escape') closeModal()
            if (event.key === 'Enter' && event.target instanceof HTMLInputElement) {
              event.preventDefault()
            }
          }}
        >
          <div className="w-full max-w-md rounded-xl border border-line bg-surface p-5 shadow-xl sm:p-6">
            <h2 id="delete-account-title" className="text-lg font-semibold text-ink">
              {t('Delete account')}
            </h2>
            <p className="mt-2 text-sm leading-6 text-ink-soft">
              {t(
                'This action is permanent and irreversible. We will delete your account, financial records, vehicle data, uploaded files and sessions forever.',
              )}
            </p>

            <div className="mt-4">
              <label htmlFor="delete-account-password" className={labelClass}>
                {t('Current password')}
              </label>
              <input
                id="delete-account-password"
                type="password"
                autoComplete="current-password"
                value={password}
                onChange={(event) => setPassword(event.target.value)}
                className={inputClass}
              />
            </div>

            <label className="mt-4 flex items-start gap-3 text-sm leading-6 text-ink-soft">
              <input
                id="delete-account-confirm"
                type="checkbox"
                checked={confirmed}
                onChange={(event) => setConfirmed(event.target.checked)}
                className="mt-1 h-4 w-4 shrink-0 rounded border-line-strong accent-danger"
              />
              <span>{t('Confirm deletion')}</span>
            </label>

            {mutation.isError ? (
              <p role="alert" className={`${errorClass} mt-4`}>
                {getErrorMessage(mutation.error)}
              </p>
            ) : null}

            <div className="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
              <button
                type="button"
                onClick={closeModal}
                disabled={mutation.isPending}
                className="inline-flex min-h-11 items-center justify-center rounded-lg border border-line-strong bg-surface px-4 py-2.5 text-sm font-semibold text-ink hover:bg-paper disabled:opacity-60"
              >
                {t('Cancel')}
              </button>
              <button
                type="button"
                disabled={!password || !confirmed || mutation.isPending}
                onClick={() => mutation.mutate()}
                className="inline-flex min-h-11 items-center justify-center rounded-lg bg-danger px-4 py-2.5 text-sm font-semibold text-white hover:bg-danger/90 disabled:cursor-not-allowed disabled:opacity-60"
              >
                {mutation.isPending ? t('Deleting...') : t('Delete my account permanently')}
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </>
  )
}
