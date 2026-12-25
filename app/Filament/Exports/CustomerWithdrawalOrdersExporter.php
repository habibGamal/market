<?php

namespace App\Filament\Exports;

use App\Models\Order;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;

class CustomerWithdrawalOrdersExporter extends Exporter
{
    protected static ?string $model = Order::class;

    public function canViewProfits(): bool
    {
        return (bool) $this->export->user?->can('view_profits_customer');
    }

    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with(['customer.area', 'driver']);
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('رقم الطلب'),
            ExportColumn::make('customer.name')
                ->label('العميل'),
            ExportColumn::make('created_at')
                ->label('تاريخ الطلب (القاهرة)')
                ->state(fn (Order $record): string => $record->created_at
                    ? $record->created_at->copy()->setTimezone(CustomerWithdrawalsReportService::TIMEZONE)->format('Y-m-d h:i A')
                    : '-'),
            ExportColumn::make('status')
                ->label('الحالة')
                ->state(fn (Order $record): string => $record->status?->getLabel() ?? '-'),
            ExportColumn::make('driver.name')
                ->label('مندوب التسليم'),
            ExportColumn::make('items_qty')
                ->label('صافي الكمية')
                ->state(fn (Order $record): string => app(CustomerWithdrawalsReportService::class)->formatQuantity(
                    (int) ($record->net_packets_qty ?? 0),
                    (int) ($record->net_pieces_qty ?? 0),
                )),
            ExportColumn::make('gross_total')
                ->label('إجمالي المسحوبات')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('effective_discount')
                ->label('الخصم')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('ledger_returns_total')
                ->label('المرتجعات')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('cancelled_total')
                ->label('الملغى (للعلم فقط)')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('ledger_net_total')
                ->label('صافي المسحوبات')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('ledger_net_profit')
                ->label('صافي الربح')
                ->formatStateUsing(function ($state, Exporter $exporter): string {
                    if (! ($exporter instanceof self && $exporter->canViewProfits())) {
                        return '***';
                    }

                    return number_format((float) $state, 2, '.', '');
                }),
            ExportColumn::make('notes')
                ->label('ملاحظات'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'تم اكتمال تصدير فواتير مسحوبات العميل وتم تصدير ' . number_format($export->successful_rows) . ' صف.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' صف فشل في التصدير.';
        }

        return $body;
    }
}
