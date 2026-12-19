<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Filament\Resources\OrderResource;
use App\Models\Order;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Components\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    public function getTabs(): array
    {
        return [
            'all' => Tab::make()
                ->label('الكل'),
            'today_pre_midnight' => Tab::make()
                ->label('طلبات اليوم (قبل منتصف الليل)')
                ->modifyQueryUsing(fn(Builder $query) => $query->todayPreMidnight())
                ->badge(fn() => Order::query()->todayPreMidnight()->count())
                ->badgeColor('warning'),
            'assignable_to_drivers' => Tab::make()
                ->label('يمكن تعيينها لمندوبين التسليم')
                ->modifyQueryUsing(fn(Builder $query) => $query->assignableToDrivers()),
            'needs_issue_note' => Tab::make()
                ->label('تحتاج الي اذن صرف')
                ->modifyQueryUsing(fn(Builder $query) => $query->needsIssueNote()),
        ];
    }
}
