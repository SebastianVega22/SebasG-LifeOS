import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState, type FormEvent } from 'react'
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

export function FinancePage() {
  const queryClient = useQueryClient()
  const [message, setMessage] = useState<Message | null>(null)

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
    return <p className="text-sm text-muted">Loading your finances…</p>
  }

  if (summaryQuery.isError || !summary) {
    return <ErrorNote message={getErrorMessage(summaryQuery.error)} />
  }

  const paymentMethods = paymentMethodsQuery.data ?? { accounts: [], cards: [] }

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow="Finance"
        title="Your money at a glance."
        description="Liquidity, monthly flow and debt attack power come from your real accounts, budgets and debts. Every number updates when you record a movement."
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

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        <Stat
          label="Liquidity"
          value={formatMoney(summary.liquidity, currency)}
          hint={`Across ${summary.accounts.length} account${summary.accounts.length === 1 ? '' : 's'}`}
        />
        <Stat
          label="Available credit"
          value={formatMoney(summary.credit_available, currency)}
          hint={`${summary.credit_cards} credit card${summary.credit_cards === 1 ? '' : 's'} · shown apart from cash`}
        />
        <Stat
          label="Monthly income"
          value={formatMoney(summary.monthly_income, currency)}
          hint={
            summary.extraordinary_income !== '0.00'
              ? `Plus ${formatMoney(summary.extraordinary_income, currency)} extraordinary`
              : 'Recurring income recorded this month'
          }
        />
        <Stat
          label="Free cash flow"
          value={formatMoney(summary.free_cash_flow, currency)}
          tone={Number(summary.free_cash_flow) < 0 ? 'danger' : 'neutral'}
          hint={`After ${formatMoney(summary.fixed_expenses, currency)} fixed and ${formatMoney(summary.minimum_payments, currency)} minimums`}
        />
        <Stat
          label="Attack power"
          value={formatMoney(summary.attack_power, currency)}
          tone={Number(summary.attack_power) > 0 ? 'accent' : 'neutral'}
          hint={`Extra money above your ${formatMoney(summary.pocket_budget, currency)} pocket budget`}
        />
      </div>

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,0.75fr)]">
        <Section
          title="Debt snapshot"
          description={`Active strategy: ${strategyLabels[summary.strategy]}.`}
          action={
            <Badge tone="brand">
              {summary.debt.count} active debt{summary.debt.count === 1 ? '' : 's'}
            </Badge>
          }
        >
          <dl className="grid gap-x-8 gap-y-4 sm:grid-cols-3">
            <div>
              <dt className="text-xs font-medium text-muted">Total balance</dt>
              <dd className="mt-1 text-xl font-semibold tabular-nums text-ink">
                {formatMoney(summary.debt.total_balance, currency)}
              </dd>
            </div>
            <div>
              <dt className="text-xs font-medium text-muted">Highest rate</dt>
              <dd className="mt-1 text-xl font-semibold tabular-nums text-ink">
                {summary.debt.highest_rate === null ? '—' : `${summary.debt.highest_rate}% EA`}
              </dd>
            </div>
            <div>
              <dt className="text-xs font-medium text-muted">Minimums / month</dt>
              <dd className="mt-1 text-xl font-semibold tabular-nums text-ink">
                {formatMoney(summary.minimum_payments, currency)}
              </dd>
            </div>
          </dl>

          <div className="mt-5">
            <p className="text-sm font-medium text-ink">Budgets this month</p>
            {summary.budgets.length === 0 ? (
              <p className="mt-1 text-sm text-muted">No budget categories yet.</p>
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
                        label={`${budget.name} budget used`}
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

        <div className="space-y-6">
          <AccountForm
            onDone={(text) => {
              setMessage({ tone: 'success', text })
              invalidate()
            }}
            onError={(text) => setMessage({ tone: 'error', text })}
          />
          <BudgetForm
            onDone={(text) => {
              setMessage({ tone: 'success', text })
              invalidate()
            }}
            onError={(text) => setMessage({ tone: 'error', text })}
          />
        </div>
      </div>

      <Section
        title="Debts"
        description="Ranked with your active strategy. Record a payment to reduce a balance; paying it off triggers the close protocol."
      >
        {debtsQuery.isLoading ? (
          <p className="text-sm text-muted">Loading debts…</p>
        ) : (debtsQuery.data?.debts.length ?? 0) === 0 ? (
          <EmptyState
            title="No debts recorded"
            description="Add a debt below or run the AI onboarding to extract them from your story."
          />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead className="text-xs text-muted">
                <tr className="border-b border-line">
                  <th className="py-2 pr-4 font-medium">Debt</th>
                  <th className="py-2 pr-4 font-medium">Creditor</th>
                  <th className="py-2 pr-4 text-right font-medium">Balance</th>
                  <th className="py-2 pr-4 text-right font-medium">Rate EA</th>
                  <th className="py-2 pr-4 text-right font-medium">Min payment</th>
                  <th className="py-2 pr-4 text-right font-medium">Stress</th>
                  <th className="py-2 pr-4 font-medium">Status</th>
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
                            Credit card
                            {debt.credit_limit
                              ? ` · limit ${formatMoney(debt.credit_limit, currency)}`
                              : ''}
                          </span>
                        ) : null}
                        {debt.keep_after_payoff ? <span>Keep product open</span> : null}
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
                          ? 'Active'
                          : debt.status === 'paid_off'
                            ? 'Paid off'
                            : 'Closed'}
                      </Badge>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Section>

      <MonthlyCheckPanel currency={currency} />

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
        <DebtForm
          onDone={(text) => {
            setMessage({ tone: 'success', text })
            invalidate()
          }}
          onError={(text) => setMessage({ tone: 'error', text })}
        />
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

      <Section title="Recent movements" description="Latest 50 transactions across accounts, budgets and debts.">
        {transactionsQuery.isLoading ? (
          <p className="text-sm text-muted">Loading transactions…</p>
        ) : (transactionsQuery.data?.length ?? 0) === 0 ? (
          <EmptyState
            title="No movements yet"
            description="Record an income, an expense or a debt payment above and it will show up here."
          />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[680px] text-left text-sm">
              <thead className="text-xs text-muted">
                <tr className="border-b border-line">
                  <th className="py-2 pr-4 font-medium">Date</th>
                  <th className="py-2 pr-4 font-medium">Description</th>
                  <th className="py-2 pr-4 font-medium">Type</th>
                  <th className="py-2 pr-4 font-medium">Account</th>
                  <th className="py-2 pr-4 text-right font-medium">Amount</th>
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
                        <span className="ml-2 text-xs text-accent">Extraordinary</span>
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
                          ? 'Debt payment'
                          : transaction.type === 'income'
                            ? 'Income'
                            : 'Expense'}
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
        )}
      </Section>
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
      onDone('Account created.')
    },
    onError: (error) => onError(getErrorMessage(error)),
  })

  return (
    <Section title="New account" description="Where your money lives today.">
      <form
        className="grid gap-4 sm:grid-cols-3"
        onSubmit={(event: FormEvent) => {
          event.preventDefault()
          mutation.mutate()
        }}
      >
        <div className="sm:col-span-3">
          <label htmlFor="account-name" className={labelClass}>
            Name
          </label>
          <input
            id="account-name"
            required
            value={name}
            onChange={(event) => setName(event.target.value)}
            className={inputClass}
            placeholder="Main checking"
          />
        </div>
        <div>
          <label htmlFor="account-type" className={labelClass}>
            Type
          </label>
          <select
            id="account-type"
            value={type}
            onChange={(event) => setType(event.target.value as typeof type)}
            className={inputClass}
          >
            {accountTypes.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
        </div>
        <div>
          <label htmlFor="account-balance" className={labelClass}>
            Balance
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
            {mutation.isPending ? 'Adding…' : 'Add account'}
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
      onDone('Budget category created.')
    },
    onError: (error) => onError(getErrorMessage(error)),
  })

  return (
    <Section title="New budget category" description="Limits feed the dashboard and the rewards check.">
      <form
        className="grid gap-4 sm:grid-cols-3"
        onSubmit={(event: FormEvent) => {
          event.preventDefault()
          mutation.mutate()
        }}
      >
        <div className="sm:col-span-3">
          <label htmlFor="budget-name" className={labelClass}>
            Name
          </label>
          <input
            id="budget-name"
            required
            value={name}
            onChange={(event) => setName(event.target.value)}
            className={inputClass}
            placeholder="Leisure"
          />
        </div>
        <div>
          <label htmlFor="budget-type" className={labelClass}>
            Type
          </label>
          <select
            id="budget-type"
            value={type}
            onChange={(event) => setType(event.target.value as typeof type)}
            className={inputClass}
          >
            {budgetTypes.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
        </div>
        <div>
          <label htmlFor="budget-limit" className={labelClass}>
            Monthly limit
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
            Alert at (%)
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
            {mutation.isPending ? 'Adding…' : 'Add category'}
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
      onDone('Debt added.')
    },
    onError: (error) => onError(getErrorMessage(error)),
  })

  return (
    <Section
      title="New debt"
      description="Stress level (1–5) and creditor type feed the tsunami and consolidation methods."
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
            Name
          </label>
          <input
            id="debt-name"
            required
            value={name}
            onChange={(event) => setName(event.target.value)}
            className={inputClass}
            placeholder="Credit card"
          />
        </div>
        <div>
          <label htmlFor="debt-creditor" className={labelClass}>
            Creditor type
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
            Current balance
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
            Interest rate EA (%)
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
            Minimum payment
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
            Emotional stress (1–5)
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
            Credit card (use as payment method)
          </label>
          {isCreditCard ? (
            <div>
              <label htmlFor="debt-limit" className={labelClass}>
                Credit limit (optional)
              </label>
              <input
                id="debt-limit"
                type="number"
                min={0}
                step="0.01"
                value={creditLimit}
                onChange={(event) => setCreditLimit(event.target.value)}
                className={`${inputClass} w-44`}
                placeholder="e.g. 6000000"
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
            Keep the product after payoff
          </label>
        </div>
        <div className="flex items-end sm:col-span-2">
          <button type="submit" disabled={mutation.isPending} className={primaryButtonClass}>
            {mutation.isPending ? 'Adding…' : 'Add debt'}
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
      const text =
        type === 'debt_payment'
          ? 'Payment recorded. If the balance reached zero, the close protocol was scheduled.'
          : type === 'income'
            ? 'Income recorded and added to your account.'
            : isCardExpense
              ? `Expense charged to ${selectedCard?.name ?? 'card'}${chosenInstallments > 1 ? ` in ${chosenInstallments} installments` : ''}.`
              : 'Expense recorded and deducted from your account.'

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
      title="Record a movement"
      description="Choose what happened and which payment method was used: an account, cash or a linked credit card."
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
            Type
          </label>
          <select
            id="tx-type"
            value={type}
            onChange={(event) => setType(event.target.value as TxType)}
            className={inputClass}
          >
            <option value="expense">Expense</option>
            <option value="income">Income</option>
            <option value="debt_payment">Debt payment</option>
          </select>
        </div>
        <div>
          <label htmlFor="tx-amount" className={labelClass}>
            Amount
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
              Payment method
            </label>
            <select
              id="tx-method"
              value={paymentMethod}
              onChange={(event) =>
                setPaymentMethod(event.target.value as 'account' | 'credit_card')
              }
              className={inputClass}
            >
              <option value="account">Account / cash</option>
              <option value="credit_card" disabled={methods.cards.length === 0}>
                Credit card {methods.cards.length === 0 ? '(none available)' : ''}
              </option>
            </select>
          </div>
        ) : null}

        {isCardExpense ? (
          <>
            <div>
              <label htmlFor="tx-card" className={labelClass}>
                Credit card
              </label>
              <select
                id="tx-card"
                required
                value={cardId}
                onChange={(event) => setCardId(event.target.value)}
                className={inputClass}
              >
                <option value="">Select a card</option>
                {methods.cards.map((card) => (
                  <option key={card.id} value={card.id}>
                    {card.name}
                    {card.available_credit !== null
                      ? ` · available ${formatMoney(card.available_credit, currency)}`
                      : ` · balance ${formatMoney(card.balance, currency)}`}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label htmlFor="tx-installments" className={labelClass}>
                Number of installments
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
                  ? 'The card debt increases and a monthly installment plan is created.'
                  : 'One installment: the full amount is added to the card debt.'}
              </p>
            </div>
          </>
        ) : type === 'debt_payment' ? (
          <div>
            <label htmlFor="tx-debt" className={labelClass}>
              Debt
            </label>
            <select
              id="tx-debt"
              required
              value={debtId}
              onChange={(event) => setDebtId(event.target.value)}
              className={inputClass}
            >
              <option value="">Select a debt</option>
              {debts
                .filter((debt) => debt.status === 'active')
                .map((debt) => (
                  <option key={debt.id} value={debt.id}>
                    {debt.name}
                    {debt.is_credit_card ? ' (credit card)' : ''}
                  </option>
                ))}
            </select>
          </div>
        ) : null}

        {type === 'expense' && paymentMethod === 'account' ? (
          <div>
            <label htmlFor="tx-account" className={labelClass}>
              Account
            </label>
            <select
              id="tx-account"
              required
              value={accountId}
              onChange={(event) => setAccountId(event.target.value)}
              className={inputClass}
            >
              <option value="">Select an account</option>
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
              {type === 'debt_payment' ? 'Pay from account' : 'Account'}
            </label>
            <select
              id="tx-account"
              required
              value={accountId}
              onChange={(event) => setAccountId(event.target.value)}
              className={inputClass}
            >
              <option value="">Select an account</option>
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
            Date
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
            Description
          </label>
          <input
            id="tx-description"
            type="text"
            required
            value={description}
            onChange={(event) => setDescription(event.target.value)}
            className={inputClass}
            placeholder="Salary, groceries, card purchase…"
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
            Extraordinary income (bonus, windfall)
          </label>
        ) : null}
        {type === 'debt_payment' ? (
          <p className={`${helperClass} sm:col-span-2`}>
            Payments reduce the debt balance and deduct the amount from the selected account. Paying
            the full balance schedules the close protocol.
          </p>
        ) : null}
        {methods.accounts.length === 0 && !isCardExpense ? (
          <p className="text-xs leading-5 text-danger sm:col-span-2">
            You need an active account to record this movement. Add one above.
          </p>
        ) : null}
        <div className="flex items-end sm:col-span-2">
          <button type="submit" disabled={mutation.isPending} className={primaryButtonClass}>
            {mutation.isPending ? 'Saving…' : 'Record movement'}
          </button>
        </div>
      </form>
    </Section>
  )
}
