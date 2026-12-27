import { Link } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { useI18n } from '../i18n'
import { primaryButtonClass, secondaryButtonClass } from '../lib/styles'

interface GuideLink {
  label: string
  to: string
}

interface ModuleCard {
  key: string
  title: string
  description: string
  to: string
  links?: GuideLink[]
  privateOnly?: boolean
}

const financeLinks: GuideLink[] = [
  { label: 'Overview', to: '/finance?section=overview' },
  { label: 'Movements', to: '/finance?section=movements' },
  { label: 'Accounts', to: '/finance?section=accounts' },
  { label: 'Budgets', to: '/finance?section=budgets' },
  { label: 'Debts', to: '/finance?section=debts' },
  { label: 'Monthly check', to: '/finance?section=monthly-check' },
  { label: 'Investments', to: '/finance/investments' },
]

const vehicleLinks: GuideLink[] = [
  { label: 'Overview', to: '/vehicles?section=overview' },
  { label: 'Fuel logs', to: '/vehicles?section=fuel' },
  { label: 'Maintenance', to: '/vehicles?section=maintenance' },
  { label: 'Plan & traffic light', to: '/vehicles?section=rules' },
  { label: 'Legal vault', to: '/vehicles?section=documents' },
  { label: 'Tires', to: '/vehicles?section=tires' },
  { label: 'Specs & references', to: '/vehicles?section=specs' },
  { label: 'Before traveling', to: '/vehicles?section=checklist' },
]

const scheduleLinks: GuideLink[] = [
  { label: 'Today', to: '/schedule?section=today' },
  { label: 'Week template', to: '/schedule?section=week-template' },
  { label: 'Pillars', to: '/schedule?section=pillars' },
  { label: 'Rewards', to: '/rewards' },
]

const guideLinks = [
  { module: 'finance', label: 'Open Finance guide', to: '/guia/finanzas' },
  { module: 'auto', label: 'Open Auto guide', to: '/guia/auto' },
  { module: 'calendar', label: 'Open Calendar guide', to: '/guia/calendario' },
] as const

const modules: ModuleCard[] = [
  {
    key: 'overview',
    title: 'Overview',
    description:
      'See your liquidity, monthly cash flow, debt and live recommendations. Talk to the AI assistant to record movements, pay obligations and update your data with real registered accounts and cards.',
    to: '/',
  },
  {
    key: 'finance',
    title: 'Finance',
    description:
      'Organize your day-to-day money: accounts, movements, budgets, debts, monthly check and investments.',
    to: '/finance',
    links: financeLinks,
  },
  {
    key: 'vehicles',
    title: 'VeyraLife Auto',
    description:
      'Track fuel, maintenance, legal documents, tires and vehicle alerts.',
    to: '/vehicles',
    links: vehicleLinks,
  },
  {
    key: 'simulator',
    title: 'Simulator',
    description:
      'Compare the five debt payoff methods and project how long it takes to become debt-free.',
    to: '/simulator',
  },
  {
    key: 'schedule',
    title: 'Calendar',
    description:
      'Plan your ideal week, habits, daily check-ins and rewards.',
    to: '/schedule',
    links: scheduleLinks,
  },
  {
    key: 'rewards',
    title: 'Rewards',
    description:
      'Turn your points into rewards from the catalog, validated against your level and pocket budget.',
    to: '/rewards',
  },
  {
    key: 'settings',
    title: 'Settings',
    description:
      'Change your currency, income cycle, paydays, debt strategy, pocket budget, language and theme.',
    to: '/settings',
  },
  {
    key: 'guide',
    title: 'Guide',
    description:
      'Initial onboarding in six steps. It captures your income, expenses, debts, accounts and monthly payments with AI help. Once your profile is loaded, the Guide locks automatically to protect your data.',
    to: '/guia',
  },
  {
    key: 'admin',
    title: 'Users',
    description:
      'Super admin only: create users, change roles, activate or deactivate accounts and reset passwords.',
    to: '/admin/users',
    privateOnly: true,
  },
]

export function AboutPage() {
  const { user } = useAuth()
  const { t } = useI18n()

  const visibleModules = modules.filter((item) => {
    if (item.privateOnly && user?.role !== 'super_admin') return false
    const required: Record<string, string | undefined> = {
      finance: 'finance',
      vehicles: 'auto',
      simulator: 'finance',
      schedule: 'calendar',
      rewards: 'calendar',
    }
    const module = required[item.key]
    if (!module) return true
    return user?.role === 'super_admin' || Boolean(user?.modules?.includes(module as never))
  })

  const visibleGuides = guideLinks.filter((item) => {
    if (user?.role === 'super_admin') return true
    return Boolean(user?.modules?.includes(item.module))
  })

  return (
    <div className="space-y-6">
      <header className="flex flex-col gap-4 rounded-xl border border-line bg-surface p-5 sm:p-6">
        <div className="max-w-3xl">
          <p className="text-sm font-medium text-brand">{t('About VeyraLife')}</p>
          <h1 className="mt-1 text-balance text-2xl font-semibold tracking-tight text-ink sm:text-3xl">
            {t('Your guide to every module in VeyraLife.')}
          </h1>
          <p className="mt-2 text-sm leading-6 text-muted">
            {t(
              'VeyraLife brings your finances, debt strategy, daily routine and rewards into one place. Here is what each module does and where to start.',
            )}
          </p>
        </div>
      </header>

      <section className="rounded-xl border border-line bg-surface p-5 sm:p-6">
        <h2 className="text-lg font-semibold tracking-tight text-ink">{t('Start here')}</h2>
        <ol className="mt-4 grid gap-3 sm:grid-cols-2">
          {[
            '1. Complete the initial Guide to load your accounts, expenses, debts and monthly payments.',
            '2. Review your accounts, movements and budgets in Finance.',
            '3. Check your recommendations and ask the AI assistant in Overview.',
            '4. Keep your routine in Schedule and redeem your points in Rewards.',
          ].map((step) => (
            <li
              key={step}
              className="rounded-lg border border-line bg-paper/60 px-4 py-3 text-sm leading-6 text-ink-soft"
            >
              {t(step)}
            </li>
          ))}
        </ol>
      </section>

      <section className="rounded-xl border border-line bg-surface p-5 sm:p-6">
        <h2 className="text-lg font-semibold tracking-tight text-ink">{t('Guides')}</h2>
        <p className="mt-1 text-sm leading-6 text-muted">
          {t('Complete each module guide in the order you selected it. You can reopen it later as a reference.')}
        </p>
        <div className="mt-4 flex flex-wrap gap-2">
          {visibleGuides.map((item) => (
            <Link key={item.to} to={item.to} className={secondaryButtonClass}>
              {t(item.label)}
            </Link>
          ))}
        </div>
      </section>

      <section>
        <div className="mb-3 flex flex-wrap items-end justify-between gap-2">
          <div>
            <h2 className="text-lg font-semibold tracking-tight text-ink">{t('Modules')}</h2>
            <p className="mt-1 text-sm leading-6 text-muted">
              {t('Open any card to jump straight to that part of VeyraLife.')}
            </p>
          </div>
        </div>

        <div className="grid gap-4 md:grid-cols-2">
          {visibleModules.map((item) => {
            const isGuide = item.key === 'guide'
            const guideLocked = isGuide && !user?.needs_onboarding

            return (
              <article
                key={item.key}
                className="flex min-w-0 flex-col rounded-xl border border-line bg-surface p-5"
              >
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <h3 className="text-base font-semibold tracking-tight text-ink">{t(item.title)}</h3>
                  {isGuide ? (
                    <span
                      className={`rounded-full px-2.5 py-1 text-[11px] font-semibold ${
                        guideLocked
                          ? 'bg-paper text-muted'
                          : 'bg-brand-soft text-brand'
                      }`}
                    >
                      {guideLocked ? t('Locked') : t('Onboarding only')}
                    </span>
                  ) : null}
                </div>

                <p className="mt-2 flex-1 text-sm leading-6 text-muted">{t(item.description)}</p>

                {item.links ? (
                  <div className="mt-4 flex flex-wrap gap-1.5">
                    {item.links.map((link) => (
                      <Link
                        key={link.to}
                        to={link.to}
                        className="rounded-full border border-line bg-paper px-2.5 py-1 text-xs text-ink-soft transition-colors hover:border-brand/40 hover:text-brand"
                      >
                        {t(link.label)}
                      </Link>
                    ))}
                  </div>
                ) : null}

                <div className="mt-5">
                  {isGuide && guideLocked ? (
                    <p className="text-xs leading-5 text-muted">
                      {t('The Guide is locked because your financial profile is already loaded. Use this section as your reference for the other modules.')}
                    </p>
                  ) : (
                    <Link
                      to={item.to}
                      className={
                        item.key === 'overview' ? primaryButtonClass : secondaryButtonClass
                      }
                    >
                      {isGuide ? t('Open Guide') : t('Open module')}
                    </Link>
                  )}
                </div>
              </article>
            )
          })}
        </div>
      </section>
    </div>
  )
}
