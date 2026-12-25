<?php

namespace App\Filament\Resources\RatingPointsRuleResource\Pages;

use App\Filament\Resources\RatingPointsRuleResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditRatingPointsRule extends EditRecord
{
    protected static string $resource = RatingPointsRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
