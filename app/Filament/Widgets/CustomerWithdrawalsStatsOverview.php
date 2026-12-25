<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Reports\CustomerWithdrawalsReportResource\Pages\ListCustomerWithdrawalsReports;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class CustomerWithdrawalsStatsOverview extends BaseWidget
{
    use InteractsWithPageTable;

    protected static ?string $pollingInterval = null;

    protected function getTablePage(): string
    {
        return ListCustomerWithdrawalsReports::class;
    }

    protected function getStats(): array
    {
        $stats = app(CustomerWithdrawalsReportService::class)->getSummaryStats($this->getPageTableQuery());
        $canViewProfits = auth()->user()?->can('view_profits_customer') ?? false;

        $cards = [
            Stat::make('إجمالي العملاء', number_format($stats['customers_count']))
                ->description('العملاء ذوو طلبات: ' . number_format($stats['active_customers_count']))
                ->descriptionIcon('heroicon-m-users')
                ->color('primary'),

            Stat::make('عدد الطلبات', number_format($stats['total_orders']))
                ->description('ضمن الفترة والفلاتر المحددة')
                ->descriptionIcon('heroicon-m-shopping-bag')
                ->color('info'),

            Stat::make('إجمالي المسحوبات', number_format($stats['gross_withdrawals'], 2) . ' ج.م')
                ->description('قبل الخصومات والمرتجعات')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('gray'),

            Stat::make('إجمالي الخصومات', number_format($stats['total_discounts'], 2) . ' ج.م')
                ->description('موزعة نسبياً عند تصفية الأصناف')
                ->descriptionIcon('heroicon-m-receipt-percent')
                ->color('warning'),

            Stat::make('إجمالي المرتجعات', number_format($stats['total_returns'], 2) . ' ج.م')
                ->description('قيمة الملغى (للعلم): ' . number_format($stats['total_cancelled'], 2) . ' ج.م')
                ->descriptionIcon('heroicon-m-arrow-uturn-left')
                ->color('danger'),

            Stat::make('صافي المسحوبات', number_format($stats['net_withdrawals'], 2) . ' ج.م')
                ->description('الإجمالي - الخصومات - المرتجعات')
                ->descriptionIcon('heroicon-m-check-badge')
                ->color('success'),
        ];

        if ($canViewProfits) {
            $cards[] = Stat::make('صافي الأرباح', number_format($stats['net_profit'], 2) . ' ج.م')
                ->description('نسبة صافي الربح: ' . number_format($stats['net_profit_percent'], 2) . '%')
                ->descriptionIcon('heroicon-m-chart-bar')
                ->color($stats['net_profit'] >= 0 ? 'success' : 'danger');
        }

        return $cards;
    }
}
