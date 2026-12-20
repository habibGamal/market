<?php

namespace App\Filament\Exports;

use App\Enums\OrderStatus;
use App\Models\OrderItem;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Carbon\Carbon;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class CustomerWithdrawalItemTransactionsExporter extends Exporter
{
    protected static ?string $model = OrderItem::class;

    public function canViewProfits(): bool
    {
        return (bool) $this->export->user?->can('view_profits_customer');
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('order_id')
                ->label('رقم الطلب'),
            ExportColumn::make('order_created_at')
                ->label('تاريخ الطلب (القاهرة)')
                ->formatStateUsing(fn ($state): string => $state
                    ? Carbon::parse($state)->setTimezone(CustomerWithdrawalsReportService::TIMEZONE)->format('Y-m-d h:i A')
                    : '-'),
            ExportColumn::make('order_status')
                ->label('حالة الطلب')
                ->formatStateUsing(fn ($state): string => OrderStatus::tryFrom((string) $state)?->getLabel() ?? (string) ($state ?? '-')),
            ExportColumn::make('product_name')
                ->label('المنتج'),
            ExportColumn::make('brand_name')
                ->label('العلامة التجارية'),
            ExportColumn::make('category_name')
                ->label('الفئة'),
            ExportColumn::make('qty')
                ->label('الكمية')
                ->state(fn (OrderItem $record): string => app(CustomerWithdrawalsReportService::class)->formatQuantity(
                    (int) ($record->packets_quantity ?? 0),
                    (int) ($record->piece_quantity ?? 0),
                )),
            ExportColumn::make('packet_price')
                ->label('سعر العبوة')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('piece_price')
                ->label('سعر القطعة')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('total')
                ->label('الإجمالي')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('profit')
                ->label('الربح')
                ->formatStateUsing(function ($state, Exporter $exporter): string {
                    if (! ($exporter instanceof self && $exporter->canViewProfits())) {
                        return '***';
                    }

                    return number_format((float) $state, 2, '.', '');
                }),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'تم اكتمال تصدير تفاصيل أصناف مسحوبات العميل وتم تصدير ' . number_format($export->successful_rows) . ' صف.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' صف فشل في التصدير.';
        }

        return $body;
    }
}
