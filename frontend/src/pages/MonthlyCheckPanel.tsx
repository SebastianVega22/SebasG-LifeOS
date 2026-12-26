import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState, type FormEvent } from 'react'
import { api, getErrorMessage } from '../lib/api'
import { formatMoney } from '../lib/format'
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
  DebtsResponse,
  InstallmentPlanItem,
  MonthlyCheck,
  PaymentMethods,
  RecurringTemplate,
} from '../lib/types'
import { Badge, EmptyState, ErrorNote } from '../components/ui'
import { useI18n } from '../i18n'

function monthString(date: Date): string {
  return `${date.getFullYear()}-${`${date.getMonth() + 1}`.padStart(2, '0')}`
}

function shiftMonth(value: string, delta: number): string {
  const [year, month] = value.split('-').map(Number)
  const date = new Date(year, month - 1 + delta, 1)
  return monthString(date)
}

function monthLabel(value: string, locale: string): string {
  const [year, month] = value.split('-').map(Number)
  return new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric' }).format(
    new Date(year, month - 1, 1),
  )
}

async function fetchCheck(month: string): Promise<MonthlyCheck> {
  const response = await api.get<{ data: MonthlyCheck }>('/finance/monthly-check', {
    params: { month },
  })
  return response.data.data
}

async function fetchMethods(): Promise<PaymentMethods> {
  const response = await api.get<{ data: PaymentMethods }>('/finance/payment-methods')
  return response.data.data
}

async function fetchDebts(): Promise<DebtsResponse> {
  const response = await api.get<{ data: DebtsResponse }>('/finance/debts')
  return response.data.data
}

export function MonthlyCheckPanel({ currency }: { currency: string }) {
  const { t, locale } = useI18n()
  const queryClient = useQueryClient()
  const [month, setMonth] = useState(() => monthString(new Date()))
  const [message, setMessage] = useState<{ tone: 'error' | 'success'; text: string } | null>(null)
  const [amountDrafts, setAmountDrafts] = useState<Record<number, string>>({})
  const [installmentDrafts, setInstallmentDrafts] = useState<Record<number, number>>({})
  const [planAccountId, setPlanAccountId] = useState<string>('')

  const checkQuery = useQuery({
    queryKey: ['finance', 'monthly-check', month],
    queryFn: () => fetchCheck(month),
  })
  const methodsQuery = useQuery({ queryKey: ['finance', 'payment-methods'], queryFn: fetchMethods })
  const debtsQuery = useQuery({ queryKey: ['finance', 'debts'], queryFn: fetchDebts })

  const accounts = methodsQuery.data?.accounts ?? []
  const cards = methodsQuery.data?.cards ?? []
  const debts = debtsQuery.data?.debts ?? []

  useEffect(() => {
    if (accounts.length > 0 && planAccountId === '') {
      setPlanAccountId(String(accounts[0].id))
    }
  }, [accounts, planAccountId])

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['finance'] })
    queryClient.invalidateQueries({ queryKey: ['rewards'] })
  }

  const payTemplate = useMutation({
    mutationFn: async ({
      template,
      amount,
      installments,
    }: {
      template: RecurringTemplate
      amount: string
      installments: number
    }) => {
      const response = await api.post(`/finance/monthly-check/${template.id}/pay`, {
        month,
        amount,
        ...(template.type === 'expense' && template.payment_method === 'credit_card'
          ? { installments }
          : {}),
      })
      return response.data.data as { transaction: { description: string; amount: string } }
    },
    onSuccess: (data, variables) => {
      const paidAmount = formatMoney(data.transaction.amount, currency)
      const hasExtra =
        variables.template.type === 'expense' && variables.template.payment_method === 'credit_card'
      const extra = hasExtra
        ? variables.installments === 1
          ? t('with {count} installment to {card}', {
              count: variables.installments,
              card: variables.template.card_name ?? t('the card'),
            })
          : t('with {count} installments to {card}', {
              count: variables.installments,
              card: variables.template.card_name ?? t('the card'),
            })
        : ''
      setMessage({
        tone: 'success',
        text: hasExtra
          ? t('"{name}" paid for {amount} {extra}.', {
              name: variables.template.name,
              amount: paidAmount,
              extra,
            })
          : t('"{name}" paid for {amount}.', {
              name: variables.template.name,
              amount: paidAmount,
            }),
      })
      invalidate()
    },
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  const payInstallment = useMutation({
    mutationFn: async (plan: InstallmentPlanItem) => {
      const response = await api.post(`/finance/installment-plans/${plan.id}/pay`, {
        month,
        account_id: Number(planAccountId),
      })
      return response.data.data as { transaction: { amount: string } }
    },
    onSuccess: (data, plan) => {
      setMessage({
        tone: 'success',
        text: t('Installment for "{description}" paid for {amount}.', {
          description: plan.description,
          amount: formatMoney(data.transaction.amount, currency),
        }),
      })
      invalidate()
    },
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  const deleteTemplate = useMutation({
    mutationFn: async (templateId: number) => {
      await api.delete(`/finance/recurring-payments/${templateId}`)
    },
    onSuccess: () => {
      setMessage({ tone: 'success', text: t('Recurring payment removed from the monthly check.') })
      invalidate()
    },
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  const assignPaycheck = useMutation({
    mutationFn: async ({ templateId, paycheck }: { templateId: number; paycheck: 1 | 2 }) => {
      await api.patch(`/finance/recurring-payments/${templateId}`, { paycheck })
    },
    onSuccess: () => {
      setMessage({ tone: 'success', text: t('Paycheck updated.') })
      invalidate()
    },
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  const check = checkQuery.data
  const isBiweekly = check?.income_cycle === 'biweekly'
  const paydays = check?.paydays ?? []
  const firstPayday = paydays[0] ?? 15
  const secondPayday = paydays[1] ?? 30
  const allPaid =
    check !== undefined &&
    check.templates.length > 0 &&
    check.templates.every((template) => template.is_paid) &&
    check.installment_plans.every((plan) => plan.paid_this_month)

  const paycheckGroups = (paycheck: 1 | 2) =>
    check ? check.templates.filter((template) => template.paycheck === paycheck) : []
  const unassignedTemplates = check
    ? check.templates.filter((template) => template.paycheck !== 1 && template.paycheck !== 2)
    : []
  const paycheckTotal = (items: RecurringTemplate[]) =>
    items.reduce((sum, template) => sum + (Number(template.amount) || 0), 0)

  function renderTemplate(template: RecurringTemplate) {
    const amountValue = amountDrafts[template.id] ?? template.amount
    const installmentsValue = installmentDrafts[template.id] ?? template.installments
    const isCard = template.type === 'expense' && template.payment_method === 'credit_card'

    return (
      <li
        key={template.id}
        className={`rounded-lg border px-3.5 py-3 ${
          template.is_paid
            ? 'border-brand/25 bg-brand-soft/40'
            : 'border-line bg-surface'
        }`}
      >
        <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
          <div className="min-w-0 flex-1">
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-sm font-medium text-ink">{template.name}</span>
              {template.type === 'debt_payment' ? (
                <Badge tone="accent">{t('Debt installment')}</Badge>
              ) : null}
              {isCard ? <Badge tone="brand">{t('Credit card')}</Badge> : null}
              {template.is_paid ? <Badge tone="success">{t('Paid')}</Badge> : null}
            </div>
            <p className="mt-0.5 text-xs leading-5 text-muted">
              {template.type === 'debt_payment'
                ? template.debt_name
                  ? t('Paid from {account} → {debt}', {
                      account: template.account_name ?? t('account'),
                      debt: template.debt_name,
                    })
                  : t('Paid from {account}', {
                      account: template.account_name ?? t('account'),
                    })
                : isCard
                  ? `${template.card_name ?? t('Credit card')}${
                      template.installments > 1
                        ? ` ${t('· default {count} installments', {
                            count: template.installments,
                          })}`
                        : ''
                    }`
                  : t('Paid from {account}', {
                      account: template.account_name ?? t('account'),
                    })}
              {template.day_of_month
                ? ` ${t('· day {day}', { day: template.day_of_month })}`
                : ''}
              {template.is_paid && template.paid_amount
                ? ` ${t('· paid {amount}', {
                    amount: formatMoney(template.paid_amount, currency),
                  })}`
                : ''}
            </p>
          </div>

          <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
            {isBiweekly ? (
              <div className="w-full sm:w-auto">
                <label htmlFor={`paycheck-${template.id}`} className="sr-only">
                  {t('Paycheck')}
                </label>
                <select
                  id={`paycheck-${template.id}`}
                  value={template.paycheck === 1 || template.paycheck === 2 ? String(template.paycheck) : ''}
                  onChange={(event) =>
                    assignPaycheck.mutate({
                      templateId: template.id,
                      paycheck: Number(event.target.value) as 1 | 2,
                    })
                  }
                  disabled={assignPaycheck.isPending}
                  className={`${inputClass} w-full py-1.5 text-base sm:w-44 sm:text-xs`}
                >
                  <option value="" disabled>
                    {t('Select paycheck')}
                  </option>
                  <option value="1">{t('First paycheck (day {day})', { day: firstPayday })}</option>
                  <option value="2">{t('Second paycheck (day {day})', { day: secondPayday })}</option>
                </select>
              </div>
            ) : null}
            {!template.is_paid ? (
              <>
                <div className="w-full sm:w-auto">
                  <label
                    htmlFor={`amount-${template.id}`}
                    className="sr-only"
                  >
                    {t('Amount')}
                  </label>
                  <input
                    id={`amount-${template.id}`}
                    type="number"
                    min={0}
                    step="0.01"
                    value={amountValue}
                    onChange={(event) =>
                      setAmountDrafts((current) => ({
                        ...current,
                        [template.id]: event.target.value,
                      }))
                    }
                    className={`${inputClass} w-full py-1.5 text-base sm:w-32 sm:text-xs`}
                    title={t('Amount for this month')}
                  />
                </div>
                {isCard ? (
                  <div className="flex items-center gap-1.5">
                    <label
                      htmlFor={`cuotas-${template.id}`}
                      className="text-xs text-muted"
                    >
                      {t('Installments')}
                    </label>
                    <input
                      id={`cuotas-${template.id}`}
                      type="number"
                      min={1}
                      max={60}
                      value={installmentsValue}
                      onChange={(event) =>
                        setInstallmentDrafts((current) => ({
                          ...current,
                          [template.id]: Math.max(1, Number(event.target.value) || 1),
                        }))
                      }
                      className={`${inputClass} w-24 py-1.5 text-base sm:w-20 sm:text-xs`}
                    />
                  </div>
                ) : null}
                <button
                  type="button"
                  onClick={() =>
                    payTemplate.mutate({
                      template,
                      amount: amountValue || template.amount,
                      installments: installmentsValue,
                    })
                  }
                  disabled={
                    payTemplate.isPending &&
                    payTemplate.variables?.template.id === template.id
                  }
                  className={`${primaryButtonClass} flex-1 px-3 py-1.5 text-xs sm:flex-none`}
                >
                  {payTemplate.isPending &&
                  payTemplate.variables?.template.id === template.id
                    ? t('Paying…')
                    : t('Mark paid')}
                </button>
              </>
            ) : null}
            <button
              type="button"
              onClick={() => deleteTemplate.mutate(template.id)}
              aria-label={t('Remove {name}', { name: template.name })}
              className="min-h-11 rounded-lg px-2 py-1.5 text-xs text-muted transition-colors hover:bg-paper hover:text-danger focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
            >
              {t('Remove')}
            </button>
          </div>
        </div>
      </li>
    )
  }

  return (
    <section className="rounded-xl border border-line bg-surface">
      <div className="flex flex-col gap-4 border-b border-line px-4 py-4 sm:flex-row sm:flex-wrap sm:items-start sm:justify-between sm:px-6">
        <div className="min-w-0">
          <h2 className="text-lg font-semibold tracking-tight text-ink">{t('Monthly check')}</h2>
          <p className="mt-1 max-w-2xl text-sm leading-6 text-muted">
            {t('Tick off this month’s bills, subscriptions and installments. Paying from an account updates its balance; paying with a credit card updates the card debt and only asks for the number of installments.')}
          </p>
        </div>
        <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
          <div className="flex min-w-0 flex-1 items-center gap-1 sm:flex-none sm:gap-2">
            <button
              type="button"
              onClick={() => setMonth((current) => shiftMonth(current, -1))}
              className={`${secondaryButtonClass} px-2.5 py-1.5 text-xs sm:px-3`}
            >
              {t('← Prev')}
            </button>
            <span className="min-w-0 flex-1 text-center text-sm font-semibold capitalize text-ink sm:min-w-32">
              {monthLabel(month, locale)}
            </span>
            <button
              type="button"
              onClick={() => setMonth((current) => shiftMonth(current, 1))}
              className={`${secondaryButtonClass} px-2.5 py-1.5 text-xs sm:px-3`}
            >
              {t('Next →')}
            </button>
          </div>
          {month !== monthString(new Date()) ? (
            <button
              type="button"
              onClick={() => setMonth(monthString(new Date()))}
              className={`${secondaryButtonClass} w-full px-3 py-1.5 text-xs sm:w-auto`}
            >
              {t('This month')}
            </button>
          ) : null}
        </div>
      </div>

      <div className="space-y-6 px-4 py-4 sm:px-6 sm:py-5">
        {message ? (
          <p
            role={message.tone === 'error' ? 'alert' : 'status'}
            aria-live="polite"
            className={message.tone === 'error' ? errorClass : successClass}
          >
            {message.text}
          </p>
        ) : null}

        {checkQuery.isLoading ? (
          <p className="text-sm text-muted">{t('Loading monthly check…')}</p>
        ) : checkQuery.isError || !check ? (
          <ErrorNote message={getErrorMessage(checkQuery.error)} />
        ) : (
          <>
            {allPaid ? (
              <p className="rounded-lg border border-success/25 bg-success-soft px-3.5 py-3 text-sm text-success">
                {t('Everything for {month} is paid. Your movements are up to date.', {
                  month: monthLabel(month, locale),
                })}
              </p>
            ) : null}

            {check.installment_plans.length > 0 ? (
              <div>
                <div className="flex flex-wrap items-center justify-between gap-3">
                  <div>
                    <h3 className="text-sm font-semibold text-ink">{t('Card installments this month')}</h3>
                    <p className="text-xs leading-5 text-muted">
                      {t('Each card purchase in installments appears here until the last installment.')}
                    </p>
                  </div>
                  <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
                    <label htmlFor="plan-account" className="text-xs text-muted">
                      {t('Pay from')}
                    </label>
                    <select
                      id="plan-account"
                      value={planAccountId}
                      onChange={(event) => setPlanAccountId(event.target.value)}
                      className={`${inputClass} w-full py-1.5 text-base sm:w-44 sm:text-xs`}
                    >
                      {accounts.length === 0 ? <option value="">{t('No accounts')}</option> : null}
                      {accounts.map((account) => (
                        <option key={account.id} value={account.id}>
                          {account.name}
                        </option>
                      ))}
                    </select>
                  </div>
                </div>
                <ul className="mt-3 space-y-2">
                  {check.installment_plans.map((plan) => (
                    <li
                      key={plan.id}
                      className={`flex flex-col gap-3 rounded-lg border px-3.5 py-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between ${
                        plan.paid_this_month
                          ? 'border-brand/25 bg-brand-soft/40'
                          : 'border-line bg-surface'
                      }`}
                    >
                      <div className="min-w-0 flex-1">
                        <p className="text-sm font-medium text-ink">{plan.description}</p>
                        <p className="mt-0.5 text-xs text-muted">
                          {t('{card} · installment {current} of {total} · {nextAmount} left: {remaining}', {
                            card: plan.card_name ?? t('Credit card'),
                            current: plan.paid_count + 1,
                            total: plan.installments_count,
                            nextAmount: formatMoney(plan.next_amount, currency),
                            remaining: formatMoney(plan.remaining_amount, currency),
                          })}
                        </p>
                      </div>
                      <div className="flex w-full items-center gap-2 sm:w-auto">
                        {plan.paid_this_month ? (
                          <Badge tone="success">{t('Paid')}</Badge>
                        ) : (
                          <button
                            type="button"
                            onClick={() => payInstallment.mutate(plan)}
                            disabled={payInstallment.isPending || planAccountId === ''}
                            className={`${primaryButtonClass} w-full px-3 py-1.5 text-xs sm:w-auto`}
                          >
                            {t('Pay installment')}
                          </button>
                        )}
                      </div>
                    </li>
                  ))}
                </ul>
              </div>
            ) : null}

            <div>
              <h3 className="text-sm font-semibold text-ink">{t('Recurring payments')}</h3>
              <p className="text-xs leading-5 text-muted">
                {t('Bills, services and debt installments configured for every month.')}
              </p>

              {check.templates.length === 0 ? (
                <div className="mt-3">
                  <EmptyState
                    title={t('No recurring payments yet')}
                    description={t('Add your water, electricity, internet, rent or card subscriptions below and they will appear here every month.')}
                  />
                </div>
              ) : isBiweekly ? (
                <div className="mt-3 space-y-4">
                  <p className="rounded-lg border border-line bg-paper/70 px-3.5 py-2.5 text-xs leading-5 text-muted">
                    {t('You are paid biweekly on days {first} and {second}. Payments are grouped by the paycheck that covers them.', {
                      first: firstPayday,
                      second: secondPayday,
                    })}
                  </p>
                  {([
                    { paycheck: 1 as const, label: t('First paycheck (day {day})', { day: firstPayday }) },
                    { paycheck: 2 as const, label: t('Second paycheck (day {day})', { day: secondPayday }) },
                  ]).map((group) => {
                    const items = paycheckGroups(group.paycheck)

                    return (
                      <div key={group.paycheck} className="rounded-xl border border-line bg-paper/40 p-3">
                        <div className="flex flex-wrap items-center justify-between gap-2 px-1 pb-2">
                          <h4 className="text-sm font-semibold text-ink">{group.label}</h4>
                          <span className="text-sm font-semibold tabular-nums text-ink">
                            {formatMoney(paycheckTotal(items), currency)}
                          </span>
                        </div>
                        {items.length === 0 ? (
                          <p className="px-1 pb-1 text-xs text-muted">
                            {t('No payments assigned to this paycheck.')}
                          </p>
                        ) : (
                          <ul className="space-y-2">{items.map(renderTemplate)}</ul>
                        )}
                      </div>
                    )
                  })}
                  {unassignedTemplates.length > 0 ? (
                    <div className="rounded-xl border border-danger/30 bg-danger-soft/40 p-3">
                      <div className="flex flex-wrap items-center justify-between gap-2 px-1 pb-2">
                        <h4 className="text-sm font-semibold text-danger">
                          {t('Unassigned paycheck')}
                        </h4>
                        <span className="text-sm font-semibold tabular-nums text-danger">
                          {formatMoney(paycheckTotal(unassignedTemplates), currency)}
                        </span>
                      </div>
                      <p className="px-1 pb-2 text-xs text-danger">
                        {t('Assign each payment to a paycheck so the split is complete.')}
                      </p>
                      <ul className="space-y-2">{unassignedTemplates.map(renderTemplate)}</ul>
                    </div>
                  ) : null}
                </div>
              ) : (
                <ul className="mt-3 space-y-2">{check.templates.map(renderTemplate)}</ul>
              )}
            </div>
          </>
        )}

        <RecurringPaymentForm
          accounts={accounts}
          cards={cards}
          debts={debts}
          currency={currency}
          isBiweekly={isBiweekly}
          paydays={paydays}
          onCreated={(name) => {
            setMessage({
              tone: 'success',
              text: t('"{name}" added to your monthly check.', { name }),
            })
            invalidate()
          }}
          onError={(text) => setMessage({ tone: 'error', text })}
        />
      </div>
    </section>
  )
}

function RecurringPaymentForm({
  accounts,
  cards,
  debts,
  currency,
  isBiweekly,
  paydays,
  onCreated,
  onError,
}: {
  accounts: PaymentMethods['accounts']
  cards: PaymentMethods['cards']
  debts: DebtsResponse['debts']
  currency: string
  isBiweekly: boolean
  paydays: number[]
  onCreated: (name: string) => void
  onError: (message: string) => void
}) {
  const { t } = useI18n()
  const [name, setName] = useState('')
  const [amount, setAmount] = useState('')
  const [type, setType] = useState<'expense' | 'debt_payment'>('expense')
  const [method, setMethod] = useState<'account' | 'credit_card'>('account')
  const [accountId, setAccountId] = useState('')
  const [cardId, setCardId] = useState('')
  const [debtId, setDebtId] = useState('')
  const [installments, setInstallments] = useState('1')
  const [day, setDay] = useState('')
  const [paycheck, setPaycheck] = useState<'1' | '2'>('1')

  useEffect(() => {
    if (accountId === '' && accounts.length > 0) setAccountId(String(accounts[0].id))
  }, [accounts, accountId])

  useEffect(() => {
    if (cardId === '' && cards.length > 0) setCardId(String(cards[0].id))
  }, [cards, cardId])

  useEffect(() => {
    if (debtId === '' && debts.length > 0) setDebtId(String(debts[0].id))
  }, [debts, debtId])

  const mutation = useMutation({
    mutationFn: async () => {
      await api.post('/finance/recurring-payments', {
        name,
        type,
        amount,
        payment_method: type === 'debt_payment' ? 'account' : method,
        account_id: type === 'debt_payment' || method === 'account' ? Number(accountId) : null,
        card_id: type === 'expense' && method === 'credit_card' ? Number(cardId) : null,
        debt_id: type === 'debt_payment' ? Number(debtId) : null,
        installments: type === 'expense' && method === 'credit_card' ? Number(installments) || 1 : 1,
        day_of_month: day.trim() === '' ? null : Number(day),
        paycheck: isBiweekly ? Number(paycheck) : null,
      })
    },
    onSuccess: () => {
      const created = name
      setName('')
      setAmount('')
      setDay('')
      setInstallments('1')
      onCreated(created)
    },
    onError: (error) => onError(getErrorMessage(error)),
  })

  const noAccounts = accounts.length === 0
  const noCards = cards.length === 0
  const noDebts = debts.filter((debt) => debt.status === 'active').length === 0

  return (
    <details className="rounded-lg border border-line bg-paper/70 px-4 py-3">
      <summary className="cursor-pointer text-sm font-semibold text-ink">
        {t('Add a recurring payment')}
      </summary>
      <form
        className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4"
        onSubmit={(event: FormEvent) => {
          event.preventDefault()
          mutation.mutate()
        }}
      >
        <div className="lg:col-span-2">
          <label htmlFor="rp-name" className={labelClass}>
            {t('Name')}
          </label>
          <input
            id="rp-name"
            required
            value={name}
            onChange={(event) => setName(event.target.value)}
            className={inputClass}
            placeholder={t('Water, electricity, internet, subscription…')}
          />
        </div>
        <div>
          <label htmlFor="rp-amount" className={labelClass}>
            {t('Monthly amount ({currency})', { currency })}
          </label>
          <input
            id="rp-amount"
            type="number"
            min={0}
            step="0.01"
            required
            value={amount}
            onChange={(event) => setAmount(event.target.value)}
            className={inputClass}
            placeholder="100000"
          />
        </div>
        <div>
          <label htmlFor="rp-day" className={labelClass}>
            {t('Day of month')}
          </label>
          <input
            id="rp-day"
            type="number"
            min={1}
            max={31}
            value={day}
            onChange={(event) => setDay(event.target.value)}
            className={inputClass}
            placeholder={t('Optional')}
          />
        </div>
        {isBiweekly ? (
          <div>
            <label htmlFor="rp-paycheck" className={labelClass}>
              {t('Paycheck')}
            </label>
            <select
              id="rp-paycheck"
              required
              value={paycheck}
              onChange={(event) => setPaycheck(event.target.value as '1' | '2')}
              className={inputClass}
            >
              <option value="1">
                {t('First paycheck (day {day})', { day: paydays[0] ?? 15 })}
              </option>
              <option value="2">
                {t('Second paycheck (day {day})', { day: paydays[1] ?? 30 })}
              </option>
            </select>
          </div>
        ) : null}
        <div>
          <label htmlFor="rp-type" className={labelClass}>
            {t('Type')}
          </label>
          <select
            id="rp-type"
            value={type}
            onChange={(event) => setType(event.target.value as 'expense' | 'debt_payment')}
            className={inputClass}
          >
            <option value="expense">{t('Bill / expense')}</option>
            <option value="debt_payment">{t('Debt installment')}</option>
          </select>
        </div>

        {type === 'debt_payment' ? (
          <>
            <div>
              <label htmlFor="rp-debt" className={labelClass}>
                {t('Debt')}
              </label>
              <select
                id="rp-debt"
                value={debtId}
                onChange={(event) => setDebtId(event.target.value)}
                disabled={noDebts}
                className={inputClass}
              >
                {noDebts ? <option value="">{t('No active debts')}</option> : null}
                {debts
                  .filter((debt) => debt.status === 'active')
                  .map((debt) => (
                    <option key={debt.id} value={debt.id}>
                      {debt.name}
                    </option>
                  ))}
              </select>
            </div>
            <div>
              <label htmlFor="rp-account-debt" className={labelClass}>
                {t('Pay from account')}
              </label>
              <select
                id="rp-account-debt"
                value={accountId}
                onChange={(event) => setAccountId(event.target.value)}
                disabled={noAccounts}
                className={inputClass}
              >
                {noAccounts ? <option value="">{t('No accounts')}</option> : null}
                {accounts.map((account) => (
                  <option key={account.id} value={account.id}>
                    {account.name}
                  </option>
                ))}
              </select>
            </div>
          </>
        ) : (
          <>
            <div>
              <label htmlFor="rp-method" className={labelClass}>
                {t('Payment method')}
              </label>
              <select
                id="rp-method"
                value={method}
                onChange={(event) => setMethod(event.target.value as 'account' | 'credit_card')}
                className={inputClass}
              >
                <option value="account">{t('Account / cash')}</option>
                <option value="credit_card">{t('Credit card')}</option>
              </select>
            </div>
            {method === 'account' ? (
              <div>
                <label htmlFor="rp-account" className={labelClass}>
                  {t('Account')}
                </label>
                <select
                  id="rp-account"
                  value={accountId}
                  onChange={(event) => setAccountId(event.target.value)}
                  disabled={noAccounts}
                  className={inputClass}
                >
                  {noAccounts ? <option value="">{t('No accounts')}</option> : null}
                  {accounts.map((account) => (
                    <option key={account.id} value={account.id}>
                      {account.name}
                    </option>
                  ))}
                </select>
              </div>
            ) : (
              <>
                <div>
                  <label htmlFor="rp-card" className={labelClass}>
                    {t('Credit card')}
                  </label>
                  <select
                    id="rp-card"
                    value={cardId}
                    onChange={(event) => setCardId(event.target.value)}
                    disabled={noCards}
                    className={inputClass}
                  >
                    {noCards ? <option value="">{t('No credit cards')}</option> : null}
                    {cards.map((card) => (
                      <option key={card.id} value={card.id}>
                        {card.name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label htmlFor="rp-installments" className={labelClass}>
                    {t('Default installments')}
                  </label>
                  <input
                    id="rp-installments"
                    type="number"
                    min={1}
                    max={60}
                    value={installments}
                    onChange={(event) => setInstallments(event.target.value)}
                    className={inputClass}
                  />
                </div>
              </>
            )}
          </>
        )}

        <div className="flex items-end sm:col-span-2 lg:col-span-4">
          <button
            type="submit"
            disabled={
              mutation.isPending ||
              noAccounts ||
              (type === 'expense' && method === 'credit_card' && noCards) ||
              (type === 'debt_payment' && noDebts)
            }
            className={`${primaryButtonClass} w-full sm:w-auto`}
          >
            {mutation.isPending ? t('Adding…') : t('Add to monthly check')}
          </button>
        </div>
        <p className={`${helperClass} sm:col-span-2 lg:col-span-4`}>
          {t('A credit-card subscription only asks for the number of installments when you mark it paid; the charge is added to that card’s linked debt.')}
        </p>
      </form>
    </details>
  )
}
