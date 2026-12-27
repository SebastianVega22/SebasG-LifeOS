import { useMutation } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { Link, Navigate, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { AuthShell } from '../components/AuthShell'
import { useI18n } from '../i18n'
import { getErrorMessage } from '../lib/api'
import { nextPendingGuide } from '../lib/modules'
import { errorClass, inputClass, labelClass, primaryButtonClass } from '../lib/styles'

export function LoginPage() {
  const { user, login } = useAuth()
  const { t } = useI18n()
  const navigate = useNavigate()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [remember, setRemember] = useState(false)

  const mutation = useMutation({
    mutationFn: login,
    onSuccess: (logged) => {
      const next = nextPendingGuide(logged)
      const fallback =
        logged.role === 'super_admin' && logged.needs_onboarding
          ? '/admin/users'
          : logged.needs_onboarding && logged.modules.includes('finance')
            ? '/guia/finanzas'
            : '/'
      navigate(next ?? fallback, { replace: true })
    },
  })

  if (user) {
    return <Navigate to={nextPendingGuide(user) ?? '/'} replace />
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    mutation.mutate({ email, password, remember })
  }

  return (
    <AuthShell
      title={t('Welcome back')}
      subtitle={t('Sign in to keep your finances and streaks moving.')}
      footer={
        <>
          {t('No account yet?')}{' '}
          <Link
            to="/register"
            className="font-medium text-brand transition-colors hover:text-brand-strong focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
          >
            {t('Create one')}
          </Link>
        </>
      }
    >
      <form onSubmit={handleSubmit} className="space-y-4">
        <div>
          <label htmlFor="email" className={labelClass}>
            {t('Email')}
          </label>
          <input
            id="email"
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

        <div>
          <div className="flex items-center justify-between gap-2">
            <label htmlFor="password" className={labelClass}>
              {t('Password')}
            </label>
            <Link
              to="/forgot-password"
              className="text-xs font-medium text-brand transition-colors hover:text-brand-strong hover:underline"
            >
              {t('Forgot password?')}
            </Link>
          </div>
          <input
            id="password"
            name="password"
            type="password"
            autoComplete="current-password"
            required
            value={password}
            onChange={(event) => setPassword(event.target.value)}
            className={inputClass}
            placeholder={t('Enter your password')}
          />
        </div>

        <label className="flex w-fit items-center gap-2.5 text-sm text-ink-soft">
          <input
            id="remember"
            name="remember"
            type="checkbox"
            checked={remember}
            onChange={(event) => setRemember(event.target.checked)}
            className="h-4 w-4 rounded border-line-strong accent-brand"
          />
          <span>{t('Keep me signed in')}</span>
        </label>

        {mutation.isError && (
          <p role="alert" aria-live="polite" className={errorClass}>
            {getErrorMessage(mutation.error)}
          </p>
        )}

        <button type="submit" disabled={mutation.isPending} className={`${primaryButtonClass} w-full`}>
          {mutation.isPending ? t('Signing in...') : t('Sign in')}
        </button>
      </form>
    </AuthShell>
  )
}
