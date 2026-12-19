<?php

namespace App\Models;

use App\Enums\PointsTransactionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class CustomerPointsTransaction extends Model
{
    protected $fillable = [
        'customer_id',
        'type',
        'points',
        'balance_before',
        'balance_after',
        'order_id',
        'reference_type',
        'reference_id',
        'meta',
        'description',
        'created_by',
    ];

    protected $casts = [
        'type' => PointsTransactionType::class,
        'points' => 'integer',
        'balance_before' => 'integer',
        'balance_after' => 'integer',
        'meta' => 'array',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
