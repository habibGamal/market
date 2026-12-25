<?php

namespace App\Enums;

use App\Models\IssueNote;
use App\Models\Order;
use App\Models\PurchaseInvoice;
use App\Models\ReceiptNote;
use App\Models\ReturnPurchaseInvoice;
use App\Models\StockCounting;
use App\Models\Waste;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

enum PrintableModel: string
{
    case ORDER = 'order';
    case ISSUE_NOTE = 'issue-note';
    case PURCHASE_INVOICE = 'purchase-invoice';
    case RECEIPT_NOTE = 'receipt-note';
    case RETURN_PURCHASE_INVOICE = 'return-purchase-invoice';
    case STOCK_COUNTING = 'stock-counting';
    case WASTE = 'waste';

    /**
     * @return class-string<Model>
     */
    public function modelClass(): string
    {
        return match ($this) {
            self::ORDER => Order::class,
            self::ISSUE_NOTE => IssueNote::class,
            self::PURCHASE_INVOICE => PurchaseInvoice::class,
            self::RECEIPT_NOTE => ReceiptNote::class,
            self::RETURN_PURCHASE_INVOICE => ReturnPurchaseInvoice::class,
            self::STOCK_COUNTING => StockCounting::class,
            self::WASTE => Waste::class,
        };
    }

    public function supportsPdf(): bool
    {
        return $this === self::ORDER;
    }

    public static function fromModel(Model|string $model): self
    {
        $class = is_object($model) ? $model::class : $model;

        return self::tryFromClass($class)
            ?? throw new InvalidArgumentException("Model class [{$class}] is not printable.");
    }

    public static function tryFromClass(?string $class): ?self
    {
        if ($class === null) {
            return null;
        }

        foreach (self::cases() as $case) {
            if ($case->modelClass() === $class) {
                return $case;
            }
        }

        return null;
    }
}
