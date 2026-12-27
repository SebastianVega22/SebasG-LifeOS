import { useMutation } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { Link, Navigate, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { AuthShell } from '../components/AuthShell'
import { useI18n } from '../i18n'
import { getErrorMessage } from '../lib/api'
import { MODULE_DEFINITIONS, nextPendingGuide } from '../lib/modules'
import { errorClass, helperClass, inputClass, labelClass, primaryButtonClass } from '../lib/styles'
import type { ModuleKey } from '../lib/types'

export function RegisterPage() {
  const { user, register } = useAuth()
  const { t } = useI18n()
  const navigate = useNavigate()
  const [name, setName] = useState('')
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [passwordConfirmation, setPasswordConfirmation] = useState('')
  const [acceptedTerms, setAcceptedTerms] = useState(false)
  const [termsError, setTermsError] = useState(false)
  const [selectedModules, setSelectedModules] = useState<ModuleKey[]>([])
  const [modulesError, setModulesError] = useState(false)

  const mutation = useMutation({
    mutationFn: register,
    onSuccess: (created) => {
      const next = nextPendingGuide(created)
      navigate(
        next ?? (created.needs_onboarding && created.modules.includes('finance') ? '/guia/finanzas' : '/'),
        { replace: true },
      )
    },
  })

  if (user) {
    return <Navigate to={user.needs_onboarding ? '/guia' : '/'} replace />
  }

  function toggleModule(key: ModuleKey) {
    setSelectedModules((current) =>
      current.includes(key) ? current.filter((item) => item !== key) : [...current, key],
    )
    setModulesError(false)
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (selectedModules.length === 0) {
      setModulesError(true)
      return
    }
    if (!acceptedTerms) {
      setTermsError(true)
      return
    }
    setTermsError(false)
    setModulesError(false)
    mutation.mutate({
      name,
      email,
      password,
      password_confirmation: passwordConfirmation,
      accept_terms: true,
      modules: selectedModules,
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

        <div className="space-y-2">
          <p className={labelClass}>{t('What interests you?')}</p>
          <p className={helperClass}>
            {t('Choose one or more modules. The guides will open in the order you select them.')}
          </p>
          <div className="grid gap-2">
            {MODULE_DEFINITIONS.map((module) => {
              const selectedIndex = selectedModules.indexOf(module.key)
              const selected = selectedIndex >= 0

              return (
                <label
                  key={module.key}
                  className={`flex cursor-pointer items-start gap-3 rounded-lg border p-3 text-sm transition-colors ${
                    selected
                      ? 'border-brand bg-brand-soft/50 text-ink'
                      : 'border-line bg-surface text-ink-soft hover:border-brand/40'
                  }`}
                >
                  <input
                    id={`module-${module.key}`}
                    type="checkbox"
                    checked={selected}
                    onChange={() => toggleModule(module.key)}
                    className="mt-1 h-4 w-4 shrink-0 rounded border-line-strong accent-brand"
                  />
                  <span className="min-w-0 flex-1">
                    <span className="flex items-center justify-between gap-2 font-semibold text-ink">
                      <span>
                        {module.icon} {t(module.labelKey)}
                      </span>
                      {selected ? (
                        <span className="rounded-full bg-brand px-2 py-0.5 text-[11px] font-semibold text-brand-contrast">
                          {selectedIndex + 1}
                        </span>
                      ) : null}
                    </span>
                    <span className="mt-0.5 block text-xs leading-5 text-muted">
                      {t(module.descriptionKey)}
                    </span>
                  </span>
                </label>
              )
            })}
          </div>
          {modulesError ? (
            <p role="alert" className={errorClass}>
              {t('Select at least one module to continue.')}
            </p>
          ) : null}
        </div>

        <div className="space-y-2">
          <label className="flex items-start gap-3 text-sm leading-6 text-ink-soft">
            <input
              id="accept_terms"
              name="accept_terms"
              type="checkbox"
              aria-required="true"
              aria-invalid={termsError}
              aria-describedby={termsError ? 'accept-terms-error' : undefined}
              checked={acceptedTerms}
              onChange={(event) => {
                setAcceptedTerms(event.target.checked)
                if (event.target.checked) setTermsError(false)
              }}
              className="mt-1 h-4 w-4 shrink-0 rounded border-line-strong accent-brand"
            />
            <span>
              {t('I have read and accept the')}{' '}
              <a
                href="/terminos"
                target="_blank"
                rel="noopener noreferrer"
                className="font-medium text-brand hover:underline"
              >
                {t('Terms and Conditions')}
              </a>{' '}
              {t('and authorize the processing of my personal data in accordance with the')}{' '}
              <a
                href="/privacidad"
                target="_blank"
                rel="noopener noreferrer"
                className="font-medium text-brand hover:underline"
              >
                {t('Privacy Policy')}
              </a>
              .
            </span>
          </label>
          {termsError ? (
            <p id="accept-terms-error" role="alert" className={errorClass}>
              {t('Accept terms and privacy policy to create your account.')}
            </p>
          ) : null}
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
