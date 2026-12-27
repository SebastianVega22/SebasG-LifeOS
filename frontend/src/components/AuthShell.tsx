import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { useI18n } from '../i18n'
import { LanguageSwitcher, ThemeToggle } from './Preferences'

interface AuthShellProps {
  title: string
  subtitle: string
  children: ReactNode
  footer: ReactNode
}

const principleKeys = [
  'Every value is configurable to your reality.',
  'Your cash flow and daily habits share one plan.',
  'Rewards stay honest against your real budget.',
]

export function AuthShell({ title, subtitle, children, footer }: AuthShellProps) {
  const { t } = useI18n()

  return (
    <main className="relative min-h-screen bg-paper lg:grid lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]">
      <div className="absolute right-3 top-3 z-10 flex items-center gap-2 sm:right-4 sm:top-4">
        <LanguageSwitcher />
        <ThemeToggle />
      </div>

      <section className="relative hidden overflow-hidden bg-hero px-10 py-12 text-on-hero lg:flex lg:flex-col">
        <div
          className="pointer-events-none absolute inset-0 opacity-[0.08]"
          aria-hidden="true"
          style={{
            backgroundImage: 'radial-gradient(circle at 1px 1px, #ffffff 1px, transparent 0)',
            backgroundSize: '24px 24px',
          }}
        />

        <Link
          to="/"
          className="relative flex w-fit items-center gap-3 rounded-lg focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-white/20"
        >
          <img src="/logo-mark.png" alt="VeyraLife" className="flex h-10 w-10 items-center justify-center rounded-lg object-cover" />
          <span>
            <span className="block text-sm font-semibold tracking-tight">VeyraLife</span>
            <span className="block text-xs text-white/60">{t('Finance and discipline')}</span>
          </span>
        </Link>

        <div className="relative my-auto max-w-md py-12">
          <p className="text-sm font-medium text-white/65">
            {t('A calmer operating system for adult life')}
          </p>
          <p className="mt-4 text-balance text-4xl font-semibold leading-tight tracking-tight">
            {t('Money clarity and daily discipline, in one place.')}
          </p>
          <p className="mt-5 text-sm leading-6 text-white/75">
            {t('Set your rules once. VeyraLife keeps your cash flow, streaks and rewards aligned with them.')}
          </p>

          <ul className="mt-10 space-y-4 border-t border-white/15 pt-8 text-sm leading-6 text-white/80">
            {principleKeys.map((key) => (
              <li key={key} className="flex gap-3">
                <span className="mt-2.5 h-1.5 w-1.5 shrink-0 rounded-full bg-white/60" aria-hidden="true" />
                <span>{t(key)}</span>
              </li>
            ))}
          </ul>
        </div>

        <p className="relative text-xs text-white/45">
          {t('Private by design. Your data stays in your workspace.')}
        </p>
      </section>

      <section className="flex min-h-screen items-center justify-center px-4 py-10 pt-20 sm:px-8 lg:pt-10">
        <div className="w-full max-w-md">
          <div className="mb-8 lg:hidden">
            <Link
              to="/"
              className="flex w-fit items-center gap-3 rounded-lg focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
            >
              <img src="/logo-mark.png" alt="VeyraLife" className="flex h-9 w-9 items-center justify-center rounded-lg object-cover" />
              <span>
                <span className="block text-sm font-semibold tracking-tight text-ink">VeyraLife</span>
                <span className="block text-xs text-muted">{t('Finance and discipline')}</span>
              </span>
            </Link>
          </div>

          <header>
            <h1 className="text-balance text-2xl font-semibold tracking-tight text-ink sm:text-3xl">
              {title}
            </h1>
            <p className="mt-2 text-sm leading-6 text-muted">{subtitle}</p>
          </header>

          <div className="mt-8 rounded-xl border border-line bg-surface p-4 shadow-sm sm:p-6">
            {children}
          </div>

          <div className="mt-6 text-sm text-muted">{footer}</div>

          <div className="mt-6 flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line pt-4 text-xs text-muted">
            <span>{t('Legal')}:</span>
            <a
              href="/terminos"
              target="_blank"
              rel="noopener noreferrer"
              className="font-medium text-muted hover:text-ink hover:underline"
            >
              {t('Terms and Conditions')}
            </a>
            <a
              href="/privacidad"
              target="_blank"
              rel="noopener noreferrer"
              className="font-medium text-muted hover:text-ink hover:underline"
            >
              {t('Privacy Policy')}
            </a>
          </div>
        </div>
      </section>
    </main>
  )
}
