<?php

namespace App\Filament\Resources\CustomerResource\RelationManagers;

use App\Enums\PointsTransactionType;
use App\Filament\Resources\OrderResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PointsTransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'pointsTransactions';

    protected static ?string $title = 'سجل حركات النقاط';

    protected static ?string $modelLabel = 'حركة نقاط';

    protected static ?string $pluralModelLabel = 'حركات النقاط';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['creator', 'order']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('رقم الحركة')
                    ->sortable(),

                Tables\Columns\TextColumn::make('type')
                    ->label('نوع العملية')
                    ->badge()
                    ->sortable(),

                Tables\Columns\TextColumn::make('points')
                    ->label('النقاط')
                    ->formatStateUsing(fn ($state): string => ((int) $state > 0 ? '+' : '') . (int) $state)
                    ->badge()
                    ->color(fn ($state): string => match (true) {
                        (int) $state > 0 => 'success',
                        (int) $state < 0 => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('balance_before')
                    ->label('الرصيد قبل')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('balance_after')
                    ->label('الرصيد بعد')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('order_id')
                    ->label('رقم الطلب')
                    ->formatStateUsing(fn ($state): string => $state ? "#{$state}" : '-')
                    ->placeholder('-')
                    ->url(function ($record): ?string {
                        if (! $record->order || ! OrderResource::canView($record->order)) {
                            return null;
                        }

                        return OrderResource::getUrl('view', ['record' => $record->order_id]);
                    })
                    ->openUrlInNewTab(),

                Tables\Columns\TextColumn::make('description')
                    ->label('الوصف')
                    ->limit(50)
                    ->placeholder('-')
                    ->searchable(),

                Tables\Columns\TextColumn::make('creator.name')
                    ->label('بواسطة')
                    ->placeholder('النظام')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('تاريخ العملية')
                    ->dateTime('Y-m-d h:i A')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('type')
                    ->label('نوع العملية')
                    ->options(PointsTransactionType::toSelectArray()),
            ])
            ->headerActions([])
            ->actions([])
            ->bulkActions([]);
    }
}
