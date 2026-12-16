import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useRef, useState, type KeyboardEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { Badge, ErrorNote } from '../components/ui'
import { api, getErrorMessage } from '../lib/api'
import {
  creditorLabels,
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
} from '../lib/styles'
import type {
  AccountType,
  AiAnalysis,
  AiProfile,
  CreditorType,
} from '../lib/types'

const guideStoragePrefix = 'lifeos:guide:v2'

const steps = [
  { title: 'Ingresos', short: 'Salario y cargo' },
  { title: 'Gastos mensuales', short: 'Detalle de gastos' },
  { title: 'Deudas', short: 'Entidades, tasas y cuotas' },
  { title: 'Dinero disponible', short: 'Cuentas y efectivo' },
  { title: 'Pagos mensuales', short: 'Recibos y cuotas' },
  { title: 'Revisión y método', short: 'Recomendación y carga' },
]

const accountTypeOptions: { value: AccountType; label: string }[] = [
  { value: 'checking', label: 'Cuenta bancaria' },
  { value: 'savings', label: 'Ahorros' },
  { value: 'cash', label: 'Efectivo' },
]

const creditorOptions = Object.entries(creditorLabels) as [CreditorType, string][]

const quickExpenses = [
  { name: 'Arriendo / vivienda', amount: '' },
  { name: 'Servicios', amount: '' },
  { name: 'Mercado / alimentación', amount: '' },
  { name: 'Transporte', amount: '' },
  { name: 'Salud', amount: '' },
  { name: 'Ocio', amount: '' },
]

const quickPayments = [
  { name: 'Agua', amount: '100000.00' },
  { name: 'Luz', amount: '100000.00' },
  { name: 'Internet', amount: '100000.00' },
  { name: 'Arriendo', amount: '' },
  { name: 'Mercado', amount: '' },
  { name: 'Transporte', amount: '' },
]

interface GuideExpense {
  name: string
  monthly_limit: string
}

interface GuideDebt {
  name: string
  creditor_type: CreditorType
  is_credit_card: boolean
  credit_limit: string
  current_balance: string
  interest_rate_ea: string
  interest_unknown: boolean
  min_payment: string
  no_min_payment: boolean
  emotional_stress_level: number
  keep_after_payoff: boolean
  is_flexible: boolean
}

interface GuideAccount {
  name: string
  type: AccountType
  balance: string
}

interface GuidePayment {
  key: string
  name: string
  amount: string
  type: 'expense' | 'debt_payment'
  payment_method: 'account' | 'credit_card'
  account_name: string
  card_name: string
  debt_name: string
  installments: number
  due_day: string
}

interface GuideDraft {
  step: number
  occupation: string
  monthly_income: string
  extraordinary_income: string
  no_fixed_expenses: boolean
  expenses: GuideExpense[]
  no_debts: boolean
  debts: GuideDebt[]
  accounts: GuideAccount[]
  payments: GuidePayment[]
  aiHistory: Record<string, AiHistoryMessage[]>
  recommendation: AiAnalysis | null
  recommendation_stale: boolean
}

interface ExtractedDebt {
  name: string
  creditor_type: CreditorType
  is_credit_card?: boolean
  credit_limit?: string | null
  current_balance: string
  interest_rate_ea: string
  min_payment: string
  emotional_stress_level: number
  keep_after_payoff: boolean
  is_flexible: boolean
}

interface ExtractedPayment {
  name: string
  amount: string
  type: 'expense' | 'debt_payment'
  payment_method: 'account' | 'credit_card'
  account_name: string
  card_name: string
  debt_name: string
  installments: number
  due_day: number | null
}

interface GuideExtractData {
  occupation?: string
  monthly_income?: string
  extraordinary_income?: string
  fixed_expenses?: GuideExpense[]
  no_fixed_expenses?: boolean
  debts?: ExtractedDebt[]
  no_debts?: boolean
  accounts?: GuideAccount[]
  no_accounts?: boolean
  payments?: ExtractedPayment[]
}

interface GuideExtractResult {
  data: GuideExtractData
  questions: string[]
  reply: string
}

interface AiHistoryMessage {
  role: 'user' | 'assistant'
  content: string
}

function makeKey(): string {
  return `p-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`
}

function initialDraft(): GuideDraft {
  return {
    step: 0,
    occupation: '',
    monthly_income: '',
    extraordinary_income: '',
    no_fixed_expenses: false,
    expenses: [],
    no_debts: false,
    debts: [],
    accounts: [],
    payments: [],
    aiHistory: {},
    recommendation: null,
    recommendation_stale: false,
  }
}

function loadDraft(storageKey: string): GuideDraft {
  try {
    const raw = window.localStorage.getItem(storageKey)
    if (!raw) return initialDraft()
    const parsed = JSON.parse(raw) as Partial<GuideDraft>
    const base = initialDraft()

    return {
      ...base,
      ...parsed,
      step: typeof parsed.step === 'number' && parsed.step >= 0 && parsed.step <= 5 ? parsed.step : 0,
      expenses: Array.isArray(parsed.expenses) ? parsed.expenses : [],
      debts: Array.isArray(parsed.debts) ? parsed.debts : [],
      accounts: Array.isArray(parsed.accounts) ? parsed.accounts : [],
      payments: Array.isArray(parsed.payments)
        ? parsed.payments.map((payment) => ({ ...payment, key: payment.key ?? makeKey() }))
        : [],
      aiHistory:
        parsed.aiHistory && typeof parsed.aiHistory === 'object' && !Array.isArray(parsed.aiHistory)
          ? parsed.aiHistory
          : {},
      recommendation: parsed.recommendation ?? null,
      recommendation_stale: Boolean(parsed.recommendation_stale),
    }
  } catch {
    return initialDraft()
  }
}

function newDebt(): GuideDebt {
  return {
    name: '',
    creditor_type: 'bank',
    is_credit_card: false,
    credit_limit: '',
    current_balance: '0.00',
    interest_rate_ea: '0.00',
    interest_unknown: false,
    min_payment: '0.00',
    no_min_payment: false,
    emotional_stress_level: 3,
    keep_after_payoff: true,
    is_flexible: false,
  }
}

function newPayment(accountName = ''): GuidePayment {
  return {
    key: makeKey(),
    name: '',
    amount: '',
    type: 'expense',
    payment_method: 'account',
    account_name: accountName,
    card_name: '',
    debt_name: '',
    installments: 1,
    due_day: '',
  }
}

function debtFromExtracted(debt: ExtractedDebt): GuideDebt {
  return {
    name: debt.name,
    creditor_type: debt.creditor_type ?? 'bank',
    is_credit_card: Boolean(debt.is_credit_card),
    credit_limit: debt.credit_limit && Number(debt.credit_limit) > 0 ? debt.credit_limit : '',
    current_balance: debt.current_balance ?? '0.00',
    interest_rate_ea: debt.interest_rate_ea ?? '0.00',
    interest_unknown: false,
    min_payment: debt.min_payment ?? '0.00',
    no_min_payment: Number(debt.min_payment ?? 0) === 0,
    emotional_stress_level: debt.emotional_stress_level ?? 3,
    keep_after_payoff: debt.keep_after_payoff ?? true,
    is_flexible: debt.is_flexible ?? false,
  }
}

function mergeExpenses(current: GuideExpense[], incoming: GuideExpense[]): GuideExpense[] {
  const map = new Map(current.map((expense) => [expense.name.trim().toLowerCase(), expense]))
  for (const expense of incoming) {
    const key = expense.name.trim().toLowerCase()
    if (key !== '') map.set(key, expense)
  }
  return Array.from(map.values())
}

function mergeDebts(current: GuideDebt[], incoming: GuideDebt[]): GuideDebt[] {
  const map = new Map(current.map((debt) => [debt.name.trim().toLowerCase(), debt]))
  for (const debt of incoming) {
    const key = debt.name.trim().toLowerCase()
    if (key !== '') map.set(key, debt)
  }
  return Array.from(map.values())
}

function mergeAccounts(current: GuideAccount[], incoming: GuideAccount[]): GuideAccount[] {
  const map = new Map(current.map((account) => [account.name.trim().toLowerCase(), account]))
  for (const account of incoming) {
    const key = account.name.trim().toLowerCase()
    if (key !== '') map.set(key, account)
  }
  return Array.from(map.values())
}

function matchName(candidates: string[], wanted: string): string {
  const target = wanted.trim().toLowerCase()
  if (target === '') return ''
  return candidates.find((candidate) => candidate.trim().toLowerCase() === target) ?? wanted.trim()
}

function buildProfile(draft: GuideDraft): AiProfile {
  return {
    occupation: draft.occupation.trim(),
    monthly_income: draft.monthly_income || '0',
    extraordinary_income: draft.extraordinary_income || '0',
    fixed_expenses: draft.no_fixed_expenses
      ? []
      : draft.expenses.map((expense) => ({
          name: expense.name.trim(),
          monthly_limit: expense.monthly_limit || '0',
        })),
    accounts: draft.accounts.map((account) => ({
      name: account.name.trim(),
      type: account.type,
      balance: account.balance || '0',
    })),
    debts: draft.no_debts
      ? []
      : draft.debts.map((debt) => ({
          name: debt.name.trim(),
          creditor_type: debt.creditor_type,
          is_credit_card: debt.is_credit_card,
          credit_limit:
            debt.is_credit_card && debt.credit_limit.trim() !== '' ? debt.credit_limit : null,
          current_balance: debt.current_balance || '0',
          interest_rate_ea: debt.interest_unknown ? '0.00' : debt.interest_rate_ea || '0',
          min_payment: debt.no_min_payment ? '0.00' : debt.min_payment || '0',
          emotional_stress_level: debt.emotional_stress_level,
          keep_after_payoff: debt.keep_after_payoff,
          is_flexible: debt.is_flexible,
        })),
  }
}

function buildRecurringPayments(draft: GuideDraft, accountNames: string[], cardNames: string[], debtNames: string[]) {
  return draft.payments.map((payment) => {
    const isDebtPayment = payment.type === 'debt_payment'

    return {
      name: payment.name.trim(),
      type: payment.type,
      amount: payment.amount || '0',
      payment_method: isDebtPayment ? 'account' : payment.payment_method,
      account_name: isDebtPayment || payment.payment_method === 'account'
        ? matchName(accountNames, payment.account_name)
        : '',
      card_name: !isDebtPayment && payment.payment_method === 'credit_card'
        ? matchName(cardNames, payment.card_name)
        : '',
      debt_name: isDebtPayment ? matchName(debtNames, payment.debt_name) : '',
      installments: payment.installments,
      due_day: payment.due_day.trim() === '' ? null : Number(payment.due_day),
    }
  })
}

function validateStep(step: number, draft: GuideDraft): string | null {
  if (step === 0) {
    if (draft.occupation.trim() === '') return 'Escribe a qué te dedicas (tu cargo u ocupación).'
    const income = Number(draft.monthly_income)
    if (draft.monthly_income.trim() === '' || !Number.isFinite(income) || income <= 0) {
      return 'Escribe tu ingreso neto mensual con un monto mayor a 0.'
    }
    return null
  }

  if (step === 1) {
    if (draft.no_fixed_expenses) return null
    if (draft.expenses.length === 0) {
      return 'Agrega al menos un gasto mensual o marca "No tengo gastos fijos".'
    }
    for (const expense of draft.expenses) {
      if (expense.name.trim() === '') return 'Cada gasto necesita un nombre.'
      const amount = Number(expense.monthly_limit)
      if (expense.monthly_limit.trim() === '' || !Number.isFinite(amount) || amount <= 0) {
        return `Escribe un monto mensual mayor a 0 para "${expense.name || 'el gasto'}".`
      }
    }
    return null
  }

  if (step === 2) {
    if (draft.no_debts) return null
    if (draft.debts.length === 0) {
      return 'Agrega al menos una deuda o marca "No tengo deudas".'
    }
    const seen = new Set<string>()
    for (const debt of draft.debts) {
      const label = debt.name.trim() || 'la deuda'
      if (debt.name.trim() === '') return 'Cada deuda necesita el nombre de la entidad o persona.'
      const key = debt.name.trim().toLowerCase()
      if (seen.has(key)) return `Hay dos deudas con el nombre "${debt.name.trim()}". Usa nombres distintos.`
      seen.add(key)

      const balance = Number(debt.current_balance)
      if (debt.current_balance.trim() === '' || !Number.isFinite(balance) || balance < 0) {
        return `Escribe un saldo total válido para ${label}.`
      }
      if (!debt.is_credit_card && balance <= 0) {
        return `Escribe el saldo total de ${label} (mayor a 0).`
      }

      if (!debt.interest_unknown) {
        const rate = Number(debt.interest_rate_ea)
        if (
          debt.interest_rate_ea.trim() === '' ||
          !Number.isFinite(rate) ||
          rate < 0 ||
          rate > 100
        ) {
          return `Escribe una tasa EA entre 0 y 100 para ${label}, o marca "No conozco la tasa".`
        }
      }

      if (!debt.no_min_payment) {
        const minimum = Number(debt.min_payment)
        if (
          debt.min_payment.trim() === '' ||
          !Number.isFinite(minimum) ||
          minimum < 0 ||
          (!debt.is_credit_card && minimum <= 0)
        ) {
          return `Escribe la cuota mínima mensual de ${label}, o marca "Sin cuota fija".`
        }
      }

      if (debt.is_credit_card && debt.credit_limit.trim() !== '') {
        const limit = Number(debt.credit_limit)
        if (!Number.isFinite(limit) || limit < 0) {
          return `El cupo total de ${label} debe ser un número mayor o igual a 0.`
        }
      }
    }
    return null
  }

  if (step === 3) {
    if (draft.accounts.length === 0) {
      return 'Agrega tu cuenta o efectivo, o usa "No tengo dinero disponible".'
    }
    const seen = new Set<string>()
    for (const account of draft.accounts) {
      if (account.name.trim() === '') return 'Cada cuenta necesita un nombre.'
      const key = account.name.trim().toLowerCase()
      if (seen.has(key)) return `Hay dos cuentas con el nombre "${account.name.trim()}".`
      seen.add(key)
      const balance = Number(account.balance)
      if (account.balance.trim() === '' || !Number.isFinite(balance) || balance < 0) {
        return `Escribe un saldo válido para "${account.name.trim()}".`
      }
    }
    return null
  }

  if (step === 4) {
    const accountNames = draft.accounts.map((account) => account.name.trim()).filter(Boolean)
    const cardNames = draft.no_debts
      ? []
      : draft.debts
          .filter((debt) => debt.is_credit_card)
          .map((debt) => debt.name.trim())
          .filter(Boolean)
    const debtNames = draft.no_debts
      ? []
      : draft.debts.map((debt) => debt.name.trim()).filter(Boolean)

    for (const payment of draft.payments) {
      const label = payment.name.trim() || 'el pago'
      if (payment.name.trim() === '') return 'Cada pago mensual necesita un nombre.'
      const amount = Number(payment.amount)
      if (payment.amount.trim() === '' || !Number.isFinite(amount) || amount <= 0) {
        return `Escribe un monto mayor a 0 para "${label}".`
      }
      if (payment.type === 'debt_payment') {
        if (!debtNames.includes(payment.debt_name)) {
          return `Selecciona a qué deuda corresponde la cuota "${label}".`
        }
        if (!accountNames.includes(payment.account_name)) {
          return `Selecciona la cuenta con la que pagas "${label}".`
        }
      } else if (payment.payment_method === 'credit_card') {
        if (!cardNames.includes(payment.card_name)) {
          return `Selecciona la tarjeta de crédito para "${label}" o agrega una tarjeta en Deudas.`
        }
        if (!Number.isInteger(payment.installments) || payment.installments < 1 || payment.installments > 60) {
          return `El número de cuotas de "${label}" debe estar entre 1 y 60.`
        }
      } else if (!accountNames.includes(payment.account_name)) {
        return `Selecciona la cuenta con la que pagas "${label}".`
      }
      if (payment.due_day.trim() !== '') {
        const day = Number(payment.due_day)
        if (!Number.isInteger(day) || day < 1 || day > 31) {
          return `El día de pago de "${label}" debe estar entre 1 y 31.`
        }
      }
    }
    return null
  }

  return null
}

export function GuidePage() {
  const { user, logout } = useAuth()
  const navigate = useNavigate()
  const queryClient = useQueryClient()

  const storageKey = user ? `${guideStoragePrefix}:${user.id}` : guideStoragePrefix
  const currency = user?.settings.currency ?? 'COP'

  const [draft, setDraft] = useState<GuideDraft>(() => loadDraft(storageKey))
  const [stepError, setStepError] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [recommendPending, setRecommendPending] = useState(false)
  const [recommendError, setRecommendError] = useState<string | null>(null)

  const completedRef = useRef(false)
  const scrollRef = useRef<HTMLDivElement | null>(null)

  useEffect(() => {
    if (!user || completedRef.current) return
    window.localStorage.setItem(storageKey, JSON.stringify(draft))
  }, [user, storageKey, draft])

  useEffect(() => {
    if (draft.step !== 5) return
    if (draft.recommendation && !draft.recommendation_stale) return
    void generateRecommendation()
    // The recommendation is regenerated only when entering the review step.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [draft.step])

  const commit = useMutation({
    mutationFn: async () => {
      if (!draft.recommendation) {
        throw new Error('Genera primero la recomendación del asesor.')
      }

      const profile = buildProfile(draft)
      const accountNames = profile.accounts.map((account) => account.name)
      const cardNames = profile.debts
        .filter((debt) => debt.is_credit_card)
        .map((debt) => debt.name)
      const debtNames = profile.debts.map((debt) => debt.name)

      const response = await api.post<{
        data: { applied: { accounts: number; budgets: number; debts: number; recurring_payments: number } }
      }>('/ai/onboarding/commit', {
        analysis_id: draft.recommendation.id,
        profile,
        recurring_payments: buildRecurringPayments(draft, accountNames, cardNames, debtNames),
      })

      return response.data.data
    },
    onSuccess: async () => {
      completedRef.current = true
      window.localStorage.removeItem(storageKey)
      queryClient.invalidateQueries({ queryKey: ['finance'] })
      queryClient.invalidateQueries({ queryKey: ['rewards'] })
      queryClient.invalidateQueries({ queryKey: ['schedule'] })
      queryClient.invalidateQueries({ queryKey: ['ai'] })
      await queryClient.refetchQueries({ queryKey: ['me'] })
      navigate('/finance', { replace: true })
    },
    onError: (requestError) => setError(getErrorMessage(requestError)),
  })

  function mutateDraft(updater: (current: GuideDraft) => GuideDraft) {
    setDraft((current) => {
      const next = updater(current)
      return {
        ...next,
        recommendation_stale: next.recommendation ? true : next.recommendation_stale,
      }
    })
  }

  function validateCurrent(): boolean {
    const message = validateStep(draft.step, draft)
    setStepError(message)
    return message === null
  }

  function goToStep(nextStep: number) {
    setStepError(null)
    setError(null)
    setDraft((current) => ({ ...current, step: nextStep }))
    scrollRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }

  function handleNext() {
    if (!validateCurrent()) return
    goToStep(Math.min(5, draft.step + 1))
  }

  function handleBack() {
    if (draft.step === 0) return
    goToStep(draft.step - 1)
  }

  function resetGuide() {
    if (!window.confirm('¿Reiniciar la Guía y borrar el borrador? Tus datos guardados no se borran.')) {
      return
    }
    const fresh = initialDraft()
    window.localStorage.removeItem(storageKey)
    setDraft(fresh)
    setStepError(null)
    setError(null)
    setRecommendError(null)
  }

  async function handleLogout() {
    await logout()
    navigate('/login', { replace: true })
  }

  async function generateRecommendation() {
    setRecommendPending(true)
    setRecommendError(null)

    try {
      const profile = buildProfile(draft)
      const response = await api.post<{ data: AiAnalysis }>('/ai/guide/recommend', { profile })
      const analysis = response.data.data

      setDraft((current) => ({
        ...current,
        recommendation: analysis,
        recommendation_stale: false,
      }))
    } catch (requestError) {
      setRecommendError(getErrorMessage(requestError))
    } finally {
      setRecommendPending(false)
    }
  }

  function applyExtract(section: string, result: GuideExtractResult): string[] {
    const data = result.data
    const notes = [...result.questions]

    mutateDraft((current) => {
      if (section === 'income') {
        return {
          ...current,
          occupation: data.occupation?.trim() ? data.occupation.trim() : current.occupation,
          monthly_income:
            data.monthly_income && Number(data.monthly_income) > 0
              ? data.monthly_income
              : current.monthly_income,
          extraordinary_income:
            data.extraordinary_income && Number(data.extraordinary_income) > 0
              ? data.extraordinary_income
              : current.extraordinary_income,
        }
      }

      if (section === 'expenses') {
        const incoming = Array.isArray(data.fixed_expenses) ? data.fixed_expenses : []
        return {
          ...current,
          no_fixed_expenses: Boolean(data.no_fixed_expenses) && incoming.length === 0,
          expenses: incoming.length > 0
            ? mergeExpenses(current.expenses, incoming)
            : current.expenses,
        }
      }

      if (section === 'debts') {
        const incoming = Array.isArray(data.debts)
          ? data.debts.filter((debt) => debt.name.trim() !== '').map(debtFromExtracted)
          : []
        return {
          ...current,
          no_debts: Boolean(data.no_debts) && incoming.length === 0,
          debts: incoming.length > 0 ? mergeDebts(current.debts, incoming) : current.debts,
        }
      }

      if (section === 'accounts') {
        const incoming = Array.isArray(data.accounts)
          ? data.accounts.filter((account) => account.name.trim() !== '')
          : []
        return {
          ...current,
          accounts: incoming.length > 0 ? mergeAccounts(current.accounts, incoming) : current.accounts,
        }
      }

      if (section === 'payments') {
        const incoming = Array.isArray(data.payments) ? data.payments : []
        if (incoming.length === 0) return current
        const accountNames = current.accounts.map((account) => account.name.trim()).filter(Boolean)
        const cardNames = current.debts
          .filter((debt) => debt.is_credit_card)
          .map((debt) => debt.name.trim())
          .filter(Boolean)
        const debtNames = current.debts.map((debt) => debt.name.trim()).filter(Boolean)
        const existing = new Map(
          current.payments.map((payment) => [payment.name.trim().toLowerCase(), payment]),
        )

        for (const payment of incoming) {
          const key = payment.name.trim().toLowerCase()
          const type = payment.type === 'debt_payment' ? 'debt_payment' : 'expense'
          const method = type === 'debt_payment' ? 'account' : payment.payment_method
          const mapped: GuidePayment = {
            key: existing.get(key)?.key ?? makeKey(),
            name: payment.name.trim(),
            amount: payment.amount,
            type,
            payment_method: method,
            account_name:
              method === 'account'
                ? matchName(accountNames, payment.account_name || accountNames[0] || '')
                : '',
            card_name:
              method === 'credit_card'
                ? matchName(cardNames, payment.card_name || cardNames[0] || '')
                : '',
            debt_name:
              type === 'debt_payment'
                ? matchName(debtNames, payment.debt_name || debtNames[0] || '')
                : '',
            installments: Math.max(1, Math.min(60, payment.installments || 1)),
            due_day: payment.due_day ? String(payment.due_day) : '',
          }
          existing.set(key, mapped)
        }

        return { ...current, payments: Array.from(existing.values()) }
      }

      return current
    })

    return notes
  }

  function applyAi(section: string, result: GuideExtractResult) {
    setStepError(null)
    applyExtract(section, result)
    setError(null)
  }

  function recordAiExchange(section: string, userText: string, assistantText: string) {
    mutateDraft((current) => {
      const history = current.aiHistory ?? {}

      return {
        ...current,
        aiHistory: {
          ...history,
          [section]: [
            ...(history[section] ?? []),
            { role: 'user' as const, content: userText },
            { role: 'assistant' as const, content: assistantText },
          ],
        },
      }
    })
  }

  const accountNames = draft.accounts.map((account) => account.name.trim()).filter(Boolean)
  const cardDebts = draft.no_debts ? [] : draft.debts.filter((debt) => debt.is_credit_card)
  const cardNames = cardDebts.map((debt) => debt.name.trim()).filter(Boolean)
  const allDebtNames = draft.no_debts ? [] : draft.debts.map((debt) => debt.name.trim()).filter(Boolean)
  const expenseTotal = draft.no_fixed_expenses
    ? 0
    : draft.expenses.reduce((sum, expense) => sum + (Number(expense.monthly_limit) || 0), 0)
  const debtTotal = draft.no_debts
    ? 0
    : draft.debts.reduce((sum, debt) => sum + (Number(debt.current_balance) || 0), 0)
  const accountsTotal = draft.accounts.reduce(
    (sum, account) => sum + (Number(account.balance) || 0),
    0,
  )
  const paymentsTotal = draft.payments.reduce(
    (sum, payment) => sum + (Number(payment.amount) || 0),
    0,
  )

  return (
    <div className="min-h-screen bg-paper" ref={scrollRef}>
      <header className="border-b border-line bg-surface">
        <div className="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-4 px-4 py-4 sm:px-6 lg:px-8">
          <div className="flex items-center gap-3">
            <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-brand text-base font-semibold text-white">
              L
            </span>
            <span>
              <span className="block text-sm font-semibold tracking-tight text-ink">LifeOS</span>
              <span className="block text-xs text-muted">Guía financiera</span>
            </span>
          </div>

          <div className="flex items-center gap-2">
            {user && !user.needs_onboarding ? (
              <Link to="/" className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}>
                Volver al panel
              </Link>
            ) : null}
            <button
              type="button"
              onClick={handleLogout}
              className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
            >
              Sign out
            </button>
          </div>
        </div>
      </header>

      <main className="mx-auto max-w-5xl px-4 py-6 sm:px-6 lg:px-8 lg:py-10">
        <div className="flex flex-wrap items-end justify-between gap-4">
          <div>
            <p className="text-sm font-medium text-brand">Guía</p>
            <h1 className="mt-1 text-balance text-3xl font-semibold tracking-tight text-ink">
              Tu perfil financiero, paso a paso.
            </h1>
            <p className="mt-2 max-w-3xl text-sm leading-6 text-muted">
              Completa cada sección con tus cifras exactas. Puedes usar el ayudante de IA dentro de
              cada paso para ordenar lo que escribas; la Guía nunca avanza hasta que la sección esté
              completa.
            </p>
          </div>
          <button
            type="button"
            onClick={resetGuide}
            className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
          >
            Reiniciar guía
          </button>
        </div>

        <nav aria-label="Pasos de la guía" className="mt-6 rounded-xl border border-line bg-surface p-4">
          <ol className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
            {steps.map((item, index) => {
              const isCurrent = draft.step === index
              const isDone = draft.step > index
              return (
                <li key={item.title} className="flex items-start gap-2.5">
                  <span
                    aria-hidden="true"
                    className={`mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold ${
                      isCurrent
                        ? 'bg-brand text-white'
                        : isDone
                          ? 'bg-success-soft text-success'
                          : 'bg-paper text-muted'
                    }`}
                  >
                    {isDone ? '✓' : index + 1}
                  </span>
                  <span className="min-w-0">
                    <span
                      className={`block text-xs font-semibold ${
                        isCurrent ? 'text-ink' : 'text-ink-soft'
                      }`}
                    >
                      {item.title}
                    </span>
                    <span className="hidden text-[11px] leading-4 text-muted sm:block">
                      {item.short}
                    </span>
                  </span>
                </li>
              )
            })}
          </ol>
        </nav>

        {error ? (
          <div className="mt-4">
            <ErrorNote message={error} />
          </div>
        ) : null}

        <section className="mt-6 rounded-xl border border-line bg-surface p-5 sm:p-7">
          <div className="flex flex-wrap items-baseline justify-between gap-2">
            <div>
              <p className="text-xs font-medium text-brand">
                Paso {draft.step + 1} de {steps.length}
              </p>
              <h2 className="mt-1 text-2xl font-semibold tracking-tight text-ink">
                {steps[draft.step].title}
              </h2>
            </div>
            {draft.step === 5 && draft.recommendation ? (
              <Badge tone={draft.recommendation_stale ? 'accent' : 'success'}>
                {draft.recommendation_stale ? 'Por actualizar' : 'Listo para cargar'}
              </Badge>
            ) : null}
          </div>

          {draft.step === 0 ? (
            <div className="mt-5 space-y-5">
              <p className="text-sm leading-6 text-muted">
                Primero lo esencial: a qué te dedicas y cuánto dinero entra al mes de forma recurrente.
                Si hoy recibes ingresos extras (prima, bono, trabajo puntual), puedes anotarlos aparte.
              </p>

              <AiAssistBox
                section="income"
                placeholder="Ejemplo: Soy desarrollador de software y gano 4.200.000 al mes. En diciembre recibo una prima de 2.000.000."
                context={{
                  occupation: draft.occupation,
                  monthly_income: draft.monthly_income,
                  extraordinary_income: draft.extraordinary_income,
                }}
                history={draft.aiHistory?.income ?? []}
                onExtract={applyAi}
                onExchange={recordAiExchange}
              />

              <div className="grid gap-5 sm:grid-cols-2">
                <div className="sm:col-span-2">
                  <label htmlFor="guide-occupation" className={labelClass}>
                    Cargo / a qué te dedicas
                  </label>
                  <input
                    id="guide-occupation"
                    value={draft.occupation}
                    onChange={(event) =>
                      mutateDraft((current) => ({ ...current, occupation: event.target.value }))
                    }
                    className={inputClass}
                    placeholder="Desarrollador de software, docente, emprendedor…"
                  />
                </div>
                <div>
                  <label htmlFor="guide-income" className={labelClass}>
                    Salario o ingreso neto mensual ({currency})
                  </label>
                  <input
                    id="guide-income"
                    type="number"
                    min={0}
                    step="0.01"
                    value={draft.monthly_income}
                    onChange={(event) =>
                      mutateDraft((current) => ({ ...current, monthly_income: event.target.value }))
                    }
                    className={inputClass}
                    placeholder="4200000"
                  />
                  <p className={helperClass}>
                    Monto neto que recibes al mes. Si te pagan por quincena, suma las dos quincenas.
                  </p>
                </div>
                <div>
                  <label htmlFor="guide-extra-income" className={labelClass}>
                    Ingresos extraordinarios próximos (opcional)
                  </label>
                  <input
                    id="guide-extra-income"
                    type="number"
                    min={0}
                    step="0.01"
                    value={draft.extraordinary_income}
                    onChange={(event) =>
                      mutateDraft((current) => ({
                        ...current,
                        extraordinary_income: event.target.value,
                      }))
                    }
                    className={inputClass}
                    placeholder="0"
                  />
                  <p className={helperClass}>Primas, bonos o ingresos que no se repiten cada mes.</p>
                </div>
              </div>
            </div>
          ) : null}

          {draft.step === 1 ? (
            <div className="mt-5 space-y-5">
              <p className="text-sm leading-6 text-muted">
                Anota tus gastos mensuales con el nombre y el monto. Mientras más detallados, mejor
                será el cálculo de tu flujo libre.
              </p>

              <AiAssistBox
                section="expenses"
                placeholder="Ejemplo: arriendo 1.100.000, servicios 320.000, mercado 650.000, transporte 250.000 y ocio 150.000."
                context={{
                  fixed_expenses: draft.expenses,
                  no_fixed_expenses: draft.no_fixed_expenses,
                }}
                history={draft.aiHistory?.expenses ?? []}
                onExtract={applyAi}
                onExchange={recordAiExchange}
              />

              <label className="flex w-fit items-center gap-2.5 text-sm text-ink-soft">
                <input
                  type="checkbox"
                  checked={draft.no_fixed_expenses}
                  onChange={(event) =>
                    mutateDraft((current) => ({
                      ...current,
                      no_fixed_expenses: event.target.checked,
                    }))
                  }
                  className="h-4 w-4 rounded border-line-strong accent-brand"
                />
                No tengo gastos fijos mensuales
              </label>

              {!draft.no_fixed_expenses ? (
                <>
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-xs font-medium text-muted">Agregar rápido:</span>
                    {quickExpenses.map((suggestion) => (
                      <button
                        key={suggestion.name}
                        type="button"
                        onClick={() =>
                          mutateDraft((current) => ({
                            ...current,
                            expenses: mergeExpenses(current.expenses, [
                              { name: suggestion.name, monthly_limit: suggestion.amount },
                            ]),
                          }))
                        }
                        className="rounded-full border border-line bg-paper px-2.5 py-1 text-xs text-ink-soft transition-colors hover:border-brand/40 hover:text-brand"
                      >
                        + {suggestion.name}
                      </button>
                    ))}
                  </div>

                  {draft.expenses.length === 0 ? (
                    <p className="rounded-lg border border-dashed border-line-strong px-4 py-5 text-center text-sm text-muted">
                      Aún no hay gastos. Agrega uno o escríbelos en el ayudante de IA.
                    </p>
                  ) : (
                    <ul className="space-y-2">
                      {draft.expenses.map((expense, index) => (
                        <li key={`expense-${index}`} className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_11rem_auto]">
                          <input
                            aria-label={`Nombre del gasto ${index + 1}`}
                            value={expense.name}
                            onChange={(event) =>
                              mutateDraft((current) => ({
                                ...current,
                                expenses: current.expenses.map((item, position) =>
                                  position === index ? { ...item, name: event.target.value } : item,
                                ),
                              }))
                            }
                            className={inputClass}
                            placeholder="Arriendo, servicios, mercado…"
                          />
                          <input
                            aria-label={`Monto mensual del gasto ${index + 1}`}
                            type="number"
                            min={0}
                            step="0.01"
                            value={expense.monthly_limit}
                            onChange={(event) =>
                              mutateDraft((current) => ({
                                ...current,
                                expenses: current.expenses.map((item, position) =>
                                  position === index
                                    ? { ...item, monthly_limit: event.target.value }
                                    : item,
                                ),
                              }))
                            }
                            className={inputClass}
                            placeholder="Monto mensual"
                          />
                          <button
                            type="button"
                            onClick={() =>
                              mutateDraft((current) => ({
                                ...current,
                                expenses: current.expenses.filter((_, position) => position !== index),
                              }))
                            }
                            aria-label={`Quitar ${expense.name || 'gasto'}`}
                            className={`${secondaryButtonClass} px-3`}
                          >
                            Quitar
                          </button>
                        </li>
                      ))}
                    </ul>
                  )}

                  <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-4">
                    <button
                      type="button"
                      onClick={() =>
                        mutateDraft((current) => ({
                          ...current,
                          expenses: [...current.expenses, { name: '', monthly_limit: '' }],
                        }))
                      }
                      className={secondaryButtonClass}
                    >
                      + Agregar gasto
                    </button>
                    <p className="text-sm text-muted">
                      Total mensual:{' '}
                      <strong className="tabular-nums text-ink">{formatMoney(expenseTotal, currency)}</strong>
                    </p>
                  </div>
                </>
              ) : (
                <p className="rounded-lg bg-paper px-4 py-3 text-sm text-muted">
                  Marcaste que no tienes gastos fijos. Continuarás sin categorías de gasto en tu
                  presupuesto inicial.
                </p>
              )}
            </div>
          ) : null}

          {draft.step === 2 ? (
            <div className="mt-5 space-y-5">
              <p className="text-sm leading-6 text-muted">
                Registra cada deuda: a quién le debes, saldo total, tasa de interés EA si la conoces y
                cuota mínima mensual. Si la deuda es una <strong>tarjeta de crédito</strong>, márcala
                para poder usarla como medio de pago y registrar compras en cuotas.
              </p>

              <AiAssistBox
                section="debts"
                placeholder="Ejemplo: tarjeta Nu con 3.500.000 al 28,5% EA, cuota mínima 350.000 y cupo de 6.000.000. Le debo 1.000.000 a mi mamá sin intereses y sin cuota fija."
                context={{
                  no_debts: draft.no_debts,
                  debts: draft.debts.map((debt) => ({
                    name: debt.name,
                    creditor_type: debt.creditor_type,
                    is_credit_card: debt.is_credit_card,
                    credit_limit: debt.credit_limit,
                    current_balance: debt.current_balance,
                    interest_rate_ea: debt.interest_unknown ? null : debt.interest_rate_ea,
                    min_payment: debt.no_min_payment ? 0 : debt.min_payment,
                  })),
                }}
                history={draft.aiHistory?.debts ?? []}
                onExtract={applyAi}
                onExchange={recordAiExchange}
              />

              <label className="flex w-fit items-center gap-2.5 text-sm text-ink-soft">
                <input
                  type="checkbox"
                  checked={draft.no_debts}
                  onChange={(event) =>
                    mutateDraft((current) => ({ ...current, no_debts: event.target.checked }))
                  }
                  className="h-4 w-4 rounded border-line-strong accent-brand"
                />
                No tengo deudas
              </label>

              {!draft.no_debts ? (
                <>
                  {draft.debts.length === 0 ? (
                    <p className="rounded-lg border border-dashed border-line-strong px-4 py-5 text-center text-sm text-muted">
                      Aún no hay deudas. Agrega una o descríbelas en el ayudante de IA.
                    </p>
                  ) : (
                    <ul className="space-y-4">
                      {draft.debts.map((debt, index) => (
                        <li key={`debt-${index}`} className="rounded-xl border border-line p-4">
                          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <div className="sm:col-span-2 lg:col-span-1">
                              <label className={labelClass}>Entidad o persona</label>
                              <input
                                value={debt.name}
                                onChange={(event) =>
                                  mutateDraft((current) => ({
                                    ...current,
                                    debts: current.debts.map((item, position) =>
                                      position === index ? { ...item, name: event.target.value } : item,
                                    ),
                                  }))
                                }
                                className={inputClass}
                                placeholder="Tarjeta Nu, Banco X, Mamá…"
                              />
                            </div>
                            <div>
                              <label className={labelClass}>Tipo de acreedor</label>
                              <select
                                value={debt.creditor_type}
                                onChange={(event) =>
                                  mutateDraft((current) => ({
                                    ...current,
                                    debts: current.debts.map((item, position) =>
                                      position === index
                                        ? { ...item, creditor_type: event.target.value as CreditorType }
                                        : item,
                                    ),
                                  }))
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
                              <label className={labelClass}>Saldo total ({currency})</label>
                              <input
                                type="number"
                                min={0}
                                step="0.01"
                                value={debt.current_balance}
                                onChange={(event) =>
                                  mutateDraft((current) => ({
                                    ...current,
                                    debts: current.debts.map((item, position) =>
                                      position === index
                                        ? { ...item, current_balance: event.target.value }
                                        : item,
                                    ),
                                  }))
                                }
                                className={inputClass}
                              />
                            </div>
                            <div>
                              <label className={labelClass}>Tasa de interés EA (%)</label>
                              <input
                                type="number"
                                min={0}
                                max={100}
                                step="0.01"
                                disabled={debt.interest_unknown}
                                value={debt.interest_unknown ? '' : debt.interest_rate_ea}
                                onChange={(event) =>
                                  mutateDraft((current) => ({
                                    ...current,
                                    debts: current.debts.map((item, position) =>
                                      position === index
                                        ? { ...item, interest_rate_ea: event.target.value }
                                        : item,
                                    ),
                                  }))
                                }
                                className={`${inputClass} disabled:bg-paper disabled:text-muted`}
                                placeholder="Ej. 28.5"
                              />
                              <label className="mt-2 flex items-center gap-2 text-xs text-ink-soft">
                                <input
                                  type="checkbox"
                                  checked={debt.interest_unknown}
                                  onChange={(event) =>
                                    mutateDraft((current) => ({
                                      ...current,
                                      debts: current.debts.map((item, position) =>
                                        position === index
                                          ? { ...item, interest_unknown: event.target.checked }
                                          : item,
                                      ),
                                    }))
                                  }
                                  className="h-3.5 w-3.5 rounded border-line-strong accent-brand"
                                />
                                No conozco la tasa
                              </label>
                            </div>
                            <div>
                              <label className={labelClass}>Cuota mínima mensual ({currency})</label>
                              <input
                                type="number"
                                min={0}
                                step="0.01"
                                disabled={debt.no_min_payment}
                                value={debt.no_min_payment ? '' : debt.min_payment}
                                onChange={(event) =>
                                  mutateDraft((current) => ({
                                    ...current,
                                    debts: current.debts.map((item, position) =>
                                      position === index
                                        ? { ...item, min_payment: event.target.value }
                                        : item,
                                    ),
                                  }))
                                }
                                className={`${inputClass} disabled:bg-paper disabled:text-muted`}
                                placeholder="Ej. 350000"
                              />
                              <label className="mt-2 flex items-center gap-2 text-xs text-ink-soft">
                                <input
                                  type="checkbox"
                                  checked={debt.no_min_payment}
                                  onChange={(event) =>
                                    mutateDraft((current) => ({
                                      ...current,
                                      debts: current.debts.map((item, position) =>
                                        position === index
                                          ? { ...item, no_min_payment: event.target.checked }
                                          : item,
                                      ),
                                    }))
                                  }
                                  className="h-3.5 w-3.5 rounded border-line-strong accent-brand"
                                />
                                Sin cuota fija
                              </label>
                            </div>
                            <div>
                              <label className={labelClass}>Estrés emocional (1–5)</label>
                              <select
                                value={debt.emotional_stress_level}
                                onChange={(event) =>
                                  mutateDraft((current) => ({
                                    ...current,
                                    debts: current.debts.map((item, position) =>
                                      position === index
                                        ? {
                                            ...item,
                                            emotional_stress_level: Number(event.target.value) || 3,
                                          }
                                        : item,
                                    ),
                                  }))
                                }
                                className={inputClass}
                              >
                                {[1, 2, 3, 4, 5].map((level) => (
                                  <option key={level} value={level}>
                                    {level} {level === 1 ? '· Tranquilo' : level === 5 ? '· Muy estresante' : ''}
                                  </option>
                                ))}
                              </select>
                            </div>
                          </div>

                          <div className="mt-4 flex flex-wrap items-center gap-x-6 gap-y-3 rounded-lg bg-paper px-3.5 py-3">
                            <label className="flex items-center gap-2 text-sm text-ink-soft">
                              <input
                                type="checkbox"
                                checked={debt.is_credit_card}
                                onChange={(event) =>
                                  mutateDraft((current) => ({
                                    ...current,
                                    debts: current.debts.map((item, position) =>
                                      position === index
                                        ? { ...item, is_credit_card: event.target.checked }
                                        : item,
                                    ),
                                  }))
                                }
                                className="h-4 w-4 rounded border-line-strong accent-brand"
                              />
                              Es tarjeta de crédito (usar para pagar)
                            </label>

                            {debt.is_credit_card ? (
                              <div className="flex items-center gap-2">
                                <label htmlFor={`credit-limit-${index}`} className="text-xs text-muted">
                                  Cupo total ({currency})
                                </label>
                                <input
                                  id={`credit-limit-${index}`}
                                  type="number"
                                  min={0}
                                  step="0.01"
                                  value={debt.credit_limit}
                                  onChange={(event) =>
                                    mutateDraft((current) => ({
                                      ...current,
                                      debts: current.debts.map((item, position) =>
                                        position === index
                                          ? { ...item, credit_limit: event.target.value }
                                          : item,
                                      ),
                                    }))
                                  }
                                  className={`${inputClass} w-36`}
                                  placeholder="Opcional"
                                />
                              </div>
                            ) : null}

                            <label className="flex items-center gap-2 text-sm text-ink-soft">
                              <input
                                type="checkbox"
                                checked={debt.keep_after_payoff}
                                onChange={(event) =>
                                  mutateDraft((current) => ({
                                    ...current,
                                    debts: current.debts.map((item, position) =>
                                      position === index
                                        ? { ...item, keep_after_payoff: event.target.checked }
                                        : item,
                                    ),
                                  }))
                                }
                                className="h-4 w-4 rounded border-line-strong accent-brand"
                              />
                              Mantener producto al pagar
                            </label>

                            <button
                              type="button"
                              onClick={() =>
                                mutateDraft((current) => ({
                                  ...current,
                                  debts: current.debts.filter((_, position) => position !== index),
                                }))
                              }
                              className={`${secondaryButtonClass} ml-auto px-3 py-1.5 text-xs`}
                            >
                              Quitar deuda
                            </button>
                          </div>
                        </li>
                      ))}
                    </ul>
                  )}

                  <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-4">
                    <button
                      type="button"
                      onClick={() =>
                        mutateDraft((current) => ({ ...current, debts: [...current.debts, newDebt()] }))
                      }
                      className={secondaryButtonClass}
                    >
                      + Agregar deuda
                    </button>
                    <p className="text-sm text-muted">
                      Total adeudado:{' '}
                      <strong className="tabular-nums text-ink">{formatMoney(debtTotal, currency)}</strong>
                    </p>
                  </div>
                </>
              ) : (
                <p className="rounded-lg bg-paper px-4 py-3 text-sm text-muted">
                  Marcaste que no tienes deudas. Tu perfil seguirá sin obligaciones y podrás enfocarte
                  en ahorro y control de gastos.
                </p>
              )}
            </div>
          ) : null}

          {draft.step === 3 ? (
            <div className="mt-5 space-y-5">
              <p className="text-sm leading-6 text-muted">
                ¿Cuánto dinero tienes disponible hoy y dónde? Agrega tus cuentas bancarias, ahorros o
                efectivo con su saldo actual. Las tarjetas de crédito ya quedaron vinculadas en el paso
                de deudas.
              </p>

              <AiAssistBox
                section="accounts"
                placeholder="Ejemplo: tengo 800.000 en mi cuenta de nómina del Banco X y 200.000 en efectivo."
                context={{ accounts: draft.accounts }}
                history={draft.aiHistory?.accounts ?? []}
                onExtract={applyAi}
                onExchange={recordAiExchange}
              />

              {draft.accounts.length === 0 ? (
                <p className="rounded-lg border border-dashed border-line-strong px-4 py-5 text-center text-sm text-muted">
                  Aún no hay cuentas. Agrega una o usa el botón de abajo si hoy no tienes dinero
                  disponible.
                </p>
              ) : (
                <ul className="space-y-2">
                  {draft.accounts.map((account, index) => (
                    <li key={`account-${index}`} className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_10rem_10rem_auto]">
                      <input
                        aria-label={`Nombre de la cuenta ${index + 1}`}
                        value={account.name}
                        onChange={(event) =>
                          mutateDraft((current) => ({
                            ...current,
                            accounts: current.accounts.map((item, position) =>
                              position === index ? { ...item, name: event.target.value } : item,
                            ),
                          }))
                        }
                        className={inputClass}
                        placeholder="Cuenta nómina, efectivo…"
                      />
                      <select
                        aria-label={`Tipo de la cuenta ${index + 1}`}
                        value={account.type}
                        onChange={(event) =>
                          mutateDraft((current) => ({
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
                        {accountTypeOptions.map((option) => (
                          <option key={option.value} value={option.value}>
                            {option.label}
                          </option>
                        ))}
                      </select>
                      <input
                        aria-label={`Saldo de la cuenta ${index + 1}`}
                        type="number"
                        min={0}
                        step="0.01"
                        value={account.balance}
                        onChange={(event) =>
                          mutateDraft((current) => ({
                            ...current,
                            accounts: current.accounts.map((item, position) =>
                              position === index ? { ...item, balance: event.target.value } : item,
                            ),
                          }))
                        }
                        className={inputClass}
                        placeholder="Saldo"
                      />
                      <button
                        type="button"
                        onClick={() =>
                          mutateDraft((current) => ({
                            ...current,
                            accounts: current.accounts.filter((_, position) => position !== index),
                          }))
                        }
                        aria-label={`Quitar ${account.name || 'cuenta'}`}
                        className={`${secondaryButtonClass} px-3`}
                      >
                        Quitar
                      </button>
                    </li>
                  ))}
                </ul>
              )}

              <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-4">
                <div className="flex flex-wrap gap-2">
                  <button
                    type="button"
                    onClick={() =>
                      mutateDraft((current) => ({
                        ...current,
                        accounts: [...current.accounts, { name: '', type: 'checking', balance: '0.00' }],
                      }))
                    }
                    className={secondaryButtonClass}
                  >
                    + Agregar cuenta
                  </button>
                  <button
                    type="button"
                    onClick={() =>
                      mutateDraft((current) => ({
                        ...current,
                        accounts: [{ name: 'Efectivo', type: 'cash', balance: '0.00' }],
                      }))
                    }
                    className={secondaryButtonClass}
                  >
                    No tengo dinero disponible
                  </button>
                </div>
                <p className="text-sm text-muted">
                  Disponible:{' '}
                  <strong className="tabular-nums text-ink">{formatMoney(accountsTotal, currency)}</strong>
                </p>
              </div>
            </div>
          ) : null}

          {draft.step === 4 ? (
            <div className="mt-5 space-y-5">
              <p className="text-sm leading-6 text-muted">
                Configura tu check mensual rápido: recibos, servicios, suscripciones y cuotas. Cada mes
                podrás marcarlos como pagados en Finanzas; si eliges tarjeta de crédito, solo se pedirá
                el número de cuotas y se sumará a la deuda de esa tarjeta.
              </p>

              <AiAssistBox
                section="payments"
                placeholder="Ejemplo: pago agua, luz e internet, cada uno 100.000 desde mi cuenta; la suscripción de música son 45.000 con la tarjeta Nu a 1 cuota; y la cuota del crédito del carro son 800.000."
                context={{
                  accounts: accountNames,
                  cards: cardNames,
                  debts: allDebtNames,
                  payments: draft.payments.map((payment) => ({
                    name: payment.name,
                    amount: payment.amount,
                    type: payment.type,
                    payment_method: payment.payment_method,
                    account_name: payment.account_name,
                    card_name: payment.card_name,
                    debt_name: payment.debt_name,
                    installments: payment.installments,
                  })),
                }}
                history={draft.aiHistory?.payments ?? []}
                onExtract={applyAi}
                onExchange={recordAiExchange}
              />

              <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs font-medium text-muted">Agregar rápido:</span>
                {quickPayments.map((suggestion) => (
                  <button
                    key={suggestion.name}
                    type="button"
                    onClick={() =>
                      mutateDraft((current) => ({
                        ...current,
                        payments: [
                          ...current.payments,
                          {
                            ...newPayment(current.accounts[0]?.name.trim() ?? ''),
                            name: suggestion.name,
                            amount: suggestion.amount,
                          },
                        ],
                      }))
                    }
                    className="rounded-full border border-line bg-paper px-2.5 py-1 text-xs text-ink-soft transition-colors hover:border-brand/40 hover:text-brand"
                  >
                    + {suggestion.name}
                  </button>
                ))}
                {!draft.no_debts && draft.debts.some((debt) => Number(debt.min_payment) > 0) ? (
                  <button
                    type="button"
                    onClick={() =>
                      mutateDraft((current) => ({
                        ...current,
                        payments: [
                          ...current.payments,
                          ...current.debts
                            .filter((debt) => !debt.no_min_payment && Number(debt.min_payment) > 0)
                            .filter(
                              (debt) =>
                                !current.payments.some(
                                  (payment) =>
                                    payment.name.trim().toLowerCase() ===
                                    `Cuota ${debt.name.trim()}`.toLowerCase(),
                                ),
                            )
                            .map((debt) => ({
                              ...newPayment(current.accounts[0]?.name.trim() ?? ''),
                              name: `Cuota ${debt.name.trim()}`,
                              amount: debt.min_payment,
                              type: 'debt_payment' as const,
                              payment_method: 'account' as const,
                              debt_name: debt.name.trim(),
                            })),
                        ],
                      }))
                    }
                    className="rounded-full border border-brand/30 bg-brand-soft px-2.5 py-1 text-xs font-medium text-brand transition-colors hover:bg-brand-soft/70"
                  >
                    + Cuotas de mis deudas
                  </button>
                ) : null}
              </div>

              {draft.payments.length === 0 ? (
                <p className="rounded-lg border border-dashed border-line-strong px-4 py-5 text-center text-sm text-muted">
                  Puedes continuar sin pagos recurrentes y agregarlos después desde Finanzas, o
                  agrega tus recibos y suscripciones aquí.
                </p>
              ) : (
                <ul className="space-y-3">
                  {draft.payments.map((payment, index) => (
                    <li key={payment.key} className="rounded-xl border border-line p-4">
                      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                          <label className={labelClass}>Concepto</label>
                          <input
                            value={payment.name}
                            onChange={(event) =>
                              mutateDraft((current) => ({
                                ...current,
                                payments: current.payments.map((item, position) =>
                                  position === index ? { ...item, name: event.target.value } : item,
                                ),
                              }))
                            }
                            className={inputClass}
                            placeholder="Agua, Luz, Internet, Arriendo…"
                          />
                        </div>
                        <div>
                          <label className={labelClass}>Monto mensual ({currency})</label>
                          <input
                            type="number"
                            min={0}
                            step="0.01"
                            value={payment.amount}
                            onChange={(event) =>
                              mutateDraft((current) => ({
                                ...current,
                                payments: current.payments.map((item, position) =>
                                  position === index ? { ...item, amount: event.target.value } : item,
                                ),
                              }))
                            }
                            className={inputClass}
                            placeholder="100000"
                          />
                        </div>
                        <div>
                          <label className={labelClass}>Tipo</label>
                          <select
                            value={payment.type}
                            onChange={(event) => {
                              const type = event.target.value as 'expense' | 'debt_payment'
                              mutateDraft((current) => ({
                                ...current,
                                payments: current.payments.map((item, position) =>
                                  position === index
                                    ? {
                                        ...item,
                                        type,
                                        payment_method: type === 'debt_payment' ? 'account' : item.payment_method,
                                        debt_name:
                                          type === 'debt_payment'
                                            ? item.debt_name || allDebtNames[0] || ''
                                            : '',
                                      }
                                    : item,
                                ),
                              }))
                            }}
                            className={inputClass}
                          >
                            <option value="expense">Gasto / recibo</option>
                            <option value="debt_payment">Cuota de deuda</option>
                          </select>
                        </div>
                        {payment.type === 'debt_payment' ? (
                          <div>
                            <label className={labelClass}>Deuda</label>
                            <select
                              value={payment.debt_name}
                              onChange={(event) =>
                                mutateDraft((current) => ({
                                  ...current,
                                  payments: current.payments.map((item, position) =>
                                    position === index
                                      ? { ...item, debt_name: event.target.value }
                                      : item,
                                  ),
                                }))
                              }
                              className={inputClass}
                            >
                              <option value="">Selecciona</option>
                              {allDebtNames.map((name) => (
                                <option key={name} value={name}>
                                  {name}
                                </option>
                              ))}
                            </select>
                          </div>
                        ) : (
                          <>
                            <div>
                              <label className={labelClass}>Medio de pago</label>
                              <select
                                value={payment.payment_method}
                                onChange={(event) => {
                                  const method = event.target.value as 'account' | 'credit_card'
                                  mutateDraft((current) => ({
                                    ...current,
                                    payments: current.payments.map((item, position) =>
                                      position === index
                                        ? {
                                            ...item,
                                            payment_method: method,
                                            account_name:
                                              method === 'account'
                                                ? item.account_name || accountNames[0] || ''
                                                : '',
                                            card_name:
                                              method === 'credit_card'
                                                ? item.card_name || cardNames[0] || ''
                                                : '',
                                          }
                                        : item,
                                    ),
                                  }))
                                }}
                                className={inputClass}
                              >
                                <option value="account">Cuenta / efectivo</option>
                                <option value="credit_card">Tarjeta de crédito</option>
                              </select>
                            </div>
                            {payment.payment_method === 'credit_card' ? (
                              <div className="grid grid-cols-2 gap-2 lg:col-span-2">
                                <div>
                                  <label className={labelClass}>Tarjeta</label>
                                  <select
                                    value={payment.card_name}
                                    onChange={(event) =>
                                      mutateDraft((current) => ({
                                        ...current,
                                        payments: current.payments.map((item, position) =>
                                          position === index
                                            ? { ...item, card_name: event.target.value }
                                            : item,
                                        ),
                                      }))
                                    }
                                    className={inputClass}
                                  >
                                    <option value="">
                                      {cardNames.length === 0 ? 'Sin tarjetas' : 'Selecciona'}
                                    </option>
                                    {cardNames.map((name) => (
                                      <option key={name} value={name}>
                                        {name}
                                      </option>
                                    ))}
                                  </select>
                                </div>
                                <div>
                                  <label className={labelClass}>Cuotas</label>
                                  <input
                                    type="number"
                                    min={1}
                                    max={60}
                                    value={payment.installments}
                                    onChange={(event) =>
                                      mutateDraft((current) => ({
                                        ...current,
                                        payments: current.payments.map((item, position) =>
                                          position === index
                                            ? {
                                                ...item,
                                                installments: Number(event.target.value) || 1,
                                              }
                                            : item,
                                        ),
                                      }))
                                    }
                                    className={inputClass}
                                  />
                                </div>
                              </div>
                            ) : null}
                          </>
                        )}
                      </div>

                      <div className="mt-3 flex flex-wrap items-end justify-between gap-3">
                        <div className="flex flex-wrap items-end gap-3">
                          {payment.type === 'debt_payment' || payment.payment_method === 'account' ? (
                            <div>
                              <label className={`${labelClass} text-xs`}>Cuenta de pago</label>
                              <select
                                value={payment.account_name}
                                onChange={(event) =>
                                  mutateDraft((current) => ({
                                    ...current,
                                    payments: current.payments.map((item, position) =>
                                      position === index
                                        ? { ...item, account_name: event.target.value }
                                        : item,
                                    ),
                                  }))
                                }
                                className={`${inputClass} w-56`}
                              >
                                <option value="">Selecciona</option>
                                {accountNames.map((name) => (
                                  <option key={name} value={name}>
                                    {name}
                                  </option>
                                ))}
                              </select>
                            </div>
                          ) : null}
                          <div>
                            <label className={`${labelClass} text-xs`}>Día del mes (opcional)</label>
                            <input
                              type="number"
                              min={1}
                              max={31}
                              value={payment.due_day}
                              onChange={(event) =>
                                mutateDraft((current) => ({
                                  ...current,
                                  payments: current.payments.map((item, position) =>
                                    position === index ? { ...item, due_day: event.target.value } : item,
                                  ),
                                }))
                              }
                              className={`${inputClass} w-28`}
                              placeholder="1–31"
                            />
                          </div>
                        </div>
                        <button
                          type="button"
                          onClick={() =>
                            mutateDraft((current) => ({
                              ...current,
                              payments: current.payments.filter((_, position) => position !== index),
                            }))
                          }
                          className={`${secondaryButtonClass} px-3 py-2 text-xs`}
                        >
                          Quitar pago
                        </button>
                      </div>
                    </li>
                  ))}
                </ul>
              )}

              <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-4">
                <button
                  type="button"
                  onClick={() =>
                    mutateDraft((current) => ({
                      ...current,
                      payments: [...current.payments, newPayment(accountNames[0] ?? '')],
                    }))
                  }
                  className={secondaryButtonClass}
                >
                  + Agregar pago mensual
                </button>
                <p className="text-sm text-muted">
                  Total mensual:{' '}
                  <strong className="tabular-nums text-ink">{formatMoney(paymentsTotal, currency)}</strong>
                </p>
              </div>
            </div>
          ) : null}

          {draft.step === 5 ? (
            <div className="mt-5 space-y-6">
              <p className="text-sm leading-6 text-muted">
                Revisa cada sección. Si algo cambió, edita ese paso y vuelve para recalcular la
                recomendación. Al cargar tu perfil se crearán tus cuentas, presupuestos, deudas,
                tarjetas, pagos mensuales y el historial del asesor.
              </p>

              <div className="grid gap-4 md:grid-cols-2">
                <SummaryCard
                  title="Ingresos"
                  onEdit={() => goToStep(0)}
                  lines={[
                    `Cargo: ${draft.occupation || '—'}`,
                    `Ingreso mensual: ${formatMoney(draft.monthly_income || '0', currency)}`,
                    `Extraordinario: ${formatMoney(draft.extraordinary_income || '0', currency)}`,
                  ]}
                />
                <SummaryCard
                  title="Gastos mensuales"
                  onEdit={() => goToStep(1)}
                  lines={
                    draft.no_fixed_expenses
                      ? ['Sin gastos fijos']
                      : draft.expenses.length === 0
                        ? ['Sin gastos registrados']
                        : [
                            ...draft.expenses.map(
                              (expense) =>
                                `${expense.name}: ${formatMoney(expense.monthly_limit || '0', currency)}`,
                            ),
                            `Total: ${formatMoney(expenseTotal, currency)}`,
                          ]
                  }
                />
                <SummaryCard
                  title="Deudas"
                  onEdit={() => goToStep(2)}
                  lines={
                    draft.no_debts
                      ? ['Sin deudas']
                      : draft.debts.length === 0
                        ? ['Sin deudas registradas']
                        : [
                            ...draft.debts.map(
                              (debt) =>
                                `${debt.name}${debt.is_credit_card ? ' (tarjeta)' : ''}: ${formatMoney(
                                  debt.current_balance || '0',
                                  currency,
                                )} · ${
                                  debt.interest_unknown ? 'tasa n/d' : `${debt.interest_rate_ea}% EA`
                                } · cuota ${
                                  debt.no_min_payment
                                    ? 'sin fija'
                                    : formatMoney(debt.min_payment || '0', currency)
                                }${
                                  debt.is_credit_card && debt.credit_limit
                                    ? ` · cupo ${formatMoney(debt.credit_limit, currency)}`
                                    : ''
                                }`,
                            ),
                            `Total adeudado: ${formatMoney(debtTotal, currency)}`,
                          ]
                  }
                />
                <SummaryCard
                  title="Dinero disponible"
                  onEdit={() => goToStep(3)}
                  lines={
                    draft.accounts.length === 0
                      ? ['Sin cuentas registradas']
                      : [
                          ...draft.accounts.map(
                            (account) =>
                              `${account.name} (${account.type}): ${formatMoney(
                                account.balance || '0',
                                currency,
                              )}`,
                          ),
                          `Total: ${formatMoney(accountsTotal, currency)}`,
                        ]
                  }
                />
                <SummaryCard
                  title="Pagos mensuales"
                  onEdit={() => goToStep(4)}
                  lines={
                    draft.payments.length === 0
                      ? ['Sin pagos recurrentes configurados']
                      : [
                          ...draft.payments.map((payment) => {
                            const medium =
                              payment.type === 'debt_payment'
                                ? `cuota de ${payment.debt_name}`
                                : payment.payment_method === 'credit_card'
                                  ? `${payment.card_name} · ${payment.installments} cuota(s)`
                                  : payment.account_name
                            return `${payment.name}: ${formatMoney(payment.amount || '0', currency)} · ${medium}`
                          }),
                          `Total: ${formatMoney(paymentsTotal, currency)}`,
                        ]
                  }
                />
              </div>

              <div className="border-t border-line pt-6">
                {recommendPending ? (
                  <p className="text-sm text-muted">Generando tu recomendación financiera…</p>
                ) : null}

                {recommendError ? (
                  <div className="space-y-3">
                    <ErrorNote message={recommendError} />
                    <button
                      type="button"
                      onClick={() => void generateRecommendation()}
                      className={secondaryButtonClass}
                    >
                      Reintentar recomendación
                    </button>
                  </div>
                ) : null}

                {draft.recommendation ? (
                  <div className="space-y-5">
                    <div className="flex flex-wrap items-start justify-between gap-4">
                      <div>
                        <p className="text-sm font-medium text-brand">Método recomendado</p>
                        <h3 className="mt-1 text-2xl font-semibold tracking-tight text-ink">
                          {strategyLabels[draft.recommendation.recommended_method]}
                        </h3>
                        <p className="mt-1 max-w-2xl text-sm leading-6 text-muted">
                          {strategyDescriptions[draft.recommendation.recommended_method]}
                        </p>
                      </div>
                      <Badge tone="brand">
                        {strategyLabels[draft.recommendation.recommended_method]}
                      </Badge>
                    </div>

                    <div className="grid gap-5 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)]">
                      <div className="space-y-4">
                        <p className="text-sm leading-6 text-ink-soft">
                          {draft.recommendation.summary_message}
                        </p>
                        <div className="rounded-lg border border-brand/25 bg-brand-soft/50 px-4 py-3">
                          <p className="text-xs font-medium text-brand">Por qué este método</p>
                          <p className="mt-1 text-sm leading-6 text-ink-soft">
                            {draft.recommendation.method_reason}
                          </p>
                        </div>
                        <div className="rounded-lg border border-accent/25 bg-accent-soft/60 px-4 py-3">
                          <p className="text-xs font-medium text-accent">Primera acción</p>
                          <p className="mt-1 text-sm leading-6 text-ink-soft">
                            {draft.recommendation.first_action}
                          </p>
                        </div>
                      </div>

                      <dl className="grid grid-cols-2 gap-x-6 gap-y-4 rounded-lg bg-paper px-4 py-4 text-sm">
                        <div>
                          <dt className="text-xs text-muted">Gastos fijos</dt>
                          <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                            {formatMoney(draft.recommendation.metrics?.fixed_expenses ?? '0', currency)}
                          </dd>
                        </div>
                        <div>
                          <dt className="text-xs text-muted">Cuotas mínimas</dt>
                          <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                            {formatMoney(draft.recommendation.metrics?.minimum_payments ?? '0', currency)}
                          </dd>
                        </div>
                        <div>
                          <dt className="text-xs text-muted">Deuda total</dt>
                          <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                            {formatMoney(draft.recommendation.metrics?.total_debt ?? '0', currency)}
                          </dd>
                        </div>
                        <div>
                          <dt className="text-xs text-muted">Flujo libre</dt>
                          <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                            {formatMoney(draft.recommendation.metrics?.free_cash_flow ?? '0', currency)}
                          </dd>
                        </div>
                        <div>
                          <dt className="text-xs text-muted">Poder de ataque</dt>
                          <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                            {formatMoney(draft.recommendation.metrics?.attack_power ?? '0', currency)}
                          </dd>
                        </div>
                        <div>
                          <dt className="text-xs text-muted">Pagos mensuales</dt>
                          <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                            {formatMoney(paymentsTotal, currency)}
                          </dd>
                        </div>
                      </dl>
                    </div>

                    <div className="flex flex-wrap items-center gap-3 border-t border-line pt-5">
                      <button
                        type="button"
                        onClick={() => commit.mutate()}
                        disabled={commit.isPending || draft.recommendation_stale}
                        className={primaryButtonClass}
                      >
                        {commit.isPending ? 'Cargando tu perfil…' : 'Cargar perfil y empezar'}
                      </button>
                      <p className="max-w-xl text-xs leading-5 text-muted">
                        Se guardarán tus cuentas, categorías de presupuesto, deudas y tarjetas, pagos
                        mensuales y el análisis del asesor; luego irás a Finanzas.
                      </p>
                    </div>
                  </div>
                ) : null}

                {commit.isError ? (
                  <p role="alert" aria-live="polite" className={`${errorClass} mt-4`}>
                    {getErrorMessage(commit.error)}
                  </p>
                ) : null}
              </div>
            </div>
          ) : null}

          {stepError ? (
            <p role="alert" aria-live="polite" className={`${errorClass} mt-5`}>
              {stepError}
            </p>
          ) : null}

          {draft.step < 5 ? (
            <div className="mt-7 flex flex-wrap items-center justify-between gap-3 border-t border-line pt-5">
              <button
                type="button"
                onClick={handleBack}
                disabled={draft.step === 0}
                className={secondaryButtonClass}
              >
                Atrás
              </button>
              <p className="text-xs text-muted">
                El borrador se guarda automáticamente en este navegador.
              </p>
              <button type="button" onClick={handleNext} className={primaryButtonClass}>
                Continuar
              </button>
            </div>
          ) : null}
        </section>
      </main>
    </div>
  )
}

function SummaryCard({
  title,
  lines,
  onEdit,
}: {
  title: string
  lines: string[]
  onEdit: () => void
}) {
  return (
    <div className="rounded-xl border border-line p-4">
      <div className="flex items-center justify-between gap-3">
        <h3 className="text-sm font-semibold text-ink">{title}</h3>
        <button
          type="button"
          onClick={onEdit}
          className="text-xs font-medium text-brand transition-colors hover:text-brand-strong focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
        >
          Editar
        </button>
      </div>
      <ul className="mt-2 space-y-1.5 text-xs leading-5 text-muted">
        {lines.map((line, index) => (
          <li key={`${title}-${index}`} className="break-words">
            {line}
          </li>
        ))}
      </ul>
    </div>
  )
}

function AiAssistBox({
  section,
  placeholder,
  context,
  history,
  onExtract,
  onExchange,
}: {
  section: 'income' | 'expenses' | 'debts' | 'accounts' | 'payments'
  placeholder: string
  context?: Record<string, unknown>
  history: AiHistoryMessage[]
  onExtract: (section: string, result: GuideExtractResult) => void
  onExchange: (section: string, userText: string, assistantText: string) => void
}) {
  const [text, setText] = useState('')
  const [error, setError] = useState<string | null>(null)

  const extract = useMutation({
    mutationFn: async (submittedText: string) => {
      const response = await api.post<{ data: GuideExtractResult }>('/ai/guide/extract', {
        section,
        text: submittedText,
        context: context ?? {},
        history,
      })
      return response.data.data
    },
    onSuccess: (result, submittedText) => {
      const assistantText =
        [
          result.reply.trim(),
          ...result.questions.map((question) => `• ${question}`),
        ]
          .filter((part) => part !== '')
          .join('\n') || 'Listo, revisa los campos que completé.'

      setError(null)
      setText('')
      onExchange(section, submittedText, assistantText)
      onExtract(section, result)
    },
    onError: (requestError) => {
      setError(getErrorMessage(requestError))
    },
  })

  function submitToAi() {
    const submitted = text.trim()
    if (extract.isPending || submitted.length < 3) return
    extract.mutate(submitted)
  }

  function handleKeyDown(event: KeyboardEvent<HTMLTextAreaElement>) {
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault()
      submitToAi()
    }
  }

  return (
    <div className="rounded-xl border border-dashed border-line-strong bg-paper/70 p-4">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <p className="text-sm font-semibold text-ink">¿Te ayudo a llenar esta sección?</p>
          <p className="mt-0.5 text-xs leading-5 text-muted">
            Escríbelo como quieras y el asesor lo convierte en campos ordenados. Recuerda lo que ya
            hablamos en esta sección para no repetir preguntas; si falta un monto, te pedirá el dato
            exacto.
          </p>
        </div>
        <Badge tone="brand">IA opcional</Badge>
      </div>

      {history.length > 0 ? (
        <div
          className="mt-3 max-h-56 space-y-2 overflow-y-auto rounded-lg border border-line bg-surface px-3 py-2.5"
          aria-label={`Historial de la conversación de ${section}`}
        >
          {history.map((message, index) => (
            <div
              key={`${message.role}-${index}`}
              className={`flex ${message.role === 'user' ? 'justify-end' : 'justify-start'}`}
            >
              <p
                className={`max-w-[90%] whitespace-pre-line rounded-xl px-3 py-1.5 text-xs leading-5 ${
                  message.role === 'user'
                    ? 'rounded-br-md bg-brand text-white'
                    : 'rounded-bl-md border border-line bg-paper text-ink-soft'
                }`}
              >
                {message.content}
              </p>
            </div>
          ))}
        </div>
      ) : null}

      <textarea
        rows={2}
        value={text}
        onChange={(event) => setText(event.target.value)}
        onKeyDown={handleKeyDown}
        className={`${inputClass} mt-3`}
        placeholder={placeholder}
        aria-label={`Ayuda de IA para ${section}`}
      />
      <div className="mt-2 flex flex-wrap items-center gap-3">
        <button
          type="button"
          onClick={submitToAi}
          disabled={extract.isPending || text.trim().length < 3}
          className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
        >
          {extract.isPending ? 'Ordenando…' : 'Ordenar con IA'}
        </button>
        <span className="text-xs text-muted">Enter para enviar · Shift+Enter para nueva línea.</span>
      </div>
      {error ? <p className="mt-2 text-xs leading-5 text-danger">{error}</p> : null}
    </div>
  )
}
