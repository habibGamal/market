<?php

namespace App\Models;

use App\Observers\OrderItemObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

#[ObservedBy([OrderItemObserver::class])]
class OrderItem extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'product_id',
        'packets_quantity',
        'packet_price',
        'packet_cost',
        'piece_quantity',
        'piece_price',
        'order_id',
        'total',
        'profit',
        'points_percent',
        'earned_points',
    ];

    protected $casts = [
        'points_percent' => 'decimal:2',
        'earned_points' => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->useLogName('order_item')
            ->setDescriptionForEvent(fn(string $eventName) => "تم " . __("general.events.$eventName") . " عنصر الطلب");
    }
}
