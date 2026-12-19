<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

#[ObservedBy(\App\Observers\ImageCleanupObserver::class)]
class Category extends Model
{
    use HasFactory, LogsActivity;

    public const PARENT_MAP_CACHE_KEY = 'categories.parent_map';

    protected $fillable = ['name', 'image', 'is_active', 'parent_id'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Invalidate cached category hierarchy used for rating points ancestor traversal.
        static::saved(fn () => Cache::forget(self::PARENT_MAP_CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::PARENT_MAP_CACHE_KEY));
    }

    /**
     * Scope a query to only include active categories.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function products()
    {
        return $this->hasMany(related: Product::class);
    }

    public function businessTypes(): BelongsToMany
    {
        return $this->belongsToMany(BusinessType::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->useLogName('category')
            ->setDescriptionForEvent(fn(string $eventName) => "تم " . __("general.events.$eventName") . " الفئة");
    }

    public function determineTitleColumnName(): string
    {
        return 'name';
    }

    public function parent()
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function ratingPointsRule(): MorphOne
    {
        return $this->morphOne(RatingPointsRule::class, 'ruleable');
    }
}
