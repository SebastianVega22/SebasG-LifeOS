import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  useEffect,
  useRef,
  useState,
  type FormEvent,
  type KeyboardEvent,
} from 'react'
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
  AiMetrics,
  AiProfile,
  AiProfileDebt,
  AiProfileExpense,
  ChatMessage,
  CreditorType,
  OnboardingChatResponse,
} from '../lib/types'

const storagePrefix = 'lifeos:onboarding:v1'

const emptyProfile: AiProfile = {
  occupation: '',
  monthly_income: '0.00',
  extraordinary_income: '0.00',
  fixed_expenses: [],
  accounts: [],
  debts: [],
}

const allMissing = ['occupation', 'monthly_income', 'fixed_expenses', 'debts', 'accounts']

const fieldLabels: Record<string, string> = {
  occupation: 'Occupation',
  monthly_income: 'Monthly income',
  fixed_expenses: 'Fixed expenses',
  debts: 'Debts',
  accounts: 'Accounts',
}

const accountTypes: AccountType[] = ['checking', 'savings', 'cash']
const creditorOptions = Object.entries(creditorLabels) as [CreditorType, string][]

interface SavedConversation {
  messages: ChatMessage[]
  status: 'collecting' | 'ready'
  profile: AiProfile
  missing: string[]
  metrics: AiMetrics | null
  analysis: AiAnalysis | null
}

function normalizeProfile(profile: AiProfile | null | undefined): AiProfile {
  if (!profile) return emptyProfile

  return {
    occupation: profile.occupation ?? '',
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
      emotional_stress_level: debt.emotional_stress_level ?? 3,
      keep_after_payoff: debt.keep_after_payoff ?? true,
      is_flexible: debt.is_flexible ?? false,
    })),
  }
}

function readConversation(key: string): SavedConversation | null {
  try {
    const raw = window.localStorage.getItem(key)
    if (!raw) return null
    const parsed = JSON.parse(raw) as SavedConversation

    if (!Array.isArray(parsed.messages) || parsed.messages.length === 0) return null

    return {
      messages: parsed.messages,
      status: parsed.status === 'ready' ? 'ready' : 'collecting',
      profile: normalizeProfile(parsed.profile),
      missing: Array.isArray(parsed.missing) ? parsed.missing : [],
      metrics: parsed.metrics ?? null,
      analysis: parsed.analysis ?? null,
    }
  } catch {
    return null
  }
}

export function OnboardingPage() {
  const { user, logout } = useAuth()
  const navigate = useNavigate()
  const queryClient = useQueryClient()

  const [messages, setMessages] = useState<ChatMessage[]>([])
  const [status, setStatus] = useState<'collecting' | 'ready'>('collecting')
  const [profile, setProfile] = useState<AiProfile>(emptyProfile)
  const [missing, setMissing] = useState<string[]>(allMissing)
  const [metrics, setMetrics] = useState<AiMetrics | null>(null)
  const [analysis, setAnalysis] = useState<AiAnalysis | null>(null)
  const [input, setInput] = useState('')
  const [pending, setPending] = useState(false)
  const [booting, setBooting] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const startedRef = useRef(false)
  const completedRef = useRef(false)
  const endRef = useRef<HTMLDivElement | null>(null)

  const storageKey = user ? `${storagePrefix}:${user.id}` : storagePrefix
  const currency = user?.settings.currency ?? 'COP'

  useEffect(() => {
    if (!user || startedRef.current) return
    startedRef.current = true

    const saved = readConversation(storageKey)

    if (saved) {
      setMessages(saved.messages)
      setStatus(saved.status)
      setProfile(saved.profile)
      setMissing(saved.missing)
      setMetrics(saved.metrics)
      setAnalysis(saved.analysis)
      setBooting(false)
      return
    }

    void startConversation()
    // The conversation starts only once per mounted user.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user])

  useEffect(() => {
    if (!user || booting || completedRef.current || messages.length === 0) return

    const snapshot: SavedConversation = { messages, status, profile, missing, metrics, analysis }
    window.localStorage.setItem(storageKey, JSON.stringify(snapshot))
  }, [user, booting, storageKey, messages, status, profile, missing, metrics, analysis])

  useEffect(() => {
    endRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' })
  }, [messages, pending, status])

  const commit = useMutation({
    mutationFn: async () => {
      if (!analysis) {
        throw new Error('The advisor has not produced an analysis yet.')
      }

      const response = await api.post<{
        data: { applied: { accounts: number; budgets: number; debts: number } }
      }>('/ai/onboarding/commit', {
        analysis_id: analysis.id,
        profile,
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

  function applyResponse(data: OnboardingChatResponse) {
    setStatus(data.status === 'ready' ? 'ready' : 'collecting')
    setProfile(normalizeProfile(data.profile))
    setMissing(Array.isArray(data.missing) ? data.missing : [])
    setMetrics(data.metrics ?? null)
    setAnalysis(data.analysis ?? null)
  }

  async function startConversation() {
    setPending(true)
    setError(null)

    try {
      const response = await api.post<{ data: OnboardingChatResponse }>('/ai/onboarding/chat', {
        messages: [],
      })
      const data = response.data.data
      setMessages([{ role: 'assistant', content: data.reply }])
      applyResponse(data)
    } catch (requestError) {
      setError(getErrorMessage(requestError))
    } finally {
      setPending(false)
      setBooting(false)
    }
  }

  function startOver() {
    window.localStorage.removeItem(storageKey)
    setMessages([])
    setStatus('collecting')
    setProfile(emptyProfile)
    setMissing(allMissing)
    setMetrics(null)
    setAnalysis(null)
    setInput('')
    setError(null)
    void startConversation()
  }

  async function sendMessage(event?: FormEvent) {
    event?.preventDefault()

    const text = input.trim()

    if (text === '' || pending || booting) return

    const nextMessages: ChatMessage[] = [...messages, { role: 'user', content: text }]

    setMessages(nextMessages)
    setInput('')
    setPending(true)
    setError(null)

    try {
      const response = await api.post<{ data: OnboardingChatResponse }>('/ai/onboarding/chat', {
        messages: nextMessages,
      })
      const data = response.data.data

      setMessages([...nextMessages, { role: 'assistant', content: data.reply }])
      applyResponse(data)
    } catch (requestError) {
      setMessages(messages)
      setInput(text)
      setError(getErrorMessage(requestError))
    } finally {
      setPending(false)
    }
  }

  function handleComposerKeyDown(event: KeyboardEvent<HTMLTextAreaElement>) {
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault()
      void sendMessage()
    }
  }

  async function handleLogout() {
    await logout()
    navigate('/login', { replace: true })
  }

  function updateExpense(index: number, patch: Partial<AiProfileExpense>) {
    setProfile((current) => ({
      ...current,
      fixed_expenses: current.fixed_expenses.map((expense, position) =>
        position === index ? { ...expense, ...patch } : expense,
      ),
    }))
  }

  function removeExpense(index: number) {
    setProfile((current) => ({
      ...current,
      fixed_expenses: current.fixed_expenses.filter((_, position) => position !== index),
    }))
  }

  function updateAccount(index: number, patch: Partial<AiProfile['accounts'][number]>) {
    setProfile((current) => ({
      ...current,
      accounts: current.accounts.map((account, position) =>
        position === index ? { ...account, ...patch } : account,
      ),
    }))
  }

  function removeAccount(index: number) {
    setProfile((current) => ({
      ...current,
      accounts: current.accounts.filter((_, position) => position !== index),
    }))
  }

  function updateDebt(index: number, patch: Partial<AiProfileDebt>) {
    setProfile((current) => ({
      ...current,
      debts: current.debts.map((debt, position) =>
        position === index ? { ...debt, ...patch } : debt,
      ),
    }))
  }

  function removeDebt(index: number) {
    setProfile((current) => ({
      ...current,
      debts: current.debts.filter((_, position) => position !== index),
    }))
  }

  const accountsTotal = profile.accounts.reduce(
    (total, account) => total + (Number(account.balance) || 0),
    0,
  )

  function captured(field: string): boolean {
    return !missing.includes(field)
  }

  return (
    <div className="min-h-screen bg-paper">
      <header className="border-b border-line bg-surface">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 px-4 py-4 sm:px-6 lg:px-8">
          <div className="flex items-center gap-3">
            <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-brand text-base font-semibold text-white">
              L
            </span>
            <span>
              <span className="block text-sm font-semibold tracking-tight text-ink">LifeOS</span>
              <span className="block text-xs text-muted">Financial onboarding</span>
            </span>
          </div>

          <div className="flex items-center gap-3">
            {user && !user.needs_onboarding ? (
              <Link to="/" className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}>
                Back to dashboard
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

      <main className="mx-auto max-w-6xl px-4 py-6 sm:px-6 lg:px-8 lg:py-10">
        <div className="mb-6">
          <p className="text-sm font-medium text-brand">Getting started</p>
          <h1 className="mt-1 text-balance text-3xl font-semibold tracking-tight text-ink">
            Cuéntame de ti.
          </h1>
          <p className="mt-2 max-w-3xl text-sm leading-6 text-muted">
            Escribe con tus propias palabras. El asesor pregunta de a una cosa a la vez hasta que
            cada número quede claro, elige el método de pago de deudas que mejor te sirve y carga tu
            perfil en LifeOS para empezar a medir y controlar tus finanzas.
          </p>
        </div>

        {error ? (
          <div className="mb-4">
            <ErrorNote message={error} />
          </div>
        ) : null}

        <div className="grid gap-6 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,0.8fr)]">
          <section className="flex min-h-[560px] flex-col overflow-hidden rounded-xl border border-line bg-surface">
            <div className="flex items-center justify-between gap-3 border-b border-line px-5 py-3.5">
              <div>
                <h2 className="text-base font-semibold tracking-tight text-ink">Conversación</h2>
                <p className="text-xs text-muted">Asesor financiero de LifeOS</p>
              </div>
              <Badge tone={status === 'ready' ? 'success' : 'accent'}>
                {status === 'ready' ? 'Ready to review' : 'Collecting data'}
              </Badge>
            </div>

            <div className="flex-1 space-y-4 overflow-y-auto px-4 py-5 sm:px-5" aria-live="polite">
              {booting && messages.length === 0 ? (
                <p className="text-sm text-muted">Preparando tu entrevista…</p>
              ) : null}

              {messages.map((message, index) => {
                const isUser = message.role === 'user'

                return (
                  <div
                    key={`${message.role}-${index}`}
                    className={`flex gap-2.5 ${isUser ? 'justify-end' : 'justify-start'}`}
                  >
                    {!isUser ? (
                      <span
                        aria-hidden="true"
                        className="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-brand-soft text-xs font-semibold text-brand"
                      >
                        L
                      </span>
                    ) : null}
                    <div
                      className={`max-w-[85%] whitespace-pre-line rounded-2xl px-4 py-2.5 text-sm leading-6 ${
                        isUser
                          ? 'rounded-br-md bg-brand text-white'
                          : 'rounded-bl-md border border-line bg-paper text-ink-soft'
                      }`}
                    >
                      {message.content}
                    </div>
                  </div>
                )
              })}

              {pending ? (
                <div className="flex gap-2.5">
                  <span
                    aria-hidden="true"
                    className="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-brand-soft text-xs font-semibold text-brand"
                  >
                    L
                  </span>
                  <div className="rounded-2xl rounded-bl-md border border-line bg-paper px-4 py-2.5 text-sm text-muted">
                    <span className="inline-flex items-center gap-1.5">
                      Pensando
                      <span className="inline-flex gap-0.5" aria-hidden="true">
                        <span className="h-1.5 w-1.5 animate-pulse rounded-full bg-muted" />
                        <span className="h-1.5 w-1.5 animate-pulse rounded-full bg-muted [animation-delay:150ms]" />
                        <span className="h-1.5 w-1.5 animate-pulse rounded-full bg-muted [animation-delay:300ms]" />
                      </span>
                    </span>
                  </div>
                </div>
              ) : null}

              <div ref={endRef} />
            </div>

            <form onSubmit={sendMessage} className="border-t border-line px-4 py-4 sm:px-5">
              <label htmlFor="onboarding-answer" className="sr-only">
                Tu respuesta
              </label>
              <div className="flex items-end gap-2">
                <textarea
                  id="onboarding-answer"
                  rows={2}
                  value={input}
                  onChange={(event) => setInput(event.target.value)}
                  onKeyDown={handleComposerKeyDown}
                  disabled={pending || booting}
                  className={`${inputClass} min-h-[52px] resize-y`}
                  placeholder="Escribe tu respuesta con montos exactos…"
                />
                <button
                  type="submit"
                  disabled={pending || booting || input.trim() === ''}
                  className={primaryButtonClass}
                >
                  {pending ? 'Enviando…' : 'Enviar'}
                </button>
              </div>
              <p className={helperClass}>Enter para enviar · Shift+Enter para una línea nueva.</p>
            </form>
          </section>

          <aside className="space-y-6 lg:sticky lg:top-6 lg:self-start">
            <section className="rounded-xl border border-line bg-surface p-5">
              <div className="flex items-start justify-between gap-3">
                <div>
                  <h2 className="text-base font-semibold tracking-tight text-ink">
                    Your profile so far
                  </h2>
                  <p className="mt-1 text-xs leading-5 text-muted">
                    Every answer updates these numbers. Nothing is saved to your finance tables until
                    you confirm.
                  </p>
                </div>
              </div>

              <ul className="mt-4 space-y-2.5">
                {Object.entries(fieldLabels).map(([field, label]) => {
                  const isCaptured = captured(field)
                  let value = 'Pendiente'

                  if (field === 'occupation') value = profile.occupation || 'Pendiente'
                  if (field === 'monthly_income') {
                    value = isCaptured
                      ? formatMoney(profile.monthly_income, currency)
                      : 'Pendiente'
                  }
                  if (field === 'fixed_expenses') {
                    value =
                      profile.fixed_expenses.length > 0
                        ? `${profile.fixed_expenses.length} partida(s) · ${formatMoney(metrics?.fixed_expenses ?? '0', currency)}`
                        : isCaptured
                          ? 'Sin gastos fijos'
                          : 'Pendiente'
                  }
                  if (field === 'debts') {
                    value =
                      profile.debts.length > 0
                        ? `${profile.debts.length} deuda(s) · ${formatMoney(metrics?.total_debt ?? '0', currency)}`
                        : isCaptured
                          ? 'Sin deudas'
                          : 'Pendiente'
                  }
                  if (field === 'accounts') {
                    value =
                      profile.accounts.length > 0
                        ? `${profile.accounts.length} cuenta(s) · ${formatMoney(accountsTotal, currency)}`
                        : isCaptured
                          ? 'Sin dinero disponible'
                          : 'Pendiente'
                  }

                  return (
                    <li key={field} className="flex items-start justify-between gap-3 text-sm">
                      <div className="min-w-0">
                        <p className="font-medium text-ink">{label}</p>
                        <p className="break-words text-xs leading-5 text-muted">{value}</p>
                      </div>
                      <Badge tone={isCaptured ? 'success' : 'neutral'}>
                        {isCaptured ? 'Listo' : 'Falta'}
                      </Badge>
                    </li>
                  )
                })}
              </ul>

              {profile.fixed_expenses.length > 0 ? (
                <div className="mt-5 border-t border-line pt-4">
                  <p className="text-xs font-semibold text-ink-soft">Gastos detectados</p>
                  <ul className="mt-2 space-y-1 text-xs text-muted">
                    {profile.fixed_expenses.map((expense, index) => (
                      <li key={`${expense.name}-${index}`} className="flex justify-between gap-3">
                        <span className="truncate">{expense.name}</span>
                        <span className="shrink-0 tabular-nums text-ink-soft">
                          {formatMoney(expense.monthly_limit, currency)}
                        </span>
                      </li>
                    ))}
                  </ul>
                </div>
              ) : null}

              {profile.debts.length > 0 ? (
                <div className="mt-4 border-t border-line pt-4">
                  <p className="text-xs font-semibold text-ink-soft">Deudas detectadas</p>
                  <ul className="mt-2 space-y-2 text-xs text-muted">
                    {profile.debts.map((debt, index) => (
                      <li key={`${debt.name}-${index}`}>
                        <div className="flex justify-between gap-3">
                          <span className="truncate font-medium text-ink-soft">{debt.name}</span>
                          <span className="shrink-0 tabular-nums">
                            {formatMoney(debt.current_balance, currency)}
                          </span>
                        </div>
                        <p className="mt-0.5">
                          {creditorLabels[debt.creditor_type]} · {debt.interest_rate_ea}% EA · cuota{' '}
                          {formatMoney(debt.min_payment, currency)}
                        </p>
                      </li>
                    ))}
                  </ul>
                </div>
              ) : null}

              {profile.accounts.length > 0 ? (
                <div className="mt-4 border-t border-line pt-4">
                  <p className="text-xs font-semibold text-ink-soft">Cuentas detectadas</p>
                  <ul className="mt-2 space-y-1 text-xs text-muted">
                    {profile.accounts.map((account, index) => (
                      <li key={`${account.name}-${index}`} className="flex justify-between gap-3">
                        <span className="truncate">
                          {account.name} · {account.type}
                        </span>
                        <span className="shrink-0 tabular-nums text-ink-soft">
                          {formatMoney(account.balance, currency)}
                        </span>
                      </li>
                    ))}
                  </ul>
                </div>
              ) : null}
            </section>

            <section className="rounded-xl border border-line bg-surface p-5">
              <h2 className="text-base font-semibold tracking-tight text-ink">How it works</h2>
              <ol className="mt-3 space-y-3 text-xs leading-5 text-muted">
                <li>
                  <strong className="font-semibold text-ink-soft">1. Conversa.</strong> Responde con
                  tus cifras reales; si algo queda vago, el asesor te pedirá el número exacto.
                </li>
                <li>
                  <strong className="font-semibold text-ink-soft">2. Revisa.</strong> Al completar
                  ingresos, gastos, deudas y cuentas, recibirás un método recomendado y una tabla
                  editable.
                </li>
                <li>
                  <strong className="font-semibold text-ink-soft">3. Carga.</strong> Al confirmar se
                  crean tus cuentas, categorías de presupuesto y deudas para empezar a controlar tu
                  dinero.
                </li>
              </ol>
              <button
                type="button"
                onClick={startOver}
                disabled={pending || booting}
                className={`${secondaryButtonClass} mt-4 w-full`}
              >
                Start over
              </button>
            </section>
          </aside>
        </div>

        {status === 'ready' && analysis ? (
          <div className="mt-6 space-y-6">
            <section className="rounded-xl border border-line bg-surface p-5 sm:p-6">
              <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                  <p className="text-sm font-medium text-brand">Ready to load</p>
                  <h2 className="mt-1 text-2xl font-semibold tracking-tight text-ink">
                    Recommended method: {strategyLabels[analysis.recommended_method]}
                  </h2>
                  <p className="mt-1 max-w-2xl text-sm leading-6 text-muted">
                    {strategyDescriptions[analysis.recommended_method]}
                  </p>
                </div>
                <Badge tone="brand">{strategyLabels[analysis.recommended_method]}</Badge>
              </div>

              <div className="mt-5 grid gap-5 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,0.8fr)]">
                <div className="space-y-4">
                  <p className="text-sm leading-6 text-ink-soft">{analysis.summary_message}</p>
                  <div className="rounded-lg border border-brand/25 bg-brand-soft/50 px-4 py-3">
                    <p className="text-xs font-medium text-brand">Why this method</p>
                    <p className="mt-1 text-sm leading-6 text-ink-soft">{analysis.method_reason}</p>
                  </div>
                  <div className="rounded-lg border border-accent/25 bg-accent-soft/60 px-4 py-3">
                    <p className="text-xs font-medium text-accent">First action</p>
                    <p className="mt-1 text-sm leading-6 text-ink-soft">{analysis.first_action}</p>
                  </div>
                </div>

                <dl className="grid grid-cols-2 gap-x-6 gap-y-4 rounded-lg bg-paper px-4 py-4 text-sm">
                  <div>
                    <dt className="text-xs text-muted">Monthly income</dt>
                    <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                      {formatMoney(profile.monthly_income, currency)}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted">Fixed expenses</dt>
                    <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                      {formatMoney(metrics?.fixed_expenses ?? '0', currency)}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted">Minimum payments</dt>
                    <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                      {formatMoney(metrics?.minimum_payments ?? '0', currency)}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted">Total debt</dt>
                    <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                      {formatMoney(metrics?.total_debt ?? '0', currency)}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted">Free cash flow</dt>
                    <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                      {formatMoney(metrics?.free_cash_flow ?? '0', currency)}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted">Attack power</dt>
                    <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">
                      {formatMoney(metrics?.attack_power ?? '0', currency)}
                    </dd>
                  </div>
                </dl>
              </div>
            </section>

            <section className="rounded-xl border border-line bg-surface p-5 sm:p-6">
              <div>
                <h2 className="text-lg font-semibold tracking-tight text-ink">Review and edit</h2>
                <p className="mt-1 max-w-2xl text-sm leading-6 text-muted">
                  Everything the advisor understood from your answers. Adjust any figure before
                  loading it into your accounts, budgets and debts.
                </p>
              </div>

              <div className="mt-5 grid gap-5 sm:grid-cols-3">
                <div>
                  <label htmlFor="onb-occupation" className={labelClass}>
                    Occupation
                  </label>
                  <input
                    id="onb-occupation"
                    value={profile.occupation}
                    onChange={(event) =>
                      setProfile((current) => ({ ...current, occupation: event.target.value }))
                    }
                    className={inputClass}
                  />
                </div>
                <div>
                  <label htmlFor="onb-income" className={labelClass}>
                    Monthly income
                  </label>
                  <input
                    id="onb-income"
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
                  <label htmlFor="onb-extra" className={labelClass}>
                    Extraordinary income
                  </label>
                  <input
                    id="onb-extra"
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
                        fixed_expenses: [
                          ...current.fixed_expenses,
                          { name: 'New expense', monthly_limit: '0.00' },
                        ],
                      }))
                    }
                    className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
                  >
                    Add expense
                  </button>
                </div>
                {profile.fixed_expenses.length === 0 ? (
                  <p className="mt-2 text-sm text-muted">No fixed expenses registered.</p>
                ) : (
                  <ul className="mt-3 space-y-2">
                    {profile.fixed_expenses.map((expense, index) => (
                      <li
                        key={`expense-${index}`}
                        className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_9rem_auto]"
                      >
                        <input
                          aria-label={`Expense ${index + 1} name`}
                          value={expense.name}
                          onChange={(event) => updateExpense(index, { name: event.target.value })}
                          className={inputClass}
                        />
                        <input
                          aria-label={`Expense ${index + 1} monthly limit`}
                          type="number"
                          min={0}
                          step="0.01"
                          value={expense.monthly_limit}
                          onChange={(event) =>
                            updateExpense(index, { monthly_limit: event.target.value })
                          }
                          className={inputClass}
                        />
                        <button
                          type="button"
                          onClick={() => removeExpense(index)}
                          aria-label={`Remove ${expense.name}`}
                          className={`${secondaryButtonClass} px-3`}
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
                  <p className="mt-2 text-sm text-muted">No accounts registered.</p>
                ) : (
                  <ul className="mt-3 space-y-2">
                    {profile.accounts.map((account, index) => (
                      <li
                        key={`account-${index}`}
                        className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_8rem_9rem_auto]"
                      >
                        <input
                          aria-label={`Account ${index + 1} name`}
                          value={account.name}
                          onChange={(event) => updateAccount(index, { name: event.target.value })}
                          className={inputClass}
                        />
                        <select
                          aria-label={`Account ${index + 1} type`}
                          value={account.type}
                          onChange={(event) =>
                            updateAccount(index, { type: event.target.value as AccountType })
                          }
                          className={inputClass}
                        >
                          {accountTypes.map((type) => (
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
                            updateAccount(index, { balance: event.target.value })
                          }
                          className={inputClass}
                        />
                        <button
                          type="button"
                          onClick={() => removeAccount(index)}
                          aria-label={`Remove ${account.name}`}
                          className={`${secondaryButtonClass} px-3`}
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
                    onClick={() =>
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
                            emotional_stress_level: 3,
                            keep_after_payoff: true,
                            is_flexible: false,
                          },
                        ],
                      }))
                    }
                    className={`${secondaryButtonClass} px-3 py-1.5 text-xs`}
                  >
                    Add debt
                  </button>
                </div>
                {profile.debts.length === 0 ? (
                  <p className="mt-2 text-sm text-muted">No debts registered.</p>
                ) : (
                  <ul className="mt-3 space-y-3">
                    {profile.debts.map((debt, index) => (
                      <li key={`debt-${index}`} className="rounded-lg border border-line p-3.5">
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                          <div>
                            <label className={helperClass}>Entity or person</label>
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
                                updateDebt(index, {
                                  creditor_type: event.target.value as CreditorType,
                                })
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
                              onChange={(event) =>
                                updateDebt(index, { current_balance: event.target.value })
                              }
                              className={inputClass}
                            />
                          </div>
                          <div>
                            <label className={helperClass}>Interest rate EA (%)</label>
                            <input
                              type="number"
                              min={0}
                              max={100}
                              step="0.01"
                              value={debt.interest_rate_ea}
                              onChange={(event) =>
                                updateDebt(index, { interest_rate_ea: event.target.value })
                              }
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
                              onChange={(event) =>
                                updateDebt(index, { min_payment: event.target.value })
                              }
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

              {commit.isError ? (
                <p role="alert" aria-live="polite" className={`${errorClass} mt-5`}>
                  {getErrorMessage(commit.error)}
                </p>
              ) : null}

              <div className="mt-6 flex flex-wrap items-center gap-3 border-t border-line pt-5">
                <button
                  type="button"
                  onClick={() => commit.mutate()}
                  disabled={commit.isPending}
                  className={primaryButtonClass}
                >
                  {commit.isPending ? 'Loading your profile…' : 'Load profile and start'}
                </button>
                <p className="max-w-xl text-xs leading-5 text-muted">
                  This creates your accounts, budget categories and debts, stores the advisor
                  analysis in your history and unlocks your finance dashboard.
                </p>
              </div>
            </section>
          </div>
        ) : null}
      </main>
    </div>
  )
}
