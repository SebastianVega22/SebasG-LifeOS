import { useMutation } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { Link, Navigate, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { AuthShell } from '../components/AuthShell'
import { getErrorMessage } from '../lib/api'
import { errorClass, inputClass, labelClass, primaryButtonClass } from '../lib/styles'

export function LoginPage() {
  const { user, login } = useAuth()
  const navigate = useNavigate()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [remember, setRemember] = useState(false)

  const mutation = useMutation({
    mutationFn: login,
    onSuccess: (logged) =>
      navigate(logged.needs_onboarding ? '/onboarding' : '/', { replace: true }),
  })

  if (user) {
    return <Navigate to={user.needs_onboarding ? '/onboarding' : '/'} replace />
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    mutation.mutate({ email, password, remember })
  }

  return (
    <AuthShell
      title="Welcome back"
      subtitle="Sign in to keep your finances and streaks moving."
      footer={
        <>
          No account yet?{' '}
          <Link
            to="/register"
            className="font-medium text-brand transition-colors hover:text-brand-strong focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
          >
            Create one
          </Link>
        </>
      }
    >
      <form onSubmit={handleSubmit} className="space-y-4">
        <div>
          <label htmlFor="email" className={labelClass}>
            Email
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
            Password
          </label>
          <input
            id="password"
            name="password"
            type="password"
            autoComplete="current-password"
            required
            value={password}
            onChange={(event) => setPassword(event.target.value)}
            className={inputClass}
            placeholder="Enter your password"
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
          <span>Keep me signed in</span>
        </label>

        {mutation.isError && (
          <p role="alert" aria-live="polite" className={errorClass}>
            {getErrorMessage(mutation.error)}
          </p>
        )}

        <button type="submit" disabled={mutation.isPending} className={`${primaryButtonClass} w-full`}>
          {mutation.isPending ? 'Signing in...' : 'Sign in'}
        </button>
      </form>
    </AuthShell>
  )
}
