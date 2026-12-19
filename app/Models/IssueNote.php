<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\IssueNoteType;
use App\Enums\PaymentStatus;
use App\Traits\InvoiceHistory;
use App\Observers\IssueNoteObserver;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;

#[ObservedBy([IssueNoteObserver::class])]
class IssueNote extends Model
{
    use LogsActivity, InvoiceHistory, HasFactory;

    protected $casts = [
        'total' => 'decimal:2',
        'status' => InvoiceStatus::class,
        'note_type' => IssueNoteType::class,
        'payment_status' => PaymentStatus::class,
    ];

    public function getActivitylogOptions(): \Spatie\Activitylog\LogOptions
    {
        return \Spatie\Activitylog\LogOptions::defaults()
            ->logAll()
            ->useLogName('issue_note')
            ->setDescriptionForEvent(fn(string $eventName) => "تم {$eventName} اذن صرف");
    }

    public function tapActivity(Activity $activity, string $eventName)
    {
        $activity->properties = $activity->properties->merge([
            'items' => $this->compareItems(['packets_quantity', 'piece_quantity', 'packet_cost', 'release_date']),
        ]);
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'officer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(IssueNoteItem::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function printTemplate()
    {
        $this->loadMissing('items.product');

        return printTemplate()
            ->title('اذن صرف')
            ->info('رقم الاذن', $this->id)
            ->info('تاريخ الاذن', $this->created_at->format('Y-m-d h:i:s A'))
            ->info('تاريخ اخر تحديث', $this->updated_at->format('Y-m-d h:i:s A'))
            ->info('المسؤول', auth()->user()?->name ?? '-')
            ->info('الملاحظات', $this->notes ?? '-')
            ->total($this->total)
            ->itemHeaders(['العلامة التجارية', 'المنتج', 'عدد العبوات', 'عدد القطع', 'تاريخ الانتاج', 'المخزون الحالي'])
            ->items($this->items->map(function ($item) {
                $product = $item->product;
                $product->loadSum('stockItems', 'piece_quantity');
                $totalPieces = $product->stock_items_sum_piece_quantity ?? 0;
                $packetToPiece = $product->packet_to_piece ?? 1;

                $packets = floor($totalPieces / $packetToPiece);
                $pieces = $totalPieces % $packetToPiece;
                $currentStock = ($packets > 0 ? "{$packets} عبوة" : '') . ($pieces > 0 ? " و {$pieces} قطعة" : '');

                return [
                    $item->product->brand->name,
                    $item->product->name,
                    $item->packets_quantity,
                    $item->piece_quantity,
                    $item->release_date,
                    $currentStock
                ];
            })->toArray());
    }

    public function getClosedAttribute()
    {
        return $this->status === InvoiceStatus::CLOSED;
    }

    public function getRawStatusAttribute()
    {
        return $this->status->value;
    }

    public function accountantReceiptNotes(): MorphMany
    {
        return $this->morphMany(AccountantReceiptNote::class, 'from_model');
    }

    public function scopeNeedAccountantReceiptNote($query)
    {
        return $query->where('note_type', IssueNoteType::RETURN_PURCHASES)
            ->where('status', InvoiceStatus::CLOSED)
            ->where('payment_status', '!=', PaymentStatus::PAID);
    }

    public function waste()
    {
        return $this->hasOne(Waste::class);
    }

    public function returnPurchaseInvoice()
    {
        return $this->hasOne(ReturnPurchaseInvoice::class);
    }

    public function getTotalPaidAttribute()
    {
        return $this->accountantReceiptNotes()->sum('paid');
    }

    public function getRemainingAmountAttribute()
    {
        return $this->total - $this->total_paid;
    }

    public function updatePaymentStatus()
    {
        $totalPaid = $this->getTotalPaidAttribute();

        if ($totalPaid >= $this->total) {
            $this->payment_status = PaymentStatus::PAID;
        } elseif ($totalPaid > 0) {
            $this->payment_status = PaymentStatus::PARTIAL_PAID;
        } else {
            $this->payment_status = PaymentStatus::UNPAID;
        }

        $this->save();
    }
}
