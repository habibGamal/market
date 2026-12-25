<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Reports\ProductsReportResource\Pages\ListProductsReports;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ReturnOrderItem;
use Carbon\Carbon;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use Flowframe\Trend\Trend;
use Flowframe\Trend\TrendValue;

class ProductsStatsOverview extends BaseWidget
{

    use InteractsWithPageTable;

    protected static ?string $pollingInterval = null;

    // protected int|string|array $columnSpan = 'full';

    public function getColumns(): int
    {
        return 3;
    }

    public array $filterFormData = [];


    protected function getTablePage(): string
    {
        return ListProductsReports::class;
    }


    protected function getStats(): array
    {

        if (empty($this->tableFilters['report_filter']['start_date']) || empty($this->tableFilters['report_filter']['end_date'])) {
            $startDate = now()->startOfMonth()->startOfDay();
            $endDate = now()->endOfDay();
        } else {
            $startDate = Carbon::parse($this->tableFilters['report_filter']['start_date']);
            $endDate = Carbon::parse($this->tableFilters['report_filter']['end_date']);
        }


        $mostOrderedProduct = $this->getMostOrderedProduct($startDate, $endDate);


        $mostProfitableProduct = $this->getMostProfitableProduct($startDate, $endDate);


        $leastOrderedProduct = $this->getLeastOrderedProduct($startDate, $endDate);


        $leastProfitableProduct = $this->getLeastProfitableProduct($startDate, $endDate);


        $mostTrendingProduct = $this->getMostTrendingProduct($startDate, $endDate);


        $mostReturnedProduct = $this->getMostReturnedProduct($startDate, $endDate);

        // Get sales products percentage
        $productSalesPercentage = $this->getProductSalesPercentage($startDate, $endDate);

        return [

            $this->formatProductStat(
                $mostOrderedProduct,
                'أكثر المنتجات طلبًا',
                'heroicon-o-shopping-bag',
                'primary'
            ),


            $this->formatProductStat(
                $mostProfitableProduct,
                'أكثر المنتجات ربحية',
                'heroicon-o-banknotes',
                'success'
            ),

            $this->formatProductStat(
                $mostTrendingProduct,
                'أكثر المنتجات رواجًا',
                'heroicon-o-arrow-trending-up',
                'success'
            ),

            $this->formatProductStat(
                $leastOrderedProduct,
                'أقل المنتجات طلبًا',
                'heroicon-o-shopping-bag',
                'warning'
            ),


            $this->formatProductStat(

                $leastProfitableProduct,
                'أقل المنتجات ربحية',
                'heroicon-o-banknotes',
                'danger'
            ),

            $this->formatProductStat(
                $mostReturnedProduct,
                'أكثر المنتجات مرتجعات',
                'heroicon-o-arrow-uturn-left',
                'danger'
            ),

            // Add the new sales percentage stat
            Stat::make('نسبة المنتجات المباعة', $productSalesPercentage ? number_format($productSalesPercentage['sales_percentage'], 2) . '%' : 'لا توجد بيانات')
                ->description(
                    $productSalesPercentage ? 'عدد المنتجات المباعة: ' . $productSalesPercentage['products_with_sales'] . ' من أصل ' . $productSalesPercentage['total_products'] : ''
                )
                ->icon('heroicon-o-chart-bar')
                ->color('info'),
        ];
    }

    private function formatProductStat($data, string $title, string $icon, string $color): Stat
    {
        if (empty($data)) {
            return Stat::make($title, 'لا توجد بيانات')
                ->icon($icon)
                ->color($color);
        }

        $trendData = $this->getProductTrend($data->product_id ?? null);
        if (! auth()->user()->can('view_profits_product')) {
            $data->total_profit = null;
        }

        $displayQuantity = $this->formatPacketQuantity((float) ($data->total_packets ?? 0));
        $quantityUnit = ! empty($data->packet_alter_name) ? $data->packet_alter_name : 'عبوة';

        return Stat::make($title, $data->product_name)
            ->description(
                view('filament.pages.reports.badges', [
                    'data' => $data,
                    'displayQuantity' => $displayQuantity,
                    'quantityUnit' => $quantityUnit,
                ])
            )
            ->icon($icon)
            ->chart($trendData)
            ->color($color);
    }

    private function packetsSumSql(string $table = 'order_items'): string
    {
        return "SUM({$table}.packets_quantity + CASE WHEN products.can_sell_pieces = 1 THEN ({$table}.piece_quantity * 1.0 / CASE WHEN products.packet_to_piece > 0 THEN products.packet_to_piece ELSE 1 END) ELSE 0 END)";
    }

    private function quantitySumSql(string $table = 'order_items'): string
    {
        return "SUM(CASE WHEN products.can_sell_pieces = 1 THEN ({$table}.packets_quantity * products.packet_to_piece + {$table}.piece_quantity) ELSE {$table}.packets_quantity END)";
    }

    private function formatPacketQuantity(float $packets): string
    {
        $rounded = round($packets, 2);
        $formatted = number_format($rounded, 2, '.', ',');

        if (str_contains($formatted, '.')) {
            $formatted = rtrim(rtrim($formatted, '0'), '.');
        }

        return $formatted;
    }

    private function getProductTrend(?int $productId): array
    {
        if (!$productId) {
            return [0, 0, 0, 0, 0, 0, 0];
        }

        if (empty($this->tableFilters['report_filter']['start_date']) || empty($this->tableFilters['report_filter']['end_date'])) {
            $startDate = now()->startOfMonth()->startOfDay();
            $endDate = now()->endOfDay();
        } else {
            $startDate = Carbon::parse($this->tableFilters['report_filter']['start_date']);
            $endDate = Carbon::parse($this->tableFilters['report_filter']['end_date']);
        }

        $trend = Trend::query(
            OrderItem::query()
                ->where('product_id', $productId)
                ->join('products', 'order_items.product_id', '=', 'products.id')
                ->join('orders', 'order_items.order_id', '=', 'orders.id')
        )
            ->dateColumn('orders.created_at')
            ->between($startDate, $endDate)
            ->perDay()
            ->sum('order_items.packets_quantity + CASE WHEN products.can_sell_pieces = 1 THEN (order_items.piece_quantity * 1.0 / CASE WHEN products.packet_to_piece > 0 THEN products.packet_to_piece ELSE 1 END) ELSE 0 END')
        ;
        return $trend->map(fn(TrendValue $value) => $value->aggregate)->toArray();
    }

    /**
     * Calculate the percentage of products with sales versus products without sales
     *
     * @param Carbon $startDate
     * @param Carbon $endDate
     * @return array|null
     */
    private function getProductSalesPercentage(Carbon $startDate, Carbon $endDate): ?array
    {
        $totalProducts = Product::count();

        if ($totalProducts === 0) {
            return null;
        }

        $productsWithSales = Product::whereHas('orderItems', function ($query) use ($startDate, $endDate) {
            $query->join('orders', 'order_items.order_id', '=', 'orders.id')
                ->whereBetween('orders.created_at', [$startDate, $endDate]);
        })->count();

        $salesPercentage = ($productsWithSales / $totalProducts) * 100;

        return [
            'total_products' => $totalProducts,
            'products_with_sales' => $productsWithSales,
            'products_without_sales' => $totalProducts - $productsWithSales,
            'sales_percentage' => $salesPercentage,
        ];
    }

    private function getMostOrderedProduct(Carbon $startDate, Carbon $endDate)
    {
        return OrderItem::select(
            'products.name as product_name',
            'products.id as product_id',
            'products.can_sell_pieces',
            'products.packet_to_piece',
            'products.packet_alter_name',
            'products.piece_alter_name',
            DB::raw($this->packetsSumSql() . ' as total_packets'),
            DB::raw($this->quantitySumSql() . ' as total_quantity'),
            DB::raw('SUM(order_items.total) as total_value'),
            DB::raw('SUM(order_items.profit) as total_profit')
        )
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->whereBetween('orders.created_at', [$startDate, $endDate])
            ->groupBy(
                'order_items.product_id',
                'products.id',
                'products.name',
                'products.can_sell_pieces',
                'products.packet_to_piece',
                'products.packet_alter_name',
                'products.piece_alter_name'
            )
            ->orderByDesc('total_packets')
            ->first();
    }

    private function getMostProfitableProduct(Carbon $startDate, Carbon $endDate)
    {
        return OrderItem::select(
            'products.name as product_name',
            'products.id as product_id',
            'products.can_sell_pieces',
            'products.packet_to_piece',
            'products.packet_alter_name',
            'products.piece_alter_name',
            DB::raw($this->packetsSumSql() . ' as total_packets'),
            DB::raw($this->quantitySumSql() . ' as total_quantity'),
            DB::raw('SUM(order_items.total) as total_value'),
            DB::raw('SUM(order_items.profit) as total_profit')
        )
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->whereBetween('orders.created_at', [$startDate, $endDate])
            ->groupBy(
                'order_items.product_id',
                'products.id',
                'products.name',
                'products.can_sell_pieces',
                'products.packet_to_piece',
                'products.packet_alter_name',
                'products.piece_alter_name'
            )
            ->orderByDesc('total_profit')
            ->first();
    }

    private function getLeastOrderedProduct(Carbon $startDate, Carbon $endDate)
    {
        return OrderItem::select(
            'products.name as product_name',
            'products.id as product_id',
            'products.can_sell_pieces',
            'products.packet_to_piece',
            'products.packet_alter_name',
            'products.piece_alter_name',
            DB::raw($this->packetsSumSql() . ' as total_packets'),
            DB::raw($this->quantitySumSql() . ' as total_quantity'),
            DB::raw('SUM(order_items.total) as total_value'),
            DB::raw('SUM(order_items.profit) as total_profit')
        )
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->whereBetween('orders.created_at', [$startDate, $endDate])
            ->groupBy(
                'order_items.product_id',
                'products.id',
                'products.name',
                'products.can_sell_pieces',
                'products.packet_to_piece',
                'products.packet_alter_name',
                'products.piece_alter_name'
            )
            ->orderBy('total_packets')
            ->first();
    }

    private function getLeastProfitableProduct(Carbon $startDate, Carbon $endDate)
    {
        return OrderItem::select(
            'products.name as product_name',
            'products.id as product_id',
            'products.can_sell_pieces',
            'products.packet_to_piece',
            'products.packet_alter_name',
            'products.piece_alter_name',
            DB::raw($this->packetsSumSql() . ' as total_packets'),
            DB::raw($this->quantitySumSql() . ' as total_quantity'),
            DB::raw('SUM(order_items.total) as total_value'),
            DB::raw('SUM(order_items.profit) as total_profit')
        )
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->whereBetween('orders.created_at', [$startDate, $endDate])
            ->groupBy(
                'order_items.product_id',
                'products.id',
                'products.name',
                'products.can_sell_pieces',
                'products.packet_to_piece',
                'products.packet_alter_name',
                'products.piece_alter_name'
            )
            ->orderBy('total_profit')
            ->first();
    }

    private function getMostTrendingProduct(Carbon $startDate, Carbon $endDate)
    {
        // Guard against zero-day ranges such as "today" (Bug Q4)
        $rangeDays = max(1, (int) abs($endDate->diffInDays($startDate)));
        $trendDays = max(1, (int) ceil($rangeDays * 0.3));
        $trendStartDate = $endDate->copy()->subDays($trendDays);
        if ($trendStartDate->lt($startDate)) {
            $trendStartDate = $startDate->copy();
        }

        return OrderItem::select(
            'products.name as product_name',
            'products.id as product_id',
            'products.can_sell_pieces',
            'products.packet_to_piece',
            'products.packet_alter_name',
            'products.piece_alter_name',
            DB::raw($this->packetsSumSql() . ' as total_packets'),
            DB::raw($this->quantitySumSql() . ' as total_quantity'),
            DB::raw('SUM(order_items.total) as total_value'),
            DB::raw('SUM(order_items.profit) as total_profit')
        )
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->whereBetween('orders.created_at', [$trendStartDate, $endDate])
            ->groupBy(
                'order_items.product_id',
                'products.id',
                'products.name',
                'products.can_sell_pieces',
                'products.packet_to_piece',
                'products.packet_alter_name',
                'products.piece_alter_name'
            )
            ->orderByRaw($this->packetsSumSql() . ' / ? DESC', [$trendDays])
            ->first();
    }

    private function getMostReturnedProduct(Carbon $startDate, Carbon $endDate)
    {
        return ReturnOrderItem::select(
            'products.name as product_name',
            'products.id as product_id',
            'products.can_sell_pieces',
            'products.packet_to_piece',
            'products.packet_alter_name',
            'products.piece_alter_name',
            DB::raw($this->packetsSumSql('return_order_items') . ' as total_packets'),
            DB::raw($this->quantitySumSql('return_order_items') . ' as total_quantity'),
            DB::raw('SUM(return_order_items.total) as total_value')
        )
            ->join('products', 'return_order_items.product_id', '=', 'products.id')
            ->whereBetween('return_order_items.created_at', [$startDate, $endDate])
            ->groupBy(
                'return_order_items.product_id',
                'products.id',
                'products.name',
                'products.can_sell_pieces',
                'products.packet_to_piece',
                'products.packet_alter_name',
                'products.piece_alter_name'
            )
            ->orderByDesc('total_packets')
            ->first();
    }
}
