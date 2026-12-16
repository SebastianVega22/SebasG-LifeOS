import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { api, getErrorMessage } from '../lib/api'
import {
  creditorLabels,
  formatDateTime,
  formatMoney,
  strategyDescriptions,
  strategyLabels,
} from '../lib/format'
import {
  errorClass,
  helperClass,
  inputClass,
  labelClass,
  primaryButtonClass,
  secondaryButtonClass,
  successClass,
} from '../lib/styles'
import type {
  AccountType,
  AiAnalysis,
  AiProfile,
  AiProfileDebt,
  CreditorType,
  DebtStrategy,
} from '../lib/types'
import { Badge, EmptyState, ErrorNote, PageHeader, Section } from '../components/ui'

const creditorOptions = Object.entries(creditorLabels) as [CreditorType, string][]
const accountTypeOptions: AccountType[] = ['checking', 'savings', 'cash']

async function fetchHistory(): Promise<AiAnalysis[]> {
  const response = await api.get<{ data: AiAnalysis[] }>('/ai/history')
  return response.data.data
}

const emptyProfile: AiProfile = {
  monthly_income: '0.00',
  extraordinary_income: '0.00',
  fixed_expenses: [],
  accounts: [],
  debts: [],
}

export function AdvisorPage() {
  const queryClient = useQueryClient()
  const [story, setStory] = useState('')
  const [analysis, setAnalysis] = useState<AiAnalysis | null>(null)
  const [profile, setProfile] = useState<AiProfile>(emptyProfile)
  const [message, setMessage] = useState<{ tone: 'error' | 'success'; text: string } | null>(null)

  const historyQuery = useQuery({ queryKey: ['ai', 'history'], queryFn: fetchHistory })

  const analyze = useMutation({
    mutationFn: async () => {
      const response = await api.post<{ data: AiAnalysis }>('/ai/onboarding/analyze', { story })
      return response.data.data
    },
    onSuccess: (data) => {
      setAnalysis(data)
      setProfile(normalizeProfile(data.profile))
      setMessage(null)
      queryClient.invalidateQueries({ queryKey: ['ai', 'history'] })
    },
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  const commit = useMutation({
    mutationFn: async () => {
      if (!analysis) return null
      const response = await api.post<{ data: { applied: { accounts: number; budgets: number; debts: number } } }>(
        '/ai/onboarding/commit',
        { analysis_id: analysis.id, profile },
      )
      return response.data.data
    },
    onSuccess: (data) => {
      if (!data) return
      setAnalysis((current) => (current ? { ...current, is_applied: true } : current))
      setMessage({
        tone: 'success',
        text: `Profile applied: ${data.applied.accounts} account(s), ${data.applied.budgets} budget category(ies) and ${data.applied.debts} debt(s) saved.`,
      })
      queryClient.invalidateQueries({ queryKey: ['finance'] })
      queryClient.invalidateQueries({ queryKey: ['ai', 'history'] })
    },
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  function handleAnalyze(event: FormEvent) {
    event.preventDefault()
    analyze.mutate()
  }

  function updateDebt(index: number, patch: Partial<AiProfileDebt>) {
    setProfile((current) => ({
      ...current,
      debts: current.debts.map((debt, position) => (position === index ? { ...debt, ...patch } : debt)),
    }))
  }

  function removeDebt(index: number) {
    setProfile((current) => ({
      ...current,
      debts: current.debts.filter((_, position) => position !== index),
    }))
  }

  function addDebt() {
    setProfile((current) => ({
      ...current,
      debts: [
        ...current.debts,
        {
          name: 'New debt',
          creditor_type: 'bank',
          current_balance: '0.00',
          interest_rate_ea: '0.00',
          min_payment: '0.00',
          emotional_stress_level: 1,
          keep_after_payoff: true,
          is_flexible: false,
        },
      ],
    }))
  }

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow="AI advisor"
        title="Tell your story. Get a plan."
        description="Write your financial situation in plain language. The assistant extracts your income, expenses, accounts and debts, recommends one of the five methods and lets you review everything before saving."
      />

      {message && (
        <p
          role={message.tone === 'error' ? 'alert' : 'status'}
          aria-live="polite"
          className={message.tone === 'error' ? errorClass : successClass}
        >
          {message.text}
        </p>
      )}

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1.05fr)_minmax(0,0.95fr)]">
        <Section
          title="Tell me about you"
          description="Include income, recurring expenses, accounts and every debt you can remember."
        >
          <form onSubmit={handleAnalyze}>
            <label htmlFor="story" className={labelClass}>
              Your financial story
            </label>
            <textarea
              id="story"
              required
              minLength={20}
              maxLength={8000}
              rows={9}
              value={story}
              onChange={(event) => setStory(event.target.value)}
              className={inputClass}
              placeholder="I earn 2,000,000 a month, pay 700,000 in rent, have a credit card with 3,000,000 at 28.5% EA and owe my mother 1,000,000 with no interest…"
            />
            <p className={helperClass}>
              More detail gives a better extraction. The raw story is stored only in your own analysis
              history.
            </p>
            <button
              type="submit"
              disabled={analyze.isPending}
              className={`${primaryButtonClass} mt-4`}
            >
              {analyze.isPending ? 'Analysing your story…' : 'Analyse my finances'}
            </button>
          </form>
        </Section>

        <Section title="How it works" description="What happens with your story.">
          <ol className="space-y-4 text-sm leading-6 text-ink-soft">
            <li>
              <strong className="font-semibold text-ink">1. Extraction.</strong> The assistant turns your
              narration into structured income, accounts, fixed expenses and debts. Missing values default
              to zero and are normalized on the server.
            </li>
            <li>
              <strong className="font-semibold text-ink">2. Recommendation.</strong> It proposes one of the
              five payoff methods, explains why and gives a first concrete action for this week.
            </li>
            <li>
              <strong className="font-semibold text-ink">3. Review &amp; save.</strong> You edit anything in
              the preview, then apply it atomically to your accounts, budgets and debts.
            </li>
          </ol>
          <div className="mt-5 grid gap-2">
            {(Object.keys(strategyLabels) as DebtStrategy[]).map((strategy) => (
              <div key={strategy} className="rounded-lg border border-line px-3.5 py-2.5">
                <p className="text-sm font-medium text-ink">{strategyLabels[strategy]}</p>
                <p className="text-xs leading-5 text-muted">{strategyDescriptions[strategy]}</p>
              </div>
            ))}
          </div>
        </Section>
      </div>

      {analyze.isError ? <ErrorNote message={getErrorMessage(analyze.error)} /> : null}

      {analysis ? (
        <div className="space-y-6">
          <Section
            title="Recommendation"
            description="Generated from your story and validated on the server."
            action={
              <Badge tone={analysis.is_applied ? 'success' : 'brand'}>
                {analysis.is_applied ? 'Applied' : 'Not applied yet'}
              </Badge>
            }
          >
            <div className="grid gap-6 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)]">
              <div>
                <p className="text-sm leading-6 text-ink-soft">{analysis.summary_message}</p>
                <div className="mt-4 rounded-lg border border-brand/25 bg-brand-soft/50 px-4 py-3">
                  <p className="text-xs font-medium text-brand">Recommended method</p>
                  <p className="mt-0.5 text-lg font-semibold text-ink">
                    {strategyLabels[analysis.recommended_method]}
                  </p>
                  <p className="mt-1 text-sm leading-6 text-ink-soft">{analysis.method_reason}</p>
                </div>
                <div className="mt-4 rounded-lg border border-accent/25 bg-accent-soft/60 px-4 py-3">
                  <p className="text-xs font-medium text-accent">First action</p>
                  <p className="mt-0.5 text-sm leading-6 text-ink-soft">{analysis.first_action}</p>
                </div>
              </div>

              <dl className="grid grid-cols-2 gap-x-6 gap-y-4 rounded-lg bg-paper px-4 py-4 text-sm">
                <div>
                  <dt className="text-xs text-muted">Monthly income</dt>
                  <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                    {formatMoney(profile.monthly_income, 'COP')}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-muted">Fixed expenses</dt>
                  <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                    {formatMoney(analysis.metrics.fixed_expenses, 'COP')}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-muted">Minimum payments</dt>
                  <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                    {formatMoney(analysis.metrics.minimum_payments, 'COP')}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-muted">Total debt</dt>
                  <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                    {formatMoney(analysis.metrics.total_debt, 'COP')}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-muted">Free cash flow</dt>
                  <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                    {formatMoney(analysis.metrics.free_cash_flow, 'COP')}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-muted">Attack power</dt>
                  <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                    {formatMoney(analysis.metrics.attack_power, 'COP')}
                  </dd>
                </div>
              </dl>
            </div>
          </Section>

          <Section
            title="Review &amp; edit"
            description="Adjust anything the assistant extracted before applying it to your account."
          >
            <div className="grid gap-5 sm:grid-cols-2">
              <div>
                <label htmlFor="ai-income" className={labelClass}>
                  Monthly income
                </label>
                <input
                  id="ai-income"
                  type="number"
                  min={0}
                  step="0.01"
                  value={profile.monthly_income}
                  onChange={(event) =>
                    setProfile((current) => ({ ...current, monthly_income: event.target.value }))
                  }
                  className={inputClass}
                />
              </div>
              <div>
                <label htmlFor="ai-extra" className={labelClass}>
                  Extraordinary income
                </label>
                <input
                  id="ai-extra"
                  type="number"
                  min={0}
                  step="0.01"
                  value={profile.extraordinary_income}
                  onChange={(event) =>
                    setProfile((current) => ({
                      ...current,
                      extraordinary_income: event.target.value,
                    }))
                  }
                  className={inputClass}
                />
              </div>
            </div>

            <div className="mt-6">
              <div className="flex items-center justify-between gap-3">
                <h3 className="text-sm font-semibold text-ink">Fixed expenses</h3>
                <button
                  type="button"
                  onClick={() =>
                    setProfile((current) => ({
                      ...current,
                      fixed_expenses: [...current.fixed_expenses, { name: 'New expense', monthly_limit: '0.00' }],
                    }))
                  }
                  className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
                >
                  Add expense
                </button>
              </div>
              {profile.fixed_expenses.length === 0 ? (
                <p className="mt-2 text-sm text-muted">No fixed expenses extracted.</p>
              ) : (
                <ul className="mt-3 space-y-2">
                  {profile.fixed_expenses.map((expense, index) => (
                    <li key={`expense-${index}`} className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_9rem_auto]">
                      <input
                        aria-label={`Expense ${index + 1} name`}
                        value={expense.name}
                        onChange={(event) =>
                          setProfile((current) => ({
                            ...current,
                            fixed_expenses: current.fixed_expenses.map((item, position) =>
                              position === index ? { ...item, name: event.target.value } : item,
                            ),
                          }))
                        }
                        className={inputClass}
                      />
                      <input
                        aria-label={`Expense ${index + 1} monthly limit`}
                        type="number"
                        min={0}
                        step="0.01"
                        value={expense.monthly_limit}
                        onChange={(event) =>
                          setProfile((current) => ({
                            ...current,
                            fixed_expenses: current.fixed_expenses.map((item, position) =>
                              position === index
                                ? { ...item, monthly_limit: event.target.value }
                                : item,
                            ),
                          }))
                        }
                        className={inputClass}
                      />
                      <button
                        type="button"
                        onClick={() =>
                          setProfile((current) => ({
                            ...current,
                            fixed_expenses: current.fixed_expenses.filter(
                              (_, position) => position !== index,
                            ),
                          }))
                        }
                        className={`${secondaryButtonClass} px-3`}
                        aria-label={`Remove ${expense.name}`}
                      >
                        Remove
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>

            <div className="mt-6">
              <div className="flex items-center justify-between gap-3">
                <h3 className="text-sm font-semibold text-ink">Accounts</h3>
                <button
                  type="button"
                  onClick={() =>
                    setProfile((current) => ({
                      ...current,
                      accounts: [
                        ...current.accounts,
                        { name: 'New account', type: 'checking', balance: '0.00' },
                      ],
                    }))
                  }
                  className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
                >
                  Add account
                </button>
              </div>
              {profile.accounts.length === 0 ? (
                <p className="mt-2 text-sm text-muted">No accounts extracted.</p>
              ) : (
                <ul className="mt-3 space-y-2">
                  {profile.accounts.map((account, index) => (
                    <li key={`account-${index}`} className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_8rem_9rem_auto]">
                      <input
                        aria-label={`Account ${index + 1} name`}
                        value={account.name}
                        onChange={(event) =>
                          setProfile((current) => ({
                            ...current,
                            accounts: current.accounts.map((item, position) =>
                              position === index ? { ...item, name: event.target.value } : item,
                            ),
                          }))
                        }
                        className={inputClass}
                      />
                      <select
                        aria-label={`Account ${index + 1} type`}
                        value={account.type}
                        onChange={(event) =>
                          setProfile((current) => ({
                            ...current,
                            accounts: current.accounts.map((item, position) =>
                              position === index
                                ? { ...item, type: event.target.value as AccountType }
                                : item,
                            ),
                          }))
                        }
                        className={inputClass}
                      >
                        {accountTypeOptions.map((type) => (
                          <option key={type} value={type}>
                            {type}
                          </option>
                        ))}
                      </select>
                      <input
                        aria-label={`Account ${index + 1} balance`}
                        type="number"
                        step="0.01"
                        value={account.balance}
                        onChange={(event) =>
                          setProfile((current) => ({
                            ...current,
                            accounts: current.accounts.map((item, position) =>
                              position === index ? { ...item, balance: event.target.value } : item,
                            ),
                          }))
                        }
                        className={inputClass}
                      />
                      <button
                        type="button"
                        onClick={() =>
                          setProfile((current) => ({
                            ...current,
                            accounts: current.accounts.filter((_, position) => position !== index),
                          }))
                        }
                        className={`${secondaryButtonClass} px-3`}
                        aria-label={`Remove ${account.name}`}
                      >
                        Remove
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>

            <div className="mt-6">
              <div className="flex items-center justify-between gap-3">
                <h3 className="text-sm font-semibold text-ink">Debts</h3>
                <button
                  type="button"
                  onClick={addDebt}
                  className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
                >
                  Add debt
                </button>
              </div>
              {profile.debts.length === 0 ? (
                <p className="mt-2 text-sm text-muted">No debts extracted.</p>
              ) : (
                <ul className="mt-3 space-y-3">
                  {profile.debts.map((debt, index) => (
                    <li key={`debt-${index}`} className="rounded-lg border border-line p-3.5">
                      <div className="grid gap-3 sm:grid-cols-2">
                        <div>
                          <label className={helperClass}>Name</label>
                          <input
                            value={debt.name}
                            onChange={(event) => updateDebt(index, { name: event.target.value })}
                            className={inputClass}
                          />
                        </div>
                        <div>
                          <label className={helperClass}>Creditor type</label>
                          <select
                            value={debt.creditor_type}
                            onChange={(event) =>
                              updateDebt(index, { creditor_type: event.target.value as CreditorType })
                            }
                            className={inputClass}
                          >
                            {creditorOptions.map(([value, label]) => (
                              <option key={value} value={value}>
                                {label}
                              </option>
                            ))}
                          </select>
                        </div>
                        <div>
                          <label className={helperClass}>Balance</label>
                          <input
                            type="number"
                            min={0}
                            step="0.01"
                            value={debt.current_balance}
                            onChange={(event) => updateDebt(index, { current_balance: event.target.value })}
                            className={inputClass}
                          />
                        </div>
                        <div>
                          <label className={helperClass}>Rate EA (%)</label>
                          <input
                            type="number"
                            min={0}
                            max={100}
                            step="0.01"
                            value={debt.interest_rate_ea}
                            onChange={(event) => updateDebt(index, { interest_rate_ea: event.target.value })}
                            className={inputClass}
                          />
                        </div>
                        <div>
                          <label className={helperClass}>Minimum payment</label>
                          <input
                            type="number"
                            min={0}
                            step="0.01"
                            value={debt.min_payment}
                            onChange={(event) => updateDebt(index, { min_payment: event.target.value })}
                            className={inputClass}
                          />
                        </div>
                        <div>
                          <label className={helperClass}>Emotional stress (1–5)</label>
                          <input
                            type="number"
                            min={1}
                            max={5}
                            value={debt.emotional_stress_level}
                            onChange={(event) =>
                              updateDebt(index, {
                                emotional_stress_level: Number(event.target.value) || 1,
                              })
                            }
                            className={inputClass}
                          />
                        </div>
                      </div>
                      <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
                        <div className="flex flex-wrap gap-5 text-sm text-ink-soft">
                          <label className="flex items-center gap-2">
                            <input
                              type="checkbox"
                              checked={debt.keep_after_payoff}
                              onChange={(event) =>
                                updateDebt(index, { keep_after_payoff: event.target.checked })
                              }
                              className="h-4 w-4 rounded border-line-strong accent-brand"
                            />
                            Keep product open
                          </label>
                          <label className="flex items-center gap-2">
                            <input
                              type="checkbox"
                              checked={debt.is_flexible}
                              onChange={(event) =>
                                updateDebt(index, { is_flexible: event.target.checked })
                              }
                              className="h-4 w-4 rounded border-line-strong accent-brand"
                            />
                            Flexible terms
                          </label>
                        </div>
                        <button
                          type="button"
                          onClick={() => removeDebt(index)}
                          className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
                        >
                          Remove debt
                        </button>
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </div>

            <div className="mt-6 flex flex-wrap items-center gap-3 border-t border-line pt-5">
              <button
                type="button"
                onClick={() => commit.mutate()}
                disabled={commit.isPending || analysis.is_applied}
                className={primaryButtonClass}
              >
                {commit.isPending
                  ? 'Applying…'
                  : analysis.is_applied
                    ? 'Already applied'
                    : 'Apply to my profile'}
              </button>
              <p className="text-xs leading-5 text-muted">
                Accounts and budgets are upserted by name; debts are upserted by name and reset to active.
              </p>
            </div>
          </Section>
        </div>
      ) : null}

      <Section title="Analysis history" description="Your latest 20 story analyses.">
        {historyQuery.isLoading ? (
          <p className="text-sm text-muted">Loading history…</p>
        ) : historyQuery.isError ? (
          <ErrorNote message={getErrorMessage(historyQuery.error)} />
        ) : (historyQuery.data?.length ?? 0) === 0 ? (
          <EmptyState
            title="No analyses yet"
            description="Your first story analysis will appear here with its recommended method and date."
          />
        ) : (
          <ul className="space-y-3">
            {historyQuery.data?.map((item) => (
              <li
                key={item.id}
                className="rounded-lg border border-line px-4 py-3.5"
              >
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-sm font-semibold text-ink">
                      {strategyLabels[item.recommended_method]}
                    </span>
                    <Badge tone={item.is_applied ? 'success' : 'neutral'}>
                      {item.is_applied ? 'Applied' : 'Preview only'}
                    </Badge>
                  </div>
                  <span className="text-xs text-muted">{formatDateTime(item.created_at)}</span>
                </div>
                <p className="mt-1.5 text-sm leading-6 text-ink-soft">{item.summary_message}</p>
                {item.first_action ? (
                  <p className="mt-1 text-xs leading-5 text-muted">First action: {item.first_action}</p>
                ) : null}
              </li>
            ))}
          </ul>
        )}
      </Section>
    </div>
  )
}

function normalizeProfile(profile: AiProfile | null | undefined): AiProfile {
  if (!profile) return emptyProfile

  return {
    monthly_income: profile.monthly_income ?? '0.00',
    extraordinary_income: profile.extraordinary_income ?? '0.00',
    fixed_expenses: (profile.fixed_expenses ?? []).map((expense) => ({
      name: expense.name ?? 'Fixed expense',
      monthly_limit: expense.monthly_limit ?? '0.00',
    })),
    accounts: (profile.accounts ?? []).map((account) => ({
      name: account.name ?? 'Account',
      type: account.type ?? 'checking',
      balance: account.balance ?? '0.00',
    })),
    debts: (profile.debts ?? []).map((debt) => ({
      name: debt.name ?? 'Debt',
      creditor_type: debt.creditor_type ?? 'bank',
      current_balance: debt.current_balance ?? '0.00',
      interest_rate_ea: debt.interest_rate_ea ?? '0.00',
      min_payment: debt.min_payment ?? '0.00',
      emotional_stress_level: debt.emotional_stress_level ?? 1,
      keep_after_payoff: debt.keep_after_payoff ?? true,
      is_flexible: debt.is_flexible ?? false,
    })),
  }
}
