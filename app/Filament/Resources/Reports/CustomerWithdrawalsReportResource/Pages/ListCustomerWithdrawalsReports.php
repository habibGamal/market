<?php

namespace App\Filament\Resources\Reports\CustomerWithdrawalsReportResource\Pages;

use App\Filament\Resources\Reports\CustomerWithdrawalsReportResource;
use App\Filament\Widgets\CustomerWithdrawalsStatsOverview;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;

class ListCustomerWithdrawalsReports extends ListRecords
{
    use ExposesTableToWidgets;

    protected static string $resource = CustomerWithdrawalsReportResource::class;

    public function getDefaultActiveTab(): string | int | null
    {
        return CustomerWithdrawalsReportService::TAB_WITHDRAWING;
    }

    public function getTabs(): array
    {
        // Filtering for each tab is applied inside CustomerWithdrawalsReportService::applySummaryQuery()
        // via Filter::baseQuery() so the leftJoinSub aliases are guaranteed to exist.
        return [
            CustomerWithdrawalsReportService::TAB_WITHDRAWING => Tab::make()
                ->label('عملاء لهم مسحوبات / مرتجعات'),
            CustomerWithdrawalsReportService::TAB_ALL => Tab::make()
                ->label('جميع العملاء'),
            CustomerWithdrawalsReportService::TAB_WITH_RETURNS => Tab::make()
                ->label('عملاء لهم مرتجعات'),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            CustomerWithdrawalsStatsOverview::class,
        ];
    }
}
