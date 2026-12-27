import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useRef, useState, type FormEvent, type KeyboardEvent } from 'react'
import { Link } from 'react-router-dom'
import { useI18n } from '../i18n'
import { api, getErrorMessage } from '../lib/api'
import { errorClass, inputClass, primaryButtonClass, secondaryButtonClass } from '../lib/styles'
import { VoiceDictation } from './VoiceDictation'

interface AssistantAction {
  type: string
  ok: boolean
  summary?: string
  error?: string
}

interface AssistantMessage {
  id: number
  role: 'user' | 'assistant'
  content: string
  actions: AssistantAction[]
  created_at: string | null
}

interface AssistantResponse {
  reply: string
  actions: AssistantAction[]
  applied: number
  errors: number
}

const suggestions = [
  'How are my finances this month?',
  'Register an expense of 50000 in transport',
  'Pay the water bill',
  'Update my main account balance',
]

interface PaymentMethods {
  accounts: { id: number; name: string }[]
  cards: unknown[]
}

async function fetchHistory(): Promise<AssistantMessage[]> {
  const response = await api.get<{ data: AssistantMessage[] }>('/ai/assistant/history')
  return response.data.data
}

async function fetchPaymentMethods(): Promise<PaymentMethods> {
  const response = await api.get<{ data: PaymentMethods }>('/finance/payment-methods')
  return response.data.data
}

async function sendMessage(message: string, language: string): Promise<AssistantResponse> {
  const response = await api.post<{ data: AssistantResponse }>('/ai/assistant', {
    message,
    language,
  })
  return response.data.data
}

export function DashboardAssistant() {
  const { t, language } = useI18n()
  const queryClient = useQueryClient()
  const [input, setInput] = useState('')
  const [error, setError] = useState<string | null>(null)
  const scrollRef = useRef<HTMLDivElement | null>(null)

  const historyQuery = useQuery({
    queryKey: ['ai', 'assistant', 'history'],
    queryFn: fetchHistory,
  })

  const methodsQuery = useQuery({
    queryKey: ['finance', 'payment-methods'],
    queryFn: fetchPaymentMethods,
  })

  const mutation = useMutation({
    mutationFn: (message: string) => sendMessage(message, language),
    onSuccess: () => {
      setInput('')
      setError(null)
      queryClient.invalidateQueries({ queryKey: ['ai', 'assistant', 'history'] })
      queryClient.invalidateQueries({ queryKey: ['finance'] })
      queryClient.invalidateQueries({ queryKey: ['me'] })
      queryClient.invalidateQueries({ queryKey: ['settings'] })
      queryClient.invalidateQueries({ queryKey: ['rewards'] })
      queryClient.invalidateQueries({ queryKey: ['schedule'] })
    },
    onError: (requestError) => setError(getErrorMessage(requestError)),
  })

  const messages = historyQuery.data ?? []
  const pendingText = mutation.isPending ? mutation.variables : null
  const hasAccounts = (methodsQuery.data?.accounts.length ?? 0) > 0

  useEffect(() => {
    if (scrollRef.current) {
      scrollRef.current.scrollTop = scrollRef.current.scrollHeight
    }
  }, [messages.length, pendingText])

  function submit(text: string) {
    const trimmed = text.trim()
    if (trimmed.length < 2 || mutation.isPending) return
    setError(null)
    mutation.mutate(trimmed)
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    submit(input)
  }

  function handleKeyDown(event: KeyboardEvent<HTMLTextAreaElement>) {
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault()
      submit(input)
    }
  }

  return (
    <section id="assistant" className="min-w-0 rounded-xl border border-line bg-surface">
      <div className="flex flex-col gap-3 border-b border-line px-4 py-4 sm:flex-row sm:items-start sm:justify-between sm:px-6">
        <div className="min-w-0">
          <h2 className="text-base font-semibold tracking-tight text-ink sm:text-lg">
            {t('AI assistant')}
          </h2>
          <p className="mt-1 max-w-3xl text-sm leading-6 text-muted">
            {t(
              'Your assistant can register expenses and income, pay recurring bills and installments, and update accounts, budgets, debts and settings. It remembers relevant past conversations.',
            )}
          </p>
        </div>
        <Link
          to="/finance?section=accounts"
          className={`${secondaryButtonClass} w-full px-3 py-1.5 text-xs sm:w-auto`}
        >
          {t('Register accounts')}
        </Link>
      </div>

      <div className="px-4 py-4 sm:px-6 sm:py-5">
        {!methodsQuery.isLoading && !hasAccounts ? (
          <div className="mb-3 flex flex-col gap-2 rounded-lg border border-accent/25 bg-accent-soft/60 px-3.5 py-3 text-sm leading-6 text-ink-soft sm:flex-row sm:items-center sm:justify-between">
            <span>
              {t(
                'You need at least one account before registering movements. Add or register your accounts first.',
              )}
            </span>
            <Link
              to="/finance?section=accounts"
              className={`${secondaryButtonClass} w-full px-3 py-1.5 text-xs sm:w-auto`}
            >
              {t('Register accounts')}
            </Link>
          </div>
        ) : null}

        <div
          ref={scrollRef}
          className="max-h-[26rem] space-y-3 overflow-y-auto rounded-lg bg-paper/60 p-3 sm:p-4"
        >
          {historyQuery.isLoading ? (
            <p className="text-sm text-muted">{t('Loading conversation…')}</p>
          ) : messages.length === 0 && pendingText === null ? (
            <div className="space-y-3">
              <p className="text-sm leading-6 text-muted">
                {t(
                  'Your assistant can register expenses and income, pay recurring bills and installments, and update accounts, budgets, debts and settings. It remembers relevant past conversations.',
                )}
              </p>
              <div className="flex flex-wrap gap-2">
                {suggestions.map((key) => (
                  <button
                    key={key}
                    type="button"
                    onClick={() => submit(t(key))}
                    className="rounded-full border border-line bg-surface px-3 py-2 text-left text-xs text-ink-soft transition-colors hover:border-brand/40 hover:text-brand"
                  >
                    {t(key)}
                  </button>
                ))}
              </div>
            </div>
          ) : (
            messages.map((message) => (
              <div
                key={message.id}
                className={`flex ${message.role === 'user' ? 'justify-end' : 'justify-start'}`}
              >
                <div
                  className={`max-w-[92%] rounded-xl px-3 py-2 text-sm leading-6 sm:max-w-[85%] ${
                    message.role === 'user'
                      ? 'whitespace-pre-line break-words rounded-br-md bg-brand text-brand-contrast'
                      : 'rounded-bl-md border border-line bg-paper text-ink-soft'
                  }`}
                >
                  <p className="whitespace-pre-line break-words">{message.content}</p>
                  {message.role === 'assistant' && message.actions?.length ? (
                    <ul className="mt-2 space-y-1 border-t border-line/70 pt-2">
                      {message.actions.map((action, index) => (
                        <li
                          key={`${message.id}-${index}`}
                          className={`flex items-start gap-1.5 text-xs leading-5 ${
                            action.ok ? 'text-success' : 'text-danger'
                          }`}
                        >
                          <span aria-hidden="true" className="shrink-0 font-semibold">
                            {action.ok ? '✓' : '!'}
                          </span>
                          <span className="break-words">{action.ok ? action.summary : action.error}</span>
                        </li>
                      ))}
                    </ul>
                  ) : null}
                </div>
              </div>
            ))
          )}

          {pendingText !== null ? (
            <>
              <div className="flex justify-end">
                <div className="max-w-[92%] whitespace-pre-line break-words rounded-xl rounded-br-md bg-brand px-3 py-2 text-sm leading-6 text-brand-contrast sm:max-w-[85%]">
                  {pendingText}
                </div>
              </div>
              <div className="flex justify-start">
                <div className="rounded-xl rounded-bl-md border border-line bg-paper px-3 py-2 text-sm text-muted">
                  {t('Thinking…')}
                </div>
              </div>
            </>
          ) : null}
        </div>

        {error ? (
          <p role="alert" aria-live="polite" className={`${errorClass} mt-3`}>
            {error}
          </p>
        ) : null}

        <form onSubmit={handleSubmit} className="mt-3 space-y-2">
          <label htmlFor="dashboard-ai-input" className="sr-only">
            {t('Ask the assistant…')}
          </label>
          <textarea
            id="dashboard-ai-input"
            rows={2}
            value={input}
            onChange={(event) => setInput(event.target.value)}
            onKeyDown={handleKeyDown}
            className={`${inputClass} resize-y`}
            placeholder={t('Ask me to register a payment or update a value…')}
          />
          <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <div className="flex flex-wrap items-center gap-2">
              <p className="text-[11px] leading-4 text-muted">
                {t('Enter to send · Shift+Enter for a new line.')}
              </p>
              <VoiceDictation
                onTranscript={(transcript) => setInput((current) => `${current}${current ? ' ' : ''}${transcript}`)}
              />
            </div>
            <button
              type="submit"
              disabled={mutation.isPending || input.trim().length < 2}
              className={`${primaryButtonClass} w-full sm:w-auto`}
            >
              {mutation.isPending ? t('Thinking…') : t('Send')}
            </button>
          </div>
        </form>
      </div>
    </section>
  )
}
