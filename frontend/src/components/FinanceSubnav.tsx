import { Link } from 'react-router-dom'
import { useI18n } from '../i18n'

export type FinanceSection =
  | 'overview'
  | 'movements'
  | 'accounts'
  | 'budgets'
  | 'debts'
  | 'monthly-check'
  | 'investments'

const tabs: { key: FinanceSection; label: string; to: string }[] = [
  { key: 'overview', label: 'Overview', to: '/finance?section=overview' },
  { key: 'movements', label: 'Movements', to: '/finance?section=movements' },
  { key: 'accounts', label: 'Accounts', to: '/finance?section=accounts' },
  { key: 'budgets', label: 'Budgets', to: '/finance?section=budgets' },
  { key: 'debts', label: 'Debts', to: '/finance?section=debts' },
  { key: 'monthly-check', label: 'Monthly check', to: '/finance?section=monthly-check' },
  { key: 'investments', label: 'Investments', to: '/finance/investments' },
]

export function FinanceSubnav({ active }: { active: FinanceSection }) {
  const { t } = useI18n()

  return (
    <nav
      aria-label={t('Finance')}
      className="no-scrollbar flex gap-1 overflow-x-auto rounded-xl border border-line bg-surface p-1.5"
    >
      {tabs.map((tab) => {
        const isActive = tab.key === active
        return (
          <Link
            key={tab.key}
            to={tab.to}
            aria-current={isActive ? 'page' : undefined}
            className={`shrink-0 whitespace-nowrap rounded-lg px-3 py-2.5 text-sm font-medium transition-colors duration-150 ${
              isActive
                ? 'bg-brand-soft text-brand'
                : 'text-muted hover:bg-paper hover:text-ink'
            }`}
          >
            {t(tab.label)}
          </Link>
        )
      })}
    </nav>
  )
}
