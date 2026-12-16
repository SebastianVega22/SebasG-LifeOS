import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { api, getErrorMessage } from '../lib/api'
import { formatMoney, formatPoints, tierLabels } from '../lib/format'
import { errorClass, primaryButtonClass, successClass } from '../lib/styles'
import type { RewardsCatalog } from '../lib/types'
import { Badge, EmptyState, ErrorNote, PageHeader, Section } from '../components/ui'

async function fetchCatalog(): Promise<RewardsCatalog> {
  const response = await api.get<{ data: RewardsCatalog }>('/rewards/catalog')
  return response.data.data
}

export function RewardsPage() {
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
        text: `Reward redeemed. ${formatPoints(data.wallet_points)} points left in your wallet.`,
      })
      queryClient.invalidateQueries({ queryKey: ['rewards'] })
      queryClient.invalidateQueries({ queryKey: ['finance'] })
      queryClient.invalidateQueries({ queryKey: ['me'] })
    },
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  if (catalogQuery.isLoading) {
    return <p className="text-sm text-muted">Loading rewards…</p>
  }

  if (catalogQuery.isError || !catalogQuery.data) {
    return <ErrorNote message={getErrorMessage(catalogQuery.error)} />
  }

  const catalog = catalogQuery.data

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow="Rewards"
        title="Spend points without breaking the plan."
        description="Every redemption checks two things first: your points balance and your real leisure budget. A paid reward also records the expense against your accounts."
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
        <div className="rounded-xl bg-brand p-6 text-white">
          <p className="text-sm text-white/65">Wallet points</p>
          <p className="mt-2 text-4xl font-semibold tabular-nums">
            {formatPoints(catalog.wallet_points)}
          </p>
          <p className="mt-2 text-xs text-white/55">Earned from completed check-ins.</p>
        </div>
        <div className="rounded-xl border border-line bg-surface p-6">
          <p className="text-sm text-muted">Leisure budget left this month</p>
          <p className="mt-2 text-4xl font-semibold tabular-nums text-ink">
            {formatMoney(catalog.leisure_available, catalog.currency)}
          </p>
          <p className="mt-2 text-xs text-muted">
            Available across your leisure &amp; rewards categories.
          </p>
        </div>
      </div>

      <Section
        title="Catalog"
        description="Small, medium and major rewards set by you."
      >
        {catalog.rewards.length === 0 ? (
          <EmptyState
            title="No rewards yet"
            description="Add rewards to your catalog to turn points into something you actually want."
          />
        ) : (
          <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            {catalog.rewards.map((reward) => (
              <li
                key={reward.id}
                className="flex flex-col rounded-xl border border-line bg-surface p-5"
              >
                <div className="flex items-start justify-between gap-3">
                  <h3 className="text-base font-semibold tracking-tight text-ink">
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
                  <div>
                    <dt className="text-xs text-muted">Points</dt>
                    <dd className="mt-0.5 font-semibold tabular-nums text-ink">
                      {formatPoints(reward.points_cost)}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted">Cash cost</dt>
                    <dd className="mt-0.5 font-semibold tabular-nums text-ink">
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
                    {redeem.isPending && redeem.variables === reward.id ? 'Redeeming…' : 'Redeem'}
                  </button>
                  {!reward.can_redeem ? (
                    <p className="mt-2 text-xs text-muted">
                      {reward.missing === 'budget'
                        ? 'Not enough leisure budget this month.'
                        : 'You need more points for this reward.'}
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
