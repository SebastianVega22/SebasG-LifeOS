import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { useI18n } from '../i18n'

export function LegalLayout({ title, updated, children }: { title: string; updated: string; children: ReactNode }) {
  const { t } = useI18n()

  return (
    <div className="min-h-screen bg-paper">
      <header className="border-b border-line bg-surface">
        <div className="mx-auto flex max-w-4xl flex-wrap items-center justify-between gap-3 px-4 py-4 sm:px-6">
          <Link to="/" className="flex items-center gap-3 rounded-lg">
            <img
              src="/logo-mark.png"
              alt="VeyraLife"
              className="h-9 w-9 rounded-lg object-cover"
            />
            <span>
              <span className="block text-sm font-semibold tracking-tight text-ink">VeyraLife</span>
              <span className="block text-xs text-muted">{t('Legal')}</span>
            </span>
          </Link>
          <div className="flex flex-wrap items-center gap-4 text-xs font-medium text-muted">
            <a href="/privacidad" className="hover:text-ink hover:underline">
              {t('Privacy Policy')}
            </a>
            <a href="/terminos" className="hover:text-ink hover:underline">
              {t('Terms and Conditions')}
            </a>
            <Link to="/" className="text-brand hover:underline">
              {t('Back to VeyraLife')}
            </Link>
          </div>
        </div>
      </header>

      <main className="mx-auto max-w-4xl px-4 py-8 sm:px-6 lg:py-12">
        <article className="rounded-2xl border border-line bg-surface p-5 shadow-sm sm:p-8 lg:p-10">
          <p className="text-xs font-medium uppercase tracking-wide text-brand">
            Última actualización: {updated} · Versión 1.0
          </p>
          <h1 className="mt-2 text-balance text-2xl font-semibold tracking-tight text-ink sm:text-3xl">
            {title}
          </h1>
          <div className="legal-copy mt-8 space-y-8 text-sm leading-7 text-ink-soft">{children}</div>
        </article>
      </main>
    </div>
  )
}
