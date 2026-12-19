<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Observers\OrderObserver;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Carbon\Carbon;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

#[ObservedBy(OrderObserver::class)]
class Order extends Model
{
    use HasFactory, LogsActivity;

    protected $casts = [
        'status' => OrderStatus::class,
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function driver()
    {
        return $this->hasOneThrough(
            Driver::class,
            DriverTask::class,
            'order_id', // Foreign key on driver_tasks table
            'id', // Foreign key on drivers table
            'id', // Local key on orders table
            'driver_id' // Local key on driver_tasks table
        );
    }

    public function driverTask(): HasOne
    {
        return $this->hasOne(DriverTask::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function cancelledItems(): HasMany
    {
        return $this->hasMany(CancelledOrderItem::class);
    }

    public function returnItems(): HasMany
    {
        return $this->hasMany(ReturnOrderItem::class);
    }

    public function issueNote(): BelongsTo
    {
        return $this->belongsTo(IssueNote::class, 'issue_note_id');
    }

    public function offers()
    {
        return $this->belongsToMany(Offer::class)->withTimestamps();
    }

    public function scopeNotCancelled($query)
    {
        return $query->whereNot('status', OrderStatus::CANCELLED);
    }

    public function scopeAssignableToDrivers($query)
    {
        return $query->whereDoesntHave('driverTask')
            ->notCancelled()
            ->whereNot('status', OrderStatus::DELIVERED)
            ->whereDate('created_at', '<', now('Africa/Cairo')->startOfDay())
        ;
    }

    public function scopeNeedsIssueNote($query)
    {
        return $query->whereNull('issue_note_id')
            ->notCancelled()
            ->whereHas('driverTask')
            ->whereDate('created_at', '<', now('Africa/Cairo')->startOfDay())
        ;
    }

    public function getIsAssinalbeToDriverAttribute(): bool
    {
        return $this->status !== OrderStatus::DELIVERED &&
            $this->status !== OrderStatus::CANCELLED &&
            $this->created_at->startOfDay()->lt(now('Africa/Cairo')->startOfDay());
    }

    public function getIsAbleToMakeIssueNoteAttribute(): bool
    {
        return is_null($this->issue_note_id) &&
            $this->status !== OrderStatus::CANCELLED &&
            $this->driverTask !== null &&
            $this->created_at->startOfDay()->lt(now('Africa/Cairo')->startOfDay());
    }

    public function scopeTodayPreMidnight($query, ?Carbon $asOfUtc = null)
    {
        $cairoStartOfDayUtc = ($asOfUtc ? $asOfUtc->copy()->setTimezone('Africa/Cairo') : now('Africa/Cairo'))
            ->startOfDay()
            ->utc();

        $query->whereNull('issue_note_id')
            ->where('status', OrderStatus::PENDING)
            ->where('created_at', '>=', $cairoStartOfDayUtc);

        if ($asOfUtc !== null) {
            $query->where('created_at', '<=', $asOfUtc->copy()->utc());
        }

        return $query;
    }

    public function getIsPreMidnightDraftEligibleAttribute(): bool
    {
        if (! is_null($this->issue_note_id) || $this->status !== OrderStatus::PENDING) {
            return false;
        }

        if ($this->created_at === null) {
            return false;
        }

        $cairoStartOfDayUtc = now('Africa/Cairo')->startOfDay()->utc();

        return $this->created_at->copy()->utc()->gte($cairoStartOfDayUtc);
    }

    protected function returnsTotal(): Attribute
    {
        return Attribute::make(
            get: function (): float {
                if ($this->relationLoaded('returnItems')) {
                    return (float) $this->returnItems->sum('total');
                }

                if (array_key_exists('returns_total', $this->attributes)) {
                    return (float) ($this->attributes['returns_total'] ?? 0);
                }

                return (float) $this->returnItems()->sum('total');
            }
        );
    }

    protected function netTotal(): Attribute
    {
        return Attribute::make(
            get: function () {
                return $this->total - $this->returns_total - $this->discount;
            }
        );
    }

    protected function profit(): Attribute
    {
        return Attribute::make(
            get: function () {
                $totalProfit = $this->items->sum('profit');
                return $totalProfit;
            }
        );
    }

    protected function netProfit(): Attribute
    {
        return Attribute::make(
            get: function () {
                $totalReturns = $this->returnItems->sum('profit');
                return $this->profit - $totalReturns - $this->discount;
            }
        );
    }

    /**
     * Calculate the net quantity for an order item after returns
     *
     * @param OrderItem $item The order item
     * @param array $returnedItems Collection of returned items grouped by product_id
     * @return array Contains 'netPieceQty', 'netPacketsQty', 'quantityDisplay', and 'netTotal'
     */
    protected function calculateNetQuantity($item, $returnedItems)
    {
        // Get returned quantities for this product (or zero if none)
        $returned = $returnedItems[$item->product_id] ?? ['piece_quantity' => 0, 'packets_quantity' => 0];

        // Calculate net quantities after returns
        $netPieceQty = max(0, $item->piece_quantity - $returned['piece_quantity']);
        $netPacketsQty = max(0, $item->packets_quantity - $returned['packets_quantity']);

        // Format quantity display
        $quantityDisplay = '';
        if ($netPacketsQty > 0) {
            $quantityDisplay .= $netPacketsQty . ' عبوة';
            if ($netPieceQty > 0) {
                $quantityDisplay .= "<br/>";
            }
        }
        if ($netPieceQty > 0) {
            $quantityDisplay .= $netPieceQty . ' قطعة';
        }

        // If everything was returned
        if ($netPieceQty == 0 && $netPacketsQty == 0) {
            $quantityDisplay = 'مرتجع بالكامل';
        }

        // Calculate the net total for this item after returns
        $netTotal = $item->total -
            ($returned['piece_quantity'] * $item->piece_price) -
            ($returned['packets_quantity'] * $item->packet_price);

        return [
            'netPieceQty' => $netPieceQty,
            'netPacketsQty' => $netPacketsQty,
            'quantityDisplay' => $quantityDisplay,
            'netTotal' => $netTotal
        ];
    }

    protected function getSortedItems(): \Illuminate\Support\Collection
    {
        return \App\Support\ArabicSorter::sortCollection(
            $this->items,
            fn ($item) => $item->product?->name ?? '',
            fn ($item) => $item->id
        );
    }

    /**
     * Compute print totals so subtotal reconciles with displayed net item rows
     * even when both returns and offer discounts apply.
     *
     * @return array{subtotal: float, discount: float, netTotal: float}
     */
    protected function getPrintTotals(): array
    {
        $totalReturns = (float) $this->returnItems->sum('total');
        $subtotal = max(0.0, (float) $this->total - $totalReturns);
        $discount = max(0.0, (float) $this->discount);
        $netTotal = max(0.0, (float) $this->netTotal);

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'netTotal' => $netTotal,
        ];
    }

    public function printTemplate()
    {
        $this->loadMissing('items.product', 'customer', 'returnItems');

        // Get returned items by product_id for easy lookup
        $returnedItems = $this->returnItems->groupBy('product_id')
            ->map(function ($items) {
                return [
                    'piece_quantity' => $items->sum('piece_quantity'),
                    'packets_quantity' => $items->sum('packets_quantity')
                ];
            });

        $totals = $this->getPrintTotals();

        $template = printTemplate()
            ->title('طلب')
            ->info('رقم الطلب', $this->id)
            ->info('تاريخ الطلب', $this->created_at->format('Y-m-d h:i:s A'))
            ->info('العميل', $this->customer->name)
            ->info('رقم الهاتف', $this->customer->phone)
            ->info('العنوان', $this->customer->address)
            ->info('الحالة', $this->status->getLabel())
            ->total($totals['netTotal'])
            ->roundTotalUp()
            ->footer(settings(SettingKey::ORDER_RECEIPT_FOOTER, '') ?? '')
            ->layout58mm();

        if ($totals['discount'] > 0) {
            $template
                ->subtotal($totals['subtotal'])
                ->discount($totals['discount']);
        }

        // Add items sorted alphabetically with conditional headers
        $this->getSortedItems()->each(function ($item) use ($template, $returnedItems) {
            $netQuantity = $this->calculateNetQuantity($item, $returnedItems);
            $itemData = [];
            $itemHeaders = [];

            // Always include product name and total
            $itemData[] = [$item->product->name , $netQuantity['netTotal']];
            $itemHeaders[] = ['المنتج' , 'الإجمالي'];

            // Include packets only if there are any
            if ($netQuantity['netPacketsQty'] > 0) {
                $itemData[] = [
                    $netQuantity['netPacketsQty'],
                    $item->packet_price
                ];
                $itemHeaders[] = [
                    'عبوات',
                    'سعر العبوة'
                ];
            }

            // Include pieces only if there are any
            if ($netQuantity['netPieceQty'] > 0) {
                $itemData[] = [
                    $netQuantity['netPieceQty'],
                    $item->piece_price
                ];
                $itemHeaders[] = [
                    'قطع',
                    'سعر القطعة'
                ];
            }

            $template->itemWithHeaders($itemData, $itemHeaders);
        });


        return $template;
    }

    public function printTemplatePdf()
    {
        $this->loadMissing('items.product', 'customer.area', 'returnItems');

        // Get returned items by product_id for easy lookup
        $returnedItems = $this->returnItems->groupBy('product_id')
            ->map(function ($items) {
                return [
                    'piece_quantity' => $items->sum('piece_quantity'),
                    'packets_quantity' => $items->sum('packets_quantity')
                ];
            });

        $totals = $this->getPrintTotals();

        // Keep address as the 7th info row so it spans both columns in the 2-column RTL grid
        $template = printTemplate()
            ->title('فاتورة طلب')
            ->info('رقم الطلب', $this->id)
            ->info('تاريخ الطلب', $this->created_at->format('Y-m-d h:i:s A'))
            ->info('اسم العميل', $this->customer->name)
            ->info('رقم الهاتف', $this->customer->phone)
            ->info('حالة الطلب', $this->status->getLabel())
            ->info('المنطقة', $this->customer->area->name ?? '')
            ->info('العنوان', $this->customer->address)
            ->total($totals['netTotal'])
            ->roundTotalUp()
            ->currency('جنيه');

        if ($totals['discount'] > 0) {
            $template
                ->subtotal($totals['subtotal'])
                ->discount($totals['discount']);
        }

        // Build table headers and rows
        $headers = ['المنتج', 'عبوات', 'سعر العبوة', 'قطع', 'سعر القطعة', 'الإجمالي'];
        $items = [];

        $this->getSortedItems()->each(function ($item) use (&$items, $returnedItems) {
            $netQuantity = $this->calculateNetQuantity($item, $returnedItems);

            // Only add items that haven't been fully returned
            if ($netQuantity['netPieceQty'] > 0 || $netQuantity['netPacketsQty'] > 0) {
                $items[] = [
                    $item->product->name,
                    $netQuantity['netPacketsQty'] > 0 ? $netQuantity['netPacketsQty'] : '-',
                    $netQuantity['netPacketsQty'] > 0 ? number_format($item->packet_price, 2) . ' جنيه' : '-',
                    $netQuantity['netPieceQty'] > 0 ? $netQuantity['netPieceQty'] : '-',
                    $netQuantity['netPieceQty'] > 0 ? number_format($item->piece_price, 2) . ' جنيه' : '-',
                    number_format($netQuantity['netTotal'], 2) . ' جنيه'
                ];
            }
        });

        $template->itemHeaders($headers)->items($items);

        return $template;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->useLogName('order')
            ->setDescriptionForEvent(fn(string $eventName) => "تم " . __("general.events.$eventName") . " الطلب");
    }
}
