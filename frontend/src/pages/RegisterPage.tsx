import { useMutation } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { Link, Navigate, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { AuthShell } from '../components/AuthShell'
import { useI18n } from '../i18n'
import { getErrorMessage } from '../lib/api'
import { errorClass, helperClass, inputClass, labelClass, primaryButtonClass } from '../lib/styles'

export function RegisterPage() {
  const { user, register } = useAuth()
  const { t } = useI18n()
  const navigate = useNavigate()
  const [name, setName] = useState('')
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [passwordConfirmation, setPasswordConfirmation] = useState('')

  const mutation = useMutation({
    mutationFn: register,
    onSuccess: (created) =>
      navigate(created.needs_onboarding ? '/guia' : '/', { replace: true }),
  })

  if (user) {
    return <Navigate to={user.needs_onboarding ? '/guia' : '/'} replace />
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    mutation.mutate({
      name,
      email,
      password,
      password_confirmation: passwordConfirmation,
    })
  }

  return (
    <AuthShell
      title={t('Create your account')}
      subtitle={t('Set up your VeyraLife in under a minute.')}
      footer={
        <>
          {t('Already have an account?')}{' '}
          <Link
            to="/login"
            className="font-medium text-brand transition-colors hover:text-brand-strong focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
          >
            {t('Sign in')}
          </Link>
        </>
      }
    >
      <form onSubmit={handleSubmit} className="space-y-4">
        <div>
          <label htmlFor="name" className={labelClass}>
            {t('Name')}
          </label>
          <input
            id="name"
            name="name"
            type="text"
            autoComplete="name"
            required
            value={name}
            onChange={(event) => setName(event.target.value)}
            className={inputClass}
            placeholder="Ada Lovelace"
          />
        </div>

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
          <label htmlFor="password" className={labelClass}>
            {t('Password')}
          </label>
          <input
            id="password"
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
          <label htmlFor="password_confirmation" className={labelClass}>
            {t('Confirm password')}
          </label>
          <input
            id="password_confirmation"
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

        <button type="submit" disabled={mutation.isPending} className={`${primaryButtonClass} w-full`}>
          {mutation.isPending ? t('Creating account...') : t('Create account')}
        </button>
      </form>
    </AuthShell>
  )
}
