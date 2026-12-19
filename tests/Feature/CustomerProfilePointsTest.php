<?php

use App\Enums\PointsTransactionType;
use App\Enums\SettingKey;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerPointsTransaction;
use App\Models\RatingPointsRule;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Cache::flush();
    settings()->set(SettingKey::RATING_POINTS_PERCENT, 1.5, 'float');
});

it('redirects guests away from the customer points page', function () {
    $this->get('/profile/points')
        ->assertRedirect('/login');
});

it('passes pointsSummary to profile edit page', function () {
    $customer = Customer::factory()->create(['rating_points' => 42]);
    $brand = Brand::factory()->create(['is_active' => true]);

    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brand->id,
        'points_percent' => 5.0,
        'is_active' => true,
    ]);

    $this->actingAs($customer, 'customer')
        ->get('/profile')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Profile/Edit')
            ->where('pointsSummary.base_percent', 1.5)
            ->where('pointsSummary.max_percent', 5)
            ->where('pointsSummary.active_rules_count', 1)
            ->where('pointsSummary.brand_rules_count', 1)
            ->where('pointsSummary.category_rules_count', 0)
        );
});

it('displays balance, stats, active rules only, and own paginated transactions on profile points page', function () {
    $customer = Customer::factory()->create(['rating_points' => 110]);
    $otherCustomer = Customer::factory()->create(['rating_points' => 50]);

    $activeBrand = Brand::factory()->create(['is_active' => true]);
    $inactiveBrand = Brand::factory()->create(['is_active' => false]);
    $activeCategory = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);

    RatingPointsRule::create(['ruleable_type' => Brand::class, 'ruleable_id' => $activeBrand->id, 'points_percent' => 4.0, 'is_active' => true]);
    RatingPointsRule::create(['ruleable_type' => Brand::class, 'ruleable_id' => $inactiveBrand->id, 'points_percent' => 8.0, 'is_active' => true]);
    RatingPointsRule::create(['ruleable_type' => Category::class, 'ruleable_id' => $activeCategory->id, 'points_percent' => 0.0, 'is_active' => true]);

    // 16 transactions for pagination check
    for ($i = 1; $i <= 16; $i++) {
        CustomerPointsTransaction::create([
            'customer_id' => $customer->id,
            'type' => PointsTransactionType::ORDER_EARNED,
            'points' => 10,
            'balance_before' => ($i - 1) * 10,
            'balance_after' => $i * 10,
            'description' => "Earned #{$i}",
        ]);
    }

    CustomerPointsTransaction::create([
        'customer_id' => $customer->id,
        'type' => PointsTransactionType::ORDER_RETURNED,
        'points' => -50,
        'balance_before' => 160,
        'balance_after' => 110,
        'description' => 'Returned items',
    ]);

    CustomerPointsTransaction::create([
        'customer_id' => $otherCustomer->id,
        'type' => PointsTransactionType::ORDER_EARNED,
        'points' => 50,
        'balance_before' => 0,
        'balance_after' => 50,
        'description' => 'Other customer secret tx',
    ]);

    $this->actingAs($customer, 'customer')
        ->get('/profile/points')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Profile/Points')
            ->where('balance', 110)
            ->where('stats.total_earned', 160)
            ->where('stats.total_deducted', 50)
            ->where('rules.base_percent', 1.5)
            ->has('rules.brands', 1)
            ->where('rules.brands.0.ruleable_id', $activeBrand->id)
            ->has('rules.categories', 1)
            ->where('rules.categories.0.ruleable_id', $activeCategory->id)
            ->has('transactions', 15)
            ->where('pagination.current_page', 1)
            ->where('pagination.total', 17)
        );

    $this->actingAs($customer, 'customer')
        ->get('/profile/points?page=2')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Profile/Points')
            ->has('transactions', 2)
            ->where('pagination.current_page', 2)
        );
});
