<?php

namespace App\Filament\Resources\StockItemResource\Pages;

use App\Filament\Resources\StockItemResource;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewStockItem extends ViewRecord
{
    protected static string $resource = StockItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('toggleActive')
                ->label(fn (): string => $this->record->is_active ? 'قفل المنتج' : 'فتح المنتج')
                ->icon(fn (): string => $this->record->is_active ? 'heroicon-o-lock-closed' : 'heroicon-o-lock-open')
                ->color(fn (): string => $this->record->is_active ? 'danger' : 'success')
                ->visible(fn (): bool => auth()->user()?->can('update', $this->record) ?? false)
                ->requiresConfirmation()
                ->modalHeading(fn (): string => $this->record->is_active ? 'تأكيد قفل المنتج' : 'تأكيد فتح المنتج')
                ->action(function (): void {
                    abort_unless(auth()->user()?->can('update', $this->record), 403);

                    $nextState = ! (bool) $this->record->is_active;
                    $this->record->update(['is_active' => $nextState]);
                    $this->record->refresh();

                    Notification::make()
                        ->title($nextState ? 'تم فتح المنتج بنجاح' : 'تم قفل المنتج بنجاح')
                        ->success()
                        ->send();
                }),
            Actions\EditAction::make(),
        ];
    }
}
