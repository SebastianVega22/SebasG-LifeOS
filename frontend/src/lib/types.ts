export type IncomeCycle = 'monthly' | 'biweekly' | 'weekly'
export type DebtStrategy = 'snowball' | 'avalanche'

export interface UserSettings {
  currency: string
  income_cycle: IncomeCycle
  debt_strategy: DebtStrategy
  pocket_budget: number
  extra_income_rule: {
    debt_pct: number
    leisure_pct: number
  }
  points_by_level: number[]
  grace_window: {
    enabled: boolean
    until: string
  }
  streak: {
    days: number
    min_completion_pct: number
    multiplier: number
  }
}

export interface User {
  id: number
  name: string
  email: string
  wallet_points: number
  current_streak: number
  longest_streak: number
  settings: UserSettings
}
