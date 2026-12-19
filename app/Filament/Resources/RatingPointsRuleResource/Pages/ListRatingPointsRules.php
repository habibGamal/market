<?php

namespace App\Filament\Resources\RatingPointsRuleResource\Pages;

use App\Filament\Resources\RatingPointsRuleResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListRatingPointsRules extends ListRecords
{
    protected static string $resource = RatingPointsRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
