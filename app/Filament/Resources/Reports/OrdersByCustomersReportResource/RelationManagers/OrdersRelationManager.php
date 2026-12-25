<?php

namespace App\Filament\Resources\Reports\OrdersByCustomersReportResource\RelationManagers;

use App\Enums\OrderStatus;
use App\Models\Order;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'orders';
    protected static ?string $title = 'الطلبات';
    protected static ?string $modelLabel = 'طلب';
    protected static ?string $pluralModelLabel = 'الطلبات';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query) {
                $query->select('orders.*')->addSelect([
                    'items_profit' => \App\Models\OrderItem::selectRaw('COALESCE(SUM(profit), 0)')
                        ->whereColumn('order_id', 'orders.id'),
                    'returns_total' => \App\Models\ReturnOrderItem::selectRaw('COALESCE(SUM(total), 0)')
                        ->whereColumn('order_id', 'orders.id'),
                    'returns_profit' => \App\Models\ReturnOrderItem::selectRaw('COALESCE(SUM(profit), 0)')
                        ->whereColumn('order_id', 'orders.id'),
                ])
                ->with(['returnItems', 'items']);
            })
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('رقم الطلب')
                    ->sortable(),
                Tables\Columns\TextColumn::make('total')
                    ->label('إجمالي الطلب')
                    ->money('EGP')
                    ->sortable(),
                Tables\Columns\TextColumn::make('returns_total')
                    ->label('قيمة المرتجعات')
                    ->money('EGP')
                    ->color(fn ($state): ?string => (float) $state > 0 ? 'danger' : null)
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderBy('returns_total', $direction);
                    }),
                Tables\Columns\TextColumn::make('netTotal')
                    ->label('الصافي')
                    ->money('EGP')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
                        $returnsTotalSql = 'COALESCE((SELECT SUM(total) FROM return_order_items WHERE return_order_items.order_id = orders.id), 0)';
                        return $query->orderByRaw("(orders.total - {$returnsTotalSql} - orders.discount) {$dir}");
                    }),
                Tables\Columns\TextColumn::make('netProfit')
                    ->label('صافي الربح')
                    ->money('EGP')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
                        $itemsProfitSql = 'COALESCE((SELECT SUM(profit) FROM order_items WHERE order_items.order_id = orders.id), 0)';
                        $returnsProfitSql = 'COALESCE((SELECT SUM(profit) FROM return_order_items WHERE return_order_items.order_id = orders.id), 0)';
                        return $query->orderByRaw("({$itemsProfitSql} - {$returnsProfitSql} - orders.discount) {$dir}");
                    }),
                Tables\Columns\TextColumn::make('net_profit_percent')
                    ->label('نسبة صافي الربح')
                    ->getStateUsing(function (Order $record) {
                        $netTotal = $record->netTotal;
                        return $netTotal > 0 ? ($record->netProfit / $netTotal) * 100 : 0;
                    })
                    ->formatStateUsing(fn ($state) => number_format($state, 2) . '%')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
                        $itemsProfitSql = 'COALESCE((SELECT SUM(profit) FROM order_items WHERE order_items.order_id = orders.id), 0)';
                        $returnsProfitSql = 'COALESCE((SELECT SUM(profit) FROM return_order_items WHERE return_order_items.order_id = orders.id), 0)';
                        $returnsTotalSql = 'COALESCE((SELECT SUM(total) FROM return_order_items WHERE return_order_items.order_id = orders.id), 0)';
                        return $query->orderByRaw("
                            CASE
                                WHEN (orders.total - {$returnsTotalSql} - orders.discount) > 0
                                THEN (({$itemsProfitSql} - {$returnsProfitSql} - orders.discount) / (orders.total - {$returnsTotalSql} - orders.discount)) * 100
                                ELSE 0
                            END {$dir}
                        ");
                    }),
                Tables\Columns\TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->sortable(),
                Tables\Columns\TextColumn::make('driver.name')
                    ->label('مندوب التسليم')
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('تاريخ الإنشاء')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('الحالة')
                    ->options(OrderStatus::class),
                Tables\Filters\SelectFilter::make('driver')
                    ->label('مندوب التسليم')
                    ->relationship('driver', 'name')
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
            ])
            ->bulkActions([])
            ->emptyStateIcon('heroicon-o-shopping-cart')
            ->emptyStateHeading('لا توجد طلبات')
            ->emptyStateDescription('هذا العميل ليس لديه طلبات حتى الآن');
    }
}
