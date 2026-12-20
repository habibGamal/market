<?php

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Filament\Resources\CustomerResource;
use App\Models\User;
use App\Services\CustomerPointsService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('adjustPoints')
                ->label('تعديل النقاط')
                ->icon('heroicon-o-sparkles')
                ->color('warning')
                ->visible(fn (): bool => auth()->user()?->can('update_customer') ?? false)
                ->form([
                    Forms\Components\Select::make('operation')
                        ->label('نوع العملية')
                        ->options([
                            'add' => 'إضافة نقاط',
                            'deduct' => 'خصم نقاط',
                        ])
                        ->default('add')
                        ->required(),
                    Forms\Components\TextInput::make('points')
                        ->label('عدد النقاط')
                        ->integer()
                        ->minValue(1)
                        ->required(),
                    Forms\Components\Textarea::make('reason')
                        ->label('السبب')
                        ->nullable()
                        ->maxLength(255),
                ])
                ->action(function (array $data): void {
                    $delta = $data['operation'] === 'deduct'
                        ? -((int) $data['points'])
                        : (int) $data['points'];

                    app(CustomerPointsService::class)->applyManualAdjustment(
                        $this->record,
                        $delta,
                        auth()->user() instanceof User ? auth()->user() : null,
                        filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                    );

                    $this->record->refresh();
                    $this->refreshFormData(['rating_points']);

                    Notification::make()
                        ->title('تم تحديث رصيد النقاط')
                        ->success()
                        ->send();
                }),
            Actions\DeleteAction::make(),
            Actions\RestoreAction::make(),
        ];
    }
}
