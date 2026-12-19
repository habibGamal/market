<?php
namespace App\Filament\Exports;

use App\Models\Order;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;

class OrderExporter extends Exporter
{
    protected static ?string $model = Order::class;

    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with(['returnItems', 'customer.area', 'driver']);
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('رقم الطلب'),
            ExportColumn::make('customer.name')->label('اسم العميل'),
            ExportColumn::make('customer.phone')->label('رقم الهاتف'),
            ExportColumn::make('customer.area.name')->label('المنطقة'),
            ExportColumn::make('customer.address')->label('العنوان'),
            ExportColumn::make('driver.name')->label('مندوب التسليم'),
            ExportColumn::make('total')->label('المجموع'),
            ExportColumn::make('returns_total')->label('قيمة المرتجعات'),
            ExportColumn::make('netTotal')->label('الصافي'),
            ExportColumn::make('status')
                ->label('الحالة')
                ->state(fn(Order $order) => $order->status->getLabel())
            ,
            ExportColumn::make('created_at')->label('تاريخ الإنشاء'),
            ExportColumn::make('updated_at')->label('تاريخ التحديث'),
            ExportColumn::make('notes')->label('ملاحظات'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'تم اكتمال تصدير الطلبات وتم تصدير ' . number_format($export->successful_rows) . ' ' . str('صف')->plural($export->successful_rows) . '.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' ' . str('صف')->plural($failedRowsCount) . ' فشل في التصدير.';
        }

        return $body;
    }
}
