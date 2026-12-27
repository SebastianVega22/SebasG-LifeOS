import type { ModuleKey, User } from './types'

export interface ModuleDefinition {
  key: ModuleKey
  labelKey: string
  descriptionKey: string
  guidePath: string
  homePath: string
  icon: string
}

export const MODULE_DEFINITIONS: ModuleDefinition[] = [
  {
    key: 'finance',
    labelKey: 'Finance',
    descriptionKey: 'Organize accounts, budgets, debts, investments and monthly payments.',
    guidePath: '/guia/finanzas',
    homePath: '/finance',
    icon: '💳',
  },
  {
    key: 'auto',
    labelKey: 'VeyraLife Auto',
    descriptionKey: 'Track fuel, maintenance, legal documents, tires and vehicle alerts.',
    guidePath: '/guia/auto',
    homePath: '/vehicles',
    icon: '🚗',
  },
  {
    key: 'calendar',
    labelKey: 'Calendar',
    descriptionKey: 'Plan your ideal week, habits, daily check-ins and rewards.',
    guidePath: '/guia/calendario',
    homePath: '/schedule',
    icon: '📅',
  },
]

export function moduleDefinition(key: ModuleKey): ModuleDefinition {
  return MODULE_DEFINITIONS.find((item) => item.key === key) ?? MODULE_DEFINITIONS[0]
}

export function hasModuleAccess(user: Pick<User, 'role' | 'modules'> | null | undefined, module: ModuleKey): boolean {
  if (!user) return false
  if (user.role === 'super_admin') return true
  return Array.isArray(user.modules) && user.modules.includes(module)
}

export function nextPendingGuide(user: Pick<User, 'modules' | 'guides'> | null | undefined): string | null {
  if (!user || !Array.isArray(user.modules)) return null

  for (const module of user.modules) {
    const status = user.guides?.[module] ?? 'pending'
    if (status !== 'completed' && status !== 'skipped') {
      return moduleDefinition(module).guidePath
    }
  }

  return null
}

export function guideStatus(user: Pick<User, 'guides'> | null | undefined, module: ModuleKey): string {
  return user?.guides?.[module] ?? 'pending'
}
