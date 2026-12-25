import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { api, getErrorMessage } from '../lib/api'
import { useI18n } from '../i18n'
import { formatMoney, formatPoints, tierLabels } from '../lib/format'
import { errorClass, primaryButtonClass, successClass } from '../lib/styles'
import type { RewardsCatalog } from '../lib/types'
import { Badge, EmptyState, ErrorNote, PageHeader, Section } from '../components/ui'

async function fetchCatalog(): Promise<RewardsCatalog> {
  const response = await api.get<{ data: RewardsCatalog }>('/rewards/catalog')
  return response.data.data
}

export function RewardsPage() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [message, setMessage] = useState<{ tone: 'error' | 'success'; text: string } | null>(null)

  const catalogQuery = useQuery({ queryKey: ['rewards', 'catalog'], queryFn: fetchCatalog })

  const redeem = useMutation({
    mutationFn: async (rewardId: number) => {
      const response = await api.post(`/rewards/redeem/${rewardId}`)
      return response.data.data as { wallet_points: number }
    },
    onSuccess: (data) => {
      setMessage({
        tone: 'success',
        text: t('Reward redeemed. {points} points left in your wallet.', {
          points: formatPoints(data.wallet_points),
        }),
      })
      queryClient.invalidateQueries({ queryKey: ['rewards'] })
      queryClient.invalidateQueries({ queryKey: ['finance'] })
      queryClient.invalidateQueries({ queryKey: ['me'] })
    },
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  if (catalogQuery.isLoading) {
    return <p className="text-sm text-muted">{t('Loading rewards…')}</p>
  }

  if (catalogQuery.isError || !catalogQuery.data) {
    return <ErrorNote message={getErrorMessage(catalogQuery.error)} />
  }

  const catalog = catalogQuery.data

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow={t('Rewards')}
        title={t('Spend points without breaking the plan.')}
        description={t(
          'Every redemption checks two things first: your points balance and your real leisure budget. A paid reward also records the expense against your accounts.',
        )}
      />

      {message && (
        <p
          role={message.tone === 'error' ? 'alert' : 'status'}
          aria-live="polite"
          className={message.tone === 'error' ? errorClass : successClass}
        >
          {message.text}
        </p>
      )}

      <div className="grid gap-4 sm:grid-cols-2">
        <div className="rounded-xl bg-hero p-5 text-on-hero sm:p-6">
          <p className="text-sm text-white/65">{t('Wallet points')}</p>
          <p className="mt-2 text-3xl font-semibold tabular-nums sm:text-4xl">
            {formatPoints(catalog.wallet_points)}
          </p>
          <p className="mt-2 text-xs text-white/55">{t('Earned from completed check-ins.')}</p>
        </div>
        <div className="rounded-xl border border-line bg-surface p-5 sm:p-6">
          <p className="text-sm text-muted">{t('Leisure budget left this month')}</p>
          <p className="mt-2 break-words text-3xl font-semibold tabular-nums text-ink sm:text-4xl">
            {formatMoney(catalog.leisure_available, catalog.currency)}
          </p>
          <p className="mt-2 text-xs text-muted">
            {t('Available across your leisure & rewards categories.')}
          </p>
        </div>
      </div>

      <Section title={t('Catalog')} description={t('Small, medium and major rewards set by you.')}>
        {catalog.rewards.length === 0 ? (
          <EmptyState
            title={t('No rewards yet')}
            description={t(
              'Add rewards to your catalog to turn points into something you actually want.',
            )}
          />
        ) : (
          <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            {catalog.rewards.map((reward) => (
              <li
                key={reward.id}
                className="flex flex-col rounded-xl border border-line bg-surface p-4 sm:p-5"
              >
                <div className="flex items-start justify-between gap-3">
                  <h3 className="min-w-0 break-words text-base font-semibold tracking-tight text-ink">
                    {reward.title}
                  </h3>
                  <Badge tone={reward.tier === 'major' ? 'accent' : reward.tier === 'medium' ? 'brand' : 'neutral'}>
                    {tierLabels[reward.tier]}
                  </Badge>
                </div>
                {reward.description ? (
                  <p className="mt-1.5 text-sm leading-6 text-muted">{reward.description}</p>
                ) : null}

                <dl className="mt-4 grid grid-cols-2 gap-3 text-sm">
                  <div className="min-w-0">
                    <dt className="text-xs text-muted">{t('Points')}</dt>
                    <dd className="mt-0.5 break-words font-semibold tabular-nums text-ink">
                      {formatPoints(reward.points_cost)}
                    </dd>
                  </div>
                  <div className="min-w-0">
                    <dt className="text-xs text-muted">{t('Cash cost')}</dt>
                    <dd className="mt-0.5 break-words font-semibold tabular-nums text-ink">
                      {formatMoney(reward.financial_cost, catalog.currency)}
                    </dd>
                  </div>
                </dl>

                <div className="mt-auto pt-4">
                  <button
                    type="button"
                    disabled={!reward.can_redeem || redeem.isPending}
                    onClick={() => redeem.mutate(reward.id)}
                    className={`${primaryButtonClass} w-full`}
                  >
                    {redeem.isPending && redeem.variables === reward.id
                      ? t('Redeeming...')
                      : t('Redeem')}
                  </button>
                  {!reward.can_redeem ? (
                    <p className="mt-2 text-xs text-muted">
                      {reward.missing === 'budget'
                        ? t('Not enough leisure budget this month.')
                        : t('You need more points for this reward.')}
                    </p>
                  ) : null}
                </div>
              </li>
            ))}
          </ul>
        )}
      </Section>
    </div>
  )
}
