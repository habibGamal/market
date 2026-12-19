<?php

use App\Enums\PointsTransactionType;
use App\Enums\SettingKey;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\RatingPointsRule;
use App\Models\User;
use App\Services\CustomerPointsService;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Cache::flush();
    settings()->set(SettingKey::RATING_POINTS_PERCENT, 1.0, 'float');
    $this->service = app(CustomerPointsService::class);
});

it('resolves rate precedence as active brand > direct category > nearest ancestor category > global', function () {
    $root = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $mid = Category::factory()->create(['parent_id' => $root->id, 'is_active' => true]);
    $leaf = Category::factory()->create(['parent_id' => $mid->id, 'is_active' => true]);
    $brand = Brand::factory()->create(['is_active' => true]);

    $product = Product::factory()->create([
        'brand_id' => $brand->id,
        'category_id' => $leaf->id,
        'is_active' => true,
    ]);

    // Global fallback when no rules exist
    $global = $this->service->resolveRateForProduct($product);
    expect($global['points_percent'])->toBe(1.0)
        ->and($global['source'])->toBe('global');

    // Root ancestor category rule applies through parent chain
    RatingPointsRule::create([
        'ruleable_type' => Category::class,
        'ruleable_id' => $root->id,
        'points_percent' => 2.5,
        'is_active' => true,
    ]);
    $fromRoot = $this->service->resolveRateForProduct($product);
    expect($fromRoot['points_percent'])->toBe(2.5)
        ->and($fromRoot['source'])->toBe('parent_category')
        ->and($fromRoot['ruleable_id'])->toBe($root->id);

    // Closer ancestor overrides root ancestor
    RatingPointsRule::create([
        'ruleable_type' => Category::class,
        'ruleable_id' => $mid->id,
        'points_percent' => 3.0,
        'is_active' => true,
    ]);
    $fromMid = $this->service->resolveRateForProduct($product);
    expect($fromMid['points_percent'])->toBe(3.0)
        ->and($fromMid['source'])->toBe('parent_category')
        ->and($fromMid['ruleable_id'])->toBe($mid->id);

    // Direct category overrides ancestors
    RatingPointsRule::create([
        'ruleable_type' => Category::class,
        'ruleable_id' => $leaf->id,
        'points_percent' => 4.0,
        'is_active' => true,
    ]);
    $fromLeaf = $this->service->resolveRateForProduct($product);
    expect($fromLeaf['points_percent'])->toBe(4.0)
        ->and($fromLeaf['source'])->toBe('category')
        ->and($fromLeaf['ruleable_id'])->toBe($leaf->id);

    // Brand rule overrides direct category
    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brand->id,
        'points_percent' => 6.0,
        'is_active' => true,
    ]);
    $fromBrand = $this->service->resolveRateForProduct($product);
    expect($fromBrand['points_percent'])->toBe(6.0)
        ->and($fromBrand['source'])->toBe('brand')
        ->and($fromBrand['ruleable_id'])->toBe($brand->id);
});

it('treats explicit zero percent rule as an exclusion override', function () {
    $brand = Brand::factory()->create(['is_active' => true]);
    $category = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $product = Product::factory()->create([
        'brand_id' => $brand->id,
        'category_id' => $category->id,
        'is_active' => true,
    ]);

    RatingPointsRule::create([
        'ruleable_type' => Category::class,
        'ruleable_id' => $category->id,
        'points_percent' => 5.0,
        'is_active' => true,
    ]);

    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brand->id,
        'points_percent' => 0.0,
        'is_active' => true,
    ]);

    $rate = $this->service->resolveRateForProduct($product);
    expect($rate['points_percent'])->toBe(0.0)
        ->and($rate['source'])->toBe('brand');
});

it('skips inactive, future, and expired rules', function () {
    $category = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $brandInactive = Brand::factory()->create(['is_active' => true]);
    $brandFuture = Brand::factory()->create(['is_active' => true]);
    $brandExpired = Brand::factory()->create(['is_active' => true]);

    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brandInactive->id,
        'points_percent' => 9.0,
        'is_active' => false,
    ]);

    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brandFuture->id,
        'points_percent' => 8.0,
        'is_active' => true,
        'starts_at' => now()->addDay(),
    ]);

    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brandExpired->id,
        'points_percent' => 7.0,
        'is_active' => true,
        'ends_at' => now()->subMinute(),
    ]);

    $p1 = Product::factory()->create(['brand_id' => $brandInactive->id, 'category_id' => $category->id]);
    $p2 = Product::factory()->create(['brand_id' => $brandFuture->id, 'category_id' => $category->id]);
    $p3 = Product::factory()->create(['brand_id' => $brandExpired->id, 'category_id' => $category->id]);

    expect($this->service->resolveRateForProduct($p1)['source'])->toBe('global')
        ->and($this->service->resolveRateForProduct($p2)['source'])->toBe('global')
        ->and($this->service->resolveRateForProduct($p3)['source'])->toBe('global');
});

it('guards against category parent cycles and respects max depth', function () {
    $a = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $b = Category::factory()->create(['parent_id' => $a->id, 'is_active' => true]);
    $a->update(['parent_id' => $b->id]);

    $brand = Brand::factory()->create(['is_active' => true]);
    $cycleProduct = Product::factory()->create(['brand_id' => $brand->id, 'category_id' => $a->id]);

    expect($this->service->resolveRateForProduct($cycleProduct)['source'])->toBe('global');

    // Chain deeper than 10 levels should stop at max depth 10
    $deepRoot = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    RatingPointsRule::create([
        'ruleable_type' => Category::class,
        'ruleable_id' => $deepRoot->id,
        'points_percent' => 10.0,
        'is_active' => true,
    ]);

    $parentId = $deepRoot->id;
    for ($i = 0; $i < 11; $i++) {
        $node = Category::factory()->create(['parent_id' => $parentId, 'is_active' => true]);
        $parentId = $node->id;
    }

    $deepProduct = Product::factory()->create(['brand_id' => $brand->id, 'category_id' => $parentId]);
    expect($this->service->resolveRateForProduct($deepProduct)['source'])->toBe('global');
});

it('allocates integer points with Largest Remainder Hamilton method', function () {
    $brand = Brand::factory()->create(['is_active' => true]);
    $category = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brand->id,
        'points_percent' => 0.5,
        'is_active' => true,
    ]);

    $product = Product::factory()->create(['brand_id' => $brand->id, 'category_id' => $category->id]);

    // 3 items each worth 100 EGP at 0.5% => 0.5 + 0.5 + 0.5 = 1.5 => rounds to 2 total
    $result = $this->service->calculatePointsForItems([
        ['product' => $product, 'total' => 100],
        ['product' => $product, 'total' => 100],
        ['product' => $product, 'total' => 100],
    ]);

    $itemPoints = array_column($result['items'], 'points');
    expect($result['total_points'])->toBe(2)
        ->and(array_sum($itemPoints))->toBe(2)
        ->and($itemPoints)->toBe([1, 1, 0]);
});

it('invalidates active rules and category parent map caches on save and delete', function () {
    $category = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $brand = Brand::factory()->create(['is_active' => true]);
    $product = Product::factory()->create(['brand_id' => $brand->id, 'category_id' => $category->id]);

    // Warm caches
    $this->service->resolveRateForProduct($product);
    expect(Cache::has(RatingPointsRule::ACTIVE_RULES_CACHE_KEY))->toBeTrue()
        ->and(Cache::has(Category::PARENT_MAP_CACHE_KEY))->toBeTrue();

    $rule = RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brand->id,
        'points_percent' => 3.5,
        'is_active' => true,
    ]);

    expect(Cache::has(RatingPointsRule::ACTIVE_RULES_CACHE_KEY))->toBeFalse();
    expect($this->service->resolveRateForProduct($product)['points_percent'])->toBe(3.5);

    $rule->delete();
    expect(Cache::has(RatingPointsRule::ACTIVE_RULES_CACHE_KEY))->toBeFalse();
    expect($this->service->resolveRateForProduct($product)['source'])->toBe('global');

    $category->update(['name' => 'Updated Category']);
    expect(Cache::has(Category::PARENT_MAP_CACHE_KEY))->toBeFalse();
});

it('filters display rules to active rules on active brands and categories only', function () {
    $activeBrand = Brand::factory()->create(['is_active' => true]);
    $inactiveBrand = Brand::factory()->create(['is_active' => false]);
    $activeCategory = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $inactiveCategory = Category::factory()->create(['parent_id' => -1, 'is_active' => false]);

    RatingPointsRule::create(['ruleable_type' => Brand::class, 'ruleable_id' => $activeBrand->id, 'points_percent' => 4.0, 'is_active' => true]);
    RatingPointsRule::create(['ruleable_type' => Brand::class, 'ruleable_id' => $inactiveBrand->id, 'points_percent' => 5.0, 'is_active' => true]);
    RatingPointsRule::create(['ruleable_type' => Category::class, 'ruleable_id' => $activeCategory->id, 'points_percent' => 2.0, 'is_active' => true]);
    RatingPointsRule::create(['ruleable_type' => Category::class, 'ruleable_id' => $inactiveCategory->id, 'points_percent' => 3.0, 'is_active' => true]);

    $display = $this->service->getActiveRulesForDisplay();

    expect($display['brands'])->toHaveCount(1)
        ->and($display['brands'][0]['ruleable_id'])->toBe($activeBrand->id)
        ->and($display['categories'])->toHaveCount(1)
        ->and($display['categories'][0]['ruleable_id'])->toBe($activeCategory->id);
});

it('records manual adjustments and skips zero deltas', function () {
    $customer = Customer::factory()->create(['rating_points' => 50]);
    $admin = User::factory()->create();

    expect($this->service->recordManualAdjustment($customer, 50, 50, $admin))->toBeNull();

    $tx = $this->service->recordManualAdjustment($customer, 50, 80, $admin, 'Bonus');
    expect($tx)->not->toBeNull()
        ->and($tx->type)->toBe(PointsTransactionType::MANUAL_ADJUSTMENT)
        ->and($tx->points)->toBe(30)
        ->and($tx->balance_before)->toBe(50)
        ->and($tx->balance_after)->toBe(80)
        ->and($tx->created_by)->toBe($admin->id);
});

it('rounds deprecated addPoints and clamps deprecated removePoints at zero', function () {
    $customer = Customer::factory()->create(['rating_points' => 1]);
    settings()->set(SettingKey::RATING_POINTS_PERCENT, 1.5, 'float');

    // 100 * 1.5% = 1.5 -> rounds to 2
    $this->service->addPoints($customer, 100);
    expect($customer->fresh()->rating_points)->toBe(3);

    // 1000 * 1.5% = 15 -> clamped to 0
    $this->service->removePoints($customer, 1000);
    expect($customer->fresh()->rating_points)->toBe(0);
});
