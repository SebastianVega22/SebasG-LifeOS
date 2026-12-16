<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Reward;
use App\Services\FinanceSummaryService;
use App\Support\CacheKeys;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RewardsController extends Controller
{
    public function __construct(
        private readonly FinanceSummaryService $summary,
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = Cache::remember(
            CacheKeys::rewards($user->id),
            120,
            function () use ($user): array {
                $summary = $this->summary->summary($user);
                $points = (int) $user->wallet_points;
                $leisure = Money::normalize($summary['leisure_available']);

                $rewards = $user->rewards()
                    ->where('is_active', true)
                    ->orderBy('points_cost')
                    ->orderBy('id')
                    ->get();

                return [
                    'wallet_points' => $points,
                    'leisure_available' => $leisure,
                    'currency' => $summary['currency'],
                    'rewards' => $rewards->map(
                        fn (Reward $reward): array => $this->rewardPayload($reward, $points, $leisure),
                    )->all(),
                ];
            },
        );

        return response()->json(['data' => $data]);
    }

    public function redeem(Request $request, int $rewardId): JsonResponse
    {
        $user = $request->user();
        $reward = $user->rewards()->where('is_active', true)->findOrFail($rewardId);

        $summary = $this->summary->summary($user);
        $leisure = Money::normalize($summary['leisure_available']);
        $financialCost = Money::normalize($reward->financial_cost);

        if ((int) $user->wallet_points < (int) $reward->points_cost) {
            throw ValidationException::withMessages([
                'points' => 'You do not have enough points for this reward.',
            ]);
        }

        if (Money::isPositive($financialCost) && bccomp($leisure, $financialCost, 2) < 0) {
            throw ValidationException::withMessages([
                'budget' => 'Not enough leisure budget for this reward.',
            ]);
        }

        $result = DB::transaction(function () use ($user, $reward, $financialCost): array {
            $leisureCategory = $user->budgetCategories()
                ->where('type', 'leisure_rewards')
                ->orderBy('id')
                ->first();

            $account = $user->financialAccounts()
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            $transaction = null;

            if (Money::isPositive($financialCost)) {
                if ($account === null) {
                    throw ValidationException::withMessages([
                        'account' => 'Add an active account before redeeming a paid reward.',
                    ]);
                }

                $transaction = $user->transactions()->create([
                    'account_id' => $account->id,
                    'category_id' => $leisureCategory?->id,
                    'type' => 'expense',
                    'amount' => $financialCost,
                    'transaction_date' => now()->toDateString(),
                    'description' => 'Reward: '.$reward->title,
                    'is_extraordinary' => false,
                ]);

                $account->update([
                    'balance' => Money::subtract(Money::normalize($account->balance), $financialCost),
                ]);
            }

            $redemption = $user->rewardRedemptions()->create([
                'reward_id' => $reward->id,
                'transaction_id' => $transaction?->id,
                'points_spent' => (int) $reward->points_cost,
                'redeemed_at' => now(),
                'status' => 'redeemed',
            ]);

            $user->forceFill([
                'wallet_points' => (int) $user->wallet_points - (int) $reward->points_cost,
            ])->save();

            return [
                'redemption' => $redemption,
                'transaction' => $transaction,
            ];
        });

        CacheKeys::forgetFinance($user->id);

        return response()->json([
            'data' => [
                'id' => $result['redemption']->id,
                'reward' => [
                    'id' => $reward->id,
                    'title' => $reward->title,
                    'points_cost' => (int) $reward->points_cost,
                    'financial_cost' => $financialCost,
                ],
                'points_spent' => (int) $reward->points_cost,
                'wallet_points' => (int) $user->refresh()->wallet_points,
                'transaction' => $result['transaction'] === null ? null : [
                    'id' => $result['transaction']->id,
                    'amount' => Money::normalize($result['transaction']->amount),
                ],
                'leisure_available' => $this->summary->summary($user->refresh())['leisure_available'],
                'status' => 'redeemed',
            ],
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function rewardPayload(Reward $reward, int $points, string $leisure): array
    {
        $financialCost = Money::normalize($reward->financial_cost);
        $hasPoints = $points >= (int) $reward->points_cost;
        $hasBudget = ! Money::isPositive($financialCost) || bccomp($leisure, $financialCost, 2) >= 0;

        return [
            'id' => $reward->id,
            'title' => $reward->title,
            'description' => $reward->description,
            'tier' => $reward->tier,
            'points_cost' => (int) $reward->points_cost,
            'financial_cost' => $financialCost,
            'can_redeem' => $hasPoints && $hasBudget,
            'missing' => $hasPoints ? ($hasBudget ? null : 'budget') : 'points',
        ];
    }
}
