import { Link, Navigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { DashboardAssistant } from '../components/DashboardAssistant'
import { FinanceRecommendations } from '../components/FinanceRecommendations'
import { useI18n } from '../i18n'
import { formatMoney, formatPoints, strategyLabels } from '../lib/format'
import { MODULE_DEFINITIONS, guideStatus, nextPendingGuide } from '../lib/modules'
import type { ModuleKey, User } from '../lib/types'
import {
  cardClass,
  panelClass,
  sectionCopyClass,
  sectionHeadingClass,
  secondaryButtonClass,
} from '../lib/styles'

const quickLinks = [
  {
    to: '/finance',
    title: 'Finance',
    copy: 'Liquidity, flow, budgets and debt snapshot.',
  },
  {
    to: '/simulator',
    title: 'Simulator',
    copy: 'Compare the five payoff methods month by month.',
  },
  {
    to: '/schedule',
    title: 'Schedule',
    copy: 'Build the week and check off today for points.',
  },
  {
    to: '/rewards',
    title: 'Rewards',
    copy: 'Redeem points against your leisure budget.',
  },
  {
    to: '/advisor',
    title: 'AI advisor',
    copy: 'Tell your story and extract your plan.',
  },
] as const

const incomeCycleKeys: Record<string, string> = {
  monthly: 'Monthly',
  biweekly: 'Biweekly',
  weekly: 'Weekly',
}

export function DashboardPage() {
  const { user } = useAuth()
  const { t, locale } = useI18n()

  if (!user) {
    return null
  }

  if (user.role === 'super_admin' && user.needs_onboarding) {
    return <Navigate to="/admin/users" replace />
  }

  const pendingGuide = nextPendingGuide(user)

  if (pendingGuide) {
    return <Navigate to={pendingGuide} replace />
  }

  if (!user.modules?.includes('finance')) {
    return <ModuleDashboard user={user} />
  }

  if (user.needs_onboarding) {
    return <Navigate to="/guia/finanzas" replace />
  }

  const quickModule: Record<string, ModuleKey | undefined> = {
    '/finance': 'finance',
    '/simulator': 'finance',
    '/schedule': 'calendar',
    '/rewards': 'calendar',
    '/advisor': 'finance',
  }
  const visibleQuickLinks = quickLinks.filter((item) => {
    const required = quickModule[item.to]
    return !required || user.modules.includes(required)
  })

  const firstName = user.name.trim().split(/\s+/)[0] || user.name
  const todayLabel = new Intl.DateTimeFormat(locale, {
    weekday: 'long',
    month: 'long',
    day: 'numeric',
  }).format(new Date())
  const rules = [
    {
      label: t('Points by difficulty'),
      value: user.settings.points_by_level.join(' / '),
      hint: t('Points earned for each task level.'),
    },
    {
      label: t('Grace window'),
      value: user.settings.grace_window.enabled
        ? t('Until {time}', { time: user.settings.grace_window.until })
        : t('Off'),
      hint: t('Late check-in allowance for yesterday.'),
    },
    {
      label: t('Streak target'),
      value: t('{days} days at {pct}%+', {
        days: user.settings.streak.days,
        pct: user.settings.streak.min_completion_pct,
      }),
      hint: t('Completion needed to keep the streak alive.'),
    },
    {
      label: t('Streak multiplier'),
      value: `${user.settings.streak.multiplier}x`,
      hint: t('Applied after a completed streak cycle.'),
    },
    {
      label: t('Extra income split'),
      value: t('{debt}% debt / {leisure}% leisure', {
        debt: user.settings.extra_income_rule.debt_pct,
        leisure: user.settings.extra_income_rule.leisure_pct,
      }),
      hint: t('How windfalls are allocated by default.'),
    },
    {
      label: t('Pocket budget'),
      value: formatMoney(user.settings.pocket_budget, user.settings.currency),
      hint: t('Monthly personal spending cap.'),
    },
  ]

  return (
    <div className="space-y-6">
      <header className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-sm font-medium text-brand">{t('Overview')}</p>
          <h1 className="mt-1 text-balance text-2xl font-semibold tracking-tight text-ink sm:text-3xl">
            {t('Good to see you, {name}.', { name: firstName })}
          </h1>
          <p className="mt-2 max-w-2xl text-sm leading-6 text-muted">
            {t(
              'Your money plan and daily discipline in one place. Review the rules behind your points, streaks and cash flow before the next check-in.',
            )}
          </p>
        </div>
        <p className="text-sm capitalize text-muted">{todayLabel}</p>
      </header>

      <DashboardAssistant />

      <FinanceRecommendations />

      <div className="grid gap-4 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,0.7fr)]">
        <section className="rounded-xl bg-hero p-5 text-on-hero shadow-sm sm:p-7">
          <div className="flex flex-wrap items-start justify-between gap-4 sm:gap-6">
            <div className="min-w-0">
              <p className="text-sm text-white/65">{t('Wallet points')}</p>
              <p className="mt-2 text-3xl font-semibold tracking-tight tabular-nums sm:text-4xl">
                {formatPoints(user.wallet_points)}
              </p>
              <p className="mt-2 text-xs text-white/55">{t('Earned from completed check-ins.')}</p>
            </div>

            <div className="rounded-lg bg-white/10 px-4 py-3">
              <p className="text-xs text-white/65">{t('Current streak')}</p>
              <p className="mt-1 text-2xl font-semibold tabular-nums">
                {user.current_streak}
                <span className="ml-1 text-sm font-normal text-white/65">{t('days')}</span>
              </p>
              <p className="mt-1 text-xs text-white/55">
                {t('Best: {days} days', { days: user.longest_streak })}
              </p>
            </div>
          </div>

          <div className="mt-7 flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-white/15 pt-5 text-xs text-white/65">
            <span>{t('Points and streaks update when you check in.')}</span>
            <Link
              to="/settings"
              className="font-medium text-white underline decoration-white/30 underline-offset-4 transition-colors hover:decoration-white focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-white/20"
            >
              {t('Adjust your rules')}
            </Link>
          </div>
        </section>

        <section className={cardClass}>
          <div className="flex items-start justify-between gap-4">
            <div>
              <h2 className={sectionHeadingClass}>{t('Your plan')}</h2>
              <p className="mt-1 text-xs leading-5 text-muted">
                {t('The settings behind every calculation.')}
              </p>
            </div>
            <Link
              to="/settings"
              className="text-sm font-medium text-brand transition-colors hover:text-brand-strong focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
            >
              {t('Edit')}
            </Link>
          </div>

          <dl className="mt-5 space-y-3 text-sm">
            {user.settings.occupation ? (
              <div className="flex items-center justify-between gap-4">
                <dt className="text-muted">{t('Occupation')}</dt>
                <dd className="text-right font-medium text-ink">{user.settings.occupation}</dd>
              </div>
            ) : null}
            <div className="flex items-center justify-between gap-4">
              <dt className="text-muted">{t('Currency')}</dt>
              <dd className="font-medium text-ink">{user.settings.currency}</dd>
            </div>
            <div className="flex items-center justify-between gap-4">
              <dt className="text-muted">{t('Income cycle')}</dt>
              <dd className="font-medium text-ink">
                {t(incomeCycleKeys[user.settings.income_cycle] ?? user.settings.income_cycle)}
              </dd>
            </div>
            <div className="flex items-center justify-between gap-4">
              <dt className="text-muted">{t('Pocket budget')}</dt>
              <dd className="font-medium tabular-nums text-ink">
                {formatMoney(user.settings.pocket_budget, user.settings.currency)}
              </dd>
            </div>
            <div className="flex items-center justify-between gap-4">
              <dt className="text-muted">{t('Debt strategy')}</dt>
              <dd className="font-medium text-ink">{strategyLabels[user.settings.debt_strategy]}</dd>
            </div>
          </dl>
        </section>
      </div>

      <section className="grid gap-3 sm:grid-cols-2 sm:gap-4 xl:grid-cols-5">
        {visibleQuickLinks.map((item) => (
          <Link
            key={item.to}
            to={item.to}
            className="group rounded-xl border border-line bg-surface p-4 transition-colors hover:border-brand/40 hover:bg-brand-soft/30 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15 sm:p-5"
          >
            <p className="text-sm font-semibold text-ink group-hover:text-brand">{t(item.title)}</p>
            <p className="mt-1 text-xs leading-5 text-muted">{t(item.copy)}</p>
          </Link>
        ))}
      </section>

      <section className={panelClass}>
        <div className="flex flex-wrap items-start justify-between gap-3 border-b border-line px-4 py-4 sm:px-6">
          <div className="min-w-0">
            <h2 className={sectionHeadingClass}>{t('Operating rules')}</h2>
            <p className={sectionCopyClass}>{t('A quick read of how VeyraLife runs your plan.')}</p>
          </div>
          <Link to="/settings" className={`${secondaryButtonClass} w-full sm:w-auto`}>
            {t('Review settings')}
          </Link>
        </div>

        <dl className="grid gap-x-8 gap-y-5 px-4 py-4 sm:grid-cols-2 sm:px-6 sm:py-5">
          {rules.map((rule) => (
            <div key={rule.label} className="border-b border-line/70 pb-4">
              <dt className="text-sm font-medium text-ink">{rule.label}</dt>
              <dd className="mt-1 text-sm text-ink-soft">{rule.value}</dd>
              <dd className="mt-1 text-xs leading-5 text-muted">{rule.hint}</dd>
            </div>
          ))}
        </dl>
      </section>
    </div>
  )
}

function ModuleDashboard({ user }: { user: User }) {
  const { t } = useI18n()
  const firstName = user.name.trim().split(/\s+/)[0] || user.name
  const enabled = MODULE_DEFINITIONS.filter((item) => user.modules?.includes(item.key))

  return (
    <div className="space-y-6">
      <header>
        <p className="text-sm font-medium text-brand">{t('Overview')}</p>
        <h1 className="mt-1 text-2xl font-semibold tracking-tight text-ink sm:text-3xl">
          {t('Good to see you, {name}.', { name: firstName })}
        </h1>
        <p className="mt-2 max-w-2xl text-sm leading-6 text-muted">
          {t('Your enabled modules are ready. Open a module or complete its guide to configure it.')}
        </p>
      </header>

      <section className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        {enabled.map((module) => {
          const status = guideStatus(user, module.key)
          const guidePending = status !== 'completed' && status !== 'skipped'

          return (
            <article key={module.key} className={cardClass}>
              <div className="flex items-start justify-between gap-3">
                <div>
                  <p className="text-2xl" aria-hidden="true">{module.icon}</p>
                  <h2 className="mt-2 text-base font-semibold text-ink">{t(module.labelKey)}</h2>
                </div>
                {guidePending ? (
                  <span className="rounded-full bg-brand-soft px-2.5 py-1 text-[11px] font-semibold text-brand">
                    {t('Guide pending')}
                  </span>
                ) : null}
              </div>
              <p className="mt-2 text-sm leading-6 text-muted">{t(module.descriptionKey)}</p>
              <div className="mt-4 flex flex-wrap gap-2">
                <Link to={module.homePath} className={secondaryButtonClass}>
                  {t('Open module')}
                </Link>
                <Link to={module.guidePath} className={secondaryButtonClass}>
                  {t('Open guide')}
                </Link>
              </div>
            </article>
          )
        })}
      </section>
    </div>
  )
}
