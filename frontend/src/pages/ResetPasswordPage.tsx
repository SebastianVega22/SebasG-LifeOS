import { useMutation } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { AuthShell } from '../components/AuthShell'
import { useI18n } from '../i18n'
import { api, ensureCsrfCookie, getErrorMessage } from '../lib/api'
import { errorClass, helperClass, inputClass, labelClass, primaryButtonClass } from '../lib/styles'

export function ResetPasswordPage() {
  const { t } = useI18n()
  const [searchParams] = useSearchParams()
  const token = searchParams.get('token') ?? ''
  const [email, setEmail] = useState(searchParams.get('email') ?? '')
  const [password, setPassword] = useState('')
  const [passwordConfirmation, setPasswordConfirmation] = useState('')
  const [done, setDone] = useState(false)

  const mutation = useMutation({
    mutationFn: async (payload: {
      token: string
      email: string
      password: string
      password_confirmation: string
    }) => {
      await ensureCsrfCookie()
      await api.post('/auth/reset-password', payload)
    },
    onSuccess: () => setDone(true),
  })

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    mutation.mutate({
      token,
      email,
      password,
      password_confirmation: passwordConfirmation,
    })
  }

  return (
    <AuthShell
      title={t('Reset your password')}
      subtitle={t('Choose a new password for your account.')}
      footer={
        <Link
          to="/login"
          className="font-medium text-brand transition-colors hover:text-brand-strong focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
        >
          {t('Back to sign in')}
        </Link>
      }
    >
      {!token ? (
        <p role="alert" className={errorClass}>
          {t('Invalid or missing reset link.')}
        </p>
      ) : done ? (
        <div className="space-y-4">
          <p role="status" className="rounded-lg border border-line bg-paper p-4 text-sm text-ink-soft">
            {t('Your password was updated. You can now sign in with your new password.')}
          </p>
          <Link to="/login" className={`${primaryButtonClass} w-full`}>
            {t('Back to sign in')}
          </Link>
        </div>
      ) : (
        <form onSubmit={handleSubmit} className="space-y-4">
          <div>
            <label htmlFor="reset-email" className={labelClass}>
              {t('Email')}
            </label>
            <input
              id="reset-email"
              name="email"
              type="email"
              autoComplete="email"
              required
              value={email}
              onChange={(event) => setEmail(event.target.value)}
              className={inputClass}
              placeholder="you@example.com"
            />
          </div>

          <div>
            <label htmlFor="reset-password" className={labelClass}>
              {t('New password')}
            </label>
            <input
              id="reset-password"
              name="password"
              type="password"
              autoComplete="new-password"
              required
              minLength={8}
              value={password}
              onChange={(event) => setPassword(event.target.value)}
              className={inputClass}
              placeholder={t('At least 8 characters')}
            />
            <p className={helperClass}>{t('Use at least 8 characters.')}</p>
          </div>

          <div>
            <label htmlFor="reset-password-confirmation" className={labelClass}>
              {t('Confirm password')}
            </label>
            <input
              id="reset-password-confirmation"
              name="password_confirmation"
              type="password"
              autoComplete="new-password"
              required
              minLength={8}
              value={passwordConfirmation}
              onChange={(event) => setPasswordConfirmation(event.target.value)}
              className={inputClass}
              placeholder={t('Repeat your password')}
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
            {mutation.isPending ? t('Updating...') : t('Update password')}
          </button>
        </form>
      )}
    </AuthShell>
  )
}
