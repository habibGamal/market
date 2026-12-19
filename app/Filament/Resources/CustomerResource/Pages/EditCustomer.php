<?php

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Filament\Resources\CustomerResource;
use App\Models\User;
use App\Services\CustomerPointsService;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;

    protected int $previousRatingPoints = 0;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
            Actions\RestoreAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (array_key_exists('rating_points', $data)) {
            $data['rating_points'] = max(0, (int) $data['rating_points']);
        }

        return $data;
    }

    protected function beforeSave(): void
    {
        $this->previousRatingPoints = (int) ($this->record->getRawOriginal('rating_points') ?? $this->record->rating_points ?? 0);
    }

    protected function afterSave(): void
    {
        $newRatingPoints = (int) $this->record->fresh()->rating_points;

        if ($newRatingPoints !== $this->previousRatingPoints) {
            app(CustomerPointsService::class)->recordManualAdjustment(
                $this->record,
                $this->previousRatingPoints,
                $newRatingPoints,
                auth()->user() instanceof User ? auth()->user() : null,
            );
        }
    }
}
