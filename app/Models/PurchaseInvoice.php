<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Observers\PurchaseInvoiceObserver;
use App\Traits\InvoiceHistory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;

#[ObservedBy(PurchaseInvoiceObserver::class)]
class PurchaseInvoice extends Model
{
    use LogsActivity, InvoiceHistory, HasFactory;

    protected $fillable = [
        'total',
        'status',
        'notes',
        'officer_id',
        'receipt_note_id',
        'supplier_id',
        'execution_date',
        'payment_date',
    ];

    public function getActivitylogOptions(): \Spatie\Activitylog\LogOptions
    {
        return \Spatie\Activitylog\LogOptions::defaults()
            ->logAll()
            ->useLogName('purchase_invoice')
            ->setDescriptionForEvent(fn(string $eventName) => "تم " . __("general.events.$eventName") . " فاتورة الشراء");
    }

    public function tapActivity(Activity $activity, string $eventName)
    {
        $activity->properties = $activity->properties->merge([
            'items' => $this->compareItems(['packets_quantity', 'piece_quantity', 'packet_cost']),
        ]);
    }

    protected $casts = [
        'status' => InvoiceStatus::class,
        'execution_date' => 'date',
        'payment_date' => 'date',
    ];

    public function officer()
    {
        return $this->belongsTo(User::class, 'officer_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items()
    {
        return $this->hasMany(PurchaseInvoiceItem::class);
    }

    public function receipt()
    {
        return $this->belongsTo(ReceiptNote::class, 'receipt_note_id');
    }

    public function printTemplate()
    {
        $this->loadMissing('items.product');

        return printTemplate()
            ->title('فاتورة شراء')
            ->info('رقم الفاتورة', $this->id)
            ->info('تاريخ الفاتورة', $this->created_at->format('Y-m-d h:i:s A'))
            ->info('تاريخ التنفيذ', $this->execution_date ? $this->execution_date->format('Y-m-d') : '-')
            ->info('تاريخ الدفع', $this->payment_date ? $this->payment_date->format('Y-m-d') : '-')
            ->info('تاريخ اخر تحديث', $this->updated_at->format('Y-m-d h:i:s A'))
            ->info('المسؤول', auth()->user()?->name ?? '-')
            ->info('إجمالي العبوات', $this->formatted_total_packets)
            ->total($this->total)
            ->itemHeaders(['المنتج', 'عدد العبوات', 'عدد القطع', 'السعر', 'الإجمالي'])
            ->items($this->items->map(function ($item) {
                return [
                    $item->product->name,
                    $item->packets_quantity,
                    $item->piece_quantity,
                    $item->packet_cost,
                    $item->total,
                ];
            })->toArray());
    }

    public function getTotalPacketsAttribute(): int
    {
        if ($this->relationLoaded('items')) {
            return (int) $this->items->sum('packets_quantity');
        }

        if (array_key_exists('items_sum_packets_quantity', $this->attributes)) {
            return (int) ($this->attributes['items_sum_packets_quantity'] ?? 0);
        }

        return (int) $this->items()->sum('packets_quantity');
    }

    public function getTotalPiecesAttribute(): int
    {
        if ($this->relationLoaded('items')) {
            return (int) $this->items->sum('piece_quantity');
        }

        if (array_key_exists('items_sum_piece_quantity', $this->attributes)) {
            return (int) ($this->attributes['items_sum_piece_quantity'] ?? 0);
        }

        return (int) $this->items()->sum('piece_quantity');
    }

    public function getTotalEquivalentPacketsAttribute(): float
    {
        $this->loadMissing('items.product');

        $total = $this->items->sum(function ($item): float {
            $packetsQuantity = (float) ($item->packets_quantity ?? 0);
            $pieceQuantity = (float) ($item->piece_quantity ?? 0);
            $packetToPiece = max(1, (int) ($item->product?->packet_to_piece ?? 1));

            return $packetsQuantity + ($pieceQuantity / $packetToPiece);
        });

        return round((float) $total, 2);
    }

    public function getFormattedTotalPacketsAttribute(): string
    {
        $packets = $this->total_packets;
        $pieces = $this->total_pieces;

        if ($pieces > 0) {
            return "{$packets} عبوة و {$pieces} قطعة";
        }

        return "{$packets} عبوة";
    }

    public function getClosedAttribute()
    {
        return $this->status === InvoiceStatus::CLOSED;
    }

    public function getDeletableAttribute()
    {
        return $this->receipt_note_id === null;
    }

    public function getRawStatusAttribute()
    {
        return $this->status->value;
    }

    /**
     * Scope a query to only include closed purchase invoices.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeClosed($query)
    {
        return $query->where('status', InvoiceStatus::CLOSED);
    }

    public function scopeWithoutReceipt($query)
    {
        return $query->closed()->where('receipt_note_id', null);
    }
}
