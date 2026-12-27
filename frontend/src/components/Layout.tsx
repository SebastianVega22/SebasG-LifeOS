import { Link, NavLink, Outlet, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { useI18n } from '../i18n'
import { LanguageSwitcher, ThemeToggle } from './Preferences'

const navigation: {
  to: string
  labelKey: string
  end: boolean
  icon: IconName
  onboardingOnly?: boolean
  module?: 'finance' | 'auto' | 'calendar'
}[] = [
  { to: '/', labelKey: 'Overview', end: true, icon: 'overview' },
  { to: '/finance', labelKey: 'Finance', end: false, icon: 'finance', module: 'finance' },
  { to: '/vehicles', labelKey: 'VeyraLife Auto', end: false, icon: 'vehicles', module: 'auto' },
  { to: '/simulator', labelKey: 'Simulator', end: false, icon: 'simulator', module: 'finance' },
  { to: '/schedule', labelKey: 'Schedule', end: false, icon: 'schedule', module: 'calendar' },
  { to: '/rewards', labelKey: 'Rewards', end: false, icon: 'rewards', module: 'calendar' },
  { to: '/guia', labelKey: 'Guide', end: false, icon: 'advisor', onboardingOnly: true, module: 'finance' },
  { to: '/about', labelKey: 'About', end: false, icon: 'about' },
  { to: '/settings', labelKey: 'Settings', end: false, icon: 'settings' },
]

type IconName =
  | 'overview'
  | 'finance'
  | 'vehicles'
  | 'simulator'
  | 'schedule'
  | 'rewards'
  | 'advisor'
  | 'about'
  | 'settings'
  | 'users'
  | 'logout'

function Icon({ name, className }: { name: IconName; className?: string }) {
  return (
    <svg
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.8"
      strokeLinecap="round"
      strokeLinejoin="round"
      className={className}
      aria-hidden="true"
    >
      {name === 'overview' && (
        <>
          <rect x="3" y="3" width="7" height="7" rx="1.5" />
          <rect x="14" y="3" width="7" height="7" rx="1.5" />
          <rect x="3" y="14" width="7" height="7" rx="1.5" />
          <rect x="14" y="14" width="7" height="7" rx="1.5" />
        </>
      )}
      {name === 'finance' && (
        <>
          <path d="M3 7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" />
          <path d="M3 10h18" />
          <path d="M7 15h4" />
        </>
      )}
      {name === 'vehicles' && (
        <>
          <path d="M5 17h14v-5l-1.8-4.2A2 2 0 0 0 15.4 6H8.6a2 2 0 0 0-1.8 1.8L5 12z" />
          <path d="M5 12h14" />
          <circle cx="7.5" cy="17" r="1.5" />
          <circle cx="16.5" cy="17" r="1.5" />
        </>
      )}
      {name === 'simulator' && (
        <>
          <path d="M4 19V5" />
          <path d="M4 19h16" />
          <path d="M8 15l3-4 3 2 4-6" />
        </>
      )}
      {name === 'schedule' && (
        <>
          <rect x="3" y="5" width="18" height="16" rx="2" />
          <path d="M3 10h18" />
          <path d="M8 3v4" />
          <path d="M16 3v4" />
          <path d="M8 15l2 2 4-4" />
        </>
      )}
      {name === 'rewards' && (
        <>
          <path d="M12 3l2.6 5.6L20 9.5l-4 4 1 5.5-5-2.8-5 2.8 1-5.5-4-4 5.4-0.9z" />
        </>
      )}
      {name === 'advisor' && (
        <>
          <path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8z" />
          <path d="M18.5 15l.8 2 2 .8-2 .8-.8 2-.8-2-2-.8 2-.8z" />
        </>
      )}
      {name === 'about' && (
        <>
          <circle cx="12" cy="12" r="9" />
          <path d="M12 11v5" />
          <path d="M12 8h.01" />
        </>
      )}
      {name === 'settings' && (
        <>
          <path d="M4 7h9" />
          <path d="M17 7h3" />
          <circle cx="15" cy="7" r="2" />
          <path d="M4 17h3" />
          <path d="M11 17h9" />
          <circle cx="9" cy="17" r="2" />
        </>
      )}
      {name === 'users' && (
        <>
          <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
          <circle cx="9" cy="7" r="4" />
          <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
          <path d="M16 3.13a4 4 0 0 1 0 7.75" />
        </>
      )}
      {name === 'logout' && (
        <>
          <path d="M9 4H5a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h4" />
          <path d="M14 8l4 4-4 4" />
          <path d="M18 12H9" />
        </>
      )}
    </svg>
  )
}

function initials(name: string | undefined): string {
  if (!name) return 'L'

  return name
    .split(' ')
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase())
    .join('')
}

export function Layout() {
  const { user, logout } = useAuth()
  const { t } = useI18n()
  const navigate = useNavigate()
  const navItems = [
    ...navigation.filter((item) => {
      if (item.onboardingOnly && !user?.needs_onboarding) return false
      if (!item.module) return true
      return user?.role === 'super_admin' || Boolean(user?.modules?.includes(item.module))
    }),
    ...(user?.role === 'super_admin'
      ? [{ to: '/admin/users', labelKey: 'Users', end: false, icon: 'users' as const }]
      : []),
  ]

  async function handleLogout() {
    await logout()
    navigate('/login', { replace: true })
  }

  return (
    <div className="min-h-screen bg-paper lg:grid lg:grid-cols-[16rem_minmax(0,1fr)]">
      <a
        href="#main"
        className="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-surface focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-brand focus:shadow-lg"
      >
        {t('Skip to content')}
      </a>

      <aside className="hidden border-r border-line bg-surface lg:sticky lg:top-0 lg:flex lg:h-screen lg:flex-col">
        <div className="px-5 py-6">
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

        <nav aria-label={t('Primary')} className="px-3">
          <p className="px-3 pb-2 text-xs font-medium text-muted">{t('Workspace')}</p>
          <div className="space-y-1">
            {navItems.map((item) => (
              <NavLink
                key={item.to}
                to={item.to}
                end={item.end}
                className={({ isActive }) =>
                  `flex items-center gap-2.5 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors duration-150 ${
                    isActive
                      ? 'bg-brand-soft text-brand'
                      : 'text-muted hover:bg-paper hover:text-ink'
                  }`
                }
              >
                <Icon name={item.icon} className="h-4 w-4" />
                {t(item.labelKey)}
              </NavLink>
            ))}
          </div>
        </nav>

        <div className="mt-auto space-y-3 border-t border-line p-4">
          <div className="flex items-center gap-2">
            <ThemeToggle />
            <LanguageSwitcher className="flex-1" />
          </div>

          <div className="rounded-lg bg-paper p-3">
            <div className="flex items-center justify-between gap-2 text-xs text-muted">
              <span>{t('Points')}</span>
              <span>{t('Streak')}</span>
            </div>
            <div className="mt-1 flex items-center justify-between gap-2">
              <span className="text-lg font-semibold tabular-nums text-ink">
                {user?.wallet_points ?? 0}
              </span>
              <span className="text-lg font-semibold tabular-nums text-ink">
                {user?.current_streak ?? 0}
                <span className="ml-1 text-xs font-normal text-muted">{t('days')}</span>
              </span>
            </div>
          </div>

          <div className="flex items-center gap-3">
            <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand-soft text-xs font-semibold text-brand">
              {initials(user?.name)}
            </span>
            <div className="min-w-0">
              <p className="truncate text-sm font-medium text-ink">{user?.name}</p>
              <p className="truncate text-xs text-muted">{user?.email}</p>
            </div>
          </div>

          <button
            type="button"
            onClick={handleLogout}
            className="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-muted transition-colors duration-150 hover:bg-paper hover:text-ink focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
          >
            <Icon name="logout" className="h-4 w-4" />
            {t('Sign out')}
          </button>
        </div>
      </aside>

      <div className="flex min-h-screen min-w-0 flex-col">
        <header className="sticky top-0 z-20 border-b border-line bg-paper/95 pt-[env(safe-area-inset-top)] backdrop-blur lg:hidden">
          <div className="flex items-center justify-between gap-2 px-4 py-2.5">
            <Link
              to="/"
              className="flex w-fit items-center gap-2.5 rounded-lg focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15"
            >
              <img src="/logo-mark.png" alt="VeyraLife" className="flex h-9 w-9 items-center justify-center rounded-lg object-cover" />
              <span className="hidden text-sm font-semibold tracking-tight text-ink sm:inline">
                VeyraLife
              </span>
            </Link>

            <div className="flex items-center gap-2">
              <LanguageSwitcher />
              <ThemeToggle />
              <button
                type="button"
                onClick={handleLogout}
                aria-label={t('Sign out')}
                className="flex h-11 w-11 items-center justify-center rounded-lg border border-line bg-surface text-muted transition-colors hover:text-ink focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15 sm:h-9 sm:w-9"
              >
                <Icon name="logout" className="h-4 w-4" />
              </button>
            </div>
          </div>

          <nav
            aria-label={t('Primary')}
            className="no-scrollbar flex gap-1 overflow-x-auto px-3 pb-2"
          >
            {navItems.map((item) => (
              <NavLink
                key={item.to}
                to={item.to}
                end={item.end}
                className={({ isActive }) =>
                  `flex shrink-0 items-center gap-2 whitespace-nowrap rounded-lg px-3 py-2.5 text-sm font-medium transition-colors duration-150 ${
                    isActive
                      ? 'bg-brand-soft text-brand'
                      : 'text-muted hover:bg-surface hover:text-ink'
                  }`
                }
              >
                <Icon name={item.icon} className="h-4 w-4" />
                {t(item.labelKey)}
              </NavLink>
            ))}
          </nav>
        </header>

        <main
          id="main"
          className="mx-auto w-full max-w-6xl flex-1 px-4 py-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] sm:px-6 sm:py-6 lg:px-10 lg:py-10"
        >
          <Outlet />
        </main>
      </div>
    </div>
  )
}
