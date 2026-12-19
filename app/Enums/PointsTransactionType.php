<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

enum PointsTransactionType: string implements HasColor, HasIcon, HasLabel
{
    case ORDER_EARNED = 'order_earned';
    case ORDER_CANCELLED = 'order_cancelled';
    case ORDER_RETURNED = 'order_returned';
    case RETURN_REMOVED = 'return_removed';
    case MANUAL_ADJUSTMENT = 'manual_adjustment';

    public function getColor(): ?string
    {
        return match ($this) {
            self::ORDER_EARNED => 'success',
            self::ORDER_CANCELLED => 'danger',
            self::ORDER_RETURNED => 'warning',
            self::RETURN_REMOVED => 'info',
            self::MANUAL_ADJUSTMENT => 'gray',
        };
    }

    public function getIcon(): ?string
    {
        return match ($this) {
            self::ORDER_EARNED => 'heroicon-o-sparkles',
            self::ORDER_CANCELLED => 'heroicon-o-x-circle',
            self::ORDER_RETURNED => 'heroicon-o-arrow-uturn-left',
            self::RETURN_REMOVED => 'heroicon-o-arrow-path',
            self::MANUAL_ADJUSTMENT => 'heroicon-o-adjustments-horizontal',
        };
    }

    public function getLabel(): ?string
    {
        return match ($this) {
            self::ORDER_EARNED => 'نقاط طلب',
            self::ORDER_CANCELLED => 'خصم إلغاء أصناف',
            self::ORDER_RETURNED => 'خصم مرتجع',
            self::RETURN_REMOVED => 'استرداد نقاط مرتجع محذوف',
            self::MANUAL_ADJUSTMENT => 'تعديل يدوي',
        };
    }

    public static function toSelectArray(): array
    {
        return [
            self::ORDER_EARNED->value => self::ORDER_EARNED->getLabel(),
            self::ORDER_CANCELLED->value => self::ORDER_CANCELLED->getLabel(),
            self::ORDER_RETURNED->value => self::ORDER_RETURNED->getLabel(),
            self::RETURN_REMOVED->value => self::RETURN_REMOVED->getLabel(),
            self::MANUAL_ADJUSTMENT->value => self::MANUAL_ADJUSTMENT->getLabel(),
        ];
    }
}
