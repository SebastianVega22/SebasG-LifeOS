export type IncomeCycle = 'monthly' | 'biweekly' | 'weekly'

export type DebtStrategy =
  | 'snowball'
  | 'avalanche'
  | 'tsunami'
  | 'cash_flow_index'
  | 'consolidation'

export type CreditorType = 'bank' | 'neobank' | 'cooperative' | 'family' | 'informal'

export type DebtStatus = 'active' | 'paid_off' | 'closed'

export type BudgetType = 'fixed_expense' | 'variable_expense' | 'leisure_rewards'

export type AccountType = 'checking' | 'savings' | 'cash'

export interface DebtEngineSettings {
  consolidation_threshold_ea: number
  consolidation_rate_ea: number
  max_projection_months: number
}

export type Language = 'en' | 'es' | 'pt'

export interface UserSettings {
  language: Language
  currency: string
  income_cycle: IncomeCycle
  paydays: number[]
  debt_strategy: DebtStrategy
  occupation: string
  pocket_budget: number
  extra_income_rule: {
    debt_pct: number
    leisure_pct: number
  }
  debt_engine: DebtEngineSettings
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

export type UserRole = 'user' | 'super_admin'

export interface User {
  id: number
  name: string
  email: string
  role: UserRole
  is_active: boolean
  wallet_points: number
  current_streak: number
  longest_streak: number
  needs_onboarding: boolean
  settings: UserSettings
}

export interface FinancialAccount {
  id: number
  name: string
  type: AccountType
  balance: string
  is_active: boolean
}

export interface BudgetStatus {
  id: number
  name: string
  type: BudgetType
  monthly_limit: string
  spent: string
  remaining: string
  used_pct: number
  alert_pct: number
  is_over_alert: boolean
}

export interface Debt {
  id: number
  name: string
  creditor_type: CreditorType
  is_credit_card: boolean
  credit_limit: string | null
  initial_balance: string
  current_balance: string
  interest_rate_ea: string
  min_payment: string
  due_day: number | null
  emotional_stress_level: number
  is_flexible: boolean
  keep_after_payoff: boolean
  priority_order: number
  status: DebtStatus
  projection_rank?: number | null
}

export interface FinanceSummary {
  currency: string
  liquidity: string
  monthly_income: string
  extraordinary_income: string
  fixed_expenses: string
  minimum_payments: string
  free_cash_flow: string
  pocket_budget: string
  attack_power: string
  leisure_available: string
  credit_available: string
  credit_cards: number
  strategy: DebtStrategy
  debt: {
    count: number
    total_balance: string
    highest_rate: string | null
  }
  budgets: BudgetStatus[]
  accounts: FinancialAccount[]
}

export interface ProjectionOrderItem {
  id: number | null
  name: string
  balance: string
  interest_rate_ea: string
  min_payment: string
  emotional_stress_level: number
  is_informal: boolean
  is_consolidated: boolean
  cash_flow_index: number | null
}

export interface ProjectionTimelinePoint {
  month: number
  total_balance: string
  interest: string
  paid: string
  freed_minimums: string
  attack_pool: string
}

export interface ProjectionDebt {
  id: number | null
  name: string
  payoff_month: number | null
  interest_paid: string
  total_paid: string
}

export interface DebtProjection {
  strategy: DebtStrategy
  attack_power: string
  order: ProjectionOrderItem[]
  months: number | null
  paid_off: boolean
  total_interest: string
  total_paid: string
  remaining_balance: string
  timeline: ProjectionTimelinePoint[]
  debts: ProjectionDebt[]
}

export interface DebtsResponse {
  strategy: DebtStrategy
  attack_power: string
  total_balance: string
  debts: Debt[]
}

export interface Transaction {
  id: number
  type: 'income' | 'expense' | 'debt_payment'
  amount: string
  transaction_date: string
  description: string
  is_extraordinary: boolean
  installments?: number
  account_id: number | null
  category_id: number | null
  debt_id: number | null
  account?: { id: number; name: string } | null
  category?: { id: number; name: string } | null
  debt?: { id: number; name: string } | null
}

export interface Pillar {
  id: number
  name: string
  color_hex: string
  icon: string
  weekly_target_minutes: number
}

export interface ScheduleBlock {
  id: number
  pillar_id: number
  title: string
  day_of_week: number
  start_time: string
  end_time: string
  difficulty_level: number
  custom_points: number | null
  is_frog: boolean
  is_active: boolean
  pillar: { id: number; name: string; color_hex: string; icon: string } | null
}

export interface DailyTask {
  id: number
  title: string
  start_time: string | null
  end_time: string | null
  difficulty_level: number
  points_value: number
  status: 'pending' | 'completed'
  completed_at: string | null
  is_frog: boolean
  pillar: { id: number; name: string; color_hex: string; icon: string } | null
}

export interface DailySchedule {
  date: string
  tasks: DailyTask[]
  completed: number
  total: number
  completion_pct: number
  points_earned: number
  streak: {
    current: number
    longest: number
    target_days: number
    multiplier: number
    is_active: boolean
  }
  grace_window: {
    enabled: boolean
    until: string
  }
  can_check_in: boolean
  wallet_points?: number
  current_streak?: number
  longest_streak?: number
}

export interface RewardItem {
  id: number
  title: string
  description: string | null
  tier: 'small' | 'medium' | 'major'
  points_cost: number
  financial_cost: string
  can_redeem: boolean
  missing: 'points' | 'budget' | null
}

export interface RewardsCatalog {
  wallet_points: number
  leisure_available: string
  currency: string
  rewards: RewardItem[]
}

export interface AiProfileDebt {
  name: string
  creditor_type: CreditorType
  is_credit_card?: boolean
  credit_limit?: string | null
  current_balance: string
  interest_rate_ea: string
  min_payment: string
  emotional_stress_level: number
  keep_after_payoff: boolean
  is_flexible: boolean
}

export interface PaymentAccount {
  id: number
  name: string
  type: AccountType
  balance: string
}

export interface PaymentCard {
  id: number
  name: string
  balance: string
  credit_limit: string | null
  available_credit: string | null
  interest_rate_ea: string
  min_payment: string
}

export interface PaymentMethods {
  accounts: PaymentAccount[]
  cards: PaymentCard[]
}

export interface RecurringTemplate {
  id: number
  name: string
  type: 'expense' | 'debt_payment'
  amount: string
  category_id: number | null
  category_name: string | null
  day_of_month: number | null
  paycheck: number | null
  payment_method: 'account' | 'credit_card'
  account_id: number | null
  account_name: string | null
  card_id: number | null
  card_name: string | null
  debt_id: number | null
  debt_name: string | null
  installments: number
  is_active: boolean
  is_paid?: boolean
  paid_at?: string | null
  paid_amount?: string | null
  paid_transaction_id?: number | null
}

export interface InstallmentPlanItem {
  id: number
  description: string
  debt_id: number
  card_name: string | null
  total_amount: string
  installments_count: number
  installment_amount: string
  next_amount: string
  remaining_installments: number
  remaining_amount: string
  paid_count: number
  started_month: string
  paid_this_month: boolean
}

export interface MonthlyCheck {
  month: string
  income_cycle: IncomeCycle
  paydays: number[]
  templates: RecurringTemplate[]
  installment_plans: InstallmentPlanItem[]
}

export interface AiProfileExpense {
  name: string
  monthly_limit: string
  type?: string
}

export interface AiProfileAccount {
  name: string
  type: AccountType
  balance: string
}

export interface AiProfile {
  occupation: string
  monthly_income: string
  extraordinary_income: string
  income_cycle?: IncomeCycle
  payday_first?: number
  payday_second?: number
  fixed_expenses: AiProfileExpense[]
  accounts: AiProfileAccount[]
  debts: AiProfileDebt[]
}

export interface ChatMessage {
  role: 'assistant' | 'user'
  content: string
}

export interface OnboardingChatResponse {
  reply: string
  status: 'collecting' | 'ready'
  profile: AiProfile
  missing: string[]
  metrics: AiMetrics
  analysis: AiAnalysis | null
}

export interface AiMetrics {
  fixed_expenses: string
  minimum_payments: string
  total_debt: string
  free_cash_flow: string
  pocket_budget: string
  attack_power: string
}

export interface AiAnalysis {
  id: number
  summary_message: string
  recommended_method: DebtStrategy
  method_label: string
  method_reason: string
  first_action: string
  is_applied: boolean
  created_at: string | null
  profile: AiProfile
  metrics: AiMetrics
}
