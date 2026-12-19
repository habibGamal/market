<?php

namespace App\Filament\Exports;

use App\Models\Product;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class ProductsReportExporter extends Exporter
{
    protected static ?string $model = Product::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('name')
                ->label('الاسم'),
            ExportColumn::make('barcode')
                ->label('الباركود'),
            ExportColumn::make('brand.name')
                ->label('العلامة التجارية'),
            ExportColumn::make('category.name')
                ->label('الفئة'),
            ExportColumn::make('order_items_sum_total_packets')
                ->label('كمية المبيعات')
                ->state(fn (Product $record): string => \App\Filament\Resources\Reports\ProductsReportResource::formatMovementQuantity(
                    (float) ($record->order_items_sum_total_packets ?? 0),
                    (float) ($record->order_items_sum_piece_quantity ?? 0),
                    $record
                )),
            ExportColumn::make('return_order_items_sum_total_packets')
                ->label('كمية المرتجعات')
                ->state(fn (Product $record): string => \App\Filament\Resources\Reports\ProductsReportResource::formatMovementQuantity(
                    (float) ($record->return_order_items_sum_total_packets ?? 0),
                    (float) ($record->return_order_items_sum_piece_quantity ?? 0),
                    $record
                )),
            ExportColumn::make('order_items_sum_total')
                ->label('قيمة المبيعات')
                ->formatStateUsing(fn ($state) => number_format($state, 2) . ' EGP'),
            ExportColumn::make('order_items_sum_profit')
                ->label('ارباح المنتج')
                ->formatStateUsing(function ($state) {
                    if (!auth()->user()->can('view_profits_product')) {
                        return '*** EGP';
                    }

                    return number_format($state, 2) . ' EGP';
                }),
            ExportColumn::make('packet_cost')
                ->label('تكلفة العبوة')
                ->formatStateUsing(fn ($state) => number_format($state, 2) . ' EGP'),
            ExportColumn::make('packet_price')
                ->label('سعر العبوة')
                ->formatStateUsing(fn ($state) => number_format($state, 2) . ' EGP'),
            ExportColumn::make('piece_price')
                ->label('سعر القطعة')
                ->formatStateUsing(fn ($state) => number_format($state, 2) . ' EGP'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'تم اكتمال تصدير تقرير المنتجات وتم تصدير ' . number_format($export->successful_rows) . ' ' . str('صف')->plural($export->successful_rows) . '.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' ' . str('صف')->plural($failedRowsCount) . ' فشل في التصدير.';
        }

        return $body;
    }
}
