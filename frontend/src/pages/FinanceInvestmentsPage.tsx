import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { FinanceSubnav } from '../components/FinanceSubnav'
import { Badge, EmptyState, ErrorNote, PageHeader, Section, Stat } from '../components/ui'
import { useI18n } from '../i18n'
import { api, getErrorMessage } from '../lib/api'
import { formatMoney, formatPercent, isoDate } from '../lib/format'
import {
  errorClass,
  helperClass,
  inputClass,
  labelClass,
  primaryButtonClass,
  successClass,
} from '../lib/styles'

type InvestmentType = 'cdt' | 'stocks' | 'etf'

interface InvestmentCalculations {
  invested: string
  current_value: string
  unrealized_gain: string
  unrealized_pct: number
  annual_return_amount: string
  annual_return_pct: number
  annual_cost: string | null
  annual_dividends: string | null
  dividend_yield_pct: number | null
  projected_value_1y: string
  projected_value_3y: string
  projected_value_5y: string
  term_months: number | null
  term_value: string | null
  total_interest: string | null
  target_amount: string | null
  time_to_target_months: number | null
}

interface InvestmentRow {
  id: number
  name: string
  type: InvestmentType
  principal: string | null
  annual_rate: string | null
  term_months: number | null
  quantity: string | null
  purchase_price: string | null
  current_price: string | null
  annual_dividend: string | null
  expected_growth_rate: string | null
  expected_return_rate: string | null
  expense_ratio: string | null
  target_amount: string | null
  start_date: string | null
  notes: string | null
  calculations: InvestmentCalculations
}

interface InvestmentsResponse {
  data: InvestmentRow[]
  meta: {
    currency: string
    count: number
    invested: string
    current_value: string
    unrealized_gain: string
    annual_return_amount: string
    annual_return_pct: number
  }
}

async function fetchInvestments(): Promise<InvestmentsResponse> {
  const response = await api.get<InvestmentsResponse>('/finance/investments')
  return response.data
}

export function FinanceInvestmentsPage() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [message, setMessage] = useState<{ tone: 'error' | 'success'; text: string } | null>(null)

  const [type, setType] = useState<InvestmentType>('cdt')
  const [name, setName] = useState('')
  const [startDate, setStartDate] = useState(() => isoDate(new Date()))
  const [target, setTarget] = useState('')
  const [principal, setPrincipal] = useState('')
  const [annualRate, setAnnualRate] = useState('')
  const [termMonths, setTermMonths] = useState('12')
  const [quantity, setQuantity] = useState('')
  const [purchasePrice, setPurchasePrice] = useState('')
  const [currentPrice, setCurrentPrice] = useState('')
  const [annualDividend, setAnnualDividend] = useState('')
  const [expectedGrowth, setExpectedGrowth] = useState('')
  const [expectedReturn, setExpectedReturn] = useState('')
  const [expenseRatio, setExpenseRatio] = useState('')

  const query = useQuery({
    queryKey: ['finance', 'investments'],
    queryFn: fetchInvestments,
  })

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['finance'] })
  }

  const createMutation = useMutation({
    mutationFn: async () => {
      const payload: Record<string, unknown> = {
        name,
        type,
        start_date: startDate || null,
        target_amount: target === '' ? null : target,
      }

      if (type === 'cdt') {
        payload.principal = principal
        payload.annual_rate = annualRate
        payload.term_months = termMonths === '' ? null : Number(termMonths)
      } else if (type === 'stocks') {
        payload.quantity = quantity
        payload.purchase_price = purchasePrice
        payload.current_price = currentPrice === '' ? null : currentPrice
        payload.annual_dividend = annualDividend === '' ? 0 : annualDividend
        payload.expected_growth_rate = expectedGrowth === '' ? 0 : expectedGrowth
      } else {
        payload.units = quantity
        payload.purchase_price = purchasePrice
        payload.current_price = currentPrice === '' ? null : currentPrice
        payload.expected_return_rate = expectedReturn
        payload.expense_ratio = expenseRatio === '' ? 0 : expenseRatio
      }

      const response = await api.post('/finance/investments', payload)
      return response.data.data as InvestmentRow
    },
    onSuccess: (created) => {
      setMessage({ tone: 'success', text: t('{name} saved.', { name: created.name }) })
      setName('')
      setTarget('')
      setPrincipal('')
      setAnnualRate('')
      setTermMonths('12')
      setQuantity('')
      setPurchasePrice('')
      setCurrentPrice('')
      setAnnualDividend('')
      setExpectedGrowth('')
      setExpectedReturn('')
      setExpenseRatio('')
      invalidate()
    },
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  const deleteMutation = useMutation({
    mutationFn: async (id: number) => {
      await api.delete(`/finance/investments/${id}`)
    },
    onSuccess: () => invalidate(),
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    createMutation.mutate()
  }

  const currency = query.data?.meta.currency ?? 'COP'
  const investments = query.data?.data ?? []
  const meta = query.data?.meta

  const typeLabel: Record<InvestmentType, string> = {
    cdt: t('CDT'),
    stocks: t('Stocks'),
    etf: t('ETF'),
  }

  const helperText =
    type === 'cdt'
      ? t('CDT projection uses annual compounding: principal × (1 + rate)^(months / 12).')
      : type === 'stocks'
        ? t('Stocks projection uses expected growth plus dividend yield, compounded annually.')
        : t('ETF projection uses expected return minus the expense ratio (TER), compounded annually.')

  function targetLabel(investment: InvestmentRow): string {
    if (!investment.calculations.target_amount) return t('No target set')
    if (investment.calculations.time_to_target_months === 0) return t('Target reached')
    if (investment.calculations.time_to_target_months === null) return '—'
    return t('{months} months', { months: investment.calculations.time_to_target_months })
  }

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow={t('Finance')}
        title={t('Investments')}
        description={t(
          'Simulate and track CDT, stocks and ETFs with annual compounding.',
        )}
      />

      <FinanceSubnav active="investments" />

      {message && (
        <p
          role={message.tone === 'error' ? 'alert' : 'status'}
          aria-live="polite"
          className={message.tone === 'error' ? errorClass : successClass}
        >
          {message.text}
        </p>
      )}

      {meta ? (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-4">
          <Stat label={t('Total invested')} value={formatMoney(meta.invested, currency)} />
          <Stat label={t('Current value')} value={formatMoney(meta.current_value, currency)} />
          <Stat
            label={t('Projected annual return')}
            value={formatMoney(meta.annual_return_amount, currency)}
            hint={formatPercent(meta.annual_return_pct)}
            tone={Number(meta.annual_return_amount) > 0 ? 'accent' : 'neutral'}
            className="col-span-2 sm:col-span-1"
          />
        </div>
      ) : null}

      <Section
        title={t('New investment')}
        description={t('Register fixed-term deposits, stock positions and ETFs to project annual returns and time to target.')}
      >
        <form onSubmit={handleSubmit} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <div>
            <label htmlFor="investment-name" className={labelClass}>
              {t('Name')}
            </label>
            <input
              id="investment-name"
              required
              value={name}
              onChange={(event) => setName(event.target.value)}
              className={inputClass}
              placeholder={type === 'cdt' ? 'CDT Bancolombia' : type === 'stocks' ? 'Ecopetrol' : 'ETF Global'}
            />
          </div>

          <div>
            <label htmlFor="investment-type" className={labelClass}>
              {t('Type')}
            </label>
            <select
              id="investment-type"
              value={type}
              onChange={(event) => setType(event.target.value as InvestmentType)}
              className={inputClass}
            >
              <option value="cdt">{t('CDT')}</option>
              <option value="stocks">{t('Stocks')}</option>
              <option value="etf">{t('ETF')}</option>
            </select>
          </div>

          <div>
            <label htmlFor="investment-start" className={labelClass}>
              {t('Start date')}
            </label>
            <input
              id="investment-start"
              type="date"
              value={startDate}
              onChange={(event) => setStartDate(event.target.value)}
              className={inputClass}
            />
          </div>

          {type === 'cdt' ? (
            <>
              <div>
                <label htmlFor="investment-principal" className={labelClass}>
                  {t('Principal')}
                </label>
                <input
                  id="investment-principal"
                  type="number"
                  min={0}
                  step="0.01"
                  required
                  value={principal}
                  onChange={(event) => setPrincipal(event.target.value)}
                  className={inputClass}
                />
              </div>
              <div>
                <label htmlFor="investment-rate" className={labelClass}>
                  {t('Annual rate EA (%)')}
                </label>
                <input
                  id="investment-rate"
                  type="number"
                  min={0}
                  max={100}
                  step="0.01"
                  required
                  value={annualRate}
                  onChange={(event) => setAnnualRate(event.target.value)}
                  className={inputClass}
                />
              </div>
              <div>
                <label htmlFor="investment-term" className={labelClass}>
                  {t('Term (months)')}
                </label>
                <input
                  id="investment-term"
                  type="number"
                  min={1}
                  max={600}
                  value={termMonths}
                  onChange={(event) => setTermMonths(event.target.value)}
                  className={inputClass}
                />
              </div>
            </>
          ) : (
            <>
              <div>
                <label htmlFor="investment-quantity" className={labelClass}>
                  {t('Quantity')}
                </label>
                <input
                  id="investment-quantity"
                  type="number"
                  min={0}
                  step="0.000001"
                  required
                  value={quantity}
                  onChange={(event) => setQuantity(event.target.value)}
                  className={inputClass}
                />
              </div>
              <div>
                <label htmlFor="investment-purchase" className={labelClass}>
                  {type === 'stocks' ? t('Purchase price') : t('Purchase price per unit')}
                </label>
                <input
                  id="investment-purchase"
                  type="number"
                  min={0}
                  step="0.01"
                  required
                  value={purchasePrice}
                  onChange={(event) => setPurchasePrice(event.target.value)}
                  className={inputClass}
                />
              </div>
              <div>
                <label htmlFor="investment-current" className={labelClass}>
                  {t('Current price (optional)')}
                </label>
                <input
                  id="investment-current"
                  type="number"
                  min={0}
                  step="0.01"
                  value={currentPrice}
                  onChange={(event) => setCurrentPrice(event.target.value)}
                  className={inputClass}
                />
              </div>
              {type === 'stocks' ? (
                <>
                  <div>
                    <label htmlFor="investment-dividend" className={labelClass}>
                      {t('Annual dividend per share')}
                    </label>
                    <input
                      id="investment-dividend"
                      type="number"
                      min={0}
                      step="0.01"
                      value={annualDividend}
                      onChange={(event) => setAnnualDividend(event.target.value)}
                      className={inputClass}
                    />
                  </div>
                  <div>
                    <label htmlFor="investment-growth" className={labelClass}>
                      {t('Expected annual growth (%)')}
                    </label>
                    <input
                      id="investment-growth"
                      type="number"
                      min={0}
                      max={100}
                      step="0.01"
                      value={expectedGrowth}
                      onChange={(event) => setExpectedGrowth(event.target.value)}
                      className={inputClass}
                    />
                  </div>
                </>
              ) : (
                <>
                  <div>
                    <label htmlFor="investment-return" className={labelClass}>
                      {t('Expected annual return (%)')}
                    </label>
                    <input
                      id="investment-return"
                      type="number"
                      min={0}
                      max={100}
                      step="0.01"
                      required
                      value={expectedReturn}
                      onChange={(event) => setExpectedReturn(event.target.value)}
                      className={inputClass}
                    />
                  </div>
                  <div>
                    <label htmlFor="investment-ter" className={labelClass}>
                      {t('Expense ratio TER (%)')}
                    </label>
                    <input
                      id="investment-ter"
                      type="number"
                      min={0}
                      max={100}
                      step="0.01"
                      value={expenseRatio}
                      onChange={(event) => setExpenseRatio(event.target.value)}
                      className={inputClass}
                    />
                  </div>
                </>
              )}
            </>
          )}

          <div>
            <label htmlFor="investment-target" className={labelClass}>
              {t('Target amount (optional)')}
            </label>
            <input
              id="investment-target"
              type="number"
              min={0}
              step="0.01"
              value={target}
              onChange={(event) => setTarget(event.target.value)}
              className={inputClass}
            />
          </div>

          <p className={`${helperClass} sm:col-span-2 lg:col-span-3`}>{helperText}</p>

          <div className="sm:col-span-2 lg:col-span-3">
            <button
              type="submit"
              disabled={createMutation.isPending}
              className={`${primaryButtonClass} w-full sm:w-auto`}
            >
              {createMutation.isPending ? t('Saving…') : t('Save investment')}
            </button>
          </div>
        </form>
      </Section>

      <Section
        title={t('My investments')}
        description={t('CDT fixed term, stocks with dividends, and ETFs net of expenses.')}
      >
        {query.isLoading ? (
          <p className="text-sm text-muted">{t('Loading…')}</p>
        ) : query.isError ? (
          <ErrorNote message={getErrorMessage(query.error)} />
        ) : investments.length === 0 ? (
          <EmptyState
            title={t('No investments yet')}
            description={t('Add your first investment above to see its projection.')}
          />
        ) : (
          <ul className="grid gap-4 lg:grid-cols-2">
            {investments.map((investment) => {
              const calc = investment.calculations
              const isCdt = investment.type === 'cdt'
              const isStocks = investment.type === 'stocks'

              return (
                <li
                  key={investment.id}
                  className="flex min-w-0 flex-col rounded-xl border border-line bg-surface p-4 sm:p-5"
                >
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <h3 className="break-words text-base font-semibold tracking-tight text-ink">
                        {investment.name}
                      </h3>
                      <div className="mt-1 flex flex-wrap items-center gap-2">
                        <Badge tone={isCdt ? 'brand' : isStocks ? 'accent' : 'neutral'}>
                          {typeLabel[investment.type]}
                        </Badge>
                        {investment.start_date ? (
                          <span className="text-xs text-muted">{investment.start_date}</span>
                        ) : null}
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={() => {
                        if (
                          window.confirm(
                            t('Delete {name}?', { name: investment.name }),
                          )
                        ) {
                          deleteMutation.mutate(investment.id)
                        }
                      }}
                      disabled={deleteMutation.isPending}
                      className="shrink-0 rounded-lg px-2 py-1.5 text-xs font-medium text-muted transition-colors hover:bg-paper hover:text-danger disabled:opacity-60"
                    >
                      {t('Delete')}
                    </button>
                  </div>

                  <dl className="mt-4 grid grid-cols-2 gap-x-4 gap-y-4 text-sm">
                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Invested')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink">
                        {formatMoney(calc.invested, currency)}
                      </dd>
                    </div>
                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Current value')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink">
                        {formatMoney(calc.current_value, currency)}
                      </dd>
                    </div>
                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Annual return')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink">
                        {formatMoney(calc.annual_return_amount, currency)}
                        <span className="ml-1 text-xs font-normal text-muted">
                          ({formatPercent(calc.annual_return_pct)})
                        </span>
                      </dd>
                    </div>

                    {!isCdt ? (
                      <div className="min-w-0">
                        <dt className="text-xs text-muted">{t('Unrealized gain')}</dt>
                        <dd className="break-words font-semibold tabular-nums text-ink">
                          {formatMoney(calc.unrealized_gain, currency)}
                          <span className="ml-1 text-xs font-normal text-muted">
                            ({formatPercent(calc.unrealized_pct)})
                          </span>
                        </dd>
                      </div>
                    ) : (
                      <div className="min-w-0">
                        <dt className="text-xs text-muted">{t('Annual rate')}</dt>
                        <dd className="break-words font-semibold tabular-nums text-ink">
                          {formatPercent(calc.annual_return_pct)} EA
                        </dd>
                      </div>
                    )}

                    {isCdt ? (
                      <>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Term value at maturity')}</dt>
                          <dd className="break-words font-semibold tabular-nums text-ink">
                            {formatMoney(calc.term_value ?? '0', currency)}
                            {calc.term_months ? (
                              <span className="ml-1 text-xs font-normal text-muted">
                                ({t('{months} months', { months: calc.term_months })})
                              </span>
                            ) : null}
                          </dd>
                        </div>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Total interest')}</dt>
                          <dd className="break-words font-semibold tabular-nums text-ink">
                            {formatMoney(calc.total_interest ?? '0', currency)}
                          </dd>
                        </div>
                      </>
                    ) : isStocks ? (
                      <>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Annual dividends')}</dt>
                          <dd className="break-words font-semibold tabular-nums text-ink">
                            {formatMoney(calc.annual_dividends ?? '0', currency)}
                          </dd>
                        </div>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Dividend yield')}</dt>
                          <dd className="break-words font-semibold tabular-nums text-ink">
                            {formatPercent(calc.dividend_yield_pct ?? 0)}
                          </dd>
                        </div>
                      </>
                    ) : (
                      <>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Annual ETF cost')}</dt>
                          <dd className="break-words font-semibold tabular-nums text-ink">
                            {formatMoney(calc.annual_cost ?? '0', currency)}
                          </dd>
                        </div>
                        <div className="min-w-0">
                          <dt className="text-xs text-muted">{t('Net annual return')}</dt>
                          <dd className="break-words font-semibold tabular-nums text-ink">
                            {formatPercent(calc.annual_return_pct)}
                          </dd>
                        </div>
                      </>
                    )}

                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Projected value')} · {t('1 year')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink">
                        {formatMoney(calc.projected_value_1y, currency)}
                      </dd>
                    </div>
                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Projected value')} · {t('3 years')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink">
                        {formatMoney(calc.projected_value_3y, currency)}
                      </dd>
                    </div>
                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Projected value')} · {t('5 years')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink">
                        {formatMoney(calc.projected_value_5y, currency)}
                      </dd>
                    </div>
                    <div className="min-w-0">
                      <dt className="text-xs text-muted">{t('Time to target')}</dt>
                      <dd className="break-words font-semibold tabular-nums text-ink">
                        {targetLabel(investment)}
                      </dd>
                    </div>
                  </dl>
                </li>
              )
            })}
          </ul>
        )}
      </Section>
    </div>
  )
}
