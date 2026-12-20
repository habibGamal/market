<?php

use App\Enums\PointsTransactionType;
use App\Filament\Resources\BrandResource\Pages\ListBrands;
use App\Filament\Resources\CategoryResource\Pages\ListCategories;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Resources\OrderResource\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\RatingPointsRuleResource\Pages\CreateRatingPointsRule;
use App\Filament\Resources\RatingPointsRuleResource\Pages\EditRatingPointsRule;
use App\Filament\Resources\RatingPointsRuleResource\Pages\ListRatingPointsRules;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerPointsTransaction;
use App\Models\Order;
use App\Models\RatingPointsRule;
use App\Models\User;
use App\Policies\RatingPointsRulePolicy;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use function Pest\Livewire\livewire;

beforeEach(function () {
    Cache::flush();
    $this->admin = User::factory()->create();

    foreach ([
        'view_rating::points::rule',
        'view_any_rating::points::rule',
        'create_rating::points::rule',
        'update_rating::points::rule',
        'delete_rating::points::rule',
        'delete_any_rating::points::rule',
        'view_any_brand',
        'view_any_category',
        'update_customer',
        'view_any_customer',
    ] as $permission) {
        $perm = Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        $this->admin->givePermissionTo($perm);
    }

    $this->actingAs($this->admin);
});

it('can render rating points rule index, create, and edit pages', function () {
    $brand = Brand::factory()->create(['is_active' => true]);
    $rule = RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brand->id,
        'points_percent' => 2.5,
        'is_active' => true,
    ]);

    livewire(ListRatingPointsRules::class)->assertSuccessful();
    livewire(CreateRatingPointsRule::class)->assertSuccessful();
    livewire(EditRatingPointsRule::class, ['record' => $rule->getRouteKey()])->assertSuccessful();
});

it('can create brand and category rules including zero percent exclusion', function () {
    $brand = Brand::factory()->create(['is_active' => true]);
    $category = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);

    livewire(CreateRatingPointsRule::class)
        ->fillForm([
            'ruleable_type' => Brand::class,
            'ruleable_id' => $brand->id,
            'points_percent' => 4.5,
            'is_active' => true,
            'description' => 'Brand bonus',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    livewire(CreateRatingPointsRule::class)
        ->fillForm([
            'ruleable_type' => Category::class,
            'ruleable_id' => $category->id,
            'points_percent' => 0,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('rating_points_rules', [
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brand->id,
        'points_percent' => 4.50,
    ]);

    $this->assertDatabaseHas('rating_points_rules', [
        'ruleable_type' => Category::class,
        'ruleable_id' => $category->id,
        'points_percent' => 0.00,
    ]);
});

it('enforces uniqueness per ruleable entity and valid percentages and dates', function () {
    $brand = Brand::factory()->create(['is_active' => true]);

    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brand->id,
        'points_percent' => 2.0,
        'is_active' => true,
    ]);

    livewire(CreateRatingPointsRule::class)
        ->fillForm([
            'ruleable_type' => Brand::class,
            'ruleable_id' => $brand->id,
            'points_percent' => 3.0,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['ruleable_id' => ['unique']]);

    $otherBrand = Brand::factory()->create(['is_active' => true]);
    livewire(CreateRatingPointsRule::class)
        ->fillForm([
            'ruleable_type' => Brand::class,
            'ruleable_id' => $otherBrand->id,
            'points_percent' => 150,
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDay()->toDateTimeString(),
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['points_percent', 'ends_at']);
});

it('logs manual adjustment transaction via header action and ignores direct rating_points edit', function () {
    $customer = Customer::factory()->create([
        'phone' => '01012345678',
        'rating_points' => 40,
    ]);

    // Saving the EditCustomer form must not mutate rating_points or log a transaction
    livewire(EditCustomer::class, ['record' => $customer->getRouteKey()])
        ->fillForm([
            'rating_points' => 999,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($customer->fresh()->rating_points)->toBe(40)
        ->and(CustomerPointsTransaction::where('customer_id', $customer->id)->count())->toBe(0);

    livewire(EditCustomer::class, ['record' => $customer->getRouteKey()])
        ->callAction('adjustPoints', data: [
            'operation' => 'add',
            'points' => 35,
            'reason' => 'Admin bonus',
        ])
        ->assertHasNoActionErrors();

    expect($customer->fresh()->rating_points)->toBe(75);

    $tx = CustomerPointsTransaction::where('customer_id', $customer->id)->firstOrFail();
    expect($tx->type)->toBe(PointsTransactionType::MANUAL_ADJUSTMENT)
        ->and($tx->points)->toBe(35)
        ->and($tx->balance_before)->toBe(40)
        ->and($tx->balance_after)->toBe(75)
        ->and($tx->description)->toBe('Admin bonus')
        ->and($tx->created_by)->toBe($this->admin->id);

    livewire(EditCustomer::class, ['record' => $customer->getRouteKey()])
        ->callAction('adjustPoints', data: [
            'operation' => 'deduct',
            'points' => 20,
            'reason' => 'Manual correction',
        ])
        ->assertHasNoActionErrors();

    expect($customer->fresh()->rating_points)->toBe(55)
        ->and(CustomerPointsTransaction::where('customer_id', $customer->id)->count())->toBe(2);
});

it('exposes points columns on categories, brands, and order items relation manager', function () {
    livewire(ListCategories::class)->assertTableColumnExists('ratingPointsRule.points_percent');
    livewire(ListBrands::class)->assertTableColumnExists('ratingPointsRule.points_percent');

    $order = Order::factory()->create();
    livewire(ItemsRelationManager::class, [
        'ownerRecord' => $order,
        'pageClass' => \App\Filament\Resources\OrderResource\Pages\ViewOrder::class,
    ])
        ->assertTableColumnExists('points_percent')
        ->assertTableColumnExists('earned_points');
});

it('checks shield permissions through RatingPointsRulePolicy', function () {
    $policy = new RatingPointsRulePolicy();
    $unauthorized = User::factory()->create();
    $brand = Brand::factory()->create();
    $rule = RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brand->id,
        'points_percent' => 1.0,
        'is_active' => true,
    ]);

    expect($policy->viewAny($this->admin))->toBeTrue()
        ->and($policy->view($this->admin, $rule))->toBeTrue()
        ->and($policy->create($this->admin))->toBeTrue()
        ->and($policy->update($this->admin, $rule))->toBeTrue()
        ->and($policy->delete($this->admin, $rule))->toBeTrue()
        ->and($policy->deleteAny($this->admin))->toBeTrue()
        ->and($policy->viewAny($unauthorized))->toBeFalse()
        ->and($policy->create($unauthorized))->toBeFalse();
});

it('evaluates isEffectiveAt accurately and renders default label for inactive or expired rules on brands and categories', function () {
    $activeBrand = Brand::factory()->create(['is_active' => true]);
    $inactiveBrand = Brand::factory()->create(['is_active' => true]);
    $expiredBrand = Brand::factory()->create(['is_active' => true]);

    $activeBrandRule = RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $activeBrand->id,
        'points_percent' => 4.5,
        'is_active' => true,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addHour(),
    ]);
    $inactiveBrandRule = RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $inactiveBrand->id,
        'points_percent' => 9.0,
        'is_active' => false,
    ]);
    $expiredBrandRule = RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $expiredBrand->id,
        'points_percent' => 7.0,
        'is_active' => true,
        'ends_at' => now()->subMinute(),
    ]);

    expect($activeBrandRule->isEffectiveAt())->toBeTrue()
        ->and($inactiveBrandRule->isEffectiveAt())->toBeFalse()
        ->and($expiredBrandRule->isEffectiveAt())->toBeFalse();

    $activeCategory = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $inactiveCategory = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $expiredCategory = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);

    RatingPointsRule::create([
        'ruleable_type' => Category::class,
        'ruleable_id' => $activeCategory->id,
        'points_percent' => 3.25,
        'is_active' => true,
    ]);
    RatingPointsRule::create([
        'ruleable_type' => Category::class,
        'ruleable_id' => $inactiveCategory->id,
        'points_percent' => 8.0,
        'is_active' => false,
    ]);
    RatingPointsRule::create([
        'ruleable_type' => Category::class,
        'ruleable_id' => $expiredCategory->id,
        'points_percent' => 6.0,
        'is_active' => true,
        'ends_at' => now()->subMinute(),
    ]);

    livewire(ListBrands::class)
        ->assertCanSeeTableRecords([$activeBrand, $inactiveBrand, $expiredBrand])
        ->assertTableColumnStateSet('ratingPointsRule.points_percent', 4.5, record: $activeBrand)
        ->assertTableColumnStateSet('ratingPointsRule.points_percent', null, record: $inactiveBrand)
        ->assertTableColumnStateSet('ratingPointsRule.points_percent', null, record: $expiredBrand)
        ->assertSee('4.50%')
        ->assertSee('افتراضي')
        ->assertDontSee('9.00%')
        ->assertDontSee('7.00%');

    livewire(ListCategories::class)
        ->assertCanSeeTableRecords([$activeCategory, $inactiveCategory, $expiredCategory])
        ->assertTableColumnStateSet('ratingPointsRule.points_percent', 3.25, record: $activeCategory)
        ->assertTableColumnStateSet('ratingPointsRule.points_percent', null, record: $inactiveCategory)
        ->assertTableColumnStateSet('ratingPointsRule.points_percent', null, record: $expiredCategory)
        ->assertSee('3.25%')
        ->assertSee('افتراضي')
        ->assertDontSee('8.00%')
        ->assertDontSee('6.00%');
});
