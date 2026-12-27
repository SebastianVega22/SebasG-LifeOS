import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useRef, useState, type KeyboardEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { translate, useI18n } from '../i18n'
import { Badge, ErrorNote } from '../components/ui'
import { LanguageSwitcher, ThemeToggle } from '../components/Preferences'
import { VoiceDictation } from '../components/VoiceDictation'
import { api, getErrorMessage } from '../lib/api'
import { nextPendingGuide } from '../lib/modules'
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

const guideStoragePrefix = 'veyralife:guide:v3'

const steps = [
  { title: 'Income', short: 'Salary and role' },
  { title: 'Monthly expenses', short: 'Expense details' },
  { title: 'Debts', short: 'Lenders, rates and payments' },
  { title: 'Available money', short: 'Accounts and cash' },
  { title: 'Monthly payments', short: 'Bills and installments' },
  { title: 'Review and method', short: 'Recommendation and loading' },
]

const accountTypeOptions: { value: AccountType; label: string }[] = [
  { value: 'checking', label: 'Bank account' },
  { value: 'savings', label: 'Savings' },
  { value: 'cash', label: 'Cash' },
]

const creditorOptions = Object.entries(creditorLabels) as [CreditorType, string][]

const quickExpenses = [
  { name: 'Rent / housing', amount: '' },
  { name: 'Utilities', amount: '' },
  { name: 'Groceries / food', amount: '' },
  { name: 'Transport', amount: '' },
  { name: 'Health', amount: '' },
  { name: 'Leisure', amount: '' },
]

const quickPayments = [
  { name: 'Water', amount: '100000.00' },
  { name: 'Electricity', amount: '100000.00' },
  { name: 'Internet', amount: '100000.00' },
  { name: 'Rent', amount: '' },
  { name: 'Groceries', amount: '' },
  { name: 'Transport', amount: '' },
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
  category_name: string
  account_name: string
  card_name: string
  debt_name: string
  installments: number
  due_day: string
  paycheck: 1 | 2 | null
}

interface GuideDraft {
  step: number
  occupation: string
  monthly_income: string
  extraordinary_income: string
  income_cycle: 'monthly' | 'biweekly'
  payday_first: string
  payday_second: string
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
  category_name?: string
  account_name: string
  card_name: string
  debt_name: string
  installments: number
  due_day: number | null
  paycheck?: number | null
}

interface GuideExtractData {
  occupation?: string
  monthly_income?: string
  extraordinary_income?: string
  income_cycle?: 'monthly' | 'biweekly' | null
  payday_first?: number | null
  payday_second?: number | null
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
    income_cycle: 'monthly',
    payday_first: '15',
    payday_second: '30',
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
      income_cycle: parsed.income_cycle === 'biweekly' ? 'biweekly' : 'monthly',
      payday_first:
        parsed.payday_first !== undefined && parsed.payday_first !== null
          ? String(parsed.payday_first)
          : '15',
      payday_second:
        parsed.payday_second !== undefined && parsed.payday_second !== null
          ? String(parsed.payday_second)
          : '30',
      step: typeof parsed.step === 'number' && parsed.step >= 0 && parsed.step <= 5 ? parsed.step : 0,
      expenses: Array.isArray(parsed.expenses) ? parsed.expenses : [],
      debts: Array.isArray(parsed.debts) ? parsed.debts : [],
      accounts: Array.isArray(parsed.accounts) ? parsed.accounts : [],
      payments: Array.isArray(parsed.payments)
        ? parsed.payments.map((payment) => ({
            ...payment,
            key: payment.key ?? makeKey(),
            category_name: payment.category_name ?? '',
            paycheck: payment.paycheck === 1 || payment.paycheck === 2 ? payment.paycheck : null,
          }))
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
    category_name: '',
    account_name: accountName,
    card_name: '',
    debt_name: '',
    installments: 1,
    due_day: '',
    paycheck: null,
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


const paymentStopWords = new Set([
  'de', 'del', 'la', 'el', 'los', 'las', 'mi', 'mis', 'tu', 'tus',
  'y', 'e', 'a', 'al', 'con', 'para', 'por', 'un', 'una',
  'cuota', 'cuotas', 'pago', 'pagos', 'suscripcion', 'suscripciones',
  'tarjeta', 'tarjetas', 'credito', 'creditos', 'deuda', 'deudas',
  'mensual', 'mensuales', 'mes',
])

function normalizedLabel(value: string): string {
  return value
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, ' ')
    .trim()
}

function meaningfulTokens(value: string): string[] {
  const normalized = normalizedLabel(value)
  if (normalized === '') return []
  const tokens = normalized.split(/\s+/).filter(Boolean)
  const meaningful = tokens.filter((token) => !paymentStopWords.has(token))
  return meaningful.length > 0 ? meaningful : tokens
}

function contextMatchScore(query: string, known: string): number {
  const queryNormalized = normalizedLabel(query)
  const knownNormalized = normalizedLabel(known)
  if (queryNormalized === '' || knownNormalized === '') return 0
  if (queryNormalized === knownNormalized) return 100
  const knownPattern = new RegExp(`(^|[^a-z0-9])${knownNormalized.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}([^a-z0-9]|$)`)
  const queryPattern = new RegExp(`(^|[^a-z0-9])${queryNormalized.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}([^a-z0-9]|$)`)
  if (queryPattern.test(knownNormalized)) return 80 + knownNormalized.length
  if (knownPattern.test(queryNormalized)) return 80 + queryNormalized.length
  const queryTokens = meaningfulTokens(query)
  const knownTokens = meaningfulTokens(known)
  const overlap = queryTokens.filter((token) => knownTokens.includes(token))
  if (overlap.length === 0) return 0
  return 50 + overlap.length * 10 + Math.max(...overlap.map((token) => token.length))
}

function findContextMatch<T extends { name: string }>(query: string, items: T[]): T | undefined {
  let best: T | undefined
  let bestScore = 0
  for (const item of items) {
    const score = contextMatchScore(query, item.name)
    if (score > bestScore) {
      best = item
      bestScore = score
    }
  }
  return bestScore > 0 ? best : undefined
}

function resolveKnownName(candidates: string[], wanted: string): string {
  const trimmed = wanted.trim()
  if (trimmed === '') return ''
  const target = normalizedLabel(trimmed)
  const exact = candidates.find((candidate) => normalizedLabel(candidate) === target)
  if (exact) return exact
  const fuzzy = findContextMatch(trimmed, candidates.map((name) => ({ name })))
  return fuzzy?.name ?? ''
}

function onlyReferencesEntity(name: string, entityName: string): boolean {
  const nameTokens = meaningfulTokens(name)
  const entityTokens = meaningfulTokens(entityName)
  if (nameTokens.length === 0 || entityTokens.length === 0) return false
  return nameTokens.every((token) => entityTokens.includes(token))
}

function hasDebtHint(name: string): boolean {
  return /\b(cuota|cuotas|pago|pagos|deuda|deudas|credito|creditos|prestamo|prestamos|minimo|minima|mensual|mensuales)\b/.test(
    normalizedLabel(name),
  )
}

function hasCardExpenseHint(name: string): boolean {
  return /\b(suscripcion|suscripciones|netflix|spotify|membresia|plan|servicio|servicios|compra|compras|streaming)\b/.test(
    normalizedLabel(name),
  )
}

function positiveAmount(value: string | number | null | undefined): string {
  const amount = Number(value)
  return Number.isFinite(amount) && amount > 0 ? String(value) : ''
}

function linkPaymentToContext(
  payment: GuidePayment,
  draft: GuideDraft,
  preferKnownAmount = false,
): GuidePayment {
  const name = payment.name.trim()
  if (name === '') return payment

  const expenses = draft.no_fixed_expenses ? [] : draft.expenses
  const debts = draft.no_debts ? [] : draft.debts
  const cards = debts.filter((debt) => debt.is_credit_card)
  const accountNames = draft.accounts.map((account) => account.name.trim()).filter(Boolean)
  const cardNames = cards.map((card) => card.name.trim()).filter(Boolean)

  const expense = findContextMatch(name, expenses)
  const debt = findContextMatch(`${name} ${payment.debt_name}`, debts)
  const card = findContextMatch(`${name} ${payment.card_name}`, cards)
  const cardEntity = card ?? (debt?.is_credit_card ? debt : undefined)
  const nonCardDebt = debt && !debt.is_credit_card ? debt : undefined
  const entity = nonCardDebt ?? cardEntity
  const onlyEntity = entity ? onlyReferencesEntity(name, entity.name) : false

  const debtHint = hasDebtHint(name)
  const cardExpenseHint = hasCardExpenseHint(name)
  const looksDebt = debtHint || (payment.type === 'debt_payment' && !cardExpenseHint)
  const looksCardExpense =
    cardExpenseHint || (payment.type === 'expense' && payment.payment_method === 'credit_card')

  const currentAmount = positiveAmount(payment.amount)
  const expenseAmount = expense ? positiveAmount(expense.monthly_limit) : ''
  const amountFor = (known: string) =>
    preferKnownAmount ? known || currentAmount : currentAmount || known

  let next: GuidePayment = { ...payment }

  if (nonCardDebt) {
    const minPayment = positiveAmount(nonCardDebt.no_min_payment ? '' : nonCardDebt.min_payment)
    next = {
      ...next,
      type: 'debt_payment',
      payment_method: 'account',
      debt_name: nonCardDebt.name.trim(),
      card_name: '',
      category_name: '',
      amount: amountFor(minPayment),
    }
  } else if (cardEntity && !onlyEntity && !looksDebt && (looksCardExpense || Boolean(expense))) {
    next = {
      ...next,
      type: 'expense',
      payment_method: 'credit_card',
      card_name: cardEntity.name.trim(),
      debt_name: '',
      account_name: '',
      category_name: expense ? expense.name.trim() : next.category_name,
      amount: amountFor(expenseAmount),
    }
  } else if (debt || cardEntity) {
    const entityDebt = debt ?? cardEntity
    const minPayment = positiveAmount(entityDebt?.no_min_payment ? '' : entityDebt?.min_payment)
    next = {
      ...next,
      type: 'debt_payment',
      payment_method: 'account',
      debt_name: entityDebt?.name.trim() ?? '',
      card_name: '',
      category_name: '',
      amount: amountFor(minPayment),
    }
  } else if (expense) {
    next = {
      ...next,
      type: 'expense',
      debt_name: '',
      category_name: expense.name.trim(),
      amount: amountFor(expenseAmount),
    }
  }

  if (next.payment_method === 'account') {
    next.card_name = ''
    const resolved = resolveKnownName(accountNames, next.account_name)
    next.account_name = resolved || (accountNames.length === 1 ? accountNames[0] : next.account_name)
  } else {
    next.account_name = ''
    const resolved = resolveKnownName(cardNames, next.card_name)
    next.card_name = resolved || (cardNames.length === 1 ? cardNames[0] : next.card_name)
  }

  return next
}

function buildProfile(draft: GuideDraft): AiProfile {
  return {
    occupation: draft.occupation.trim(),
    monthly_income: draft.monthly_income || '0',
    extraordinary_income: draft.extraordinary_income || '0',
    income_cycle: draft.income_cycle,
    payday_first: draft.income_cycle === 'biweekly' ? Number(draft.payday_first) || 15 : undefined,
    payday_second: draft.income_cycle === 'biweekly' ? Number(draft.payday_second) || 30 : undefined,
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
      category_name: payment.category_name.trim(),
      account_name: isDebtPayment || payment.payment_method === 'account'
        ? matchName(accountNames, payment.account_name)
        : '',
      card_name: !isDebtPayment && payment.payment_method === 'credit_card'
        ? matchName(cardNames, payment.card_name)
        : '',
      debt_name: isDebtPayment ? matchName(debtNames, payment.debt_name) : '',
      installments: payment.installments,
      due_day: payment.due_day.trim() === '' ? null : Number(payment.due_day),
      paycheck: draft.income_cycle === 'biweekly' ? payment.paycheck : null,
    }
  })
}

function validateStep(step: number, draft: GuideDraft): string | null {
  if (step === 0) {
    if (draft.occupation.trim() === '') {
      return translate('Tell us what you do (your role or occupation).')
    }
    const income = Number(draft.monthly_income)
    if (draft.monthly_income.trim() === '' || !Number.isFinite(income) || income <= 0) {
      return translate('Enter your monthly net income with an amount greater than 0.')
    }
    if (draft.income_cycle === 'biweekly') {
      const firstDay = Number(draft.payday_first)
      const secondDay = Number(draft.payday_second)
      if (
        !Number.isInteger(firstDay) ||
        !Number.isInteger(secondDay) ||
        firstDay < 1 ||
        firstDay > 31 ||
        secondDay < 1 ||
        secondDay > 31
      ) {
        return translate('Paydays must be between 1 and 31.')
      }
    }
    return null
  }

  if (step === 1) {
    if (draft.no_fixed_expenses) return null
    if (draft.expenses.length === 0) {
      return translate('Add at least one monthly expense or check "I have no fixed expenses".')
    }
    for (const expense of draft.expenses) {
      if (expense.name.trim() === '') return translate('Each expense needs a name.')
      const amount = Number(expense.monthly_limit)
      if (expense.monthly_limit.trim() === '' || !Number.isFinite(amount) || amount <= 0) {
        return translate('Enter a monthly amount greater than 0 for "{name}".', {
          name: expense.name || translate('the expense'),
        })
      }
    }
    return null
  }

  if (step === 2) {
    if (draft.no_debts) return null
    if (draft.debts.length === 0) {
      return translate('Add at least one debt or check "I have no debts".')
    }
    const seen = new Set<string>()
    for (const debt of draft.debts) {
      const label = debt.name.trim() || translate('the debt')
      if (debt.name.trim() === '') {
        return translate('Each debt needs the name of the institution or person.')
      }
      const key = debt.name.trim().toLowerCase()
      if (seen.has(key)) {
        return translate('There are two debts named "{name}". Use different names.', {
          name: debt.name.trim(),
        })
      }
      seen.add(key)

      const balance = Number(debt.current_balance)
      if (debt.current_balance.trim() === '' || !Number.isFinite(balance) || balance < 0) {
        return translate('Enter a valid total balance for {label}.', { label })
      }
      if (!debt.is_credit_card && balance <= 0) {
        return translate('Enter the total balance of {label} (greater than 0).', { label })
      }

      if (!debt.interest_unknown) {
        const rate = Number(debt.interest_rate_ea)
        if (
          debt.interest_rate_ea.trim() === '' ||
          !Number.isFinite(rate) ||
          rate < 0 ||
          rate > 100
        ) {
          return translate(
            'Enter an EA rate between 0 and 100 for {label}, or check "I don\'t know the rate".',
            { label },
          )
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
          return translate(
            'Enter the minimum monthly payment for {label}, or check "No fixed payment".',
            { label },
          )
        }
      }

      if (debt.is_credit_card && debt.credit_limit.trim() !== '') {
        const limit = Number(debt.credit_limit)
        if (!Number.isFinite(limit) || limit < 0) {
          return translate(
            'The total credit limit for {label} must be a number greater than or equal to 0.',
            { label },
          )
        }
      }
    }
    return null
  }

  if (step === 3) {
    if (draft.accounts.length === 0) {
      return translate('Add your account or cash, or use "I have no available money".')
    }
    const seen = new Set<string>()
    for (const account of draft.accounts) {
      if (account.name.trim() === '') return translate('Each account needs a name.')
      const key = account.name.trim().toLowerCase()
      if (seen.has(key)) {
        return translate('There are two accounts named "{name}".', {
          name: account.name.trim(),
        })
      }
      seen.add(key)
      const balance = Number(account.balance)
      if (account.balance.trim() === '' || !Number.isFinite(balance) || balance < 0) {
        return translate('Enter a valid balance for "{name}".', { name: account.name.trim() })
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
      const label = payment.name.trim() || translate('the payment')
      if (payment.name.trim() === '') return translate('Each monthly payment needs a name.')
      const amount = Number(payment.amount)
      if (payment.amount.trim() === '' || !Number.isFinite(amount) || amount <= 0) {
        return translate('Enter an amount greater than 0 for "{name}".', { name: label })
      }
      if (payment.type === 'debt_payment') {
        if (!debtNames.includes(payment.debt_name)) {
          return translate('Select which debt the payment "{label}" belongs to.', { label })
        }
        if (!accountNames.includes(payment.account_name)) {
          return translate('Select the account you pay "{label}" with.', { label })
        }
      } else if (payment.payment_method === 'credit_card') {
        if (!cardNames.includes(payment.card_name)) {
          return translate(
            'Select the credit card for "{label}" or add a card under Debts.',
            { label },
          )
        }
        if (!Number.isInteger(payment.installments) || payment.installments < 1 || payment.installments > 60) {
          return translate(
            'The number of installments for "{label}" must be between 1 and 60.',
            { label },
          )
        }
      } else if (!accountNames.includes(payment.account_name)) {
        return translate('Select the account you pay "{label}" with.', { label })
      }
      if (payment.due_day.trim() !== '') {
        const day = Number(payment.due_day)
        if (!Number.isInteger(day) || day < 1 || day > 31) {
          return translate('The payment day for "{label}" must be between 1 and 31.', { label })
        }
      }
      if (
        draft.income_cycle === 'biweekly' &&
        payment.paycheck !== 1 &&
        payment.paycheck !== 2
      ) {
        return translate('Select the paycheck for "{name}".', { name: label })
      }
    }
    return null
  }

  return null
}

export function GuidePage() {
  const { user, logout, completeGuide } = useAuth()
  const { t } = useI18n()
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
    if (!user.needs_onboarding) {
      window.localStorage.removeItem(storageKey)
      return
    }
    window.localStorage.setItem(storageKey, JSON.stringify(draft))
  }, [user, storageKey, draft])

  useEffect(() => {
    if (!user || !user.needs_onboarding || draft.step !== 5) return
    if (draft.recommendation && !draft.recommendation_stale) return
    void generateRecommendation()
    // The recommendation is regenerated only when entering the review step.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [draft.step, user?.needs_onboarding])

  const commit = useMutation({
    mutationFn: async () => {
      if (!draft.recommendation) {
        throw new Error(translate('Generate the advisor recommendation first.'))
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
      const updated = await completeGuide('finance').catch(() => null)
      await queryClient.refetchQueries({ queryKey: ['me'] })
      navigate(updated ? (nextPendingGuide(updated) ?? '/about') : '/about', { replace: true })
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
    if (
      !window.confirm(
        t('Reset the Guide and delete the draft? Your saved data is not deleted.'),
      )
    ) {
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
        const nextCycle =
          data.income_cycle === 'biweekly'
            ? 'biweekly'
            : data.income_cycle === 'monthly'
              ? 'monthly'
              : current.income_cycle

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
          income_cycle: nextCycle,
          payday_first:
            data.payday_first && Number(data.payday_first) >= 1 && Number(data.payday_first) <= 31
              ? String(data.payday_first)
              : current.payday_first,
          payday_second:
            data.payday_second && Number(data.payday_second) >= 1 && Number(data.payday_second) <= 31
              ? String(data.payday_second)
              : current.payday_second,
          payments:
            nextCycle === 'monthly'
              ? current.payments.map((payment) => ({ ...payment, paycheck: null }))
              : current.payments,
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
        const cardNames = current.no_debts
          ? []
          : current.debts
              .filter((debt) => debt.is_credit_card)
              .map((debt) => debt.name.trim())
              .filter(Boolean)
        const debtNames = current.no_debts
          ? []
          : current.debts.map((debt) => debt.name.trim()).filter(Boolean)
        const expenseNames = current.no_fixed_expenses
          ? []
          : current.expenses.map((expense) => expense.name.trim()).filter(Boolean)
        const existing = new Map(
          current.payments.map((payment) => [payment.name.trim().toLowerCase(), payment]),
        )

        for (const payment of incoming) {
          const name = payment.name.trim()
          if (name === '') continue
          const key = name.toLowerCase()
          const previous = existing.get(key)
          const type = payment.type === 'debt_payment' ? 'debt_payment' : 'expense'
          const method =
            type === 'debt_payment'
              ? 'account'
              : payment.payment_method === 'credit_card'
                ? 'credit_card'
                : 'account'

          let mapped: GuidePayment = {
            key: previous?.key ?? makeKey(),
            name,
            amount: positiveAmount(payment.amount),
            type,
            payment_method: method,
            category_name: payment.category_name?.trim()
              ? resolveKnownName(expenseNames, payment.category_name)
              : '',
            account_name:
              method === 'account'
                ? resolveKnownName(accountNames, payment.account_name || previous?.account_name || '')
                : '',
            card_name:
              method === 'credit_card'
                ? resolveKnownName(cardNames, payment.card_name)
                : '',
            debt_name:
              type === 'debt_payment'
                ? resolveKnownName(debtNames, payment.debt_name)
                : '',
            installments: Math.max(1, Math.min(60, payment.installments || 1)),
            due_day: payment.due_day ? String(payment.due_day) : '',
            paycheck:
              current.income_cycle === 'biweekly'
                ? payment.paycheck === 1 || payment.paycheck === 2
                  ? payment.paycheck
                  : (previous?.paycheck ?? null)
                : null,
          }

          mapped = linkPaymentToContext(mapped, current, true)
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
          ].slice(-30),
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
  const paycheckOnePayments =
    draft.income_cycle === 'biweekly'
      ? draft.payments.filter((payment) => payment.paycheck === 1)
      : []
  const paycheckTwoPayments =
    draft.income_cycle === 'biweekly'
      ? draft.payments.filter((payment) => payment.paycheck === 2)
      : []
  const unassignedPayments =
    draft.income_cycle === 'biweekly'
      ? draft.payments.filter((payment) => payment.paycheck !== 1 && payment.paycheck !== 2)
      : []
  const paycheckOneTotal = paycheckOnePayments.reduce(
    (sum, payment) => sum + (Number(payment.amount) || 0),
    0,
  )
  const paycheckTwoTotal = paycheckTwoPayments.reduce(
    (sum, payment) => sum + (Number(payment.amount) || 0),
    0,
  )
  const monthlyIncomeAmount = Number(draft.monthly_income) || 0
  const estimatedPaycheckAmount = monthlyIncomeAmount / 2
  const firstPayday = Math.max(1, Math.min(31, Number(draft.payday_first) || 15))
  const secondPayday = Math.max(1, Math.min(31, Number(draft.payday_second) || 30))
  const firstPaycheckLabel = t('First paycheck (day {day})', { day: firstPayday })
  const secondPaycheckLabel = t('Second paycheck (day {day})', { day: secondPayday })

  if (user && !user.needs_onboarding) {
    return (
      <div className="min-h-screen bg-paper">
        <header className="border-b border-line bg-surface">
          <div className="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-4 px-4 py-4 sm:px-6 lg:px-8">
            <div className="flex items-center gap-3">
              <img src="/logo-mark.png" alt="VeyraLife" className="flex h-9 w-9 items-center justify-center rounded-lg object-cover" />
              <span>
                <span className="block text-sm font-semibold tracking-tight text-ink">VeyraLife</span>
                <span className="block text-xs text-muted">{t('Financial guide')}</span>
              </span>
            </div>
            <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
              <LanguageSwitcher />
              <ThemeToggle />
              <Link to="/about" className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}>
                {t('Open About')}
              </Link>
            </div>
          </div>
        </header>

        <main className="mx-auto flex max-w-3xl justify-center px-4 py-12 sm:px-6 lg:py-20">
          <section className="w-full rounded-2xl border border-line bg-surface p-6 text-center shadow-sm sm:p-10">
            <img src="/logo-mark.png" alt="VeyraLife" className="flex h-12 w-12 items-center justify-center rounded-xl object-cover" />
            <div className="mt-4 flex justify-center">
              <Badge tone="brand">{t('Financial guide')}</Badge>
            </div>
            <h1 className="mt-4 text-balance text-2xl font-semibold tracking-tight text-ink sm:text-3xl">
              {t('Your financial profile is already loaded.')}
            </h1>
            <p className="mx-auto mt-3 max-w-xl text-sm leading-6 text-muted">
              {t(
                'For your security, the initial Guide is locked once your accounts and profile are created.',
              )}
            </p>
            <div className="mt-6 flex flex-wrap justify-center gap-3">
              <Link to="/" className={primaryButtonClass}>
                {t('Go to overview')}
              </Link>
              <Link to="/finance" className={secondaryButtonClass}>
                {t('Open Finance')}
              </Link>
              <Link to="/about" className={secondaryButtonClass}>
                {t('Open About')}
              </Link>
            </div>
          </section>
        </main>
      </div>
    )
  }

  return (
    <div className="min-h-screen bg-paper" ref={scrollRef}>
      <header className="border-b border-line bg-surface">
        <div className="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-4 px-4 py-4 sm:px-6 lg:px-8">
          <div className="flex items-center gap-3">
            <img src="/logo-mark.png" alt="VeyraLife" className="flex h-9 w-9 items-center justify-center rounded-lg object-cover" />
            <span>
              <span className="block text-sm font-semibold tracking-tight text-ink">VeyraLife</span>
              <span className="block text-xs text-muted">{t('Financial guide')}</span>
            </span>
          </div>

          <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
            <LanguageSwitcher />
            <ThemeToggle />
            {user && !user.needs_onboarding ? (
              <Link to="/" className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}>
                {t('Back to dashboard')}
              </Link>
            ) : null}
            {user?.role === 'super_admin' ? (
              <Link to="/admin/users" className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}>
                {t('Users')}
              </Link>
            ) : null}
            <button
              type="button"
              onClick={handleLogout}
              className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
            >
              {t('Sign out')}
            </button>
          </div>
        </div>
      </header>

      <main className="mx-auto max-w-5xl px-4 py-6 sm:px-6 lg:px-8 lg:py-10">
        <div className="flex flex-wrap items-end justify-between gap-4">
          <div>
            <p className="text-sm font-medium text-brand">{t('Guide')}</p>
            <h1 className="mt-1 text-balance text-2xl font-semibold tracking-tight text-ink sm:text-3xl">
              {t('Your financial profile, step by step.')}
            </h1>
            <p className="mt-2 max-w-3xl text-sm leading-6 text-muted">
              {t(
                'Complete each section with your exact numbers. You can use the AI assistant inside each step to organize what you write; the Guide never advances until the section is complete.',
              )}
            </p>
          </div>
          <button
            type="button"
            onClick={resetGuide}
            className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
          >
            {t('Reset guide')}
          </button>
        </div>

        <nav aria-label={t('Guide steps')} className="mt-6 rounded-xl border border-line bg-surface p-4">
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
                        ? 'bg-brand text-brand-contrast'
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
                      {t(item.title)}
                    </span>
                    <span className="hidden text-[11px] leading-4 text-muted sm:block">
                      {t(item.short)}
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

        <section className="mt-6 rounded-xl border border-line bg-surface p-4 sm:p-7">
          <div className="flex flex-wrap items-baseline justify-between gap-2">
            <div>
              <p className="text-xs font-medium text-brand">
                {t('Step {current} of {total}', {
                  current: draft.step + 1,
                  total: steps.length,
                })}
              </p>
              <h2 className="mt-1 text-2xl font-semibold tracking-tight text-ink">
                {t(steps[draft.step].title)}
              </h2>
            </div>
            {draft.step === 5 && draft.recommendation ? (
              <Badge tone={draft.recommendation_stale ? 'accent' : 'success'}>
                {draft.recommendation_stale ? t('Needs update') : t('Ready to load')}
              </Badge>
            ) : null}
          </div>

          {draft.step === 0 ? (
            <div className="mt-5 space-y-5">
              <p className="text-sm leading-6 text-muted">
                {t(
                  'First, the essentials: what you do and how much money comes in every month on a recurring basis. If you receive extra income today (bonus, one-off work), you can note it separately.',
                )}
              </p>

              <AiAssistBox
                section="income"
                placeholder={t(
                  'Example: I am a software developer and I earn 4,200,000 a month. In December I receive a bonus of 2,000,000.',
                )}
                context={{
                  occupation: draft.occupation,
                  monthly_income: draft.monthly_income,
                  extraordinary_income: draft.extraordinary_income,
                  income_cycle: draft.income_cycle,
                  payday_first: draft.income_cycle === 'biweekly' ? firstPayday : null,
                  payday_second: draft.income_cycle === 'biweekly' ? secondPayday : null,
                }}
                history={draft.aiHistory?.income ?? []}
                onExtract={applyAi}
                onExchange={recordAiExchange}
              />

              <div className="grid gap-5 sm:grid-cols-2">
                <div className="sm:col-span-2">
                  <label htmlFor="guide-occupation" className={labelClass}>
                    {t('Role / what you do')}
                  </label>
                  <input
                    id="guide-occupation"
                    value={draft.occupation}
                    onChange={(event) =>
                      mutateDraft((current) => ({ ...current, occupation: event.target.value }))
                    }
                    className={inputClass}
                    placeholder={t('Software developer, teacher, entrepreneur…')}
                  />
                </div>
                <div>
                  <label htmlFor="guide-income" className={labelClass}>
                    {t('Salary or monthly net income ({currency})', { currency })}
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
                    {t(
                      'Net amount you receive per month. If you are paid biweekly, add both paychecks.',
                    )}
                  </p>
                </div>
                <div>
                  <label htmlFor="guide-extra-income" className={labelClass}>
                    {t('Bonuses or extraordinary income (optional)')}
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
                  <p className={helperClass}>
                    {t('Semiannual bonuses or income that does not repeat every month (e.g. half your salary in June and December).')}
                  </p>
                </div>
                <div className="rounded-xl border border-line bg-paper/60 p-4 sm:col-span-2">
                  <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
                    <div>
                      <label htmlFor="guide-income-cycle" className={labelClass}>
                        {t('How are you paid?')}
                      </label>
                      <select
                        id="guide-income-cycle"
                        value={draft.income_cycle}
                        onChange={(event) => {
                          const cycle = event.target.value as 'monthly' | 'biweekly'
                          mutateDraft((current) => ({
                            ...current,
                            income_cycle: cycle,
                            payday_first: current.payday_first || '15',
                            payday_second: current.payday_second || '30',
                            payments:
                              cycle === 'monthly'
                                ? current.payments.map((payment) => ({
                                    ...payment,
                                    paycheck: null,
                                  }))
                                : current.payments,
                          }))
                        }}
                        className={inputClass}
                      >
                        <option value="monthly">{t('Monthly')}</option>
                        <option value="biweekly">{t('Biweekly')}</option>
                      </select>
                      <p className={helperClass}>
                        {draft.income_cycle === 'biweekly'
                          ? t('Each payment will be assigned to the paycheck that covers it. You can adjust the paydays whenever you want.')
                          : t('At the end you will review your monthly payments without splitting them by paycheck.')}
                      </p>
                    </div>
                    {draft.income_cycle === 'biweekly' ? (
                      <div className="grid grid-cols-2 gap-3 sm:w-64">
                        <div>
                          <label htmlFor="guide-payday-first" className={labelClass}>
                            {t('First payday')}
                          </label>
                          <input
                            id="guide-payday-first"
                            type="number"
                            min={1}
                            max={31}
                            value={draft.payday_first}
                            onChange={(event) =>
                              mutateDraft((current) => ({
                                ...current,
                                payday_first: event.target.value,
                              }))
                            }
                            className={inputClass}
                          />
                        </div>
                        <div>
                          <label htmlFor="guide-payday-second" className={labelClass}>
                            {t('Second payday')}
                          </label>
                          <input
                            id="guide-payday-second"
                            type="number"
                            min={1}
                            max={31}
                            value={draft.payday_second}
                            onChange={(event) =>
                              mutateDraft((current) => ({
                                ...current,
                                payday_second: event.target.value,
                              }))
                            }
                            className={inputClass}
                          />
                        </div>
                      </div>
                    ) : null}
                  </div>
                  {draft.income_cycle === 'biweekly' && monthlyIncomeAmount > 0 ? (
                    <p className={`${helperClass} mt-2`}>
                      {t('Estimated per paycheck: {amount}', {
                        amount: formatMoney(estimatedPaycheckAmount, currency),
                      })}
                    </p>
                  ) : null}
                </div>
              </div>
            </div>
          ) : null}

          {draft.step === 1 ? (
            <div className="mt-5 space-y-5">
              <p className="text-sm leading-6 text-muted">
                {t(
                  'List your monthly expenses with a name and amount. The more detailed they are, the better your free cash flow calculation will be.',
                )}
              </p>

              <AiAssistBox
                section="expenses"
                placeholder={t(
                  'Example: rent 1,100,000, utilities 320,000, groceries 650,000, transport 250,000 and leisure 150,000.',
                )}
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
                {t('I have no fixed monthly expenses')}
              </label>

              {!draft.no_fixed_expenses ? (
                <>
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-xs font-medium text-muted">{t('Quick add:')}</span>
                    {quickExpenses.map((suggestion) => (
                      <button
                        key={suggestion.name}
                        type="button"
                        onClick={() =>
                          mutateDraft((current) => ({
                            ...current,
                            expenses: mergeExpenses(current.expenses, [
                              { name: t(suggestion.name), monthly_limit: suggestion.amount },
                            ]),
                          }))
                        }
                        className="rounded-full border border-line bg-paper px-2.5 py-1 text-xs text-ink-soft transition-colors hover:border-brand/40 hover:text-brand"
                      >
                        + {t(suggestion.name)}
                      </button>
                    ))}
                  </div>

                  {draft.expenses.length === 0 ? (
                    <p className="rounded-lg border border-dashed border-line-strong px-4 py-5 text-center text-sm text-muted">
                      {t('No expenses yet. Add one or write them in the AI assistant.')}
                    </p>
                  ) : (
                    <ul className="space-y-2">
                      {draft.expenses.map((expense, index) => (
                        <li key={`expense-${index}`} className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_11rem_auto]">
                          <input
                            aria-label={t('Expense name {index}', { index: index + 1 })}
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
                            placeholder={t('Rent, utilities, groceries…')}
                          />
                          <input
                            aria-label={t('Monthly expense amount {index}', { index: index + 1 })}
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
                            placeholder={t('Monthly amount')}
                          />
                          <button
                            type="button"
                            onClick={() =>
                              mutateDraft((current) => ({
                                ...current,
                                expenses: current.expenses.filter((_, position) => position !== index),
                              }))
                            }
                            aria-label={t('Remove {name}', { name: expense.name || t('expense') })}
                            className={`${secondaryButtonClass} px-3`}
                          >
                            {t('Remove')}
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
                      {t('+ Add expense')}
                    </button>
                    <p className="text-sm text-muted">
                      {t('Monthly total:')}{' '}
                      <strong className="tabular-nums text-ink">{formatMoney(expenseTotal, currency)}</strong>
                    </p>
                  </div>
                </>
              ) : (
                <p className="rounded-lg bg-paper px-4 py-3 text-sm text-muted">
                  {t(
                    'You marked that you have no fixed expenses. You will continue without expense categories in your initial budget.',
                  )}
                </p>
              )}
            </div>
          ) : null}

          {draft.step === 2 ? (
            <div className="mt-5 space-y-5">
              <p className="text-sm leading-6 text-muted">
                {t(
                  'Record each debt: who you owe, total balance, EA interest rate if you know it, and minimum monthly payment. If the debt is a',
                )}{' '}
                <strong>{t('credit card')}</strong>
                {t(', mark it so you can use it as a payment method and record installment purchases.')}
              </p>

              <AiAssistBox
                section="debts"
                placeholder={t(
                  'Example: Nu card with 3,500,000 at 28.5% EA, minimum payment 350,000 and credit limit of 6,000,000. I owe my mom 1,000,000 with no interest and no fixed payment.',
                )}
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
                {t('I have no debts')}
              </label>

              {!draft.no_debts ? (
                <>
                  {draft.debts.length === 0 ? (
                    <p className="rounded-lg border border-dashed border-line-strong px-4 py-5 text-center text-sm text-muted">
                      {t('No debts yet. Add one or describe them in the AI assistant.')}
                    </p>
                  ) : (
                    <ul className="space-y-4">
                      {draft.debts.map((debt, index) => (
                        <li key={`debt-${index}`} className="rounded-xl border border-line p-4">
                          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <div className="sm:col-span-2 lg:col-span-1">
                              <label className={labelClass}>{t('Institution or person')}</label>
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
                                placeholder={t('Nu card, Bank X, Mom…')}
                              />
                            </div>
                            <div>
                              <label className={labelClass}>{t('Creditor type')}</label>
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
                              <label className={labelClass}>
                                {t('Total balance ({currency})', { currency })}
                              </label>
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
                              <label className={labelClass}>{t('EA interest rate (%)')}</label>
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
                                placeholder={t('E.g. 28.5')}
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
                                {t("I don't know the rate")}
                              </label>
                            </div>
                            <div>
                              <label className={labelClass}>
                                {t('Minimum monthly payment ({currency})', { currency })}
                              </label>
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
                                placeholder={t('E.g. 350000')}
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
                                {t('No fixed payment')}
                              </label>
                            </div>
                            <div>
                              <label className={labelClass}>{t('Emotional stress (1–5)')}</label>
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
                                    {level} {level === 1 ? t('· Calm') : level === 5 ? t('· Very stressful') : ''}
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
                              {t('It is a credit card (use for payments)')}
                            </label>

                            {debt.is_credit_card ? (
                              <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
                                <label htmlFor={`credit-limit-${index}`} className="text-xs text-muted">
                                  {t('Total credit limit ({currency})', { currency })}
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
                                  className={`${inputClass} w-full sm:w-36`}
                                  placeholder={t('Optional')}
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
                              {t('Keep product after paying off')}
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
                              {t('Remove debt')}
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
                      {t('+ Add debt')}
                    </button>
                    <p className="text-sm text-muted">
                      {t('Total owed:')}{' '}
                      <strong className="tabular-nums text-ink">{formatMoney(debtTotal, currency)}</strong>
                    </p>
                  </div>
                </>
              ) : (
                <p className="rounded-lg bg-paper px-4 py-3 text-sm text-muted">
                  {t(
                    'You marked that you have no debts. Your profile will continue without obligations and you can focus on savings and spending control.',
                  )}
                </p>
              )}
            </div>
          ) : null}

          {draft.step === 3 ? (
            <div className="mt-5 space-y-5">
              <p className="text-sm leading-6 text-muted">
                {t(
                  'How much money do you have available today and where? Add your bank accounts, savings or cash with their current balance. Credit cards are already linked in the debts step.',
                )}
              </p>

              <AiAssistBox
                section="accounts"
                placeholder={t(
                  'Example: I have 800,000 in my payroll account at Bank X and 200,000 in cash.',
                )}
                context={{ accounts: draft.accounts }}
                history={draft.aiHistory?.accounts ?? []}
                onExtract={applyAi}
                onExchange={recordAiExchange}
              />

              {draft.accounts.length === 0 ? (
                <p className="rounded-lg border border-dashed border-line-strong px-4 py-5 text-center text-sm text-muted">
                  {t(
                    'No accounts yet. Add one or use the button below if you have no available money today.',
                  )}
                </p>
              ) : (
                <ul className="space-y-2">
                  {draft.accounts.map((account, index) => (
                    <li key={`account-${index}`} className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_10rem_10rem_auto]">
                      <input
                        aria-label={t('Account name {index}', { index: index + 1 })}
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
                        placeholder={t('Payroll account, cash…')}
                      />
                      <select
                        aria-label={t('Account type {index}', { index: index + 1 })}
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
                            {t(option.label)}
                          </option>
                        ))}
                      </select>
                      <input
                        aria-label={t('Account balance {index}', { index: index + 1 })}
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
                        placeholder={t('Balance')}
                      />
                      <button
                        type="button"
                        onClick={() =>
                          mutateDraft((current) => ({
                            ...current,
                            accounts: current.accounts.filter((_, position) => position !== index),
                          }))
                        }
                        aria-label={t('Remove {name}', { name: account.name || t('account') })}
                        className={`${secondaryButtonClass} px-3`}
                      >
                        {t('Remove')}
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
                    {t('+ Add account')}
                  </button>
                  <button
                    type="button"
                    onClick={() =>
                      mutateDraft((current) => ({
                        ...current,
                        accounts: [{ name: t('Cash'), type: 'cash', balance: '0.00' }],
                      }))
                    }
                    className={secondaryButtonClass}
                  >
                    {t('I have no available money')}
                  </button>
                </div>
                <p className="text-sm text-muted">
                  {t('Available:')}{' '}
                  <strong className="tabular-nums text-ink">{formatMoney(accountsTotal, currency)}</strong>
                </p>
              </div>
            </div>
          ) : null}

          {draft.step === 4 ? (
            <div className="mt-5 space-y-5">
              <p className="text-sm leading-6 text-muted">
                {t(
                  'Set up your quick monthly check: bills, utilities, subscriptions and installments. Each month you can mark them as paid in Finance; if you choose a credit card, only the number of installments will be asked and it will be added to the debt on that card.',
                )}
              </p>

              <div className="rounded-xl border border-line bg-paper/60 px-4 py-3">
                <div className="flex flex-wrap items-end justify-between gap-3">
                  <div>
                    <p className="text-sm font-medium text-ink">
                      {draft.income_cycle === 'biweekly'
                        ? t('You are paid biweekly on days {first} and {second}. Assign every payment to its paycheck.', {
                            first: firstPayday,
                            second: secondPayday,
                          })
                        : t('You are paid monthly. Review your payments below; no paycheck split is needed.')}
                    </p>
                    {draft.income_cycle === 'biweekly' && monthlyIncomeAmount > 0 ? (
                      <p className="mt-0.5 text-xs text-muted">
                        {t('Estimated per paycheck: {amount}', {
                          amount: formatMoney(estimatedPaycheckAmount, currency),
                        })}
                      </p>
                    ) : null}
                  </div>
                  {draft.income_cycle === 'biweekly' ? (
                    <div className="flex items-end gap-2">
                      <div>
                        <label htmlFor="guide-payments-payday-first" className="text-xs text-muted">
                          {t('First payday')}
                        </label>
                        <input
                          id="guide-payments-payday-first"
                          type="number"
                          min={1}
                          max={31}
                          value={draft.payday_first}
                          onChange={(event) =>
                            mutateDraft((current) => ({
                              ...current,
                              payday_first: event.target.value,
                            }))
                          }
                          className={`${inputClass} w-20`}
                        />
                      </div>
                      <div>
                        <label htmlFor="guide-payments-payday-second" className="text-xs text-muted">
                          {t('Second payday')}
                        </label>
                        <input
                          id="guide-payments-payday-second"
                          type="number"
                          min={1}
                          max={31}
                          value={draft.payday_second}
                          onChange={(event) =>
                            mutateDraft((current) => ({
                              ...current,
                              payday_second: event.target.value,
                            }))
                          }
                          className={`${inputClass} w-20`}
                        />
                      </div>
                    </div>
                  ) : null}
                </div>
              </div>

              <p className="rounded-lg border border-line bg-paper/60 px-3.5 py-2.5 text-xs leading-5 text-muted">
                {t('If you name a payment that matches one of your expenses or debts, it will be linked automatically with its registered data and amount.')}
              </p>

              <AiAssistBox
                section="payments"
                placeholder={t(
                  'Example: I pay water, electricity and internet, 100,000 each from my account; the music subscription is 45,000 on the Nu card in 1 installment; and the car loan payment is 800,000.',
                )}
                context={{
                  accounts: draft.accounts.map((account) => ({
                    name: account.name.trim(),
                    type: account.type,
                    balance: account.balance || '0',
                  })),
                  cards: cardDebts.map((debt) => ({
                    name: debt.name.trim(),
                    credit_limit: debt.is_credit_card && debt.credit_limit ? debt.credit_limit : null,
                    current_balance: debt.current_balance || '0',
                    min_payment: debt.no_min_payment ? '0' : debt.min_payment || '0',
                  })),
                  debts: draft.no_debts
                    ? []
                    : draft.debts.map((debt) => ({
                        name: debt.name.trim(),
                        is_credit_card: debt.is_credit_card,
                        credit_limit:
                          debt.is_credit_card && debt.credit_limit ? debt.credit_limit : null,
                        current_balance: debt.current_balance || '0',
                        interest_rate_ea: debt.interest_unknown
                          ? '0'
                          : debt.interest_rate_ea || '0',
                        min_payment: debt.no_min_payment ? '0' : debt.min_payment || '0',
                        no_min_payment: debt.no_min_payment,
                      })),
                  fixed_expenses: draft.no_fixed_expenses
                    ? []
                    : draft.expenses.map((expense) => ({
                        name: expense.name.trim(),
                        monthly_limit: expense.monthly_limit || '0',
                      })),
                  income_cycle: draft.income_cycle,
                  payday_first: draft.income_cycle === 'biweekly' ? firstPayday : null,
                  payday_second: draft.income_cycle === 'biweekly' ? secondPayday : null,
                  monthly_income: draft.monthly_income,
                  payments: draft.payments.map((payment) => ({
                    name: payment.name,
                    amount: payment.amount,
                    type: payment.type,
                    payment_method: payment.payment_method,
                    category_name: payment.category_name,
                    account_name: payment.account_name,
                    card_name: payment.card_name,
                    debt_name: payment.debt_name,
                    installments: payment.installments,
                    due_day: payment.due_day,
                    paycheck: payment.paycheck,
                  })),
                }}
                history={draft.aiHistory?.payments ?? []}
                onExtract={applyAi}
                onExchange={recordAiExchange}
              />

              <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs font-medium text-muted">{t('Quick add:')}</span>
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
                            name: t(suggestion.name),
                            amount: suggestion.amount,
                          },
                        ],
                      }))
                    }
                    className="rounded-full border border-line bg-paper px-2.5 py-1 text-xs text-ink-soft transition-colors hover:border-brand/40 hover:text-brand"
                  >
                    + {t(suggestion.name)}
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
                                    t('Installment {name}', { name: debt.name.trim() }).toLowerCase(),
                                ),
                            )
                            .map((debt) => ({
                              ...newPayment(current.accounts[0]?.name.trim() ?? ''),
                              name: t('Installment {name}', { name: debt.name.trim() }),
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
                    {t('+ My debt payments')}
                  </button>
                ) : null}
              </div>

              {draft.payments.length === 0 ? (
                <p className="rounded-lg border border-dashed border-line-strong px-4 py-5 text-center text-sm text-muted">
                  {t(
                    'You can continue without recurring payments and add them later from Finance, or add your bills and subscriptions here.',
                  )}
                </p>
              ) : (
                <ul className="space-y-3">
                  {draft.payments.map((payment, index) => (
                    <li key={payment.key} className="rounded-xl border border-line p-4">
                      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                          <label className={labelClass}>{t('Description')}</label>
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
                            onBlur={() =>
                              mutateDraft((current) => ({
                                ...current,
                                payments: current.payments.map((item, position) =>
                                  position === index ? linkPaymentToContext(item, current) : item,
                                ),
                              }))
                            }
                            className={inputClass}
                            placeholder={t('Water, Electricity, Internet, Rent…')}
                          />
                        </div>
                        <div>
                          <label className={labelClass}>
                            {t('Monthly amount ({currency})', { currency })}
                          </label>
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
                          <label className={labelClass}>{t('Type')}</label>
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
                            <option value="expense">{t('Expense / bill')}</option>
                            <option value="debt_payment">{t('Debt payment')}</option>
                          </select>
                        </div>
                        {payment.type === 'debt_payment' ? (
                          <div>
                            <label className={labelClass}>{t('Debt')}</label>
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
                              <option value="">{t('Select')}</option>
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
                              <label className={labelClass}>{t('Payment method')}</label>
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
                                <option value="account">{t('Account / cash')}</option>
                                <option value="credit_card">{t('Credit card')}</option>
                              </select>
                            </div>
                            {payment.payment_method === 'credit_card' ? (
                              <div className="grid grid-cols-2 gap-2 lg:col-span-2">
                                <div>
                                  <label className={labelClass}>{t('Card')}</label>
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
                                      {cardNames.length === 0 ? t('No cards') : t('Select')}
                                    </option>
                                    {cardNames.map((name) => (
                                      <option key={name} value={name}>
                                        {name}
                                      </option>
                                    ))}
                                  </select>
                                </div>
                                <div>
                                  <label className={labelClass}>{t('Installments')}</label>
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

                      {payment.category_name ||
                      (payment.type === 'debt_payment' && payment.debt_name) ||
                      (payment.payment_method === 'credit_card' && payment.card_name) ? (
                        <div className="mt-3 flex flex-wrap items-center gap-2">
                          {payment.category_name ? (
                            <Badge tone="success">
                              {t('Linked to expense: {name}', { name: payment.category_name })}
                            </Badge>
                          ) : null}
                          {payment.type === 'debt_payment' && payment.debt_name ? (
                            <Badge tone="accent">
                              {t('Linked to debt: {name}', { name: payment.debt_name })}
                            </Badge>
                          ) : null}
                          {payment.payment_method === 'credit_card' && payment.card_name ? (
                            <Badge tone="brand">
                              {t('Charged to card: {name}', { name: payment.card_name })}
                            </Badge>
                          ) : null}
                        </div>
                      ) : null}

                      <div className="mt-3 flex flex-wrap items-end justify-between gap-3">
                        <div className="flex flex-wrap items-end gap-3">
                          {payment.type === 'debt_payment' || payment.payment_method === 'account' ? (
                            <div className="w-full sm:w-56">
                              <label className={`${labelClass} text-xs`}>{t('Payment account')}</label>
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
                                className={inputClass}
                              >
                                <option value="">{t('Select')}</option>
                                {accountNames.map((name) => (
                                  <option key={name} value={name}>
                                    {name}
                                  </option>
                                ))}
                              </select>
                            </div>
                          ) : null}
                          <div className="w-full sm:w-28">
                            <label className={`${labelClass} text-xs`}>{t('Day of month (optional)')}</label>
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
                              className={inputClass}
                              placeholder="1–31"
                            />
                          </div>
                          {draft.income_cycle === 'biweekly' ? (
                            <div className="w-full sm:w-52">
                              <label className={`${labelClass} text-xs`}>{t('Paycheck')}</label>
                              <select
                                required
                                aria-invalid={payment.paycheck !== 1 && payment.paycheck !== 2}
                                value={
                                  payment.paycheck === 1 || payment.paycheck === 2
                                    ? String(payment.paycheck)
                                    : ''
                                }
                                onChange={(event) =>
                                  mutateDraft((current) => ({
                                    ...current,
                                    payments: current.payments.map((item, position) =>
                                      position === index
                                        ? {
                                            ...item,
                                            paycheck:
                                              event.target.value === '1'
                                                ? 1
                                                : event.target.value === '2'
                                                  ? 2
                                                  : null,
                                          }
                                        : item,
                                    ),
                                  }))
                                }
                                className={inputClass}
                              >
                                <option value="">{t('Select paycheck')}</option>
                                <option value="1">{firstPaycheckLabel}</option>
                                <option value="2">{secondPaycheckLabel}</option>
                              </select>
                            </div>
                          ) : null}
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
                          {t('Remove payment')}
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
                  {t('+ Add monthly payment')}
                </button>
                <p className="text-sm text-muted">
                  {t('Monthly total:')}{' '}
                  <strong className="tabular-nums text-ink">{formatMoney(paymentsTotal, currency)}</strong>
                </p>
              </div>

              {draft.income_cycle === 'biweekly' ? (
                <div className="space-y-3">
                  <div className="grid gap-3 sm:grid-cols-2">
                    {[
                      {
                        key: 1 as const,
                        label: firstPaycheckLabel,
                        items: paycheckOnePayments,
                        total: paycheckOneTotal,
                      },
                      {
                        key: 2 as const,
                        label: secondPaycheckLabel,
                        items: paycheckTwoPayments,
                        total: paycheckTwoTotal,
                      },
                    ].map((group) => (
                      <div key={group.key} className="rounded-xl border border-line bg-paper/60 p-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <h3 className="text-sm font-semibold text-ink">{group.label}</h3>
                          <strong className="text-sm tabular-nums text-ink">
                            {formatMoney(group.total, currency)}
                          </strong>
                        </div>
                        {group.items.length === 0 ? (
                          <p className="mt-2 text-xs text-muted">
                            {t('No payments assigned to this paycheck.')}
                          </p>
                        ) : (
                          <ul className="mt-2 space-y-1 text-sm text-ink-soft">
                            {group.items.map((payment) => (
                              <li key={payment.key} className="flex items-center justify-between gap-2">
                                <span className="min-w-0 truncate">{payment.name || t('Payment')}</span>
                                <span className="shrink-0 tabular-nums">
                                  {formatMoney(payment.amount || '0', currency)}
                                </span>
                              </li>
                            ))}
                          </ul>
                        )}
                        {estimatedPaycheckAmount > 0 ? (
                          <p className="mt-2 text-xs text-muted">
                            {t('Estimated remaining: {amount}', {
                              amount: formatMoney(estimatedPaycheckAmount - group.total, currency),
                            })}
                          </p>
                        ) : null}
                      </div>
                    ))}
                  </div>
                  {unassignedPayments.length > 0 ? (
                    <p
                      role="alert"
                      className="rounded-lg border border-danger/25 bg-danger-soft px-3.5 py-2.5 text-xs text-danger"
                    >
                      {t('{count} payment(s) still need a paycheck.', {
                        count: unassignedPayments.length,
                      })}
                    </p>
                  ) : null}
                </div>
              ) : null}
            </div>
          ) : null}

          {draft.step === 5 ? (
            <div className="mt-5 space-y-6">
              <p className="text-sm leading-6 text-muted">
                {t(
                  'Review each section. If something changed, edit that step and come back to recalculate the recommendation. Loading your profile will create your accounts, budgets, debts, cards, monthly payments and advisor history.',
                )}
              </p>

              <div className="grid gap-4 md:grid-cols-2">
                <SummaryCard
                  title={t('Income')}
                  onEdit={() => goToStep(0)}
                  lines={[
                    t('Role: {value}', { value: draft.occupation || '—' }),
                    t('Monthly income: {amount}', {
                      amount: formatMoney(draft.monthly_income || '0', currency),
                    }),
                    t('Pay frequency: {value}', {
                      value:
                        draft.income_cycle === 'biweekly'
                          ? t('Biweekly · paydays {first} and {second}', {
                              first: firstPayday,
                              second: secondPayday,
                            })
                          : t('Monthly'),
                    }),
                    t('Extraordinary: {amount}', {
                      amount: formatMoney(draft.extraordinary_income || '0', currency),
                    }),
                  ]}
                />
                <SummaryCard
                  title={t('Monthly expenses')}
                  onEdit={() => goToStep(1)}
                  lines={
                    draft.no_fixed_expenses
                      ? [t('No fixed expenses')]
                      : draft.expenses.length === 0
                        ? [t('No expenses recorded')]
                        : [
                            ...draft.expenses.map((expense) =>
                              t('{name}: {amount}', {
                                name: expense.name,
                                amount: formatMoney(expense.monthly_limit || '0', currency),
                              }),
                            ),
                            t('Total: {amount}', {
                              amount: formatMoney(expenseTotal, currency),
                            }),
                          ]
                  }
                />
                <SummaryCard
                  title={t('Debts')}
                  onEdit={() => goToStep(2)}
                  lines={
                    draft.no_debts
                      ? [t('No debts')]
                      : draft.debts.length === 0
                        ? [t('No debts recorded')]
                        : [
                            ...draft.debts.map((debt) => {
                              const cardSuffix = debt.is_credit_card
                                ? ` ${t('(card)')}`
                                : ''
                              const rateText = debt.interest_unknown
                                ? t('rate n/a')
                                : `${debt.interest_rate_ea}% EA`
                              const limitSuffix =
                                debt.is_credit_card && debt.credit_limit
                                  ? ` · ${t('credit limit {amount}', {
                                      amount: formatMoney(debt.credit_limit, currency),
                                    })}`
                                  : ''
                              if (debt.no_min_payment) {
                                return t(
                                  '{name}{card}: {balance} · {rate} · no fixed payment{limit}',
                                  {
                                    name: debt.name,
                                    card: cardSuffix,
                                    balance: formatMoney(
                                      debt.current_balance || '0',
                                      currency,
                                    ),
                                    rate: rateText,
                                    limit: limitSuffix,
                                  },
                                )
                              }
                              return t(
                                '{name}{card}: {balance} · {rate} · payment {amount}{limit}',
                                {
                                  name: debt.name,
                                  card: cardSuffix,
                                  balance: formatMoney(debt.current_balance || '0', currency),
                                  rate: rateText,
                                  amount: formatMoney(debt.min_payment || '0', currency),
                                  limit: limitSuffix,
                                },
                              )
                            }),
                            t('Total owed: {amount}', {
                              amount: formatMoney(debtTotal, currency),
                            }),
                          ]
                  }
                />
                <SummaryCard
                  title={t('Available money')}
                  onEdit={() => goToStep(3)}
                  lines={
                    draft.accounts.length === 0
                      ? [t('No accounts recorded')]
                      : [
                          ...draft.accounts.map((account) => {
                            const typeLabel =
                              account.type === 'checking'
                                ? t('Bank account')
                                : account.type === 'savings'
                                  ? t('Savings')
                                  : t('Cash')
                            return `${account.name} (${typeLabel}): ${formatMoney(
                              account.balance || '0',
                              currency,
                            )}`
                          }),
                          t('Total: {amount}', {
                            amount: formatMoney(accountsTotal, currency),
                          }),
                        ]
                  }
                />
                <SummaryCard
                  title={t('Monthly payments')}
                  onEdit={() => goToStep(4)}
                  lines={
                    draft.payments.length === 0
                      ? [t('No recurring payments configured')]
                      : [
                          ...draft.payments.map((payment) => {
                            const medium =
                              payment.type === 'debt_payment'
                                ? t('payment for {name}', { name: payment.debt_name })
                                : payment.payment_method === 'credit_card'
                                  ? t('{card} · {count} installment(s)', {
                                      card: payment.card_name,
                                      count: payment.installments,
                                    })
                                  : payment.account_name
                                                        const paycheckSuffix =
                              draft.income_cycle === 'biweekly' &&
                              (payment.paycheck === 1 || payment.paycheck === 2)
                                ? ` · ${
                                    payment.paycheck === 1 ? firstPaycheckLabel : secondPaycheckLabel
                                  }`
                                : ''
                            return `${payment.name}: ${formatMoney(payment.amount || '0', currency)} · ${medium}${paycheckSuffix}`
                          }),
                          ...(draft.income_cycle === 'biweekly'
                            ? [
                                t('{label}: {amount}', {
                                  label: firstPaycheckLabel,
                                  amount: formatMoney(paycheckOneTotal, currency),
                                }),
                                t('{label}: {amount}', {
                                  label: secondPaycheckLabel,
                                  amount: formatMoney(paycheckTwoTotal, currency),
                                }),
                              ]
                            : []),
                          t('Total: {amount}', {
                            amount: formatMoney(paymentsTotal, currency),
                          }),
                        ]
                  }
                />
              </div>

              <div className="border-t border-line pt-6">
                {recommendPending ? (
                  <p className="text-sm text-muted">
                    {t('Generating your financial recommendation…')}
                  </p>
                ) : null}

                {recommendError ? (
                  <div className="space-y-3">
                    <ErrorNote message={recommendError} />
                    <button
                      type="button"
                      onClick={() => void generateRecommendation()}
                      className={secondaryButtonClass}
                    >
                      {t('Retry recommendation')}
                    </button>
                  </div>
                ) : null}

                {draft.recommendation ? (
                  <div className="space-y-5">
                    <div className="flex flex-wrap items-start justify-between gap-4">
                      <div>
                        <p className="text-sm font-medium text-brand">{t('Recommended method')}</p>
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
                          <p className="text-xs font-medium text-brand">{t('Why this method')}</p>
                          <p className="mt-1 text-sm leading-6 text-ink-soft">
                            {draft.recommendation.method_reason}
                          </p>
                        </div>
                        <div className="rounded-lg border border-accent/25 bg-accent-soft/60 px-4 py-3">
                          <p className="text-xs font-medium text-accent">{t('First action')}</p>
                          <p className="mt-1 text-sm leading-6 text-ink-soft">
                            {draft.recommendation.first_action}
                          </p>
                        </div>
                      </div>

                      <dl className="grid grid-cols-1 gap-x-4 gap-y-4 rounded-lg bg-paper px-4 py-4 text-sm min-[380px]:grid-cols-2 sm:gap-x-6">
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Fixed expenses')}</dt>
                          <dd className="mt-1 break-words text-base font-semibold tabular-nums text-ink sm:text-lg">
                            {formatMoney(draft.recommendation.metrics?.fixed_expenses ?? '0', currency)}
                          </dd>
                        </div>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Minimum payments')}</dt>
                          <dd className="mt-1 break-words text-base font-semibold tabular-nums text-ink sm:text-lg">
                            {formatMoney(draft.recommendation.metrics?.minimum_payments ?? '0', currency)}
                          </dd>
                        </div>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Total debt')}</dt>
                          <dd className="mt-1 break-words text-base font-semibold tabular-nums text-ink sm:text-lg">
                            {formatMoney(draft.recommendation.metrics?.total_debt ?? '0', currency)}
                          </dd>
                        </div>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Free cash flow')}</dt>
                          <dd className="mt-1 break-words text-base font-semibold tabular-nums text-ink sm:text-lg">
                            {formatMoney(draft.recommendation.metrics?.free_cash_flow ?? '0', currency)}
                          </dd>
                        </div>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Attack power')}</dt>
                          <dd className="mt-1 break-words text-base font-semibold tabular-nums text-ink sm:text-lg">
                            {formatMoney(draft.recommendation.metrics?.attack_power ?? '0', currency)}
                          </dd>
                        </div>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Monthly payments')}</dt>
                          <dd className="mt-1 break-words text-base font-semibold tabular-nums text-ink sm:text-lg">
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
                        {commit.isPending ? t('Loading your profile…') : t('Load profile and start')}
                      </button>
                      <p className="max-w-xl text-xs leading-5 text-muted">
                        {t(
                          'Your accounts, budget categories, debts and cards, monthly payments and advisor analysis will be saved; then you will go to Finance.',
                        )}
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
                {t('Back')}
              </button>
              <p className="text-xs text-muted">
                {t('The draft is saved automatically in this browser.')}
              </p>
              <button type="button" onClick={handleNext} className={primaryButtonClass}>
                {t('Continue')}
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
  const { t } = useI18n()

  return (
    <div className="rounded-xl border border-line p-4">
      <div className="flex items-center justify-between gap-3">
        <h3 className="text-sm font-semibold text-ink">{title}</h3>
        <button
          type="button"
          onClick={onEdit}
          className="text-xs font-medium text-brand transition-colors hover:text-brand-strong focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
        >
          {t('Edit')}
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
  const { t } = useI18n()
  const [text, setText] = useState('')
  const [error, setError] = useState<string | null>(null)
  const sectionLabels: Record<typeof section, string> = {
    income: t('Income'),
    expenses: t('Monthly expenses'),
    debts: t('Debts'),
    accounts: t('Available money'),
    payments: t('Monthly payments'),
  }

  const extract = useMutation({
    mutationFn: async (submittedText: string) => {
      const response = await api.post<{ data: GuideExtractResult }>('/ai/guide/extract', {
        section,
        text: submittedText,
        context: context ?? {},
        history: history.slice(-30),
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
          .join('\n') || t('Done, review the fields I completed.')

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
          <p className="text-sm font-semibold text-ink">
            {t('Can I help you fill in this section?')}
          </p>
          <p className="mt-0.5 text-xs leading-5 text-muted">
            {t(
              'Write it however you like and the advisor turns it into organized fields. It remembers what we already discussed in this section so it does not repeat questions; if an amount is missing, it will ask for the exact figure.',
            )}
          </p>
        </div>
        <Badge tone="brand">{t('AI optional')}</Badge>
      </div>

      {history.length > 0 ? (
        <div
          className="mt-3 max-h-56 space-y-2 overflow-y-auto rounded-lg border border-line bg-surface px-3 py-2.5"
          aria-label={t('Conversation history for {section}', {
            section: sectionLabels[section],
          })}
        >
          {history.map((message, index) => (
            <div
              key={`${message.role}-${index}`}
              className={`flex ${message.role === 'user' ? 'justify-end' : 'justify-start'}`}
            >
              <p
                className={`max-w-[90%] whitespace-pre-line rounded-xl px-3 py-1.5 text-xs leading-5 ${
                  message.role === 'user'
                    ? 'rounded-br-md bg-brand text-brand-contrast'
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
        aria-label={t('AI help for {section}', { section: sectionLabels[section] })}
      />
      <div className="mt-2 flex flex-wrap items-center gap-3">
        <button
          type="button"
          onClick={submitToAi}
          disabled={extract.isPending || text.trim().length < 3}
          className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
        >
          {extract.isPending ? t('Organizing…') : t('Organize with AI')}
        </button>
        <VoiceDictation
          onTranscript={(transcript) => setText((current) => `${current}${current ? ' ' : ''}${transcript}`)}
        />
        <span className="text-xs text-muted">
          {t('Enter to send · Shift+Enter for a new line.')}
        </span>
      </div>
      {error ? <p className="mt-2 text-xs leading-5 text-danger">{error}</p> : null}
    </div>
  )
}
