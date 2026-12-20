<?php

namespace App\Services\Reports;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerWithdrawalsReportService
{
    public const TIMEZONE = 'Africa/Cairo';

    public const RANGE_TODAY = 'today';
    public const RANGE_YESTERDAY = 'yesterday';
    public const RANGE_THIS_WEEK = 'this_week';
    public const RANGE_THIS_MONTH = 'this_month';
    public const RANGE_LAST_MONTH = 'last_month';
    public const RANGE_LAST_3_MONTHS = 'last_3_months';
    public const RANGE_LAST_6_MONTHS = 'last_6_months';
    public const RANGE_THIS_YEAR = 'this_year';
    public const RANGE_ALL_TIME = 'all_time';
    public const RANGE_CUSTOM = 'custom';

    public const BASIS_ORDER_DATE = 'order_date';
    public const BASIS_RETURN_DATE = 'return_date';

    public const TAB_WITHDRAWING = 'withdrawing';
    public const TAB_ALL = 'all';
    public const TAB_WITH_RETURNS = 'with_returns';

    /**
     * @return array<string, string>
     */
    public static function dateRangeOptions(): array
    {
        return [
            self::RANGE_TODAY => 'اليوم',
            self::RANGE_YESTERDAY => 'أمس',
            self::RANGE_THIS_WEEK => 'هذا الأسبوع',
            self::RANGE_THIS_MONTH => 'هذا الشهر',
            self::RANGE_LAST_MONTH => 'الشهر الماضي',
            self::RANGE_LAST_3_MONTHS => 'آخر 3 أشهر',
            self::RANGE_LAST_6_MONTHS => 'آخر 6 أشهر',
            self::RANGE_THIS_YEAR => 'هذا العام',
            self::RANGE_ALL_TIME => 'كل الفترات',
            self::RANGE_CUSTOM => 'فترة مخصصة',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function returnDateBasisOptions(): array
    {
        return [
            self::BASIS_ORDER_DATE => 'تاريخ الطلب',
            self::BASIS_RETURN_DATE => 'تاريخ المرتجع',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function defaultStatuses(): array
    {
        return [
            OrderStatus::PENDING->value,
            OrderStatus::PREPARING->value,
            OrderStatus::OUT_FOR_DELIVERY->value,
            OrderStatus::DELIVERED->value,
        ];
    }

    /**
     * Normalize raw filter state (Filament filter array, URL query params, etc.)
     * into Cairo-aware UTC boundaries and user-scoped area constraints.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public function parseFilters(array $raw = [], ?User $user = null): array
    {
        if (isset($raw['report_filter']) && is_array($raw['report_filter'])) {
            $raw = array_merge($raw, $raw['report_filter']);
        }

        $dateRangeOptions = self::dateRangeOptions();
        $dateRange = (string) ($raw['date_range'] ?? self::RANGE_THIS_MONTH);
        if (! array_key_exists($dateRange, $dateRangeOptions)) {
            $dateRange = self::RANGE_THIS_MONTH;
        }

        $isAllTime = $dateRange === self::RANGE_ALL_TIME;
        if ($isAllTime) {
            $startCairo = null;
            $endCairo = null;
        } else {
            [$startCairo, $endCairo] = $this->resolveCairoRange(
                $dateRange,
                isset($raw['start_date']) ? (string) $raw['start_date'] : null,
                isset($raw['end_date']) ? (string) $raw['end_date'] : null,
            );
        }

        $customerIds = $this->normalizeIds($raw['customer_id'] ?? null);
        $requestedAreaIds = $this->normalizeIds($raw['area_id'] ?? null);
        $govIds = $this->normalizeIds($raw['gov_id'] ?? null);
        $cityIds = $this->normalizeIds($raw['city_id'] ?? null);
        $businessTypeIds = $this->normalizeIds($raw['business_type_id'] ?? null);
        $brandIds = $this->normalizeIds($raw['brand_id'] ?? null);
        $categoryIds = $this->normalizeIds($raw['category_id'] ?? null);
        $productIds = $this->normalizeIds($raw['product_id'] ?? null);

        $allStatusValues = array_map(fn (OrderStatus $status) => $status->value, OrderStatus::cases());
        $rawStatus = $raw['status'] ?? null;
        $statusExplicit = false;

        if ($rawStatus === 'all') {
            $statuses = $allStatusValues;
            $statusExplicit = true;
        } elseif ($rawStatus !== null && $rawStatus !== '' && $rawStatus !== []) {
            $candidate = is_string($rawStatus) ? explode(',', $rawStatus) : (array) $rawStatus;
            $statuses = collect($candidate)
                ->map(fn ($value) => trim((string) $value))
                ->filter(fn (string $value) => in_array($value, $allStatusValues, true))
                ->unique()
                ->values()
                ->all();

            if (! empty($statuses)) {
                $sortedNormalized = $statuses;
                $sortedDefaults = self::defaultStatuses();
                sort($sortedNormalized);
                sort($sortedDefaults);
                // Treating the default non-cancelled list as implicit keeps fully cancelled orders in total_cancelled
                $statusExplicit = $sortedNormalized !== $sortedDefaults;
            } else {
                $statuses = self::defaultStatuses();
            }
        } else {
            $statuses = self::defaultStatuses();
        }

        $returnDateBasis = (string) ($raw['return_date_basis'] ?? self::BASIS_ORDER_DATE);
        if (! in_array($returnDateBasis, [self::BASIS_ORDER_DATE, self::BASIS_RETURN_DATE], true)) {
            $returnDateBasis = self::BASIS_ORDER_DATE;
        }

        $tab = (string) ($raw['tab'] ?? self::TAB_WITHDRAWING);
        if (! in_array($tab, [self::TAB_WITHDRAWING, self::TAB_ALL, self::TAB_WITH_RETURNS], true)) {
            $tab = self::TAB_WITHDRAWING;
        }

        $trashed = (string) ($raw['trashed'] ?? '');
        if (! in_array($trashed, ['', 'with', 'only'], true)) {
            $trashed = '';
        }

        // Enforce user area scoping
        $scopedAreaIds = $user
            ? $user->areas()->pluck('areas.id')->map(fn ($id) => (int) $id)->all()
            : [];
        $isAreaRestricted = ! empty($scopedAreaIds);

        if ($isAreaRestricted) {
            $effectiveAreaIds = ! empty($requestedAreaIds)
                ? array_values(array_intersect($requestedAreaIds, $scopedAreaIds))
                : $scopedAreaIds;
        } else {
            $effectiveAreaIds = ! empty($requestedAreaIds) ? $requestedAreaIds : null;
        }

        return [
            'date_range' => $dateRange,
            'period_label' => $dateRangeOptions[$dateRange],
            'is_all_time' => $isAllTime,
            'start_date' => $startCairo?->toDateString(),
            'end_date' => $endCairo?->toDateString(),
            'start_cairo' => $startCairo,
            'end_cairo' => $endCairo,
            'start_utc' => $startCairo?->copy()->utc(),
            'end_utc' => $endCairo?->copy()->utc(),
            'customer_id' => $customerIds,
            'area_id' => $requestedAreaIds,
            'gov_id' => $govIds,
            'city_id' => $cityIds,
            'business_type_id' => $businessTypeIds,
            'brand_id' => $brandIds,
            'category_id' => $categoryIds,
            'product_id' => $productIds,
            'status' => $statuses,
            'status_explicit' => $statusExplicit,
            'include_cancelled' => in_array(OrderStatus::CANCELLED->value, $statuses, true),
            'return_date_basis' => $returnDateBasis,
            'tab' => $tab,
            'trashed' => $trashed,
            'has_product_filter' => ! empty($brandIds) || ! empty($categoryIds) || ! empty($productIds),
            'scoped_area_ids' => $scopedAreaIds,
            'is_area_restricted' => $isAreaRestricted,
            'effective_area_ids' => $effectiveAreaIds,
        ];
    }

    /**
     * Format the period label cleanly for badges, indicators, and section titles.
     *
     * @param  array<string, mixed>  $filters
     */
    public function formatPeriodLabel(array $filters): string
    {
        if (! empty($filters['is_all_time']) || empty($filters['start_date']) || empty($filters['end_date'])) {
            return (string) ($filters['period_label'] ?? self::dateRangeOptions()[self::RANGE_ALL_TIME]);
        }

        return "{$filters['period_label']} ({$filters['start_date']} إلى {$filters['end_date']})";
    }

    /**
     * Convert parsed filters into clean URL query parameters.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function toQueryParams(array $filters): array
    {
        $params = [
            'date_range' => $filters['date_range'] ?? self::RANGE_THIS_MONTH,
            'return_date_basis' => $filters['return_date_basis'] ?? self::BASIS_ORDER_DATE,
        ];

        if (($filters['date_range'] ?? null) === self::RANGE_CUSTOM) {
            $params['start_date'] = $filters['start_date'] ?? null;
            $params['end_date'] = $filters['end_date'] ?? null;
        }

        foreach (['customer_id', 'area_id', 'gov_id', 'city_id', 'business_type_id', 'brand_id', 'category_id', 'product_id'] as $key) {
            if (! empty($filters[$key])) {
                $params[$key] = array_values($filters[$key]);
            }
        }

        if (! empty($filters['status_explicit']) && ! empty($filters['status'])) {
            $params['status'] = array_values($filters['status']);
        }

        if (! empty($filters['trashed'])) {
            $params['trashed'] = $filters['trashed'];
        }

        if (! empty($filters['tab']) && $filters['tab'] !== self::TAB_WITHDRAWING) {
            $params['tab'] = $filters['tab'];
        }

        return array_filter($params, fn ($value) => $value !== null && $value !== '' && $value !== []);
    }

    /**
     * Apply the customer withdrawals summary projection and 4 keyed leftJoinSub
     * subqueries to a Customer Eloquent Builder.
     *
     * @param  array<string, mixed>  $filters
     */
    public function applySummaryQuery(Builder $query, array $filters, bool $applyTrashed = false): Builder
    {
        if ($applyTrashed) {
            $this->applyTrashedScope($query, $filters['trashed'] ?? '');
        }

        $this->applyCustomerAttributeFilters($query, $filters);

        $ordersSub = $this->buildCustomerOrdersSubquery($filters);
        $itemsSub = $this->buildCustomerItemsSubquery($filters);
        $returnsSub = $this->buildCustomerReturnsSubquery($filters);
        $cancelsSub = $this->buildCustomerCancelsSubquery($filters);

        $netWithdrawalsSql = '(COALESCE(cw_items.gross_withdrawals, 0) - COALESCE(cw_orders.total_discounts, 0) - COALESCE(cw_returns.total_returns, 0))';
        $netProfitSql = '(COALESCE(cw_items.gross_profit, 0) - COALESCE(cw_returns.returns_profit, 0) - COALESCE(cw_orders.total_discounts, 0))';

        $query->select([
            'customers.*',
            DB::raw('COALESCE(cw_orders.orders_count, 0) as orders_count'),
            DB::raw('COALESCE(cw_orders.total_discounts, 0) as total_discounts'),
            DB::raw('cw_orders.last_order_at as last_order_at'),
            DB::raw('COALESCE(cw_items.gross_withdrawals, 0) as gross_withdrawals'),
            DB::raw('COALESCE(cw_items.gross_packets, 0) - COALESCE(cw_returns.return_packets, 0) as net_packets_qty'),
            DB::raw('COALESCE(cw_items.gross_pieces, 0) - COALESCE(cw_returns.return_pieces, 0) as net_pieces_qty'),
            DB::raw('COALESCE(cw_returns.total_returns, 0) as total_returns'),
            DB::raw('COALESCE(cw_cancels.total_cancelled, 0) as total_cancelled'),
            DB::raw("{$netWithdrawalsSql} as net_withdrawals"),
            DB::raw("{$netProfitSql} as net_profit"),
            DB::raw("CASE WHEN {$netWithdrawalsSql} > 0 THEN ({$netProfitSql} / {$netWithdrawalsSql}) * 100 ELSE 0 END as net_profit_percent"),
        ])
            ->leftJoinSub($ordersSub, 'cw_orders', 'customers.id', '=', 'cw_orders.customer_id')
            ->leftJoinSub($itemsSub, 'cw_items', 'customers.id', '=', 'cw_items.customer_id')
            ->leftJoinSub($returnsSub, 'cw_returns', 'customers.id', '=', 'cw_returns.customer_id')
            ->leftJoinSub($cancelsSub, 'cw_cancels', 'customers.id', '=', 'cw_cancels.customer_id');

        $tab = $filters['tab'] ?? self::TAB_WITHDRAWING;

        if ($tab === self::TAB_WITHDRAWING) {
            $query->where(function (Builder $q): void {
                $q->whereRaw('COALESCE(cw_orders.orders_count, 0) > 0')
                    ->orWhereRaw('COALESCE(cw_returns.total_returns, 0) > 0');
            });
        } elseif ($tab === self::TAB_WITH_RETURNS) {
            $query->whereRaw('COALESCE(cw_returns.total_returns, 0) > 0');
        }

        return $query;
    }

    /**
     * Compute aggregate KPI statistics via a derived table wrapping the summary query.
     *
     * @return array<string, int|float>
     */
    public function getSummaryStats(Builder $summaryQuery): array
    {
        // Clear limit and offset directly because offset(null) compiles to OFFSET 0, which MariaDB 10.4 rejects in subqueries
        $baseQuery = $summaryQuery->clone()->reorder()->toBase();
        $baseQuery->limit = null;
        $baseQuery->offset = null;

        $row = DB::query()
            ->fromSub($baseQuery, 'cw_summary')
            ->selectRaw('COUNT(*) as customers_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN orders_count > 0 THEN 1 ELSE 0 END), 0) as active_customers_count')
            ->selectRaw('COALESCE(SUM(orders_count), 0) as total_orders')
            ->selectRaw('COALESCE(SUM(gross_withdrawals), 0) as gross_withdrawals')
            ->selectRaw('COALESCE(SUM(total_discounts), 0) as total_discounts')
            ->selectRaw('COALESCE(SUM(total_returns), 0) as total_returns')
            ->selectRaw('COALESCE(SUM(total_cancelled), 0) as total_cancelled')
            ->selectRaw('COALESCE(SUM(net_withdrawals), 0) as net_withdrawals')
            ->selectRaw('COALESCE(SUM(net_profit), 0) as net_profit')
            ->first();

        $netWithdrawals = (float) ($row->net_withdrawals ?? 0);
        $netProfit = (float) ($row->net_profit ?? 0);

        return [
            'customers_count' => (int) ($row->customers_count ?? 0),
            'active_customers_count' => (int) ($row->active_customers_count ?? 0),
            'total_orders' => (int) ($row->total_orders ?? 0),
            'gross_withdrawals' => round((float) ($row->gross_withdrawals ?? 0), 2),
            'total_discounts' => round((float) ($row->total_discounts ?? 0), 2),
            'total_returns' => round((float) ($row->total_returns ?? 0), 2),
            'total_cancelled' => round((float) ($row->total_cancelled ?? 0), 2),
            'net_withdrawals' => round($netWithdrawals, 2),
            'net_profit' => round($netProfit, 2),
            'net_profit_percent' => $netWithdrawals > 0 ? round(($netProfit / $netWithdrawals) * 100, 2) : 0.0,
        ];
    }

    /**
     * Fetch a single customer's period summary metrics using the exact same SQL logic.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getCustomerPeriodSummary(Customer $customer, array $filters): array
    {
        $summaryFilters = array_merge($filters, [
            'tab' => self::TAB_ALL,
            'customer_id' => [$customer->id],
        ]);

        $record = $this->applySummaryQuery(
            Customer::query()->withoutGlobalScopes([SoftDeletingScope::class]),
            $summaryFilters
        )->first();

        $grossWithdrawals = (float) ($record->gross_withdrawals ?? 0);
        $totalDiscounts = (float) ($record->total_discounts ?? 0);
        $totalReturns = (float) ($record->total_returns ?? 0);
        $totalCancelled = (float) ($record->total_cancelled ?? 0);
        $netWithdrawals = (float) ($record->net_withdrawals ?? 0);
        $netProfit = (float) ($record->net_profit ?? 0);

        return [
            'orders_count' => (int) ($record->orders_count ?? 0),
            'net_packets_qty' => (int) ($record->net_packets_qty ?? 0),
            'net_pieces_qty' => (int) ($record->net_pieces_qty ?? 0),
            'net_qty_display' => $this->formatQuantity((int) ($record->net_packets_qty ?? 0), (int) ($record->net_pieces_qty ?? 0)),
            'gross_withdrawals' => round($grossWithdrawals, 2),
            'total_discounts' => round($totalDiscounts, 2),
            'total_returns' => round($totalReturns, 2),
            'total_cancelled' => round($totalCancelled, 2),
            'net_withdrawals' => round($netWithdrawals, 2),
            'net_profit' => round($netProfit, 2),
            'net_profit_percent' => $netWithdrawals > 0 ? round(($netProfit / $netWithdrawals) * 100, 2) : 0.0,
            'last_order_at' => $record?->last_order_at
                ? Carbon::parse($record->last_order_at)->setTimezone(self::TIMEZONE)->format('Y-m-d h:i A')
                : null,
        ];
    }

    /**
     * Build invoice-by-invoice ledger query for a single customer.
     *
     * @param  array<string, mixed>  $filters
     */
    public function getCustomerOrdersQuery(Customer $customer, array $filters): Builder
    {
        $query = Order::query()->where('orders.customer_id', $customer->id);

        return $this->applyOrdersLedgerToQuery($query, $filters);
    }

    /**
     * Build invoice-by-invoice ledger query across multiple customers.
     *
     * @param  array<string, mixed>  $filters
     */
    public function getMultiCustomerOrdersQuery(array $filters): Builder
    {
        $query = Order::query()
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->with(['customer.area', 'customer.businessType', 'driver']);

        $this->applyTrashedScope($query, $filters['trashed'] ?? '', 'customers');
        $this->applyCustomerAttributeFilters($query, $filters, 'customers');

        return $this->applyOrdersLedgerToQuery($query, $filters);
    }

    /**
     * Apply invoice-level ledger subqueries and filters onto an Order Builder.
     * Ensures sums reconcile exactly with applySummaryQuery().
     *
     * @param  array<string, mixed>  $filters
     */
    public function applyOrdersLedgerToQuery(Builder $query, array $filters): Builder
    {
        $isAllTime = ! empty($filters['is_all_time']);
        $startUtc = $filters['start_utc'];
        $endUtc = $filters['end_utc'];
        $statuses = $filters['status'];
        $hasProductFilter = (bool) $filters['has_product_filter'];
        $isReturnDateBasis = $filters['return_date_basis'] === self::BASIS_RETURN_DATE;

        $oiSub = DB::table('order_items')
            ->join('orders as o_oi', 'o_oi.id', '=', 'order_items.order_id')
            ->whereIn('o_oi.status', $statuses)
            ->select('order_items.order_id')
            ->selectRaw('COALESCE(SUM(order_items.total), 0) as gross_total')
            ->selectRaw('COALESCE(SUM(order_items.profit), 0) as gross_profit')
            ->selectRaw('COALESCE(SUM(order_items.packets_quantity), 0) as items_packets_qty')
            ->selectRaw('COALESCE(SUM(order_items.piece_quantity), 0) as items_pieces_qty')
            ->groupBy('order_items.order_id');
        if (! $isAllTime) {
            $oiSub->whereBetween('o_oi.created_at', [$startUtc, $endUtc]);
        }
        $this->applyProductFiltersToItemsTable($oiSub, $filters, 'order_items');

        $riSub = DB::table('return_order_items')
            ->join('orders as o_ri', 'o_ri.id', '=', 'return_order_items.order_id')
            ->select('return_order_items.order_id')
            ->selectRaw('COALESCE(SUM(return_order_items.total), 0) as returns_total')
            ->selectRaw('COALESCE(SUM(return_order_items.profit), 0) as returns_profit')
            ->selectRaw('COALESCE(SUM(return_order_items.packets_quantity), 0) as return_packets_qty')
            ->selectRaw('COALESCE(SUM(return_order_items.piece_quantity), 0) as return_pieces_qty')
            ->groupBy('return_order_items.order_id');
        $this->applyDateAndStatusToReturnItems($riSub, $filters, 'return_order_items', 'o_ri');
        $this->applyProductFiltersToItemsTable($riSub, $filters, 'return_order_items');

        $ciSub = DB::table('cancelled_order_items')
            ->join('orders as o_ci', 'o_ci.id', '=', 'cancelled_order_items.order_id')
            ->select('cancelled_order_items.order_id')
            ->selectRaw('COALESCE(SUM(cancelled_order_items.total), 0) as cancelled_total')
            ->groupBy('cancelled_order_items.order_id');
        $this->applyDateAndStatusToCancelItems($ciSub, $filters, 'cancelled_order_items', 'o_ci');
        $this->applyProductFiltersToItemsTable($ciSub, $filters, 'cancelled_order_items');

        // Only count orders.discount when the order itself falls inside the selected date range and status
        $statusPlaceholders = implode(',', array_fill(0, count($statuses), '?'));
        if ($isAllTime) {
            $inRangeExpr = "CASE WHEN orders.status IN ({$statusPlaceholders}) THEN 1 ELSE 0 END";
            $inRangeBindings = $statuses;
        } else {
            $inRangeStart = $startUtc->toDateTimeString();
            $inRangeEnd = $endUtc->toDateTimeString();
            $inRangeExpr = "CASE WHEN orders.created_at BETWEEN ? AND ? AND orders.status IN ({$statusPlaceholders}) THEN 1 ELSE 0 END";
            $inRangeBindings = array_merge([$inRangeStart, $inRangeEnd], $statuses);
        }

        if ($hasProductFilter) {
            $effectiveDiscountSql = "CASE WHEN ({$inRangeExpr}) = 1 AND orders.total > 0 THEN orders.discount * ((COALESCE(cw_oi.gross_total, 0) * 1.0) / orders.total) ELSE 0 END";
        } else {
            $effectiveDiscountSql = "CASE WHEN ({$inRangeExpr}) = 1 THEN orders.discount ELSE 0 END";
        }

        $grossSql = 'COALESCE(cw_oi.gross_total, 0)';
        $returnsSql = 'COALESCE(cw_ri.returns_total, 0)';
        $cancelledSql = 'COALESCE(cw_ci.cancelled_total, 0)';
        $netTotalSql = "({$grossSql} - ({$effectiveDiscountSql}) - {$returnsSql})";
        $netProfitSql = "(COALESCE(cw_oi.gross_profit, 0) - COALESCE(cw_ri.returns_profit, 0) - ({$effectiveDiscountSql}))";

        $query->select([
            'orders.*',
            DB::raw("{$grossSql} as gross_total"),
            // Prefix with ledger_ so Order accessors (returnsTotal, netTotal, netProfit) do not shadow SQL expressions
            DB::raw("{$returnsSql} as ledger_returns_total"),
            DB::raw("{$cancelledSql} as cancelled_total"),
            DB::raw('COALESCE(cw_oi.items_packets_qty, 0) - COALESCE(cw_ri.return_packets_qty, 0) as net_packets_qty'),
            DB::raw('COALESCE(cw_oi.items_pieces_qty, 0) - COALESCE(cw_ri.return_pieces_qty, 0) as net_pieces_qty'),
        ])
            ->selectRaw("({$effectiveDiscountSql}) as effective_discount", $inRangeBindings)
            ->selectRaw("{$netTotalSql} as ledger_net_total", $inRangeBindings)
            ->selectRaw("{$netProfitSql} as ledger_net_profit", $inRangeBindings)
            ->leftJoinSub($oiSub, 'cw_oi', 'orders.id', '=', 'cw_oi.order_id')
            ->leftJoinSub($riSub, 'cw_ri', 'orders.id', '=', 'cw_ri.order_id')
            ->leftJoinSub($ciSub, 'cw_ci', 'orders.id', '=', 'cw_ci.order_id');

        if ($isReturnDateBasis) {
            $query->where(function (Builder $q) use ($isAllTime, $startUtc, $endUtc, $statuses): void {
                $q->where(function (Builder $orderQ) use ($isAllTime, $startUtc, $endUtc, $statuses): void {
                    if (! $isAllTime) {
                        $orderQ->whereBetween('orders.created_at', [$startUtc, $endUtc]);
                    }
                    $orderQ->whereIn('orders.status', $statuses);
                })->orWhereRaw('COALESCE(cw_ri.returns_total, 0) > 0');
            });
        } else {
            if (! $isAllTime) {
                $query->whereBetween('orders.created_at', [$startUtc, $endUtc]);
            }
            $query->whereIn('orders.status', $statuses);
        }

        if ($hasProductFilter) {
            $query->where(function (Builder $q): void {
                $q->whereRaw('COALESCE(cw_oi.gross_total, 0) > 0')
                    ->orWhereRaw('COALESCE(cw_ri.returns_total, 0) > 0');
            });
        }

        return $query;
    }

    /**
     * Build product/brand/category breakdown query keyed by products.id for a single customer.
     *
     * @param  array<string, mixed>  $filters
     */
    public function getCustomerProductsQuery(Customer $customer, array $filters): Builder
    {
        return $this->buildProductsBreakdownQuery($filters, [$customer->id]);
    }

    /**
     * Build product/brand/category breakdown query keyed by products.id across multiple customers.
     *
     * @param  array<string, mixed>  $filters
     */
    public function getMultiCustomerProductsQuery(array $filters): Builder
    {
        return $this->buildProductsBreakdownQuery($filters, null);
    }

    /**
     * Build detailed row-by-row order items query for a single customer.
     *
     * @param  array<string, mixed>  $filters
     */
    public function getCustomerItemTransactionsQuery(Customer $customer, array $filters): Builder
    {
        $query = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('orders.customer_id', $customer->id)
            ->whereIn('orders.status', $filters['status'])
            ->select([
                'order_items.*',
                DB::raw('orders.created_at as order_created_at'),
                DB::raw('orders.status as order_status'),
                DB::raw('products.name as product_name'),
                DB::raw('products.barcode as product_barcode'),
                DB::raw('brands.name as brand_name'),
                DB::raw('categories.name as category_name'),
            ]);

        if (empty($filters['is_all_time'])) {
            $query->whereBetween('orders.created_at', [$filters['start_utc'], $filters['end_utc']]);
        }

        if (! empty($filters['product_id'])) {
            $query->whereIn('order_items.product_id', $filters['product_id']);
        }

        if (! empty($filters['brand_id'])) {
            $query->whereIn('products.brand_id', $filters['brand_id']);
        }

        if (! empty($filters['category_id'])) {
            $query->whereIn('products.category_id', $filters['category_id']);
        }

        return $query;
    }

    /**
     * Stream a UTF-8 BOM CSV response using League\Csv\Writer when available,
     * falling back to native fputcsv().
     *
     * @param  array<int, string>  $headers
     * @param  iterable<int, array<int, mixed>>  $rows
     */
    public function streamCsv(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        $safeFilename = preg_replace('/[^A-Za-z0-9_\-.]/', '_', $filename) ?: 'customer_withdrawals.csv';

        return response()->streamDownload(function () use ($headers, $rows): void {
            $handle = fopen('php://output', 'wb');
            if ($handle === false) {
                return;
            }

            // Emit UTF-8 BOM for proper Arabic rendering in Excel
            fwrite($handle, "\xEF\xBB\xBF");

            if (class_exists(\League\Csv\Writer::class)) {
                $writer = \League\Csv\Writer::createFromStream($handle);
                $writer->insertOne(array_map([$this, 'sanitizeCsvCell'], $headers));
                foreach ($rows as $row) {
                    $writer->insertOne(array_map([$this, 'sanitizeCsvCell'], $row));
                }
            } else {
                fputcsv($handle, array_map([$this, 'sanitizeCsvCell'], $headers));
                foreach ($rows as $row) {
                    fputcsv($handle, array_map([$this, 'sanitizeCsvCell'], $row));
                }
            }

            fclose($handle);
        }, $safeFilename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function streamSummaryCsv(array $filters, bool $canViewProfits): StreamedResponse
    {
        $query = $this->applySummaryQuery(
            Customer::query()
                ->withoutGlobalScopes([SoftDeletingScope::class])
                ->with(['area:id,name', 'businessType:id,name']),
            $filters,
            applyTrashed: true
        )->orderByDesc('net_withdrawals')->orderBy('customers.id');

        $headers = [
            'رقم العميل',
            'اسم العميل',
            'الهاتف',
            'المنطقة',
            'نوع النشاط',
            'عدد الطلبات',
            'صافي الكمية',
            'إجمالي المسحوبات',
            'الخصومات',
            'المرتجعات',
            'الملغى (للعلم فقط)',
            'صافي المسحوبات',
        ];

        if ($canViewProfits) {
            $headers[] = 'صافي الربح';
            $headers[] = 'نسبة صافي الربح %';
        }

        $headers[] = 'آخر طلب';

        $rows = (function () use ($query, $canViewProfits) {
            // Use lazy() instead of cursor() so Eloquent preserves eager-loaded relations and avoids N+1 queries
            foreach ($query->lazy(500) as $record) {
                $row = [
                    $record->id,
                    $record->name,
                    $record->phone,
                    $record->area?->name ?? '-',
                    $record->businessType?->name ?? '-',
                    (int) $record->orders_count,
                    $this->formatQuantity((int) $record->net_packets_qty, (int) $record->net_pieces_qty),
                    number_format((float) $record->gross_withdrawals, 2, '.', ''),
                    number_format((float) $record->total_discounts, 2, '.', ''),
                    number_format((float) $record->total_returns, 2, '.', ''),
                    number_format((float) $record->total_cancelled, 2, '.', ''),
                    number_format((float) $record->net_withdrawals, 2, '.', ''),
                ];

                if ($canViewProfits) {
                    $row[] = number_format((float) $record->net_profit, 2, '.', '');
                    $row[] = number_format((float) $record->net_profit_percent, 2, '.', '');
                }

                $row[] = $record->last_order_at
                    ? Carbon::parse($record->last_order_at)->setTimezone(self::TIMEZONE)->format('Y-m-d h:i A')
                    : '-';

                yield $row;
            }
        })();

        return $this->streamCsv('customer_withdrawals_summary_' . now(self::TIMEZONE)->format('Ymd_His') . '.csv', $headers, $rows);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function streamInvoicesCsv(array $filters, bool $canViewProfits, ?Customer $customer = null): StreamedResponse
    {
        $query = $customer
            ? $this->getCustomerOrdersQuery($customer, $filters)->with(['customer.area', 'driver'])
            : $this->getMultiCustomerOrdersQuery($filters);

        $query->orderByDesc('orders.created_at')->orderByDesc('orders.id');

        $headers = [
            'رقم الطلب',
            'العميل',
            'المنطقة',
            'تاريخ الطلب (القاهرة)',
            'الحالة',
            'المندوب',
            'صافي الكمية',
            'إجمالي المسحوبات',
            'الخصم',
            'المرتجعات',
            'الملغى (للعلم فقط)',
            'صافي المسحوبات',
        ];

        if ($canViewProfits) {
            $headers[] = 'صافي الربح';
        }

        $headers[] = 'ملاحظات';

        $rows = (function () use ($query, $canViewProfits) {
            foreach ($query->lazy(500) as $order) {
                $row = [
                    $order->id,
                    $order->customer?->name ?? '-',
                    $order->customer?->area?->name ?? '-',
                    $order->created_at?->copy()->setTimezone(self::TIMEZONE)->format('Y-m-d h:i A') ?? '-',
                    $order->status?->getLabel() ?? '-',
                    $order->driver?->name ?? '-',
                    $this->formatQuantity((int) $order->net_packets_qty, (int) $order->net_pieces_qty),
                    number_format((float) $order->gross_total, 2, '.', ''),
                    number_format((float) $order->effective_discount, 2, '.', ''),
                    number_format((float) $order->ledger_returns_total, 2, '.', ''),
                    number_format((float) $order->cancelled_total, 2, '.', ''),
                    number_format((float) $order->ledger_net_total, 2, '.', ''),
                ];

                if ($canViewProfits) {
                    $row[] = number_format((float) $order->ledger_net_profit, 2, '.', '');
                }

                $row[] = $order->notes ?? '';

                yield $row;
            }
        })();

        $prefix = $customer ? "customer_{$customer->id}_invoices_" : 'customer_withdrawals_invoices_';

        return $this->streamCsv($prefix . now(self::TIMEZONE)->format('Ymd_His') . '.csv', $headers, $rows);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function streamProductsCsv(array $filters, bool $canViewProfits, ?Customer $customer = null): StreamedResponse
    {
        $query = $customer
            ? $this->getCustomerProductsQuery($customer, $filters)
            : $this->getMultiCustomerProductsQuery($filters);

        $query->orderByDesc('net_total')->orderBy('products.id');

        $headers = [
            'رقم المنتج',
            'المنتج',
            'العلامة التجارية',
            'الفئة',
            'عدد الفواتير',
            'الكمية المسحوبة',
            'كمية المرتجع',
            'صافي الكمية',
            'إجمالي المسحوبات',
            'الخصم النسبي',
            'المرتجعات',
            'الملغى (للعلم فقط)',
            'صافي المسحوبات',
        ];

        if ($canViewProfits) {
            $headers[] = 'صافي الربح';
        }

        $rows = (function () use ($query, $canViewProfits) {
            foreach ($query->lazy(500) as $product) {
                $row = [
                    $product->id,
                    $product->name,
                    $product->brand_name ?? '-',
                    $product->category_name ?? '-',
                    (int) $product->orders_count,
                    $this->formatQuantity((int) $product->gross_packets, (int) $product->gross_pieces),
                    $this->formatQuantity((int) $product->return_packets, (int) $product->return_pieces),
                    $this->formatQuantity((int) $product->net_packets, (int) $product->net_pieces),
                    number_format((float) $product->gross_total, 2, '.', ''),
                    number_format((float) $product->prorated_discount, 2, '.', ''),
                    number_format((float) $product->return_total, 2, '.', ''),
                    number_format((float) $product->cancelled_total, 2, '.', ''),
                    number_format((float) $product->net_total, 2, '.', ''),
                ];

                if ($canViewProfits) {
                    $row[] = number_format((float) $product->net_profit, 2, '.', '');
                }

                yield $row;
            }
        })();

        $prefix = $customer ? "customer_{$customer->id}_products_" : 'customer_withdrawals_products_';

        return $this->streamCsv($prefix . now(self::TIMEZONE)->format('Ymd_His') . '.csv', $headers, $rows);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function streamItemTransactionsCsv(array $filters, bool $canViewProfits, Customer $customer): StreamedResponse
    {
        $query = $this->getCustomerItemTransactionsQuery($customer, $filters)
            ->orderByDesc('orders.created_at')
            ->orderByDesc('order_items.id');

        $headers = [
            'رقم الطلب',
            'تاريخ الطلب (القاهرة)',
            'حالة الطلب',
            'المنتج',
            'العلامة التجارية',
            'الفئة',
            'الكمية',
            'سعر العبوة',
            'سعر القطعة',
            'الإجمالي',
        ];

        if ($canViewProfits) {
            $headers[] = 'الربح';
        }

        $rows = (function () use ($query, $canViewProfits) {
            foreach ($query->lazy(500) as $item) {
                $status = OrderStatus::tryFrom((string) $item->order_status);
                $row = [
                    $item->order_id,
                    $item->order_created_at
                        ? Carbon::parse($item->order_created_at)->setTimezone(self::TIMEZONE)->format('Y-m-d h:i A')
                        : '-',
                    $status?->getLabel() ?? (string) ($item->order_status ?? '-'),
                    $item->product_name ?? '-',
                    $item->brand_name ?? '-',
                    $item->category_name ?? '-',
                    $this->formatQuantity((int) $item->packets_quantity, (int) $item->piece_quantity),
                    number_format((float) $item->packet_price, 2, '.', ''),
                    number_format((float) $item->piece_price, 2, '.', ''),
                    number_format((float) $item->total, 2, '.', ''),
                ];

                if ($canViewProfits) {
                    $row[] = number_format((float) $item->profit, 2, '.', '');
                }

                yield $row;
            }
        })();

        return $this->streamCsv("customer_{$customer->id}_item_transactions_" . now(self::TIMEZONE)->format('Ymd_His') . '.csv', $headers, $rows);
    }

    public function formatQuantity(int|float $packets, int|float $pieces): string
    {
        $packets = (int) $packets;
        $pieces = (int) $pieces;

        if ($packets === 0 && $pieces === 0) {
            return '0';
        }

        $parts = [];
        if ($packets !== 0) {
            $parts[] = "{$packets} عبوة";
        }
        if ($pieces !== 0) {
            $parts[] = "{$pieces} قطعة";
        }

        return implode(' / ', $parts);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function buildCustomerOrdersSubquery(array $filters): QueryBuilder
    {
        $startUtc = $filters['start_utc'];
        $endUtc = $filters['end_utc'];
        $statuses = $filters['status'];

        if (! $filters['has_product_filter']) {
            $query = DB::table('orders')
                ->whereIn('orders.status', $statuses)
                ->select('orders.customer_id')
                ->selectRaw('COUNT(DISTINCT orders.id) as orders_count')
                ->selectRaw('COALESCE(SUM(orders.discount), 0) as total_discounts')
                ->selectRaw('MAX(orders.created_at) as last_order_at')
                ->groupBy('orders.customer_id');

            if (empty($filters['is_all_time'])) {
                $query->whereBetween('orders.created_at', [$startUtc, $endUtc]);
            }

            return $query;
        }

        $matchedPerOrder = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', $statuses)
            ->select([
                'orders.id as order_id',
                'orders.customer_id',
                'orders.discount as order_discount',
                'orders.total as order_total',
                'orders.created_at as order_created_at',
            ])
            ->selectRaw('COALESCE(SUM(order_items.total), 0) as matched_total')
            ->groupBy('orders.id', 'orders.customer_id', 'orders.discount', 'orders.total', 'orders.created_at');

        if (empty($filters['is_all_time'])) {
            $matchedPerOrder->whereBetween('orders.created_at', [$startUtc, $endUtc]);
        }

        $this->applyProductFiltersToItemsTable($matchedPerOrder, $filters, 'order_items');

        return DB::query()
            ->fromSub($matchedPerOrder, 'cw_matched')
            ->select('cw_matched.customer_id')
            ->selectRaw('COUNT(DISTINCT cw_matched.order_id) as orders_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN cw_matched.order_total > 0 THEN cw_matched.order_discount * ((cw_matched.matched_total * 1.0) / cw_matched.order_total) ELSE 0 END), 0) as total_discounts')
            ->selectRaw('MAX(cw_matched.order_created_at) as last_order_at')
            ->groupBy('cw_matched.customer_id');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function buildCustomerItemsSubquery(array $filters): QueryBuilder
    {
        $sub = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', $filters['status'])
            ->select('orders.customer_id')
            ->selectRaw('COALESCE(SUM(order_items.total), 0) as gross_withdrawals')
            ->selectRaw('COALESCE(SUM(order_items.profit), 0) as gross_profit')
            ->selectRaw('COALESCE(SUM(order_items.packets_quantity), 0) as gross_packets')
            ->selectRaw('COALESCE(SUM(order_items.piece_quantity), 0) as gross_pieces')
            ->groupBy('orders.customer_id');

        if (empty($filters['is_all_time'])) {
            $sub->whereBetween('orders.created_at', [$filters['start_utc'], $filters['end_utc']]);
        }

        $this->applyProductFiltersToItemsTable($sub, $filters, 'order_items');

        return $sub;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function buildCustomerReturnsSubquery(array $filters): QueryBuilder
    {
        $sub = DB::table('return_order_items')
            ->join('orders', 'orders.id', '=', 'return_order_items.order_id')
            ->select('orders.customer_id')
            ->selectRaw('COALESCE(SUM(return_order_items.total), 0) as total_returns')
            ->selectRaw('COALESCE(SUM(return_order_items.profit), 0) as returns_profit')
            ->selectRaw('COALESCE(SUM(return_order_items.packets_quantity), 0) as return_packets')
            ->selectRaw('COALESCE(SUM(return_order_items.piece_quantity), 0) as return_pieces')
            ->groupBy('orders.customer_id');

        $this->applyDateAndStatusToReturnItems($sub, $filters, 'return_order_items', 'orders');
        $this->applyProductFiltersToItemsTable($sub, $filters, 'return_order_items');

        return $sub;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function buildCustomerCancelsSubquery(array $filters): QueryBuilder
    {
        $sub = DB::table('cancelled_order_items')
            ->join('orders', 'orders.id', '=', 'cancelled_order_items.order_id')
            ->select('orders.customer_id')
            ->selectRaw('COALESCE(SUM(cancelled_order_items.total), 0) as total_cancelled')
            ->groupBy('orders.customer_id');

        $this->applyDateAndStatusToCancelItems($sub, $filters, 'cancelled_order_items', 'orders');
        $this->applyProductFiltersToItemsTable($sub, $filters, 'cancelled_order_items');

        return $sub;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int, int>|null  $forceCustomerIds
     */
    protected function buildProductsBreakdownQuery(array $filters, ?array $forceCustomerIds = null): Builder
    {
        $itemsSub = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->whereIn('orders.status', $filters['status'])
            ->select('order_items.product_id')
            ->selectRaw('COUNT(DISTINCT orders.id) as orders_count')
            ->selectRaw('COALESCE(SUM(order_items.packets_quantity), 0) as gross_packets')
            ->selectRaw('COALESCE(SUM(order_items.piece_quantity), 0) as gross_pieces')
            ->selectRaw('COALESCE(SUM(order_items.total), 0) as gross_total')
            ->selectRaw('COALESCE(SUM(order_items.profit), 0) as gross_profit')
            ->selectRaw('COALESCE(SUM(CASE WHEN orders.total > 0 THEN orders.discount * ((order_items.total * 1.0) / orders.total) ELSE 0 END), 0) as prorated_discount')
            ->groupBy('order_items.product_id');

        if (empty($filters['is_all_time'])) {
            $itemsSub->whereBetween('orders.created_at', [$filters['start_utc'], $filters['end_utc']]);
        }

        $returnsSub = DB::table('return_order_items')
            ->join('orders', 'orders.id', '=', 'return_order_items.order_id')
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->select('return_order_items.product_id')
            ->selectRaw('COALESCE(SUM(return_order_items.packets_quantity), 0) as return_packets')
            ->selectRaw('COALESCE(SUM(return_order_items.piece_quantity), 0) as return_pieces')
            ->selectRaw('COALESCE(SUM(return_order_items.total), 0) as return_total')
            ->selectRaw('COALESCE(SUM(return_order_items.profit), 0) as return_profit')
            ->groupBy('return_order_items.product_id');
        $this->applyDateAndStatusToReturnItems($returnsSub, $filters, 'return_order_items', 'orders');

        $cancelsSub = DB::table('cancelled_order_items')
            ->join('orders', 'orders.id', '=', 'cancelled_order_items.order_id')
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->select('cancelled_order_items.product_id')
            ->selectRaw('COALESCE(SUM(cancelled_order_items.total), 0) as cancelled_total')
            ->groupBy('cancelled_order_items.product_id');
        $this->applyDateAndStatusToCancelItems($cancelsSub, $filters, 'cancelled_order_items', 'orders');

        foreach ([$itemsSub, $returnsSub, $cancelsSub] as $sub) {
            if ($forceCustomerIds !== null) {
                $sub->whereIn('orders.customer_id', $forceCustomerIds);
            } else {
                $this->applyCustomerFiltersToQueryBuilder($sub, $filters, 'customers');
                $this->applyTrashedToQueryBuilder($sub, $filters['trashed'] ?? '', 'customers');
            }
        }

        $this->applyProductFiltersToItemsTable($itemsSub, $filters, 'order_items');
        $this->applyProductFiltersToItemsTable($returnsSub, $filters, 'return_order_items');
        $this->applyProductFiltersToItemsTable($cancelsSub, $filters, 'cancelled_order_items');

        $netTotalSql = '(COALESCE(cw_p_items.gross_total, 0) - COALESCE(cw_p_items.prorated_discount, 0) - COALESCE(cw_p_returns.return_total, 0))';
        $netProfitSql = '(COALESCE(cw_p_items.gross_profit, 0) - COALESCE(cw_p_returns.return_profit, 0) - COALESCE(cw_p_items.prorated_discount, 0))';

        return Product::query()
            ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->leftJoinSub($itemsSub, 'cw_p_items', 'products.id', '=', 'cw_p_items.product_id')
            ->leftJoinSub($returnsSub, 'cw_p_returns', 'products.id', '=', 'cw_p_returns.product_id')
            ->leftJoinSub($cancelsSub, 'cw_p_cancels', 'products.id', '=', 'cw_p_cancels.product_id')
            ->select([
                'products.id',
                'products.name',
                'products.barcode',
                'products.brand_id',
                'products.category_id',
                'products.packet_to_piece',
                'products.created_at',
                DB::raw('brands.name as brand_name'),
                DB::raw('categories.name as category_name'),
                DB::raw('COALESCE(cw_p_items.orders_count, 0) as orders_count'),
                DB::raw('COALESCE(cw_p_items.gross_packets, 0) as gross_packets'),
                DB::raw('COALESCE(cw_p_items.gross_pieces, 0) as gross_pieces'),
                DB::raw('COALESCE(cw_p_returns.return_packets, 0) as return_packets'),
                DB::raw('COALESCE(cw_p_returns.return_pieces, 0) as return_pieces'),
                DB::raw('COALESCE(cw_p_items.gross_packets, 0) - COALESCE(cw_p_returns.return_packets, 0) as net_packets'),
                DB::raw('COALESCE(cw_p_items.gross_pieces, 0) - COALESCE(cw_p_returns.return_pieces, 0) as net_pieces'),
                DB::raw('COALESCE(cw_p_items.gross_total, 0) as gross_total'),
                DB::raw('COALESCE(cw_p_items.prorated_discount, 0) as prorated_discount'),
                DB::raw('COALESCE(cw_p_returns.return_total, 0) as return_total'),
                DB::raw('COALESCE(cw_p_cancels.cancelled_total, 0) as cancelled_total'),
                DB::raw("{$netTotalSql} as net_total"),
                DB::raw("{$netProfitSql} as net_profit"),
            ])
            ->where(function (Builder $q): void {
                $q->whereRaw('COALESCE(cw_p_items.gross_total, 0) > 0')
                    ->orWhereRaw('COALESCE(cw_p_returns.return_total, 0) > 0')
                    ->orWhereRaw('COALESCE(cw_p_cancels.cancelled_total, 0) > 0');
            });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function applyCustomerAttributeFilters(Builder $query, array $filters, string $table = 'customers'): void
    {
        if (! empty($filters['customer_id'])) {
            $query->whereIn("{$table}.id", $filters['customer_id']);
        }

        if ($filters['effective_area_ids'] !== null) {
            $query->whereIn("{$table}.area_id", $filters['effective_area_ids']);
        }

        if (! empty($filters['gov_id'])) {
            $query->whereIn("{$table}.gov_id", $filters['gov_id']);
        }

        if (! empty($filters['city_id'])) {
            $query->whereIn("{$table}.city_id", $filters['city_id']);
        }

        if (! empty($filters['business_type_id'])) {
            $query->whereIn("{$table}.business_type_id", $filters['business_type_id']);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function applyCustomerFiltersToQueryBuilder(QueryBuilder $query, array $filters, string $table = 'customers'): void
    {
        if (! empty($filters['customer_id'])) {
            $query->whereIn("{$table}.id", $filters['customer_id']);
        }

        if ($filters['effective_area_ids'] !== null) {
            $query->whereIn("{$table}.area_id", $filters['effective_area_ids']);
        }

        if (! empty($filters['gov_id'])) {
            $query->whereIn("{$table}.gov_id", $filters['gov_id']);
        }

        if (! empty($filters['city_id'])) {
            $query->whereIn("{$table}.city_id", $filters['city_id']);
        }

        if (! empty($filters['business_type_id'])) {
            $query->whereIn("{$table}.business_type_id", $filters['business_type_id']);
        }
    }

    protected function applyTrashedScope(Builder $query, string $trashed, string $table = 'customers'): void
    {
        if ($trashed === 'with') {
            return;
        }

        if ($trashed === 'only') {
            $query->whereNotNull("{$table}.deleted_at");

            return;
        }

        $query->whereNull("{$table}.deleted_at");
    }

    protected function applyTrashedToQueryBuilder(QueryBuilder $query, string $trashed, string $table = 'customers'): void
    {
        if ($trashed === 'with') {
            return;
        }

        if ($trashed === 'only') {
            $query->whereNotNull("{$table}.deleted_at");

            return;
        }

        $query->whereNull("{$table}.deleted_at");
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function applyDateAndStatusToReturnItems(
        QueryBuilder $sub,
        array $filters,
        string $itemTable,
        string $ordersAlias
    ): void {
        if ($filters['return_date_basis'] === self::BASIS_RETURN_DATE) {
            if (empty($filters['is_all_time'])) {
                $sub->whereBetween("{$itemTable}.created_at", [$filters['start_utc'], $filters['end_utc']]);
            }
            if (! empty($filters['status_explicit'])) {
                $sub->whereIn("{$ordersAlias}.status", $filters['status']);
            }
        } else {
            if (empty($filters['is_all_time'])) {
                $sub->whereBetween("{$ordersAlias}.created_at", [$filters['start_utc'], $filters['end_utc']]);
            }
            $sub->whereIn("{$ordersAlias}.status", $filters['status']);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function applyDateAndStatusToCancelItems(
        QueryBuilder $sub,
        array $filters,
        string $itemTable,
        string $ordersAlias
    ): void {
        if (empty($filters['is_all_time'])) {
            if ($filters['return_date_basis'] === self::BASIS_RETURN_DATE) {
                $sub->whereBetween("{$itemTable}.created_at", [$filters['start_utc'], $filters['end_utc']]);
            } else {
                $sub->whereBetween("{$ordersAlias}.created_at", [$filters['start_utc'], $filters['end_utc']]);
            }
        }

        if (! empty($filters['status_explicit'])) {
            $sub->whereIn("{$ordersAlias}.status", $filters['status']);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function applyProductFiltersToItemsTable(QueryBuilder $sub, array $filters, string $itemTable): void
    {
        if (! $filters['has_product_filter']) {
            return;
        }

        if (! empty($filters['product_id'])) {
            $sub->whereIn("{$itemTable}.product_id", $filters['product_id']);
        }

        if (! empty($filters['brand_id']) || ! empty($filters['category_id'])) {
            $productAlias = "p_{$itemTable}";
            $sub->join("products as {$productAlias}", "{$productAlias}.id", '=', "{$itemTable}.product_id");

            if (! empty($filters['brand_id'])) {
                $sub->whereIn("{$productAlias}.brand_id", $filters['brand_id']);
            }

            if (! empty($filters['category_id'])) {
                $sub->whereIn("{$productAlias}.category_id", $filters['category_id']);
            }
        }
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function resolveCairoRange(string $dateRange, ?string $rawStart, ?string $rawEnd): array
    {
        $now = Carbon::now(self::TIMEZONE);

        if ($dateRange === self::RANGE_CUSTOM && ($rawStart || $rawEnd)) {
            $start = $rawStart
                ? $this->parseCairoBoundary($rawStart, isEnd: false)
                : $now->copy()->startOfMonth();
            $end = $rawEnd
                ? $this->parseCairoBoundary($rawEnd, isEnd: true)
                : $now->copy()->endOfDay();

            if ($start->gt($end)) {
                [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
            }

            return [$start, $end];
        }

        return match ($dateRange) {
            self::RANGE_TODAY => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            self::RANGE_YESTERDAY => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            self::RANGE_THIS_WEEK => [$now->copy()->startOfWeek(), $now->copy()->endOfDay()],
            self::RANGE_LAST_MONTH => [
                $now->copy()->subMonthNoOverflow()->startOfMonth(),
                $now->copy()->subMonthNoOverflow()->endOfMonth(),
            ],
            self::RANGE_LAST_3_MONTHS => [$now->copy()->subMonthsNoOverflow(3)->startOfDay(), $now->copy()->endOfDay()],
            self::RANGE_LAST_6_MONTHS => [$now->copy()->subMonthsNoOverflow(6)->startOfDay(), $now->copy()->endOfDay()],
            self::RANGE_THIS_YEAR => [$now->copy()->startOfYear(), $now->copy()->endOfDay()],
            default => [$now->copy()->startOfMonth(), $now->copy()->endOfDay()],
        };
    }

    protected function parseCairoBoundary(string $value, bool $isEnd): Carbon
    {
        $trimmed = trim($value);
        try {
            $parsed = Carbon::parse($trimmed, self::TIMEZONE);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
                return $isEnd ? $parsed->endOfDay() : $parsed->startOfDay();
            }

            return $parsed;
        } catch (\Throwable) {
            $now = Carbon::now(self::TIMEZONE);

            return $isEnd ? $now->endOfDay() : $now->startOfMonth();
        }
    }

    /**
     * @return array<int, int>
     */
    protected function normalizeIds(mixed $input): array
    {
        if ($input === null || $input === '' || $input === []) {
            return [];
        }

        if (is_string($input)) {
            $input = explode(',', $input);
        } elseif (! is_array($input)) {
            $input = [$input];
        }

        return collect($input)
            ->map(fn ($value) => (int) trim((string) $value))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    protected function sanitizeCsvCell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || $value === '-' || is_numeric($value)) {
            return $value;
        }

        if (in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }
}
