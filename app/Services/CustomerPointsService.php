<?php

namespace App\Services;

use App\Enums\PointsTransactionType;
use App\Enums\SettingKey;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerPointsTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\RatingPointsRule;
use App\Models\ReturnOrderItem;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CustomerPointsService
{
    private const CACHE_TTL_SECONDS = 3600;
    private const MAX_CATEGORY_DEPTH = 10;

    /**
     * Resolve the effective rating points rate for a product.
     *
     * Precedence (override mode):
     * 1. Active Brand rule
     * 2. Active direct Category rule
     * 3. Nearest active ancestor Category rule (walks parent_id > 0; -1 is root sentinel)
     * 4. Global RATING_POINTS_PERCENT setting
     *
     * @return array{
     *     points_percent: float,
     *     source: 'brand'|'category'|'parent_category'|'global',
     *     rule_id: int|null,
     *     ruleable_type: string|null,
     *     ruleable_id: int|null,
     * }
     */
    public function resolveRateForProduct(Product $product, ?CarbonInterface $at = null): array
    {
        $timestamp = ($at ?? now())->getTimestamp();
        $rulesMap = $this->getActiveRulesMap();

        if ($product->brand_id !== null) {
            $brandRule = $rulesMap[Brand::class][(int) $product->brand_id] ?? null;
            if ($brandRule !== null && $this->isRuleEntryActive($brandRule, $timestamp)) {
                return [
                    'points_percent' => $brandRule['points_percent'],
                    'source' => 'brand',
                    'rule_id' => $brandRule['id'],
                    'ruleable_type' => Brand::class,
                    'ruleable_id' => (int) $product->brand_id,
                ];
            }
        }

        if ($product->category_id !== null) {
            $categoryId = (int) $product->category_id;
            $categoryRule = $rulesMap[Category::class][$categoryId] ?? null;
            if ($categoryRule !== null && $this->isRuleEntryActive($categoryRule, $timestamp)) {
                return [
                    'points_percent' => $categoryRule['points_percent'],
                    'source' => 'category',
                    'rule_id' => $categoryRule['id'],
                    'ruleable_type' => Category::class,
                    'ruleable_id' => $categoryId,
                ];
            }

            $parentMap = $this->getCategoryParentMap();
            $currentId = $categoryId;
            $visited = [$categoryId => true];
            $depth = 0;

            while ($depth < self::MAX_CATEGORY_DEPTH) {
                $parentId = $parentMap[$currentId] ?? null;
                if ($parentId === null || (int) $parentId <= 0) {
                    break;
                }

                $parentId = (int) $parentId;
                if (isset($visited[$parentId])) {
                    break;
                }

                $visited[$parentId] = true;
                $ancestorRule = $rulesMap[Category::class][$parentId] ?? null;
                if ($ancestorRule !== null && $this->isRuleEntryActive($ancestorRule, $timestamp)) {
                    return [
                        'points_percent' => $ancestorRule['points_percent'],
                        'source' => 'parent_category',
                        'rule_id' => $ancestorRule['id'],
                        'ruleable_type' => Category::class,
                        'ruleable_id' => $parentId,
                    ];
                }

                $currentId = $parentId;
                $depth++;
            }
        }

        return [
            'points_percent' => $this->getGlobalRate(),
            'source' => 'global',
            'rule_id' => null,
            'ruleable_type' => null,
            'ruleable_id' => null,
        ];
    }

    /**
     * Calculate integer points for a list of items using Largest Remainder (Hamilton) allocation.
     *
     * Each entry can be an OrderItem/model with `product` / `product_id` and `total`,
     * or an array with `product` (optional), `product_id`, and `total` (or `delta_total`).
     *
     * @param  iterable<int|string, mixed>  $items
     * @return array{
     *     total_points: int,
     *     items: array<int|string, array{
     *         product_id: int|null,
     *         total: float,
     *         points_percent: float,
     *         source: string,
     *         rule_id: int|null,
     *         exact_points: float,
     *         points: int,
     *     }>,
     * }
     */
    public function calculatePointsForItems(iterable $items, ?CarbonInterface $at = null): array
    {
        $entries = [];
        $missingProductIds = [];

        foreach ($items as $key => $item) {
            if (is_array($item)) {
                $product = $item['product'] ?? null;
                $productId = isset($item['product_id']) ? (int) $item['product_id'] : ($product instanceof Product ? (int) $product->id : null);
                $lineTotal = max(0.0, (float) ($item['delta_total'] ?? $item['total'] ?? 0));
            } elseif (is_object($item)) {
                $product = $item->relationLoaded('product') ? $item->product : ($item->product ?? null);
                $productId = isset($item->product_id) ? (int) $item->product_id : ($product instanceof Product ? (int) $product->id : null);
                $lineTotal = max(0.0, (float) ($item->total ?? 0));
            } else {
                continue;
            }

            if (! $product instanceof Product && $productId !== null) {
                $missingProductIds[$productId] = $productId;
            }

            $entries[$key] = [
                'product' => $product instanceof Product ? $product : null,
                'product_id' => $productId,
                'total' => $lineTotal,
            ];
        }

        if ($entries === []) {
            return [
                'total_points' => 0,
                'items' => [],
            ];
        }

        $loadedProducts = $missingProductIds !== []
            ? Product::query()->whereIn('id', array_values($missingProductIds))->get()->keyBy('id')
            : collect();

        $results = [];
        $exactValues = [];

        foreach ($entries as $key => $entry) {
            $product = $entry['product'] ?? ($entry['product_id'] !== null ? $loadedProducts->get($entry['product_id']) : null);

            $rate = $product instanceof Product
                ? $this->resolveRateForProduct($product, $at)
                : [
                    'points_percent' => $this->getGlobalRate(),
                    'source' => 'global',
                    'rule_id' => null,
                    'ruleable_type' => null,
                    'ruleable_id' => null,
                ];

            $exactPoints = $entry['total'] * ($rate['points_percent'] / 100);
            $exactValues[$key] = $exactPoints;

            $results[$key] = [
                'product_id' => $entry['product_id'],
                'total' => $entry['total'],
                'points_percent' => $rate['points_percent'],
                'source' => $rate['source'],
                'rule_id' => $rate['rule_id'],
                'exact_points' => round($exactPoints, 6),
                'points' => 0,
            ];
        }

        $allocated = $this->allocateLargestRemainder($exactValues);
        foreach ($allocated as $key => $points) {
            $results[$key]['points'] = $points;
        }

        return [
            'total_points' => array_sum($allocated),
            'items' => $results,
        ];
    }

    /**
     * Award points for newly added or merged order items and snapshot rates onto OrderItem rows.
     *
     * Each entry in $touchedItems can be an OrderItem model or:
     * ['order_item' => OrderItem, 'delta_total' => float]
     */
    public function awardPointsForOrderItems(Order $order, array $touchedItems, ?CarbonInterface $at = null): int
    {
        if ($touchedItems === []) {
            return 0;
        }

        return DB::transaction(function () use ($order, $touchedItems, $at) {
            $normalized = [];
            $missingProductIds = [];

            foreach ($touchedItems as $index => $entry) {
                if ($entry instanceof OrderItem) {
                    $orderItem = $entry;
                    $deltaTotal = max(0.0, (float) $entry->total);
                } elseif (is_array($entry) && ($entry['order_item'] ?? null) instanceof OrderItem) {
                    $orderItem = $entry['order_item'];
                    $deltaTotal = max(0.0, (float) ($entry['delta_total'] ?? $orderItem->total));
                } else {
                    continue;
                }

                $product = $orderItem->relationLoaded('product') ? $orderItem->product : null;
                if (! $product instanceof Product) {
                    $missingProductIds[(int) $orderItem->product_id] = (int) $orderItem->product_id;
                }

                $normalized[$index] = [
                    'order_item' => $orderItem,
                    'product' => $product,
                    'product_id' => (int) $orderItem->product_id,
                    'delta_total' => $deltaTotal,
                ];
            }

            if ($normalized === []) {
                return 0;
            }

            if ($missingProductIds !== []) {
                $products = Product::query()->whereIn('id', array_values($missingProductIds))->get()->keyBy('id');
                foreach ($normalized as $index => $row) {
                    if (! $row['product'] instanceof Product) {
                        $normalized[$index]['product'] = $products->get($row['product_id']);
                    }
                }
            }

            $calculation = $this->calculatePointsForItems(
                array_map(fn (array $row) => [
                    'product' => $row['product'],
                    'product_id' => $row['product_id'],
                    'total' => $row['delta_total'],
                ], $normalized),
                $at,
            );

            // Track running totals per order_item id in case multiple entries merged into the same row.
            $deltaSumByItemId = [];
            foreach ($normalized as $row) {
                $itemId = (int) $row['order_item']->id;
                $deltaSumByItemId[$itemId] = ($deltaSumByItemId[$itemId] ?? 0.0) + $row['delta_total'];
            }

            $runningState = [];
            $metaItems = [];

            foreach ($normalized as $index => $row) {
                $orderItem = $row['order_item'];
                $itemId = (int) $orderItem->id;
                $calcRow = $calculation['items'][$index];

                if (! isset($runningState[$itemId])) {
                    $totalAfterFinal = max(0.0, (float) $orderItem->total);
                    $totalBeforeAllDeltas = max(0.0, round($totalAfterFinal - $deltaSumByItemId[$itemId], 2));

                    $runningState[$itemId] = [
                        'order_item' => $orderItem,
                        'total' => $totalBeforeAllDeltas,
                        'points_percent' => $orderItem->points_percent !== null ? (float) $orderItem->points_percent : null,
                        'earned_points' => (int) ($orderItem->earned_points ?? 0),
                    ];
                }

                $state = &$runningState[$itemId];
                $newTotal = $state['total'] + $row['delta_total'];

                if ($state['points_percent'] !== null && $state['total'] > 0.0001 && $newTotal > 0.0001) {
                    $state['points_percent'] = round(
                        (($state['total'] * $state['points_percent']) + ($row['delta_total'] * $calcRow['points_percent'])) / $newTotal,
                        2
                    );
                } else {
                    $state['points_percent'] = round($calcRow['points_percent'], 2);
                }

                $state['total'] = $newTotal;
                $state['earned_points'] += $calcRow['points'];
                unset($state);

                $metaItems[] = [
                    'order_item_id' => $itemId,
                    'product_id' => $row['product_id'],
                    'delta_total' => round($row['delta_total'], 2),
                    'points_percent' => $calcRow['points_percent'],
                    'source' => $calcRow['source'],
                    'rule_id' => $calcRow['rule_id'],
                    'points' => $calcRow['points'],
                ];
            }

            // Persist snapshot columns even for 0% excluded items (distinguishes 0 from legacy null).
            foreach ($runningState as $state) {
                $orderItem = $state['order_item'];
                $orderItem->points_percent = $state['points_percent'];
                $orderItem->earned_points = $state['earned_points'];
                $orderItem->saveQuietly();
            }

            $totalAwarded = (int) $calculation['total_points'];
            if ($totalAwarded <= 0) {
                return 0;
            }

            $customer = Customer::query()->lockForUpdate()->findOrFail($order->customer_id);
            $balanceBefore = (int) $customer->rating_points;
            $balanceAfter = $balanceBefore + $totalAwarded;

            $customer->rating_points = $balanceAfter;
            $customer->save();

            CustomerPointsTransaction::create([
                'customer_id' => $customer->id,
                'type' => PointsTransactionType::ORDER_EARNED,
                'points' => $totalAwarded,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'order_id' => $order->id,
                'reference_type' => Order::class,
                'reference_id' => $order->id,
                'meta' => ['items' => $metaItems],
                'description' => "نقاط مكتسبة من الطلب رقم #{$order->id}",
                'created_by' => $this->resolveAdminUserId(),
            ]);

            return $totalAwarded;
        });
    }

    /**
     * Deduct points for cancelled order items using snapshotted rates with zero-residue full reversal.
     *
     * Legacy items (null points_percent and null earned_points) fall back to the global setting.
     *
     * @param  array<int, array<string, mixed>>  $cancelledSnapshots
     */
    public function deductPointsForCancelledItems(Order $order, array $cancelledSnapshots): int
    {
        if ($cancelledSnapshots === []) {
            return 0;
        }

        return DB::transaction(function () use ($order, $cancelledSnapshots) {
            $globalRate = $this->getGlobalRate();
            $deductions = [];
            $fractionalExacts = [];
            $metaRows = [];

            foreach ($cancelledSnapshots as $index => $snapshot) {
                $cancelledItem = $snapshot['cancelled_item'];
                $orderItemPointsPercent = $snapshot['order_item_points_percent'] ?? null;
                $orderItemEarnedPoints = $snapshot['order_item_earned_points'] ?? null;
                $orderItemTotalBefore = max(0.0, (float) ($snapshot['order_item_total_before'] ?? 0));
                $cancelledTotal = max(0.0, (float) ($snapshot['cancelled_total'] ?? $cancelledItem->total));
                $isFullCancel = (bool) ($snapshot['is_full_cancel'] ?? false);

                $isLegacy = $orderItemPointsPercent === null && $orderItemEarnedPoints === null;

                if ($isLegacy) {
                    $effectivePercent = $globalRate;
                    $fractionalExacts[$index] = $cancelledTotal * ($effectivePercent / 100);
                    $deductions[$index] = 0;
                    $cap = null;
                } else {
                    $effectivePercent = round((float) ($orderItemPointsPercent ?? 0), 2);
                    $earnedBefore = $orderItemEarnedPoints !== null ? max(0, (int) $orderItemEarnedPoints) : null;

                    if ($isFullCancel && $earnedBefore !== null) {
                        $deductions[$index] = $earnedBefore;
                        $cap = $earnedBefore;
                    } else {
                        $exact = ($earnedBefore !== null && $orderItemTotalBefore > 0.0001)
                            ? $earnedBefore * ($cancelledTotal / $orderItemTotalBefore)
                            : $cancelledTotal * ($effectivePercent / 100);

                        $fractionalExacts[$index] = $exact;
                        $deductions[$index] = 0;
                        $cap = $earnedBefore;
                    }
                }

                $metaRows[$index] = [
                    'cancelled_item' => $cancelledItem,
                    'order_item' => $snapshot['order_item'] ?? null,
                    'order_item_earned_points' => $orderItemEarnedPoints,
                    'effective_percent' => $effectivePercent,
                    'cancelled_total' => round($cancelledTotal, 2),
                    'is_full_cancel' => $isFullCancel,
                    'is_legacy' => $isLegacy,
                    'cap' => $cap,
                ];
            }

            if ($fractionalExacts !== []) {
                $allocated = $this->allocateLargestRemainder($fractionalExacts);
                foreach ($allocated as $index => $points) {
                    $cap = $metaRows[$index]['cap'];
                    $deductions[$index] = $cap !== null ? min($cap, $points) : $points;
                }
            }

            $totalRequested = array_sum($deductions);

            // Update remaining earned_points on surviving tracked order items before applying balance clamp.
            foreach ($metaRows as $index => $row) {
                $survivingOrderItem = $row['order_item'];
                if ($survivingOrderItem instanceof OrderItem && $row['order_item_earned_points'] !== null) {
                    $survivingOrderItem->earned_points = max(0, (int) $row['order_item_earned_points'] - $deductions[$index]);
                    $survivingOrderItem->saveQuietly();
                }
            }

            $customer = Customer::query()->lockForUpdate()->findOrFail($order->customer_id);
            $balanceBefore = max(0, (int) $customer->rating_points);
            $balanceAfter = max(0, $balanceBefore - $totalRequested);
            $actualApplied = $balanceBefore - $balanceAfter;

            $remainingCap = $actualApplied;
            $metaItems = [];

            foreach ($metaRows as $index => $row) {
                $appliedForItem = min($deductions[$index], $remainingCap);
                $remainingCap -= $appliedForItem;

                $cancelledItem = $row['cancelled_item'];
                $cancelledItem->points_percent = $row['effective_percent'];
                $cancelledItem->deducted_points = $appliedForItem;
                $cancelledItem->saveQuietly();

                $metaItems[] = [
                    'cancelled_order_item_id' => $cancelledItem->id,
                    'product_id' => $cancelledItem->product_id,
                    'cancelled_total' => $row['cancelled_total'],
                    'points_percent' => $row['effective_percent'],
                    'requested_points' => $deductions[$index],
                    'deducted_points' => $appliedForItem,
                    'is_legacy' => $row['is_legacy'],
                    'is_full_cancel' => $row['is_full_cancel'],
                ];
            }

            if ($totalRequested <= 0) {
                return 0;
            }

            if ($actualApplied > 0) {
                $customer->rating_points = $balanceAfter;
                $customer->save();
            }

            CustomerPointsTransaction::create([
                'customer_id' => $customer->id,
                'type' => PointsTransactionType::ORDER_CANCELLED,
                'points' => -$actualApplied,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'order_id' => $order->id,
                'reference_type' => Order::class,
                'reference_id' => $order->id,
                'meta' => [
                    'requested_deduction' => $totalRequested,
                    'clamped' => $actualApplied < $totalRequested,
                    'items' => $metaItems,
                ],
                'description' => "خصم نقاط بسبب إلغاء أصناف من الطلب رقم #{$order->id}",
                'created_by' => $this->resolveAdminUserId(),
            ]);

            return $actualApplied;
        });
    }

    /**
     * Deduct points for returned order items using snapshotted rates and previously deducted totals.
     *
     * @param  array<int, array<string, mixed>>  $returnSnapshots
     */
    public function deductPointsForReturnedItems(Order $order, array $returnSnapshots): int
    {
        if ($returnSnapshots === []) {
            return 0;
        }

        return DB::transaction(function () use ($order, $returnSnapshots) {
            $globalRate = $this->getGlobalRate();
            $deductions = [];
            $fractionalExacts = [];
            $metaRows = [];

            foreach ($returnSnapshots as $index => $snapshot) {
                $returnItem = $snapshot['return_item'];
                $orderItemPointsPercent = $snapshot['order_item_points_percent'] ?? null;
                $orderItemEarnedPoints = $snapshot['order_item_earned_points'] ?? null;
                $orderItemTotal = max(0.0, (float) ($snapshot['order_item_total'] ?? 0));
                $returnTotal = max(0.0, (float) ($snapshot['return_total'] ?? $returnItem->total));
                $previouslyDeducted = max(0, (int) ($snapshot['previously_deducted_points'] ?? 0));
                $isFinalReturn = (bool) ($snapshot['is_final_return'] ?? false);

                $isLegacy = $orderItemPointsPercent === null && $orderItemEarnedPoints === null;

                if ($isLegacy) {
                    $effectivePercent = $globalRate;
                    $fractionalExacts[$index] = $returnTotal * ($effectivePercent / 100);
                    $deductions[$index] = 0;
                    $cap = null;
                } else {
                    $effectivePercent = round((float) ($orderItemPointsPercent ?? 0), 2);
                    $remainingEarnable = $orderItemEarnedPoints !== null
                        ? max(0, (int) $orderItemEarnedPoints - $previouslyDeducted)
                        : null;

                    if ($isFinalReturn && $remainingEarnable !== null) {
                        $deductions[$index] = $remainingEarnable;
                        $cap = $remainingEarnable;
                    } else {
                        $exact = ($orderItemEarnedPoints !== null && $orderItemTotal > 0.0001)
                            ? ((int) $orderItemEarnedPoints) * ($returnTotal / $orderItemTotal)
                            : $returnTotal * ($effectivePercent / 100);

                        $fractionalExacts[$index] = $remainingEarnable !== null ? min((float) $remainingEarnable, $exact) : $exact;
                        $deductions[$index] = 0;
                        $cap = $remainingEarnable;
                    }
                }

                $metaRows[$index] = [
                    'return_item' => $returnItem,
                    'effective_percent' => $effectivePercent,
                    'return_total' => round($returnTotal, 2),
                    'is_final_return' => $isFinalReturn,
                    'is_legacy' => $isLegacy,
                    'cap' => $cap,
                ];
            }

            if ($fractionalExacts !== []) {
                $allocated = $this->allocateLargestRemainder($fractionalExacts);
                foreach ($allocated as $index => $points) {
                    $cap = $metaRows[$index]['cap'];
                    $deductions[$index] = $cap !== null ? min($cap, $points) : $points;
                }
            }

            $totalRequested = array_sum($deductions);

            $customer = Customer::query()->lockForUpdate()->findOrFail($order->customer_id);
            $balanceBefore = max(0, (int) $customer->rating_points);
            $balanceAfter = max(0, $balanceBefore - $totalRequested);
            $actualApplied = $balanceBefore - $balanceAfter;

            $remainingCap = $actualApplied;
            $metaItems = [];

            foreach ($metaRows as $index => $row) {
                $appliedForItem = min($deductions[$index], $remainingCap);
                $remainingCap -= $appliedForItem;

                $returnItem = $row['return_item'];
                $returnItem->points_percent = $row['effective_percent'];
                $returnItem->deducted_points = $appliedForItem;
                $returnItem->saveQuietly();

                $metaItems[] = [
                    'return_order_item_id' => $returnItem->id,
                    'product_id' => $returnItem->product_id,
                    'return_total' => $row['return_total'],
                    'points_percent' => $row['effective_percent'],
                    'requested_points' => $deductions[$index],
                    'deducted_points' => $appliedForItem,
                    'is_legacy' => $row['is_legacy'],
                    'is_final_return' => $row['is_final_return'],
                ];
            }

            if ($totalRequested <= 0) {
                return 0;
            }

            if ($actualApplied > 0) {
                $customer->rating_points = $balanceAfter;
                $customer->save();
            }

            CustomerPointsTransaction::create([
                'customer_id' => $customer->id,
                'type' => PointsTransactionType::ORDER_RETURNED,
                'points' => -$actualApplied,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'order_id' => $order->id,
                'reference_type' => Order::class,
                'reference_id' => $order->id,
                'meta' => [
                    'requested_deduction' => $totalRequested,
                    'clamped' => $actualApplied < $totalRequested,
                    'items' => $metaItems,
                ],
                'description' => "خصم نقاط بسبب مرتجع على الطلب رقم #{$order->id}",
                'created_by' => $this->resolveAdminUserId(),
            ]);

            return $actualApplied;
        });
    }

    /**
     * Restore points previously deducted for return items that are being removed.
     */
    public function restorePointsForRemovedReturns(Order $order, Collection $returnItems): int
    {
        $totalToRestore = (int) $returnItems->sum(fn ($item) => max(0, (int) ($item->deducted_points ?? 0)));
        if ($totalToRestore <= 0) {
            return 0;
        }

        return DB::transaction(function () use ($order, $returnItems, $totalToRestore) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($order->customer_id);
            $balanceBefore = (int) $customer->rating_points;
            $balanceAfter = $balanceBefore + $totalToRestore;

            $customer->rating_points = $balanceAfter;
            $customer->save();

            $isSingle = $returnItems->count() === 1;

            CustomerPointsTransaction::create([
                'customer_id' => $customer->id,
                'type' => PointsTransactionType::RETURN_REMOVED,
                'points' => $totalToRestore,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'order_id' => $order->id,
                'reference_type' => $isSingle ? ReturnOrderItem::class : Order::class,
                'reference_id' => $isSingle ? $returnItems->first()->id : $order->id,
                'meta' => [
                    'return_item_ids' => $returnItems->pluck('id')->values()->all(),
                ],
                'description' => "استرداد نقاط بعد حذف مرتجع من الطلب رقم #{$order->id}",
                'created_by' => $this->resolveAdminUserId(),
            ]);

            return $totalToRestore;
        });
    }

    /**
     * Atomically apply a manual points balance adjustment under a row lock.
     */
    public function applyManualAdjustment(
        Customer $customer,
        int $delta,
        ?User $admin = null,
        ?string $reason = null
    ): ?CustomerPointsTransaction {
        return DB::transaction(function () use ($customer, $delta, $admin, $reason) {
            $locked = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $balanceBefore = max(0, (int) $locked->rating_points);
            $balanceAfter = max(0, $balanceBefore + $delta);

            if ($balanceAfter === $balanceBefore) {
                return null;
            }

            $locked->rating_points = $balanceAfter;
            $locked->saveQuietly();

            return $this->recordManualAdjustment($locked, $balanceBefore, $balanceAfter, $admin, $reason);
        });
    }

    /**
     * Record a manual points balance adjustment performed by an administrator.
     */
    public function recordManualAdjustment(
        Customer $customer,
        int $balanceBefore,
        int $balanceAfter,
        ?User $admin = null,
        ?string $reason = null
    ): ?CustomerPointsTransaction {
        $delta = $balanceAfter - $balanceBefore;
        if ($delta === 0) {
            return null;
        }

        return CustomerPointsTransaction::create([
            'customer_id' => $customer->id,
            'type' => PointsTransactionType::MANUAL_ADJUSTMENT,
            'points' => $delta,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'order_id' => null,
            'reference_type' => $admin ? User::class : null,
            'reference_id' => $admin?->id,
            'description' => $reason ?: 'تعديل يدوي لرصيد النقاط من لوحة التحكم',
            'created_by' => $admin?->id ?? $this->resolveAdminUserId(),
        ]);
    }

    /**
     * Summary counts and percentages for the customer profile overview card.
     *
     * @return array{
     *     base_percent: float,
     *     max_percent: float,
     *     active_rules_count: int,
     *     brand_rules_count: int,
     *     category_rules_count: int,
     * }
     */
    public function getRulesSummary(?CarbonInterface $at = null): array
    {
        $display = $this->getActiveRulesForDisplay($at);
        $brandCount = count($display['brands']);
        $categoryCount = count($display['categories']);

        $allPercents = array_merge(
            [$display['base_percent']],
            array_column($display['brands'], 'points_percent'),
            array_column($display['categories'], 'points_percent'),
        );

        return [
            'base_percent' => $display['base_percent'],
            'max_percent' => $allPercents !== [] ? max($allPercents) : 0.0,
            'active_rules_count' => $brandCount + $categoryCount,
            'brand_rules_count' => $brandCount,
            'category_rules_count' => $categoryCount,
        ];
    }

    /**
     * Retrieve currently active rules attached to active brands and categories for storefront display.
     *
     * @return array{
     *     base_percent: float,
     *     brands: array<int, array<string, mixed>>,
     *     categories: array<int, array<string, mixed>>,
     * }
     */
    public function getActiveRulesForDisplay(?CarbonInterface $at = null): array
    {
        $rules = RatingPointsRule::query()
            ->activeNow($at)
            ->with('ruleable')
            ->get();

        $brands = [];
        $categories = [];

        foreach ($rules as $rule) {
            $target = $rule->ruleable;
            if ($target === null || ! (bool) $target->is_active) {
                continue;
            }

            $isBrand = $rule->ruleable_type === Brand::class;
            $entry = [
                'id' => (int) $rule->id,
                'ruleable_id' => (int) $rule->ruleable_id,
                'name' => (string) $target->name,
                'image' => $target->image,
                'points_percent' => (float) $rule->points_percent,
                'description' => $rule->description,
                'starts_at' => $rule->starts_at?->toIso8601String(),
                'ends_at' => $rule->ends_at?->toIso8601String(),
                'href' => $isBrand
                    ? "/product-list?model=brand&id={$rule->ruleable_id}"
                    : "/product-list?model=category&id={$rule->ruleable_id}",
            ];

            if ($isBrand) {
                $brands[] = $entry;
            } else {
                $categories[] = $entry;
            }
        }

        $sorter = static fn (array $a, array $b): int => ($b['points_percent'] <=> $a['points_percent']) ?: strcmp($a['name'], $b['name']);
        usort($brands, $sorter);
        usort($categories, $sorter);

        return [
            'base_percent' => $this->getGlobalRate(),
            'brands' => $brands,
            'categories' => $categories,
        ];
    }

    /**
     * @deprecated Use awardPointsForOrderItems() for per-item snapshotting and ledger tracking.
     */
    public function addPoints(Customer $customer, float $total): bool
    {
        return DB::transaction(function () use ($customer, $total) {
            $locked = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $ratingPointsPercent = $this->getGlobalRate();
            $pointsToAdd = (int) round(max(0.0, $total) * ($ratingPointsPercent / 100));
            $locked->rating_points = (int) $locked->rating_points + $pointsToAdd;
            $saved = $locked->save();
            $customer->rating_points = $locked->rating_points;

            return $saved;
        });
    }

    /**
     * @deprecated Use deductPointsForCancelledItems() or deductPointsForReturnedItems().
     */
    public function removePoints(Customer $customer, float $total): bool
    {
        return DB::transaction(function () use ($customer, $total) {
            $locked = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $ratingPointsPercent = $this->getGlobalRate();
            $pointsToRemove = (int) round(max(0.0, $total) * ($ratingPointsPercent / 100));
            $locked->rating_points = max(0, (int) $locked->rating_points - $pointsToRemove);
            $saved = $locked->save();
            $customer->rating_points = $locked->rating_points;

            return $saved;
        });
    }

    private function getGlobalRate(): float
    {
        return max(0.0, (float) settings(SettingKey::RATING_POINTS_PERCENT, 0));
    }

    /**
     * Cache all enabled rules and evaluate starts_at/ends_at windows in memory so time changes never serve stale rules.
     *
     * @return array<string, array<int, array{id: int, points_percent: float, starts_at: int|null, ends_at: int|null}>>
     */
    private function getActiveRulesMap(): array
    {
        return Cache::remember(RatingPointsRule::ACTIVE_RULES_CACHE_KEY, self::CACHE_TTL_SECONDS, function () {
            $map = [
                Brand::class => [],
                Category::class => [],
            ];

            $rules = RatingPointsRule::query()
                ->where('is_active', true)
                ->get(['id', 'ruleable_type', 'ruleable_id', 'points_percent', 'starts_at', 'ends_at']);

            foreach ($rules as $rule) {
                $map[$rule->ruleable_type][(int) $rule->ruleable_id] = [
                    'id' => (int) $rule->id,
                    'points_percent' => max(0.0, (float) $rule->points_percent),
                    'starts_at' => $rule->starts_at?->getTimestamp(),
                    'ends_at' => $rule->ends_at?->getTimestamp(),
                ];
            }

            return $map;
        });
    }

    /**
     * @return array<int, int|null>
     */
    private function getCategoryParentMap(): array
    {
        return Cache::remember(Category::PARENT_MAP_CACHE_KEY, self::CACHE_TTL_SECONDS, function () {
            return Category::query()
                ->pluck('parent_id', 'id')
                ->mapWithKeys(fn ($parentId, $id) => [(int) $id => $parentId !== null ? (int) $parentId : null])
                ->all();
        });
    }

    /**
     * @param  array{id: int, points_percent: float, starts_at: int|null, ends_at: int|null}  $entry
     */
    private function isRuleEntryActive(array $entry, int $timestamp): bool
    {
        if ($entry['starts_at'] !== null && $entry['starts_at'] > $timestamp) {
            return false;
        }

        if ($entry['ends_at'] !== null && $entry['ends_at'] < $timestamp) {
            return false;
        }

        return true;
    }

    /**
     * Largest Remainder (Hamilton) allocation so integer parts always sum to the rounded total.
     *
     * @param  array<int|string, float>  $exactValues
     * @return array<int|string, int>
     */
    private function allocateLargestRemainder(array $exactValues): array
    {
        if ($exactValues === []) {
            return [];
        }

        $normalized = [];
        $totalExact = 0.0;

        foreach ($exactValues as $key => $value) {
            $clean = max(0.0, round((float) $value, 8));
            $normalized[$key] = $clean;
            $totalExact += $clean;
        }

        $targetTotal = (int) round(round($totalExact, 8), 0, PHP_ROUND_HALF_UP);
        $allocated = [];
        $remainders = [];
        $floorSum = 0;

        foreach ($normalized as $key => $clean) {
            $floor = (int) floor($clean);
            $allocated[$key] = $floor;
            $remainders[$key] = $clean - $floor;
            $floorSum += $floor;
        }

        $leftover = $targetTotal - $floorSum;

        if ($leftover > 0) {
            $keys = array_keys($remainders);
            usort($keys, fn ($a, $b) => $remainders[$b] <=> $remainders[$a]);

            $count = count($keys);
            for ($i = 0; $i < $leftover && $i < $count; $i++) {
                $allocated[$keys[$i]]++;
            }
        }

        return $allocated;
    }

    private function resolveAdminUserId(): ?int
    {
        $webUser = auth()->guard('web')->user();

        return $webUser instanceof User ? (int) $webUser->id : null;
    }
}
