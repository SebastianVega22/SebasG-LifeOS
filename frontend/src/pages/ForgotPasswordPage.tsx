import { useMutation } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { AuthShell } from '../components/AuthShell'
import { useI18n } from '../i18n'
import { api, ensureCsrfCookie, getErrorMessage } from '../lib/api'
import { errorClass, inputClass, labelClass, primaryButtonClass } from '../lib/styles'

export function ForgotPasswordPage() {
  const { t } = useI18n()
  const [email, setEmail] = useState('')
  const [sent, setSent] = useState(false)

  const mutation = useMutation({
    mutationFn: async (payload: { email: string }) => {
      await ensureCsrfCookie()
      await api.post('/auth/forgot-password', payload)
    },
    onSuccess: () => setSent(true),
  })

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    mutation.mutate({ email })
  }

  return (
    <AuthShell
      title={t('Recover your password')}
      subtitle={t('Enter your email and we will send you a reset link if an account exists.')}
      footer={
        <Link
          to="/login"
          className="font-medium text-brand transition-colors hover:text-brand-strong focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
        >
          {t('Back to sign in')}
        </Link>
      }
    >
      {sent ? (
        <div className="space-y-4">
          <p role="status" className="rounded-lg border border-line bg-paper p-4 text-sm text-ink-soft">
            {t('If the email is registered, you will receive a password reset link shortly.')}
          </p>
          <Link to="/login" className={`${primaryButtonClass} w-full`}>
            {t('Back to sign in')}
          </Link>
        </div>
      ) : (
        <form onSubmit={handleSubmit} className="space-y-4">
          <div>
            <label htmlFor="forgot-email" className={labelClass}>
              {t('Email')}
            </label>
            <input
              id="forgot-email"
              name="email"
              type="email"
              autoComplete="email"
              spellCheck={false}
              required
              value={email}
              onChange={(event) => setEmail(event.target.value)}
              className={inputClass}
              placeholder="you@example.com"
            />
          </div>

          {mutation.isError && (
            <p role="alert" aria-live="polite" className={errorClass}>
              {getErrorMessage(mutation.error)}
            </p>
          )}

          <button
            type="submit"
            disabled={mutation.isPending}
            className={`${primaryButtonClass} w-full`}
          >
            {mutation.isPending ? t('Sending...') : t('Send reset link')}
          </button>
        </form>
      )}
    </AuthShell>
  )
}
