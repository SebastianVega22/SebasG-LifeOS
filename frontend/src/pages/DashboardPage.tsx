import { Link } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { cardClass } from '../lib/styles'

export function DashboardPage() {
  const { user } = useAuth()

  if (!user) {
    return null
  }

  const cards = [
    {
      label: 'Wallet points',
      value: user.wallet_points,
      hint: 'Earned from daily check-ins',
      accent: 'text-indigo-300',
    },
    {
      label: 'Current streak',
      value: `${user.current_streak} days`,
      hint: `Best streak: ${user.longest_streak} days`,
      accent: 'text-amber-300',
    },
    {
      label: 'Currency',
      value: user.settings.currency,
      hint: `${user.settings.income_cycle} income cycle`,
      accent: 'text-emerald-300',
    },
    {
      label: 'Debt strategy',
      value: user.settings.debt_strategy,
      hint: 'Used by the projection engine',
      accent: 'text-sky-300',
    },
  ]

  return (
    <div className="space-y-8">
      <section>
        <h1 className="text-2xl font-semibold tracking-tight">
          Welcome back, {user.name.split(' ')[0]}
        </h1>
        <p className="mt-1 text-sm text-slate-400">
          This is the LifeOS shell. The finance engine, weekly calendar and rewards store land in
          the next sprints.
        </p>
      </section>

      <section className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {cards.map((card) => (
          <article key={card.label} className={cardClass}>
            <p className="text-xs font-medium tracking-wide text-slate-500 uppercase">
              {card.label}
            </p>
            <p className={`mt-2 text-2xl font-semibold ${card.accent}`}>{card.value}</p>
            <p className="mt-1 text-xs text-slate-500">{card.hint}</p>
          </article>
        ))}
      </section>

      <section className={cardClass}>
        <div className="flex flex-wrap items-center justify-between gap-4">
          <div>
            <h2 className="text-lg font-semibold">Finish your setup</h2>
            <p className="mt-1 text-sm text-slate-400">
              Currency, income cycle, points, streaks and budget rules are all configurable.
            </p>
          </div>
          <Link
            to="/settings"
            className="rounded-lg bg-indigo-500 px-4 py-2 text-sm font-semibold text-white transition hover:bg-indigo-400"
          >
            Open settings
          </Link>
        </div>
      </section>
    </div>
  )
}
