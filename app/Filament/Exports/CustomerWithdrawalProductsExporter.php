<?php

namespace App\Filament\Exports;

use App\Models\Product;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class CustomerWithdrawalProductsExporter extends Exporter
{
    protected static ?string $model = Product::class;

    public function canViewProfits(): bool
    {
        return (bool) $this->export->user?->can('view_profits_customer');
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('رقم المنتج'),
            ExportColumn::make('name')
                ->label('المنتج'),
            ExportColumn::make('brand_name')
                ->label('العلامة التجارية'),
            ExportColumn::make('category_name')
                ->label('الفئة'),
            ExportColumn::make('orders_count')
                ->label('عدد الفواتير'),
            ExportColumn::make('gross_qty')
                ->label('الكمية المسحوبة')
                ->state(fn (Product $record): string => app(CustomerWithdrawalsReportService::class)->formatQuantity(
                    (int) ($record->gross_packets ?? 0),
                    (int) ($record->gross_pieces ?? 0),
                )),
            ExportColumn::make('return_qty')
                ->label('كمية المرتجع')
                ->state(fn (Product $record): string => app(CustomerWithdrawalsReportService::class)->formatQuantity(
                    (int) ($record->return_packets ?? 0),
                    (int) ($record->return_pieces ?? 0),
                )),
            ExportColumn::make('net_qty')
                ->label('صافي الكمية')
                ->state(fn (Product $record): string => app(CustomerWithdrawalsReportService::class)->formatQuantity(
                    (int) ($record->net_packets ?? 0),
                    (int) ($record->net_pieces ?? 0),
                )),
            ExportColumn::make('gross_total')
                ->label('إجمالي المسحوبات')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('prorated_discount')
                ->label('الخصم النسبي')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('return_total')
                ->label('المرتجعات')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('cancelled_total')
                ->label('الملغى (للعلم فقط)')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, '.', '')),
            ExportColumn::make('net_total')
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
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'تم اكتمال تصدير أصناف مسحوبات العميل وتم تصدير ' . number_format($export->successful_rows) . ' صف.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' صف فشل في التصدير.';
        }

        return $body;
    }
}
