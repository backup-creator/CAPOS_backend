<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LoyaltyProgram;
use App\Models\LoyaltyTransaction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class LoyaltyService
{
    public function isEnabledFor(Tenant $tenant, EntitlementService $entitlements): bool
    {
        $settings = StoreSetting::query()->first();

        return in_array('loyalty', $settings?->enabled_modules ?? [], true)
            && in_array('loyalty', $entitlements->availableModules($tenant), true)
            && LoyaltyProgram::query()->where('is_enabled', true)->exists();
    }

    public function enabledProgramFor(Tenant $tenant, EntitlementService $entitlements): ?LoyaltyProgram
    {
        if (! $this->isEnabledFor($tenant, $entitlements)) {
            return null;
        }

        return LoyaltyProgram::query()->where('is_enabled', true)->first();
    }

    /** @param  array<string, mixed>  $payload */
    public function applyToSale(Sale $sale, array $payload, User $user, EntitlementService $entitlements): ?array
    {
        $hasLoyaltyData = isset($payload['customer_id'])
            || isset($payload['customer_snapshot'])
            || ! empty($payload['loyalty_redeem'])
            || (int) ($payload['loyalty_points_redeemed'] ?? 0) > 0
            || (float) ($payload['loyalty_discount_php'] ?? 0) > 0;

        if (! $hasLoyaltyData) {
            return null;
        }

        $tenant = Tenant::query()->findOrFail($user->tenant_id);
        $program = $this->enabledProgramFor($tenant, $entitlements);
        if (! $program) {
            throw ValidationException::withMessages([
                'loyalty' => ['This loyalty program is not active for the store or plan.'],
            ]);
        }

        $customer = $this->resolveCustomer($payload);
        if (! $customer) {
            throw ValidationException::withMessages(['customer_id' => ['Select a loyalty member before applying a reward.']]);
        }

        $redeem = (bool) ($payload['loyalty_redeem'] ?? false);
        $discount = round((float) ($payload['loyalty_discount_php'] ?? 0), 2);
        $pointsRedeemed = (int) ($payload['loyalty_points_redeemed'] ?? 0);
        $programType = $program->program_type ?? 'stamps';
        $manualDiscount = round((float) $sale->discount_amount - $discount, 2);
        if ($manualDiscount < 0) {
            throw ValidationException::withMessages(['loyalty_discount_php' => ['The loyalty reward exceeds the recorded sale discount.']]);
        }

        if ($programType === 'points') {
            if (! empty($payload['loyalty_reward_item_uuid'])) {
                throw ValidationException::withMessages(['loyalty_reward_item_uuid' => ['Points redemption does not use a cart item selection.']]);
            }
            if ($redeem) {
                $pointValue = (float) $program->point_value_php;
                $availableAfterManualDiscount = max(0, (float) $sale->subtotal - $manualDiscount);
                $maxRedeemablePoints = min(
                    (int) $customer->points_balance,
                    $pointValue > 0 ? (int) floor(($availableAfterManualDiscount + 0.000001) / $pointValue) : 0,
                );
                $expectedDiscount = round($pointsRedeemed * $pointValue, 2);
                if ($pointsRedeemed < 1 || $pointsRedeemed > $maxRedeemablePoints) {
                    throw ValidationException::withMessages(['loyalty_points_redeemed' => ['This member does not have enough points for this sale.']]);
                }
                if ($expectedDiscount <= 0 || abs($expectedDiscount - $discount) > 0.01) {
                    throw ValidationException::withMessages(['loyalty_discount_php' => ['The points discount does not match the active program.']]);
                }
            } elseif ($pointsRedeemed > 0 || $discount > 0) {
                throw ValidationException::withMessages(['loyalty_redeem' => ['Select Redeem Points before applying a loyalty discount.']]);
            }
        } else {
            if ($pointsRedeemed > 0) {
                throw ValidationException::withMessages(['loyalty_points_redeemed' => ['Points cannot be redeemed by a stamp-card program.']]);
            }
            if ($redeem) {
                if ($customer->stamps_balance < $program->stamps_required) {
                    throw ValidationException::withMessages(['loyalty_redeem' => ['This member does not have enough stamps to redeem a reward.']]);
                }

                $expectedDiscount = $this->rewardDiscount($program, $sale, $payload);
                if ($expectedDiscount <= 0 || abs($expectedDiscount - $discount) > 0.01) {
                    throw ValidationException::withMessages(['loyalty_discount_php' => ['The loyalty reward does not match the active program.']]);
                }
            } elseif ($discount > 0 || ! empty($payload['loyalty_reward_item_uuid'])) {
                throw ValidationException::withMessages(['loyalty_redeem' => ['Select Redeem Reward before applying a loyalty discount.']]);
            }
        }

        $stampsEarned = $programType === 'stamps' ? $this->qualifyingStamps($sale, $program) : 0;
        $stampsRedeemed = $programType === 'stamps' && $redeem ? $program->stamps_required : 0;
        $pointsEarned = $programType === 'points' ? $this->qualifyingPoints($sale, $program) : 0;
        $pointsRedeemed = $programType === 'points' && $redeem ? $pointsRedeemed : 0;
        $sale->forceFill([
            'customer_id' => $customer->id,
            'loyalty_discount_php' => $discount,
            'loyalty_program_type' => $programType,
        ])->save();

        if ($stampsRedeemed > 0) {
            LoyaltyTransaction::create([
                'customer_id' => $customer->id,
                'sale_id' => $sale->id,
                'type' => 'redeem',
                'stamps_delta' => -$stampsRedeemed,
                'points_delta' => 0,
                'notes' => $program->reward_type === 'free_item' ? 'Free qualifying item reward' : 'Fixed discount reward',
            ]);
            $customer->decrement('stamps_balance', $stampsRedeemed);
        }

        if ($stampsEarned > 0) {
            LoyaltyTransaction::create([
                'customer_id' => $customer->id,
                'sale_id' => $sale->id,
                'type' => 'earn',
                'stamps_delta' => $stampsEarned,
                'points_delta' => 0,
                'notes' => 'Stamps earned from qualifying items',
            ]);
            $customer->increment('stamps_balance', $stampsEarned);
            $customer->increment('lifetime_stamps', $stampsEarned);
        }

        if ($pointsRedeemed > 0) {
            LoyaltyTransaction::create([
                'customer_id' => $customer->id,
                'sale_id' => $sale->id,
                'type' => 'redeem',
                'stamps_delta' => 0,
                'points_delta' => -$pointsRedeemed,
                'notes' => 'Points redeemed as a peso discount',
            ]);
            $customer->decrement('points_balance', $pointsRedeemed);
        }

        if ($pointsEarned > 0) {
            LoyaltyTransaction::create([
                'customer_id' => $customer->id,
                'sale_id' => $sale->id,
                'type' => 'earn',
                'stamps_delta' => 0,
                'points_delta' => $pointsEarned,
                'notes' => 'Points earned from qualifying spend',
            ]);
            $customer->increment('points_balance', $pointsEarned);
            $customer->increment('lifetime_points', $pointsEarned);
        }

        $customer->increment('total_visits');
        $customer->refresh();
        $sale->forceFill([
            'loyalty_balance_after' => $customer->stamps_balance,
            'loyalty_stamps_earned' => $stampsEarned,
            'loyalty_stamps_redeemed' => $stampsRedeemed,
            'loyalty_stamps_required' => $programType === 'stamps' ? $program->stamps_required : null,
            'loyalty_points_earned' => $pointsEarned,
            'loyalty_points_redeemed' => $pointsRedeemed,
            'loyalty_points_balance_after' => $customer->points_balance,
        ])->save();

        return [
            'customer_id' => $customer->id,
            'phone' => $customer->phone,
            'program_type' => $programType,
            'stamps_balance' => $customer->stamps_balance,
            'lifetime_stamps' => $customer->lifetime_stamps,
            'points_balance' => $customer->points_balance,
            'lifetime_points' => $customer->lifetime_points,
            'total_visits' => $customer->total_visits,
            'stamps_earned' => $stampsEarned,
            'stamps_redeemed' => $stampsRedeemed,
            'stamps_required' => $programType === 'stamps' ? $program->stamps_required : null,
            'points_earned' => $pointsEarned,
            'points_redeemed' => $pointsRedeemed,
        ];
    }

    private function resolveCustomer(array $payload): ?Customer
    {
        if (isset($payload['customer_id'])) {
            return Customer::query()->lockForUpdate()->findOrFail((int) $payload['customer_id']);
        }

        $snapshot = $payload['customer_snapshot'] ?? null;
        if (! is_array($snapshot)) {
            return null;
        }

        $customer = Customer::query()->where('phone', $snapshot['phone'])->lockForUpdate()->first();
        if ($customer) {
            return $customer;
        }
        if (! ($snapshot['privacy_consent'] ?? false)) {
            throw ValidationException::withMessages([
                'customer_snapshot.privacy_consent' => ['Record the member’s consent before saving their loyalty details.'],
            ]);
        }

        return Customer::create([
            'name' => $snapshot['name'],
            'phone' => $snapshot['phone'],
            'privacy_consent_at' => $snapshot['privacy_consent_at'] ?? now(),
        ]);
    }

    private function rewardDiscount(LoyaltyProgram $program, Sale $sale, array $payload): float
    {
        if ($program->reward_type === 'fixed_discount') {
            if (! empty($payload['loyalty_reward_item_uuid'])) {
                throw ValidationException::withMessages([
                    'loyalty_reward_item_uuid' => ['A fixed discount reward does not use a cart item selection.'],
                ]);
            }
            $manualDiscount = (float) $sale->discount_amount - (float) ($payload['loyalty_discount_php'] ?? 0);

            return round(min((float) $program->reward_value, max(0, (float) $sale->subtotal - $manualDiscount)), 2);
        }

        $rewardItemUuid = $payload['loyalty_reward_item_uuid'] ?? null;
        $rewardItem = $sale->items->firstWhere('uuid', $rewardItemUuid);
        if (! $rewardItem || (float) $rewardItem->quantity < 1) {
            throw ValidationException::withMessages(['loyalty_reward_item_uuid' => ['Choose one qualifying item in the cart for this reward.']]);
        }

        $categoryIds = $program->qualifying_category_ids;
        $qualifies = $categoryIds === null || in_array($rewardItem->product?->category_id, $categoryIds, true);
        $unitPrice = (float) $rewardItem->unit_price;
        if (! $qualifies || $unitPrice > (float) $program->reward_value) {
            throw ValidationException::withMessages([
                'loyalty_reward_item_uuid' => ['Choose a qualifying item whose price is within the reward value.'],
            ]);
        }

        return round($unitPrice, 2);
    }

    private function qualifyingStamps(Sale $sale, LoyaltyProgram $program): int
    {
        $categoryIds = $program->qualifying_category_ids;
        $products = Product::query()
            ->whereIn('id', $sale->items->pluck('product_id'))
            ->get(['id', 'category_id'])
            ->keyBy('id');

        return $sale->items->sum(function ($item) use ($categoryIds, $products): int {
            $product = $products->get($item->product_id);
            if (! $product || ($categoryIds !== null && ! in_array($product->category_id, $categoryIds, true))) {
                return 0;
            }

            return (int) floor((float) $item->quantity);
        });
    }

    private function qualifyingPoints(Sale $sale, LoyaltyProgram $program): int
    {
        $spendPerPoint = (float) $program->spend_per_point;
        if ($spendPerPoint <= 0 || (float) $sale->subtotal <= 0) {
            return 0;
        }

        $categoryIds = $program->qualifying_category_ids;
        $products = Product::query()
            ->whereIn('id', $sale->items->pluck('product_id'))
            ->get(['id', 'category_id'])
            ->keyBy('id');
        $qualifyingSubtotal = (float) $sale->items->sum(function ($item) use ($categoryIds, $products): float {
            $product = $products->get($item->product_id);
            if (! $product || ($categoryIds !== null && ! in_array($product->category_id, $categoryIds, true))) {
                return 0;
            }

            return (float) $item->line_total;
        });
        $discountShare = (float) $sale->discount_amount * ($qualifyingSubtotal / (float) $sale->subtotal);
        $qualifyingNetSpend = max(0, $qualifyingSubtotal - $discountShare);

        return (int) floor(($qualifyingNetSpend + 0.000001) / $spendPerPoint);
    }
}
