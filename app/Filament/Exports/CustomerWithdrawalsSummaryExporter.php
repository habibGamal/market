<?php

namespace App\Filament\Exports;

use App\Models\Customer;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Carbon\Carbon;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;

class CustomerWithdrawalsSummaryExporter extends Exporter
{
    protected static ?string $model = Customer::class;

    public function canViewProfits(): bool
    {
        return (bool) $this->export->user?->can('view_profits_customer');
    }

    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with(['area:id,name', 'businessType:id,name']);
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('رقم العميل'),
            ExportColumn::make('name')
                ->label('اسم العميل'),
            ExportColumn::make('phone')
                ->label('رقم الهاتف'),
            ExportColumn::make('area.name')
                ->label('المنطقة'),
            ExportColumn::make('businessType.name')
                ->label('نوع النشاط'),
            ExportColumn::make('orders_count')
                ->label('عدد الطلبات'),
            ExportColumn::make('net_qty')
                ->label('صافي الكمية')
                ->state(fn (Customer $record): string => app(CustomerWithdrawalsReportService::class)->formatQuantity(
                    (int) ($record->net_packets_qty ?? 0),
                    (int) ($record->net_pieces_qty ?? 0),
                )),
            ExportColumn::make('gross_withdrawals')
                ->label('إجمالي المسحوبات')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('total_discounts')
                ->label('الخصومات')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('total_returns')
                ->label('المرتجعات')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('total_cancelled')
                ->label('الملغى (للعلم فقط)')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('net_withdrawals')
                ->label('صافي المسحوبات')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('net_profit')
                ->label('صافي الربح')
                ->formatStateUsing(function ($state, Exporter $exporter): string {
                    if (! ($exporter instanceof self && $exporter->canViewProfits())) {
                        return '***';
                    }

                    return number_format((float) $state, 2, '.', '');
                }),
            ExportColumn::make('net_profit_percent')
                ->label('نسبة صافي الربح %')
                ->formatStateUsing(function ($state, Exporter $exporter): string {
                    if (! ($exporter instanceof self && $exporter->canViewProfits())) {
                        return '***';
                    }

                    return number_format((float) $state, 2, '.', '') . '%';
                }),
            ExportColumn::make('last_order_at')
                ->label('آخر طلب')
                ->formatStateUsing(fn ($state): string => $state
                    ? Carbon::parse($state)->setTimezone(CustomerWithdrawalsReportService::TIMEZONE)->format('Y-m-d h:i A')
                    : '-'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'تم اكتمال تصدير ملخص مسحوبات العملاء وتم تصدير ' . number_format($export->successful_rows) . ' صف.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' صف فشل في التصدير.';
        }

        return $body;
    }
}
