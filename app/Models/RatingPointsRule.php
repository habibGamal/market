<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class RatingPointsRule extends Model
{
    use LogsActivity;

    public const ACTIVE_RULES_CACHE_KEY = 'rating_points_rules.active';

    protected $fillable = [
        'ruleable_type',
        'ruleable_id',
        'points_percent',
        'is_active',
        'starts_at',
        'ends_at',
        'description',
    ];

    protected $casts = [
        'points_percent' => 'decimal:2',
        'is_active' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Invalidate cached active rules whenever a rule is created, updated, or deleted.
        static::saved(fn () => Cache::forget(self::ACTIVE_RULES_CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::ACTIVE_RULES_CACHE_KEY));
    }

    public function ruleable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Determine whether this rule is active and within its effective date window.
     */
    public function isEffectiveAt(?CarbonInterface $at = null): bool
    {
        $now = $at ?? now();

        return (bool) $this->is_active
            && ($this->starts_at === null || $this->starts_at->lte($now))
            && ($this->ends_at === null || $this->ends_at->gte($now));
    }

    /**
     * Filter rules that are active and within their effective date window.
     */
    public function scopeActiveNow(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $now = $at ?? now();

        return $query
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->useLogName('rating_points_rule')
            ->setDescriptionForEvent(fn (string $eventName) => 'تم ' . __("general.events.$eventName") . ' قاعدة نقاط التقييم');
    }
}
