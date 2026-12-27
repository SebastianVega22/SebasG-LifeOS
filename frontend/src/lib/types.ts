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

export type VolumeUnit = 'gal' | 'l'

export interface VehicleSettings {
  default_volume_unit: VolumeUnit
  near_km_pct: number
  near_days: number
  consumption_anomaly_pct: number
  fuel_types: string[]
  fuel_grades: string[]
  maintenance_types: string[]
  maintenance_categories: string[]
  document_types: string[]
  document_warning_days: number[]
  odometer_reminder_days: number
  tire_rotation_km: number
  tire_actions: string[]
  expense_categories: string[]
  checklist_oil_km: number
  checklist_items: string[]
}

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
  vehicle?: VehicleSettings
}

export type UserRole = 'user' | 'super_admin'

export type ModuleKey = 'finance' | 'auto' | 'calendar'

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
  modules: ModuleKey[]
  guides: Record<string, string>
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

export interface Vehicle {
  id: number
  catalog_model_id: number | null
  brand: string
  model: string
  year: number
  plate: string
  plate_last_digit: string
  vin: string | null
  engine_number: string | null
  engine_displacement: string | null
  fuel_type: string
  tank_capacity: string | null
  volume_unit: VolumeUnit
  current_odometer: string
  city_pico_placa: string | null
  pico_placa_city_id: number | null
}

export interface PicoPlacaCity {
  id: number
  name: string
  slug: string
  department: string | null
  timezone: string
  digits_by_weekday: Record<string, number[]>
  active_hours: { start: string; end: string }
  source_url: string | null
  verified_at: string | null
  notes: string | null
}

export interface PicoPlacaStatus {
  configured: boolean
  city: { id: number; name: string; slug: string; department: string | null; timezone: string } | null
  date: string
  weekday?: number
  last_digit?: number
  restricted_digits_today?: number[]
  hours?: { start: string; end: string }
  is_holiday?: boolean
  restricted: boolean
  currently_restricted: boolean
  within_hours?: boolean
  message: string
  next_restriction: { date: string; weekday: number; start: string; end: string } | null
  source_url: string | null
  verified_at: string | null
  disclaimer?: string
}

export interface FuelSegment {
  from_date: string
  to_date: string
  from_odometer: string
  to_odometer: string
  distance: string
  volume: string
  efficiency: string
  cost: string
  cost_per_km: string
}

export interface FuelMetrics {
  volume_unit: VolumeUnit
  efficiency_unit: string
  efficiency: string | null
  cost_per_km: string | null
  monthly_km: string | null
  total_distance: string
  total_volume: string
  total_cost: string
  pending_volume: string
  segments: FuelSegment[]
}

export interface FuelLog {
  id: number
  vehicle_id: number
  date: string
  odometer: string
  volume: string
  unit_price: string
  total_cost: string
  is_full_tank: boolean
  station: string | null
  fuel_grade: string | null
  source: string
}

export interface TelegramIntegrationStatus {
  configured: boolean
  linked: boolean
  linked_at: string | null
  bot_username: string | null
  webhook_path: string
}

export interface TelegramLinkToken {
  token: string
  url: string | null
  expires_in: number
  configured: boolean
  bot_username: string | null
}

export interface ReceiptScanItem {
  part_name: string
  kind?: 'part' | 'service'
  brand: string | null
  part_number: string | null
  quantity: string
  unit_cost: string
}

export interface ReceiptScanResult {
  document_type: 'fuel' | 'maintenance' | 'unknown'
  plate: string | null
  date: string | null
  odometer: string | null
  volume: string | null
  unit_price: string | null
  total_cost: string | null
  is_full_tank: boolean
  station: string | null
  fuel_grade: string | null
  shop_name: string | null
  category: string | null
  labor_cost: string | null
  parts_cost: string | null
  services_cost: string | null
  notes: string | null
  items: ReceiptScanItem[]
  matched_vehicle_id: number | null
  volume_unit: VolumeUnit
}

export interface MaintenanceRuleStatus {
  id: number
  title: string
  category: string | null
  interval_km: number | null
  interval_months: number | null
  last_done_odometer: string | null
  last_done_date: string | null
  km_remaining: string | null
  km_used_pct: number | null
  next_due_odometer: string | null
  days_remaining: number | null
  next_due_date: string | null
  status: 'ok' | 'near' | 'overdue'
  color: 'green' | 'yellow' | 'red'
  reason: 'km' | 'date' | 'both' | 'none'
}

export interface MaintenanceItem {
  id?: number
  part_name: string
  kind?: 'part' | 'service'
  brand: string | null
  part_number: string | null
  quantity: string
  unit_cost: string
  warranty_months: number | null
  warranty_km: number | null
}

export interface MaintenanceLog {
  id: number
  vehicle_id: number
  date: string
  odometer: string
  type: string
  category: string
  shop_name: string | null
  labor_cost: string
  parts_cost: string
  services_cost: string
  total_cost: string
  notes: string | null
  attachment_path: string | null
  attachment_name: string | null
  items: MaintenanceItem[]
}

export interface VehicleOverview {
  vehicle: Vehicle
  fuel_metrics: FuelMetrics
  pico_placa: PicoPlacaStatus
  maintenance_rules: MaintenanceRuleStatus[]
  summary: {
    fuel_logs_count: number
    maintenance_logs_count: number
    total_fuel_cost: string
    total_maintenance_cost: string
    documents_cost: string
    tires_cost: string
    other_expenses_cost: string
    total_vehicle_cost: string
    alerts_count: number
    overdue_count: number
  }
}

export interface VehicleExpense {
  id: number
  vehicle_id: number
  category: string
  description: string
  date: string
  amount: string
  odometer: string | null
  notes: string | null
}

export interface VehicleDocument {
  id: number
  vehicle_id: number
  type: string
  issue_date: string | null
  expiry_date: string
  cost: string
  notes: string | null
  has_file: boolean
  file_name: string | null
  days_remaining: number
  status: 'ok' | 'due' | 'expired'
  color: 'green' | 'yellow' | 'red'
}

export interface TireLog {
  id: number
  vehicle_id: number
  brand: string | null
  reference: string | null
  size: string | null
  action: string
  date: string
  odometer: string
  cost: string
  notes: string | null
}

export interface TireStatus {
  rotation_interval_km: number
  current_odometer: string
  current_tires: {
    id: number
    brand: string | null
    reference: string | null
    size: string | null
    purchase_date: string
    purchase_odometer: string
  } | null
  rotation: {
    baseline_id: number | null
    baseline_action: string | null
    baseline_date: string | null
    baseline_odometer: string | null
    km_since: string | null
    km_remaining: string | null
    needs_rotation: boolean
  }
  last_alignment: { date: string; odometer: string } | null
  last_balancing: { date: string; odometer: string } | null
}

export interface VehicleSpec {
  id: number
  vehicle_id: number
  category: string
  label: string
  value: string | null
  notes: string | null
}

export interface VehicleCatalogModel {
  id: number
  brand: string
  model: string
  year_from: number
  year_to: number
  engine: string | null
  engine_displacement: number | null
  fuel_type: string
  tank_capacity: string | null
  tank_capacity_liters: string | null
  tank_capacity_gallons: string | null
  specs_count: number
  rules_count: number
}

export interface VehicleCatalogDetail extends VehicleCatalogModel {
  specs: {
    id: number
    category: string
    label: string
    recommended_value: string
    notes: string | null
  }[]
  rules: {
    id: number
    title: string
    category: string | null
    interval_km: number | null
    interval_months: number | null
  }[]
}

export interface ServicePrediction {
  rule_id: number
  title: string
  category: string | null
  status: 'ok' | 'near' | 'overdue'
  color: 'green' | 'yellow' | 'red'
  km_remaining: string | null
  days_remaining_by_date: number | null
  next_due_odometer: string | null
  next_due_date: string | null
  estimated_days: number | null
  estimated_date: string | null
  estimated_months: number | null
  source: 'km' | 'date' | null
  message: string
}

export interface VehiclePrediction {
  monthly_km: string | null
  daily_km: string | null
  efficiency: string | null
  efficiency_unit: string
  predictions: ServicePrediction[]
}

export interface ChecklistAlert {
  type: string
  severity: 'danger' | 'warning' | 'info'
  icon: string
  message: string
  reference_id: number | null
}

export interface VehicleChecklist {
  date: string
  current_odometer: string
  alerts: ChecklistAlert[]
  manual_items: { key: string; label: string }[]
  ready: boolean
}

export interface VehicleNotification {
  id: string
  type: string | null
  severity: 'info' | 'warning' | 'danger' | string
  title: string
  message: string
  vehicle_id: number | null
  vehicle_label: string | null
  read_at: string | null
  created_at: string | null
}
