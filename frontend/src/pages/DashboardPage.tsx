import { Link, Navigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { strategyLabels } from '../lib/format'
import {
  cardClass,
  panelClass,
  sectionCopyClass,
  sectionHeadingClass,
  secondaryButtonClass,
} from '../lib/styles'

function capitalize(value: string): string {
  return value.charAt(0).toUpperCase() + value.slice(1)
}

function formatPoints(value: number): string {
  return new Intl.NumberFormat('en-US').format(value)
}

function formatCurrency(value: number, currency: string): string {
  try {
    return new Intl.NumberFormat('en-US', {
      style: 'currency',
      currency,
      maximumFractionDigits: 2,
    }).format(value)
  } catch {
    return `${currency} ${value.toFixed(2)}`
  }
}

const todayLabel = new Intl.DateTimeFormat('en-US', {
  weekday: 'long',
  month: 'long',
  day: 'numeric',
}).format(new Date())

export function DashboardPage() {
  const { user } = useAuth()

  if (!user) {
    return null
  }

  if (user.needs_onboarding) {
    return <Navigate to="/onboarding" replace />
  }

  const firstName = user.name.trim().split(/\s+/)[0] || user.name
  const rules = [
    {
      label: 'Points by difficulty',
      value: user.settings.points_by_level.join(' / '),
      hint: 'Points earned for each task level.',
    },
    {
      label: 'Grace window',
      value: user.settings.grace_window.enabled
        ? `Until ${user.settings.grace_window.until}`
        : 'Off',
      hint: 'Late check-in allowance for yesterday.',
    },
    {
      label: 'Streak target',
      value: `${user.settings.streak.days} days at ${user.settings.streak.min_completion_pct}%+`,
      hint: 'Completion needed to keep the streak alive.',
    },
    {
      label: 'Streak multiplier',
      value: `${user.settings.streak.multiplier}x`,
      hint: 'Applied after a completed streak cycle.',
    },
    {
      label: 'Extra income split',
      value: `${user.settings.extra_income_rule.debt_pct}% debt / ${user.settings.extra_income_rule.leisure_pct}% leisure`,
      hint: 'How windfalls are allocated by default.',
    },
    {
      label: 'Pocket budget',
      value: formatCurrency(user.settings.pocket_budget, user.settings.currency),
      hint: 'Monthly personal spending cap.',
    },
  ]

  return (
    <div className="space-y-6">
      <header className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-sm font-medium text-brand">Overview</p>
          <h1 className="mt-1 text-balance text-3xl font-semibold tracking-tight text-ink">
            Good to see you, {firstName}.
          </h1>
          <p className="mt-2 max-w-2xl text-sm leading-6 text-muted">
            Your money plan and daily discipline in one place. Review the rules behind your points,
            streaks and cash flow before the next check-in.
          </p>
        </div>
        <p className="text-sm text-muted">{todayLabel}</p>
      </header>

      <div className="grid gap-4 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,0.7fr)]">
        <section className="rounded-xl bg-brand p-6 text-white sm:p-7">
          <div className="flex flex-wrap items-start justify-between gap-6">
            <div>
              <p className="text-sm text-white/65">Wallet points</p>
              <p className="mt-2 text-4xl font-semibold tracking-tight tabular-nums">
                {formatPoints(user.wallet_points)}
              </p>
              <p className="mt-2 text-xs text-white/55">Earned from completed check-ins.</p>
            </div>

            <div className="rounded-lg bg-white/10 px-4 py-3">
              <p className="text-xs text-white/65">Current streak</p>
              <p className="mt-1 text-2xl font-semibold tabular-nums">
                {user.current_streak}
                <span className="ml-1 text-sm font-normal text-white/65">days</span>
              </p>
              <p className="mt-1 text-xs text-white/55">Best: {user.longest_streak} days</p>
            </div>
          </div>

          <div className="mt-7 flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-white/15 pt-5 text-xs text-white/65">
            <span>Points and streaks update when you check in.</span>
            <Link
              to="/settings"
              className="font-medium text-white underline decoration-white/30 underline-offset-4 transition-colors hover:decoration-white focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-white/20"
            >
              Adjust your rules
            </Link>
          </div>
        </section>

        <section className={cardClass}>
          <div className="flex items-start justify-between gap-4">
            <div>
              <h2 className={sectionHeadingClass}>Your plan</h2>
              <p className="mt-1 text-xs leading-5 text-muted">The settings behind every calculation.</p>
            </div>
            <Link
              to="/settings"
              className="text-sm font-medium text-brand transition-colors hover:text-brand-strong focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
            >
              Edit
            </Link>
          </div>

          <dl className="mt-5 space-y-3 text-sm">
            {user.settings.occupation ? (
              <div className="flex items-center justify-between gap-4">
                <dt className="text-muted">Occupation</dt>
                <dd className="text-right font-medium text-ink">{user.settings.occupation}</dd>
              </div>
            ) : null}
            <div className="flex items-center justify-between gap-4">
              <dt className="text-muted">Currency</dt>
              <dd className="font-medium text-ink">{user.settings.currency}</dd>
            </div>
            <div className="flex items-center justify-between gap-4">
              <dt className="text-muted">Income cycle</dt>
              <dd className="font-medium text-ink">{capitalize(user.settings.income_cycle)}</dd>
            </div>
            <div className="flex items-center justify-between gap-4">
              <dt className="text-muted">Pocket budget</dt>
              <dd className="font-medium tabular-nums text-ink">
                {formatCurrency(user.settings.pocket_budget, user.settings.currency)}
              </dd>
            </div>
            <div className="flex items-center justify-between gap-4">
              <dt className="text-muted">Debt strategy</dt>
              <dd className="font-medium text-ink">{strategyLabels[user.settings.debt_strategy]}</dd>
            </div>
          </dl>
        </section>
      </div>

      <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        {[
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
        ].map((item) => (
          <Link
            key={item.to}
            to={item.to}
            className="group rounded-xl border border-line bg-surface p-5 transition-colors hover:border-brand/40 hover:bg-brand-soft/30 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
          >
            <p className="text-sm font-semibold text-ink group-hover:text-brand">{item.title}</p>
            <p className="mt-1 text-xs leading-5 text-muted">{item.copy}</p>
          </Link>
        ))}
      </section>

      <section className={panelClass}>
        <div className="flex flex-wrap items-start justify-between gap-4 border-b border-line px-5 py-4 sm:px-6">
          <div>
            <h2 className={sectionHeadingClass}>Operating rules</h2>
            <p className={sectionCopyClass}>A quick read of how LifeOS runs your plan.</p>
          </div>
          <Link to="/settings" className={secondaryButtonClass}>
            Review settings
          </Link>
        </div>

        <dl className="grid gap-x-8 gap-y-5 px-5 py-5 sm:grid-cols-2 sm:px-6">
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
