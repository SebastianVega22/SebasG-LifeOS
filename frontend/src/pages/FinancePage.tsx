import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState, type FormEvent } from 'react'
import { useSearchParams } from 'react-router-dom'
import { FinanceRecommendations } from '../components/FinanceRecommendations'
import { FinanceSubnav, type FinanceSection } from '../components/FinanceSubnav'
import { api, getErrorMessage } from '../lib/api'
import {
  creditorLabels,
  formatDate,
  formatMoney,
  formatPercent,
  strategyLabels,
} from '../lib/format'
import {
  helperClass,
  inputClass,
  labelClass,
  primaryButtonClass,
  secondaryButtonClass,
  successClass,
} from '../lib/styles'
import type {
  CreditorType,
  DebtsResponse,
  FinanceSummary,
  PaymentMethods,
  Transaction,
} from '../lib/types'
import { Badge, EmptyState, ErrorNote, PageHeader, Progress, Section, Stat } from '../components/ui'
import { useI18n } from '../i18n'
import { MonthlyCheckPanel } from './MonthlyCheckPanel'

const accountTypes = [
  { value: 'checking', label: 'Checking' },
  { value: 'savings', label: 'Savings' },
  { value: 'cash', label: 'Cash' },
] as const

const budgetTypes = [
  { value: 'fixed_expense', label: 'Fixed expense' },
  { value: 'variable_expense', label: 'Variable expense' },
  { value: 'leisure_rewards', label: 'Leisure & rewards' },
] as const

const creditorOptions = Object.entries(creditorLabels) as [CreditorType, string][]

type TxType = 'income' | 'expense' | 'debt_payment'

interface Message {
  tone: 'error' | 'success'
  text: string
}

async function fetchSummary(): Promise<FinanceSummary> {
  const response = await api.get<{ data: FinanceSummary }>('/finance/dashboard')
  return response.data.data
}

async function fetchDebts(): Promise<DebtsResponse> {
  const response = await api.get<{ data: DebtsResponse }>('/finance/debts')
  return response.data.data
}

async function fetchTransactions(): Promise<Transaction[]> {
  const response = await api.get<{ data: Transaction[] }>('/finance/transactions')
  return response.data.data
}

async function fetchPaymentMethods(): Promise<PaymentMethods> {
  const response = await api.get<{ data: PaymentMethods }>('/finance/payment-methods')
  return response.data.data
}

const financeSections: FinanceSection[] = [
  'overview',
  'movements',
  'accounts',
  'budgets',
  'debts',
  'monthly-check',
]

export function FinancePage() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [searchParams] = useSearchParams()
  const [message, setMessage] = useState<Message | null>(null)
  const requestedSection = searchParams.get('section') ?? 'overview'
  const activeSection: FinanceSection = financeSections.includes(
    requestedSection as FinanceSection,
  )
    ? (requestedSection as FinanceSection)
    : 'overview'

  useEffect(() => {
    window.scrollTo({ top: 0 })
  }, [activeSection])

  const summaryQuery = useQuery({ queryKey: ['finance', 'dashboard'], queryFn: fetchSummary })
  const debtsQuery = useQuery({ queryKey: ['finance', 'debts'], queryFn: fetchDebts })
  const transactionsQuery = useQuery({ queryKey: ['finance', 'transactions'], queryFn: fetchTransactions })
  const paymentMethodsQuery = useQuery({
    queryKey: ['finance', 'payment-methods'],
    queryFn: fetchPaymentMethods,
  })

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['finance'] })
    queryClient.invalidateQueries({ queryKey: ['rewards'] })
  }

  const summary = summaryQuery.data
  const currency = summary?.currency ?? 'COP'

  if (summaryQuery.isLoading) {
    return <p className="text-sm text-muted">{t('Loading your finances…')}</p>
  }

  if (summaryQuery.isError || !summary) {
    return <ErrorNote message={getErrorMessage(summaryQuery.error)} />
  }

  const paymentMethods = paymentMethodsQuery.data ?? { accounts: [], cards: [] }

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow={t('Finance')}
        title={t('Your money at a glance.')}
        description={t(
          'Liquidity, monthly flow and debt attack power come from your real accounts, budgets and debts. Every number updates when you record a movement.',
        )}
      />

      {message && (
        <p
          role={message.tone === 'error' ? 'alert' : 'status'}
          aria-live="polite"
          className={message.tone === 'error' ? 'rounded-lg border border-danger/25 bg-danger-soft px-3.5 py-3 text-sm leading-6 text-danger' : successClass}
        >
          {message.text}
        </p>
      )}

      <FinanceSubnav active={activeSection} />

      <div className={activeSection === 'overview' ? 'space-y-6' : 'hidden'}>
      <div className="grid grid-cols-2 gap-3 sm:gap-4 sm:grid-cols-2 xl:grid-cols-5">
        <Stat
          label={t('Liquidity')}
          value={formatMoney(summary.liquidity, currency)}
          hint={
            summary.accounts.length === 1
              ? t('Across {count} account', { count: summary.accounts.length })
              : t('Across {count} accounts', { count: summary.accounts.length })
          }
        />
        <Stat
          label={t('Available credit')}
          value={formatMoney(summary.credit_available, currency)}
          hint={
            summary.credit_cards === 1
              ? t('{count} credit card · shown apart from cash', { count: summary.credit_cards })
              : t('{count} credit cards · shown apart from cash', { count: summary.credit_cards })
          }
        />
        <Stat
          label={t('Monthly income')}
          value={formatMoney(summary.monthly_income, currency)}
          hint={
            summary.extraordinary_income !== '0.00'
              ? t('Plus {amount} extraordinary', {
                  amount: formatMoney(summary.extraordinary_income, currency),
                })
              : t('Recurring income recorded this month')
          }
        />
        <Stat
          label={t('Free cash flow')}
          value={formatMoney(summary.free_cash_flow, currency)}
          tone={Number(summary.free_cash_flow) < 0 ? 'danger' : 'neutral'}
          hint={t('After {fixed} fixed and {minimums} minimums', {
            fixed: formatMoney(summary.fixed_expenses, currency),
            minimums: formatMoney(summary.minimum_payments, currency),
          })}
        />
        <Stat
          label={t('Attack power')}
          value={formatMoney(summary.attack_power, currency)}
          tone={Number(summary.attack_power) > 0 ? 'accent' : 'neutral'}
          hint={t('Extra money above your {amount} pocket budget', {
            amount: formatMoney(summary.pocket_budget, currency),
          })}
          className="col-span-2 sm:col-span-1"
        />
      </div>

      <FinanceRecommendations />

      <div className="grid gap-6">
        <Section
          title={t('Debt snapshot')}
          description={t('Active strategy: {strategy}.', {
            strategy: strategyLabels[summary.strategy],
          })}
          action={
            <Badge tone="brand">
              {summary.debt.count === 1
                ? t('{count} active debt', { count: summary.debt.count })
                : t('{count} active debts', { count: summary.debt.count })}
            </Badge>
          }
        >
          <dl className="grid gap-x-8 gap-y-4 sm:grid-cols-3">
            <div>
              <dt className="text-xs font-medium text-muted">{t('Total balance')}</dt>
              <dd className="mt-1 text-xl font-semibold tabular-nums text-ink">
                {formatMoney(summary.debt.total_balance, currency)}
              </dd>
            </div>
            <div>
              <dt className="text-xs font-medium text-muted">{t('Highest rate')}</dt>
              <dd className="mt-1 text-xl font-semibold tabular-nums text-ink">
                {summary.debt.highest_rate === null ? '—' : `${summary.debt.highest_rate}% EA`}
              </dd>
            </div>
            <div>
              <dt className="text-xs font-medium text-muted">{t('Minimums / month')}</dt>
              <dd className="mt-1 text-xl font-semibold tabular-nums text-ink">
                {formatMoney(summary.minimum_payments, currency)}
              </dd>
            </div>
          </dl>

          <div className="mt-5">
            <p className="text-sm font-medium text-ink">{t('Budgets this month')}</p>
            {summary.budgets.length === 0 ? (
              <p className="mt-1 text-sm text-muted">{t('No budget categories yet.')}</p>
            ) : (
              <ul className="mt-3 space-y-4">
                {summary.budgets.map((budget) => (
                  <li key={budget.id}>
                    <div className="flex items-baseline justify-between gap-3 text-sm">
                      <span className="font-medium text-ink">{budget.name}</span>
                      <span className="text-muted tabular-nums">
                        {formatMoney(budget.spent, currency)} / {formatMoney(budget.monthly_limit, currency)}
                      </span>
                    </div>
                    <div className="mt-1.5 flex items-center gap-3">
                      <Progress
                        pct={budget.used_pct}
                        tone={budget.is_over_alert ? 'danger' : 'brand'}
                        label={t('{name} budget used', { name: budget.name })}
                      />
                      <span className="w-12 shrink-0 text-right text-xs text-muted tabular-nums">
                        {formatPercent(budget.used_pct)}
                      </span>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </Section>
      </div>
      </div>

      <div className={activeSection === 'accounts' ? 'space-y-6' : 'hidden'}>
        <Section
          title={t('Accounts')}
          description={t('Balances available for your daily operations.')}
        >
          {summary.accounts.length === 0 ? (
            <EmptyState
              title={t('No accounts yet')}
              description={t('Add your first account below.')}
            />
          ) : (
            <ul className="space-y-3">
              {summary.accounts.map((account) => {
                const typeLabel =
                  account.type === 'checking'
                    ? t('Checking')
                    : account.type === 'savings'
                      ? t('Savings')
                      : t('Cash')

                return (
                  <li
                    key={account.id}
                    className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-line px-3.5 py-3"
                  >
                    <div className="min-w-0">
                      <p className="break-words font-medium text-ink">{account.name}</p>
                      <p className="text-xs text-muted">{typeLabel}</p>
                    </div>
                    <p className="shrink-0 font-semibold tabular-nums text-ink">
                      {formatMoney(account.balance, currency)}
                    </p>
                  </li>
                )
              })}
            </ul>
          )}
        </Section>

        <div id="accounts" className="scroll-mt-28">
          <AccountForm
            onDone={(text) => {
              setMessage({ tone: 'success', text })
              invalidate()
            }}
            onError={(text) => setMessage({ tone: 'error', text })}
          />
        </div>
      </div>

      <div className={activeSection === 'budgets' ? 'space-y-6' : 'hidden'}>
        <Section
          title={t('Budgets this month')}
          description={t('Spending limits and current usage.')}
        >
          {summary.budgets.length === 0 ? (
            <EmptyState
              title={t('No budget categories yet.')}
              description={t('Add your first budget below.')}
            />
          ) : (
            <ul className="space-y-4">
              {summary.budgets.map((budget) => (
                <li key={budget.id}>
                  <div className="flex items-baseline justify-between gap-3 text-sm">
                    <span className="font-medium text-ink">{budget.name}</span>
                    <span className="text-muted tabular-nums">
                      {formatMoney(budget.spent, currency)} / {formatMoney(budget.monthly_limit, currency)}
                    </span>
                  </div>
                  <div className="mt-1.5 flex items-center gap-3">
                    <Progress
                      pct={budget.used_pct}
                      tone={budget.is_over_alert ? 'danger' : 'brand'}
                      label={t('{name} budget used', { name: budget.name })}
                    />
                    <span className="w-12 shrink-0 text-right text-xs text-muted tabular-nums">
                      {formatPercent(budget.used_pct)}
                    </span>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Section>

        <BudgetForm
          onDone={(text) => {
            setMessage({ tone: 'success', text })
            invalidate()
          }}
          onError={(text) => setMessage({ tone: 'error', text })}
        />
      </div>

      <div className={activeSection === 'debts' ? 'space-y-6' : 'hidden'}>
      <Section
        title={t('Debts')}
        description={t('Ranked with your active strategy. Record a payment to reduce a balance; paying it off triggers the close protocol.')}
      >
        {debtsQuery.isLoading ? (
          <p className="text-sm text-muted">{t('Loading debts…')}</p>
        ) : (debtsQuery.data?.debts.length ?? 0) === 0 ? (
          <EmptyState
            title={t('No debts recorded')}
            description={t('Add a debt below or run the AI onboarding to extract them from your story.')}
          />
        ) : (
          <>
            <ul className="space-y-3 md:hidden">
              {debtsQuery.data?.debts.map((debt) => (
                <li key={debt.id} className="rounded-lg border border-line p-3.5">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="break-words font-medium text-ink">{debt.name}</span>
                        {debt.projection_rank ? (
                          <Badge tone="neutral">#{debt.projection_rank}</Badge>
                        ) : null}
                      </div>
                      <p className="mt-0.5 text-xs text-muted">
                        {creditorLabels[debt.creditor_type]}
                      </p>
                      {debt.is_credit_card || debt.keep_after_payoff ? (
                        <div className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted">
                          {debt.is_credit_card ? (
                            <span className="font-medium text-brand">
                              {t('Credit card')}
                              {debt.credit_limit
                                ? ` · ${t('limit {amount}', {
                                    amount: formatMoney(debt.credit_limit, currency),
                                  })}`
                                : ''}
                            </span>
                          ) : null}
                          {debt.keep_after_payoff ? <span>{t('Keep product open')}</span> : null}
                        </div>
                      ) : null}
                    </div>
                    <Badge tone={debt.status === 'active' ? 'brand' : 'success'}>
                      {debt.status === 'active'
                        ? t('Active')
                        : debt.status === 'paid_off'
                          ? t('Paid off')
                          : t('Closed')}
                    </Badge>
                  </div>
                  <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Balance')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink">
                        {formatMoney(debt.current_balance, currency)}
                      </dd>
                    </div>
                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Rate EA')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink-soft">
                        {debt.interest_rate_ea}%
                      </dd>
                    </div>
                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Min payment')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink-soft">
                        {formatMoney(debt.min_payment, currency)}
                      </dd>
                    </div>
                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Stress')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink-soft">
                        {debt.emotional_stress_level}/5
                      </dd>
                    </div>
                  </dl>
                </li>
              ))}
            </ul>

            <div className="hidden overflow-x-auto md:block">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead className="text-xs text-muted">
                <tr className="border-b border-line">
                  <th className="py-2 pr-4 font-medium">{t('Debt')}</th>
                  <th className="py-2 pr-4 font-medium">{t('Creditor')}</th>
                  <th className="py-2 pr-4 text-right font-medium">{t('Balance')}</th>
                  <th className="py-2 pr-4 text-right font-medium">{t('Rate EA')}</th>
                  <th className="py-2 pr-4 text-right font-medium">{t('Min payment')}</th>
                  <th className="py-2 pr-4 text-right font-medium">{t('Stress')}</th>
                  <th className="py-2 pr-4 font-medium">{t('Status')}</th>
                </tr>
              </thead>
              <tbody>
                {debtsQuery.data?.debts.map((debt) => (
                  <tr key={debt.id} className="border-b border-line/70 last:border-b-0">
                    <td className="py-3 pr-4">
                      <div className="flex items-center gap-2">
                        <span className="font-medium text-ink">{debt.name}</span>
                        {debt.projection_rank ? (
                          <Badge tone="neutral">#{debt.projection_rank}</Badge>
                        ) : null}
                      </div>
                      <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted">
                        {debt.is_credit_card ? (
                          <span className="font-medium text-brand">
                            {t('Credit card')}
                            {debt.credit_limit
                              ? ` · ${t('limit {amount}', {
                                  amount: formatMoney(debt.credit_limit, currency),
                                })}`
                              : ''}
                          </span>
                        ) : null}
                        {debt.keep_after_payoff ? <span>{t('Keep product open')}</span> : null}
                      </div>
                    </td>
                    <td className="py-3 pr-4 text-ink-soft">{creditorLabels[debt.creditor_type]}</td>
                    <td className="py-3 pr-4 text-right tabular-nums text-ink">
                      {formatMoney(debt.current_balance, currency)}
                    </td>
                    <td className="py-3 pr-4 text-right tabular-nums text-ink-soft">
                      {debt.interest_rate_ea}%
                    </td>
                    <td className="py-3 pr-4 text-right tabular-nums text-ink-soft">
                      {formatMoney(debt.min_payment, currency)}
                    </td>
                    <td className="py-3 pr-4 text-right tabular-nums text-ink-soft">
                      {debt.emotional_stress_level}/5
                    </td>
                    <td className="py-3 pr-4">
                      <Badge tone={debt.status === 'active' ? 'brand' : 'success'}>
                        {debt.status === 'active'
                          ? t('Active')
                          : debt.status === 'paid_off'
                            ? t('Paid off')
                            : t('Closed')}
                      </Badge>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            </div>
          </>
        )}
      </Section>
      </div>

      <div className={activeSection === 'monthly-check' ? 'space-y-6' : 'hidden'}>
        <MonthlyCheckPanel currency={currency} />
      </div>

      <div className={activeSection === 'debts' ? 'space-y-6' : 'hidden'}>
        <DebtForm
          onDone={(text) => {
            setMessage({ tone: 'success', text })
            invalidate()
          }}
          onError={(text) => setMessage({ tone: 'error', text })}
        />
      </div>

      <div className={activeSection === 'movements' ? 'space-y-6' : 'hidden'}>
        <TransactionForm
          methods={paymentMethods}
          debts={debtsQuery.data?.debts ?? []}
          currency={currency}
          onDone={(text) => {
            setMessage({ tone: 'success', text })
            invalidate()
          }}
          onError={(text) => setMessage({ tone: 'error', text })}
        />
      </div>

      <div className={activeSection === 'movements' ? 'space-y-6' : 'hidden'}>
      <Section
        title={t('Recent movements')}
        description={t('Latest 50 transactions across accounts, budgets and debts.')}
      >
        {transactionsQuery.isLoading ? (
          <p className="text-sm text-muted">{t('Loading transactions…')}</p>
        ) : (transactionsQuery.data?.length ?? 0) === 0 ? (
          <EmptyState
            title={t('No movements yet')}
            description={t('Record an income, an expense or a debt payment above and it will show up here.')}
          />
        ) : (
          <>
            <ul className="space-y-3 md:hidden">
              {transactionsQuery.data?.map((transaction) => (
                <li key={transaction.id} className="rounded-lg border border-line p-3.5">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words text-sm font-medium text-ink">
                        {transaction.description}
                        {transaction.is_extraordinary ? (
                          <span className="ml-2 text-xs font-normal text-accent">
                            {t('Extraordinary')}
                          </span>
                        ) : null}
                      </p>
                      <p className="mt-1 text-xs leading-5 text-muted">
                        {formatDate(transaction.transaction_date)}
                        {' · '}
                        {transaction.account?.name ?? '—'}
                      </p>
                    </div>
                    <p
                      className={`shrink-0 text-sm font-semibold tabular-nums ${
                        transaction.type === 'income' ? 'text-success' : 'text-ink'
                      }`}
                    >
                      {transaction.type === 'income' ? '+' : '−'}
                      {formatMoney(transaction.amount, currency)}
                    </p>
                  </div>
                  <div className="mt-2">
                    <Badge
                      tone={
                        transaction.type === 'income'
                          ? 'success'
                          : transaction.type === 'debt_payment'
                            ? 'accent'
                            : 'neutral'
                      }
                    >
                      {transaction.type === 'debt_payment'
                        ? t('Debt payment')
                        : transaction.type === 'income'
                          ? t('Income')
                          : t('Expense')}
                    </Badge>
                  </div>
                </li>
              ))}
            </ul>

            <div className="hidden overflow-x-auto md:block">
            <table className="w-full min-w-[680px] text-left text-sm">
              <thead className="text-xs text-muted">
                <tr className="border-b border-line">
                  <th className="py-2 pr-4 font-medium">{t('Date')}</th>
                  <th className="py-2 pr-4 font-medium">{t('Description')}</th>
                  <th className="py-2 pr-4 font-medium">{t('Type')}</th>
                  <th className="py-2 pr-4 font-medium">{t('Account')}</th>
                  <th className="py-2 pr-4 text-right font-medium">{t('Amount')}</th>
                </tr>
              </thead>
              <tbody>
                {transactionsQuery.data?.map((transaction) => (
                  <tr key={transaction.id} className="border-b border-line/70 last:border-b-0">
                    <td className="py-3 pr-4 whitespace-nowrap text-ink-soft">
                      {formatDate(transaction.transaction_date)}
                    </td>
                    <td className="py-3 pr-4 text-ink">
                      {transaction.description}
                      {transaction.is_extraordinary ? (
                        <span className="ml-2 text-xs text-accent">{t('Extraordinary')}</span>
                      ) : null}
                    </td>
                    <td className="py-3 pr-4">
                      <Badge
                        tone={
                          transaction.type === 'income'
                            ? 'success'
                            : transaction.type === 'debt_payment'
                              ? 'accent'
                              : 'neutral'
                        }
                      >
                        {transaction.type === 'debt_payment'
                          ? t('Debt payment')
                          : transaction.type === 'income'
                            ? t('Income')
                            : t('Expense')}
                      </Badge>
                    </td>
                    <td className="py-3 pr-4 text-ink-soft">{transaction.account?.name ?? '—'}</td>
                    <td
                      className={`py-3 pr-4 text-right tabular-nums ${
                        transaction.type === 'income' ? 'text-success' : 'text-ink'
                      }`}
                    >
                      {transaction.type === 'income' ? '+' : '−'}
                      {formatMoney(transaction.amount, currency)}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            </div>
          </>
        )}
      </Section>
      </div>
    </div>
  )
}

function AccountForm({
  onDone,
  onError,
}: {
  onDone: (message: string) => void
  onError: (message: string) => void
}) {
  const { t } = useI18n()
  const [name, setName] = useState('')
  const [type, setType] = useState<'checking' | 'savings' | 'cash'>('checking')
  const [balance, setBalance] = useState('0')

  const mutation = useMutation({
    mutationFn: async () => {
      await api.post('/finance/accounts', { name, type, balance })
    },
    onSuccess: () => {
      setName('')
      setBalance('0')
      onDone(t('Account created.'))
    },
    onError: (error) => onError(getErrorMessage(error)),
  })

  return (
    <Section title={t('New account')} description={t('Where your money lives today.')}>
      <form
        className="grid gap-4 sm:grid-cols-3"
        onSubmit={(event: FormEvent) => {
          event.preventDefault()
          mutation.mutate()
        }}
      >
        <div className="sm:col-span-3">
          <label htmlFor="account-name" className={labelClass}>
            {t('Name')}
          </label>
          <input
            id="account-name"
            required
            value={name}
            onChange={(event) => setName(event.target.value)}
            className={inputClass}
            placeholder={t('Main checking')}
          />
        </div>
        <div>
          <label htmlFor="account-type" className={labelClass}>
            {t('Type')}
          </label>
          <select
            id="account-type"
            value={type}
            onChange={(event) => setType(event.target.value as typeof type)}
            className={inputClass}
          >
            {accountTypes.map((option) => (
              <option key={option.value} value={option.value}>
                {t(option.label)}
              </option>
            ))}
          </select>
        </div>
        <div>
          <label htmlFor="account-balance" className={labelClass}>
            {t('Balance')}
          </label>
          <input
            id="account-balance"
            type="number"
            step="0.01"
            value={balance}
            onChange={(event) => setBalance(event.target.value)}
            className={inputClass}
          />
        </div>
        <div className="flex items-end">
          <button type="submit" disabled={mutation.isPending} className={`${secondaryButtonClass} w-full`}>
            {mutation.isPending ? t('Adding…') : t('Add account')}
          </button>
        </div>
      </form>
    </Section>
  )
}

function BudgetForm({
  onDone,
  onError,
}: {
  onDone: (message: string) => void
  onError: (message: string) => void
}) {
  const { t } = useI18n()
  const [name, setName] = useState('')
  const [type, setType] = useState<'fixed_expense' | 'variable_expense' | 'leisure_rewards'>(
    'fixed_expense',
  )
  const [limit, setLimit] = useState('0')
  const [alertPct, setAlertPct] = useState('80')

  const mutation = useMutation({
    mutationFn: async () => {
      await api.post('/finance/budgets', {
        name,
        type,
        monthly_limit: limit,
        alert_pct: Number(alertPct) || 80,
      })
    },
    onSuccess: () => {
      setName('')
      setLimit('0')
      onDone(t('Budget category created.'))
    },
    onError: (error) => onError(getErrorMessage(error)),
  })

  return (
    <Section
      title={t('New budget category')}
      description={t('Limits feed the dashboard and the rewards check.')}
    >
      <form
        className="grid gap-4 sm:grid-cols-3"
        onSubmit={(event: FormEvent) => {
          event.preventDefault()
          mutation.mutate()
        }}
      >
        <div className="sm:col-span-3">
          <label htmlFor="budget-name" className={labelClass}>
            {t('Name')}
          </label>
          <input
            id="budget-name"
            required
            value={name}
            onChange={(event) => setName(event.target.value)}
            className={inputClass}
            placeholder={t('Leisure')}
          />
        </div>
        <div>
          <label htmlFor="budget-type" className={labelClass}>
            {t('Type')}
          </label>
          <select
            id="budget-type"
            value={type}
            onChange={(event) => setType(event.target.value as typeof type)}
            className={inputClass}
          >
            {budgetTypes.map((option) => (
              <option key={option.value} value={option.value}>
                {t(option.label)}
              </option>
            ))}
          </select>
        </div>
        <div>
          <label htmlFor="budget-limit" className={labelClass}>
            {t('Monthly limit')}
          </label>
          <input
            id="budget-limit"
            type="number"
            min={0}
            step="0.01"
            value={limit}
            onChange={(event) => setLimit(event.target.value)}
            className={inputClass}
          />
        </div>
        <div>
          <label htmlFor="budget-alert" className={labelClass}>
            {t('Alert at (%)')}
          </label>
          <input
            id="budget-alert"
            type="number"
            min={1}
            max={100}
            value={alertPct}
            onChange={(event) => setAlertPct(event.target.value)}
            className={inputClass}
          />
        </div>
        <div className="flex items-end sm:col-span-3">
          <button type="submit" disabled={mutation.isPending} className={`${secondaryButtonClass} w-full sm:w-auto`}>
            {mutation.isPending ? t('Adding…') : t('Add category')}
          </button>
        </div>
      </form>
    </Section>
  )
}

function DebtForm({
  onDone,
  onError,
}: {
  onDone: (message: string) => void
  onError: (message: string) => void
}) {
  const { t } = useI18n()
  const [name, setName] = useState('')
  const [creditorType, setCreditorType] = useState<CreditorType>('bank')
  const [balance, setBalance] = useState('0')
  const [rate, setRate] = useState('0')
  const [minimum, setMinimum] = useState('0')
  const [stress, setStress] = useState('1')
  const [keep, setKeep] = useState(false)
  const [isCreditCard, setIsCreditCard] = useState(false)
  const [creditLimit, setCreditLimit] = useState('')

  const mutation = useMutation({
    mutationFn: async () => {
      await api.post('/finance/debts', {
        name,
        creditor_type: creditorType,
        is_credit_card: isCreditCard,
        credit_limit: isCreditCard && creditLimit.trim() !== '' ? creditLimit : null,
        current_balance: balance,
        interest_rate_ea: rate,
        min_payment: minimum,
        emotional_stress_level: Number(stress) || 1,
        keep_after_payoff: keep,
      })
    },
    onSuccess: () => {
      setName('')
      setBalance('0')
      setRate('0')
      setMinimum('0')
      setStress('1')
      setKeep(false)
      setIsCreditCard(false)
      setCreditLimit('')
      onDone(t('Debt added.'))
    },
    onError: (error) => onError(getErrorMessage(error)),
  })

  return (
    <Section
      title={t('New debt')}
      description={t('Stress level (1–5) and creditor type feed the tsunami and consolidation methods.')}
    >
      <form
        className="grid gap-4 sm:grid-cols-2"
        onSubmit={(event: FormEvent) => {
          event.preventDefault()
          mutation.mutate()
        }}
      >
        <div className="sm:col-span-2">
          <label htmlFor="debt-name" className={labelClass}>
            {t('Name')}
          </label>
          <input
            id="debt-name"
            required
            value={name}
            onChange={(event) => setName(event.target.value)}
            className={inputClass}
            placeholder={t('Credit card')}
          />
        </div>
        <div>
          <label htmlFor="debt-creditor" className={labelClass}>
            {t('Creditor type')}
          </label>
          <select
            id="debt-creditor"
            value={creditorType}
            onChange={(event) => setCreditorType(event.target.value as CreditorType)}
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
          <label htmlFor="debt-balance" className={labelClass}>
            {t('Current balance')}
          </label>
          <input
            id="debt-balance"
            type="number"
            min={0}
            step="0.01"
            required
            value={balance}
            onChange={(event) => setBalance(event.target.value)}
            className={inputClass}
          />
        </div>
        <div>
          <label htmlFor="debt-rate" className={labelClass}>
            {t('Interest rate EA (%)')}
          </label>
          <input
            id="debt-rate"
            type="number"
            min={0}
            max={100}
            step="0.01"
            value={rate}
            onChange={(event) => setRate(event.target.value)}
            className={inputClass}
          />
        </div>
        <div>
          <label htmlFor="debt-min" className={labelClass}>
            {t('Minimum payment')}
          </label>
          <input
            id="debt-min"
            type="number"
            min={0}
            step="0.01"
            value={minimum}
            onChange={(event) => setMinimum(event.target.value)}
            className={inputClass}
          />
        </div>
        <div>
          <label htmlFor="debt-stress" className={labelClass}>
            {t('Emotional stress (1–5)')}
          </label>
          <input
            id="debt-stress"
            type="number"
            min={1}
            max={5}
            value={stress}
            onChange={(event) => setStress(event.target.value)}
            className={inputClass}
          />
        </div>
        <div className="flex flex-col gap-3 sm:col-span-2 sm:flex-row sm:flex-wrap sm:items-end">
          <label className="flex items-center gap-2.5 pb-2.5 text-sm text-ink-soft">
            <input
              type="checkbox"
              checked={isCreditCard}
              onChange={(event) => setIsCreditCard(event.target.checked)}
              className="h-4 w-4 rounded border-line-strong accent-brand"
            />
            {t('Credit card (use as payment method)')}
          </label>
          {isCreditCard ? (
            <div>
              <label htmlFor="debt-limit" className={labelClass}>
                {t('Credit limit (optional)')}
              </label>
              <input
                id="debt-limit"
                type="number"
                min={0}
                step="0.01"
                value={creditLimit}
                onChange={(event) => setCreditLimit(event.target.value)}
                className={`${inputClass} w-full sm:w-44`}
                placeholder={t('e.g. 6000000')}
              />
            </div>
          ) : null}
          <label className="flex items-center gap-2.5 pb-2.5 text-sm text-ink-soft">
            <input
              type="checkbox"
              checked={keep}
              onChange={(event) => setKeep(event.target.checked)}
              className="h-4 w-4 rounded border-line-strong accent-brand"
            />
            {t('Keep the product after payoff')}
          </label>
        </div>
        <div className="flex items-end sm:col-span-2">
          <button
            type="submit"
            disabled={mutation.isPending}
            className={`${primaryButtonClass} w-full sm:w-auto`}
          >
            {mutation.isPending ? t('Adding…') : t('Add debt')}
          </button>
        </div>
      </form>
    </Section>
  )
}

function TransactionForm({
  methods,
  debts,
  currency,
  onDone,
  onError,
}: {
  methods: PaymentMethods
  debts: DebtsResponse['debts']
  currency: string
  onDone: (message: string) => void
  onError: (message: string) => void
}) {
  const { t } = useI18n()
  const [type, setType] = useState<TxType>('expense')
  const [paymentMethod, setPaymentMethod] = useState<'account' | 'credit_card'>('account')
  const [accountId, setAccountId] = useState('')
  const [cardId, setCardId] = useState('')
  const [installments, setInstallments] = useState('1')
  const [debtId, setDebtId] = useState('')
  const [amount, setAmount] = useState('0')
  const [date, setDate] = useState(() => {
    const now = new Date()
    return `${now.getFullYear()}-${`${now.getMonth() + 1}`.padStart(2, '0')}-${`${now.getDate()}`.padStart(2, '0')}`
  })
  const [description, setDescription] = useState('')
  const [extraordinary, setExtraordinary] = useState(false)

  useEffect(() => {
    if (accountId === '' && methods.accounts.length > 0) {
      setAccountId(String(methods.accounts[0].id))
    }
    if (cardId === '' && methods.cards.length > 0) {
      setCardId(String(methods.cards[0].id))
    }
    if (debtId === '' && debts.length > 0) {
      const firstActive = debts.find((debt) => debt.status === 'active')
      if (firstActive) setDebtId(String(firstActive.id))
    }
  }, [methods, debts, accountId, cardId, debtId])

  const isCardExpense = type === 'expense' && paymentMethod === 'credit_card'
  const selectedCard = methods.cards.find((card) => String(card.id) === cardId)

  const mutation = useMutation({
    mutationFn: async () => {
      const payload: Record<string, unknown> = {
        type,
        amount,
        transaction_date: date,
        description,
        is_extraordinary: extraordinary,
      }

      if (isCardExpense) {
        payload.card_id = Number(cardId)
        payload.installments = Math.max(1, Math.min(60, Number(installments) || 1))
      } else if (accountId !== '') {
        payload.account_id = Number(accountId)
      }

      if (type === 'debt_payment' && debtId !== '') {
        payload.debt_id = Number(debtId)
      }

      await api.post('/finance/transactions', payload)
    },
    onSuccess: () => {
      const chosenInstallments = Math.max(1, Math.min(60, Number(installments) || 1))
      const cardName = selectedCard?.name ?? t('card')
      const text =
        type === 'debt_payment'
          ? t('Payment recorded. If the balance reached zero, the close protocol was scheduled.')
          : type === 'income'
            ? t('Income recorded and added to your account.')
            : isCardExpense
              ? chosenInstallments > 1
                ? t('Expense charged to {card} in {count} installments.', {
                    card: cardName,
                    count: chosenInstallments,
                  })
                : t('Expense charged to {card}.', { card: cardName })
              : t('Expense recorded and deducted from your account.')

      setAmount('0')
      setDescription('')
      setExtraordinary(false)
      setInstallments('1')
      onDone(text)
    },
    onError: (error) => onError(getErrorMessage(error)),
  })

  return (
    <Section
      title={t('Record a movement')}
      description={t('Choose what happened and which payment method was used: an account, cash or a linked credit card.')}
    >
      <form
        className="grid gap-4 sm:grid-cols-2"
        onSubmit={(event: FormEvent) => {
          event.preventDefault()
          mutation.mutate()
        }}
      >
        <div>
          <label htmlFor="tx-type" className={labelClass}>
            {t('Type')}
          </label>
          <select
            id="tx-type"
            value={type}
            onChange={(event) => setType(event.target.value as TxType)}
            className={inputClass}
          >
            <option value="expense">{t('Expense')}</option>
            <option value="income">{t('Income')}</option>
            <option value="debt_payment">{t('Debt payment')}</option>
          </select>
        </div>
        <div>
          <label htmlFor="tx-amount" className={labelClass}>
            {t('Amount')}
          </label>
          <input
            id="tx-amount"
            type="number"
            min={0}
            step="0.01"
            required
            value={amount}
            onChange={(event) => setAmount(event.target.value)}
            className={inputClass}
          />
        </div>

        {type === 'expense' ? (
          <div className="sm:col-span-2">
            <label htmlFor="tx-method" className={labelClass}>
              {t('Payment method')}
            </label>
            <select
              id="tx-method"
              value={paymentMethod}
              onChange={(event) =>
                setPaymentMethod(event.target.value as 'account' | 'credit_card')
              }
              className={inputClass}
            >
              <option value="account">{t('Account / cash')}</option>
              <option value="credit_card" disabled={methods.cards.length === 0}>
                {t('Credit card')} {methods.cards.length === 0 ? t('(none available)') : ''}
              </option>
            </select>
          </div>
        ) : null}

        {isCardExpense ? (
          <>
            <div>
              <label htmlFor="tx-card" className={labelClass}>
                {t('Credit card')}
              </label>
              <select
                id="tx-card"
                required
                value={cardId}
                onChange={(event) => setCardId(event.target.value)}
                className={inputClass}
              >
                <option value="">{t('Select a card')}</option>
                {methods.cards.map((card) => (
                  <option key={card.id} value={card.id}>
                    {card.name}
                    {card.available_credit !== null
                      ? ` ${t('· available {amount}', {
                          amount: formatMoney(card.available_credit, currency),
                        })}`
                      : ` ${t('· balance {amount}', {
                          amount: formatMoney(card.balance, currency),
                        })}`}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label htmlFor="tx-installments" className={labelClass}>
                {t('Number of installments')}
              </label>
              <input
                id="tx-installments"
                type="number"
                min={1}
                max={60}
                value={installments}
                onChange={(event) => setInstallments(event.target.value)}
                className={inputClass}
              />
              <p className={helperClass}>
                {Number(installments) > 1
                  ? t('The card debt increases and a monthly installment plan is created.')
                  : t('One installment: the full amount is added to the card debt.')}
              </p>
            </div>
          </>
        ) : type === 'debt_payment' ? (
          <div>
            <label htmlFor="tx-debt" className={labelClass}>
              {t('Debt')}
            </label>
            <select
              id="tx-debt"
              required
              value={debtId}
              onChange={(event) => setDebtId(event.target.value)}
              className={inputClass}
            >
              <option value="">{t('Select a debt')}</option>
              {debts
                .filter((debt) => debt.status === 'active')
                .map((debt) => (
                  <option key={debt.id} value={debt.id}>
                    {debt.name}
                    {debt.is_credit_card ? ` ${t('(credit card)')}` : ''}
                  </option>
                ))}
            </select>
          </div>
        ) : null}

        {type === 'expense' && paymentMethod === 'account' ? (
          <div>
            <label htmlFor="tx-account" className={labelClass}>
              {t('Account')}
            </label>
            <select
              id="tx-account"
              required
              value={accountId}
              onChange={(event) => setAccountId(event.target.value)}
              className={inputClass}
            >
              <option value="">{t('Select an account')}</option>
              {methods.accounts.map((account) => (
                <option key={account.id} value={account.id}>
                  {account.name} · {formatMoney(account.balance, currency)}
                </option>
              ))}
            </select>
          </div>
        ) : null}

        {type === 'income' || type === 'debt_payment' ? (
          <div>
            <label htmlFor="tx-account" className={labelClass}>
              {type === 'debt_payment' ? t('Pay from account') : t('Account')}
            </label>
            <select
              id="tx-account"
              required
              value={accountId}
              onChange={(event) => setAccountId(event.target.value)}
              className={inputClass}
            >
              <option value="">{t('Select an account')}</option>
              {methods.accounts.map((account) => (
                <option key={account.id} value={account.id}>
                  {account.name}
                </option>
              ))}
            </select>
          </div>
        ) : null}

        <div>
          <label htmlFor="tx-date" className={labelClass}>
            {t('Date')}
          </label>
          <input
            id="tx-date"
            type="date"
            required
            value={date}
            onChange={(event) => setDate(event.target.value)}
            className={inputClass}
          />
        </div>
        <div>
          <label htmlFor="tx-description" className={labelClass}>
            {t('Description')}
          </label>
          <input
            id="tx-description"
            type="text"
            required
            value={description}
            onChange={(event) => setDescription(event.target.value)}
            className={inputClass}
            placeholder={t('Salary, groceries, card purchase…')}
          />
        </div>
        {type === 'income' ? (
          <label className="flex items-end gap-2.5 pb-2.5 text-sm text-ink-soft">
            <input
              type="checkbox"
              checked={extraordinary}
              onChange={(event) => setExtraordinary(event.target.checked)}
              className="h-4 w-4 rounded border-line-strong accent-brand"
            />
            {t('Extraordinary income (bonus, windfall)')}
          </label>
        ) : null}
        {type === 'debt_payment' ? (
          <p className={`${helperClass} sm:col-span-2`}>
            {t('Payments reduce the debt balance and deduct the amount from the selected account. Paying the full balance schedules the close protocol.')}
          </p>
        ) : null}
        {methods.accounts.length === 0 && !isCardExpense ? (
          <p className="text-xs leading-5 text-danger sm:col-span-2">
            {t('You need an active account to record this movement. Add one above.')}
          </p>
        ) : null}
        <div className="flex items-end sm:col-span-2">
          <button
            type="submit"
            disabled={mutation.isPending}
            className={`${primaryButtonClass} w-full sm:w-auto`}
          >
            {mutation.isPending ? t('Saving…') : t('Record movement')}
          </button>
        </div>
      </form>
    </Section>
  )
}
