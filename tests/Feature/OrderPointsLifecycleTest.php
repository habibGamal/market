<?php

use App\Enums\PointsTransactionType;
use App\Enums\SettingKey;
use App\Models\Brand;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerPointsTransaction;
use App\Models\Order;
use App\Models\Product;
use App\Models\RatingPointsRule;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderServices;
use App\Services\PlaceOrderServices;
use App\Services\StockServices;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Cache::flush();
    Warehouse::query()->firstOrCreate(
        ['id' => 1],
        ['name' => 'Main Warehouse', 'address' => 'Test Address'],
    );
    settings()->set(SettingKey::RATING_POINTS_PERCENT, 1.0, 'float');
    settings()->set(SettingKey::MIN_TOTAL_ORDER, 0, 'float');
    settings()->set(SettingKey::STOP_SELLING, false, 'boolean');

    $this->admin = User::factory()->create();
    $this->customer = Customer::factory()->create([
        'blocked' => false,
        'rating_points' => 0,
    ]);

    $this->brand = Brand::factory()->create(['is_active' => true]);
    $this->category = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $this->product = Product::factory()->create([
        'brand_id' => $this->brand->id,
        'category_id' => $this->category->id,
        'packet_cost' => 80,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_to_piece' => 10,
        'is_active' => true,
        'can_sell_pieces' => true,
    ]);

    $this->stockServices = app(StockServices::class);
    $this->stockServices->addTo($this->product, [
        now()->format('Y-m-d') => 500,
    ]);

    $this->placeOrderServices = app(PlaceOrderServices::class);
    $this->orderServices = app(OrderServices::class);
});

it('snapshots item rates, awards points, and creates a ledger transaction on placeOrder', function () {
    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $this->brand->id,
        'points_percent' => 2.5,
        'is_active' => true,
    ]);

    $cart = Cart::create(['customer_id' => $this->customer->id, 'total' => 1000]);
    $cart->items()->create([
        'product_id' => $this->product->id,
        'packets_quantity' => 10,
        'piece_quantity' => 0,
    ]);

    $this->actingAs($this->customer, 'customer');
    $order = $this->placeOrderServices->placeOrder($cart->load('items.product', 'customer'));

    $item = $order->items()->firstOrFail();
    expect((float) $item->points_percent)->toBe(2.5)
        ->and($item->earned_points)->toBe(25)
        ->and($this->customer->fresh()->rating_points)->toBe(25);

    $tx = CustomerPointsTransaction::where('customer_id', $this->customer->id)->firstOrFail();
    expect($tx->type)->toBe(PointsTransactionType::ORDER_EARNED)
        ->and($tx->points)->toBe(25)
        ->and($tx->balance_before)->toBe(0)
        ->and($tx->balance_after)->toBe(25)
        ->and($tx->order_id)->toBe($order->id)
        ->and($tx->created_by)->toBeNull();
});

it('returns estimated_points in previewOrder and rolls back all points mutations', function () {
    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $this->brand->id,
        'points_percent' => 3.0,
        'is_active' => true,
    ]);

    $cart = Cart::create(['customer_id' => $this->customer->id, 'total' => 500]);
    $cart->items()->create([
        'product_id' => $this->product->id,
        'packets_quantity' => 5,
        'piece_quantity' => 0,
    ]);

    $this->actingAs($this->customer, 'customer');
    $preview = $this->placeOrderServices->previewOrder($cart->load('items.product', 'customer'));

    expect($preview['estimated_points'])->toBe(15)
        ->and($this->customer->fresh()->rating_points)->toBe(0)
        ->and(CustomerPointsTransaction::count())->toBe(0)
        ->and(Order::count())->toBe(0);
});

it('awards delta points and updates weighted effective rate on same-day merged orders', function () {
    $rule = RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $this->brand->id,
        'points_percent' => 1.0,
        'is_active' => true,
    ]);

    // First order: 1000 EGP at 1% => 10 points
    $cart1 = Cart::create(['customer_id' => $this->customer->id, 'total' => 1000]);
    $cart1->items()->create([
        'product_id' => $this->product->id,
        'packets_quantity' => 10,
        'piece_quantity' => 0,
    ]);

    $this->actingAs($this->customer, 'customer');
    $order1 = $this->placeOrderServices->placeOrder($cart1->load('items.product', 'customer'));

    // Change rule to 2% before second cart merges into same-day order
    $rule->update(['points_percent' => 2.0]);

    // Second order: +500 EGP at 2% => +10 delta points (total 20, weighted rate 1.33%)
    $cart2 = Cart::create(['customer_id' => $this->customer->id, 'total' => 500]);
    $cart2->items()->create([
        'product_id' => $this->product->id,
        'packets_quantity' => 5,
        'piece_quantity' => 0,
    ]);

    $order2 = $this->placeOrderServices->placeOrder($cart2->load('items.product', 'customer'));

    expect($order2->id)->toBe($order1->id);

    $item = $order2->items()->firstOrFail();
    expect($item->earned_points)->toBe(20)
        ->and((float) $item->points_percent)->toBe(1.33)
        ->and($this->customer->fresh()->rating_points)->toBe(20)
        ->and(CustomerPointsTransaction::where('type', PointsTransactionType::ORDER_EARNED)->count())->toBe(2);
});

it('deducts cancelled items at snapshotted rate with zero rounding residue and clamps balance at zero', function () {
    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $this->brand->id,
        'points_percent' => 2.0,
        'is_active' => true,
    ]);

    $cart = Cart::create(['customer_id' => $this->customer->id, 'total' => 1000]);
    $cart->items()->create([
        'product_id' => $this->product->id,
        'packets_quantity' => 10,
        'piece_quantity' => 0,
    ]);

    $this->actingAs($this->customer, 'customer');
    $order = $this->placeOrderServices->placeOrder($cart->load('items.product', 'customer'));
    expect($this->customer->fresh()->rating_points)->toBe(20);

    // Change global and brand rates to ensure snapshot is used instead
    settings()->set(SettingKey::RATING_POINTS_PERCENT, 10.0, 'float');
    RatingPointsRule::where('ruleable_id', $this->brand->id)->update(['points_percent' => 10.0]);

    Auth::login($this->admin);
    $orderItem = $order->items()->firstOrFail();

    // Partial cancel: 3 packets (300 EGP) => 6 points deducted, 14 remaining on item
    $this->orderServices->cancelledItems($order, [[
        'order_item_id' => $orderItem->id,
        'product_id' => $this->product->id,
        'packets_quantity' => 3,
        'packet_price' => 100,
        'piece_quantity' => 0,
        'piece_price' => 10,
        'notes' => 'Partial cancel',
    ]]);

    expect($this->customer->fresh()->rating_points)->toBe(14)
        ->and($orderItem->fresh()->earned_points)->toBe(14);

    // Full cancel remaining 7 packets => exact remaining 14 points deducted, balance = 0
    $this->orderServices->cancelledItems($order->fresh(), [[
        'order_item_id' => $orderItem->id,
        'product_id' => $this->product->id,
        'packets_quantity' => 7,
        'packet_price' => 100,
        'piece_quantity' => 0,
        'piece_price' => 10,
        'notes' => 'Full cancel remaining',
    ]]);

    expect($this->customer->fresh()->rating_points)->toBe(0);

    // Legacy null snapshot falls back to current global rate and clamps at 0
    $legacyOrder = Order::factory()->pending()->create(['customer_id' => $this->customer->id]);
    $legacyItem = $legacyOrder->items()->create([
        'product_id' => $this->product->id,
        'packets_quantity' => 2,
        'packet_price' => 100,
        'packet_cost' => 80,
        'piece_quantity' => 0,
        'piece_price' => 10,
    ]);
    $this->stockServices->reserve($this->product, 20);
    $this->customer->update(['rating_points' => 5]);

    $this->orderServices->cancelledItems($legacyOrder, [[
        'order_item_id' => $legacyItem->id,
        'product_id' => $this->product->id,
        'packets_quantity' => 2,
        'packet_price' => 100,
        'piece_quantity' => 0,
        'piece_price' => 10,
    ]]);

    // Legacy 200 * 10% = 20 requested, clamped to available 5 => balance 0
    expect($this->customer->fresh()->rating_points)->toBe(0);
    $cancelled = $legacyOrder->cancelledItems()->firstOrFail();
    expect((float) $cancelled->points_percent)->toBe(10.0)
        ->and($cancelled->deducted_points)->toBe(5);
});

it('tracks returned deductions per product and restores points when return items are removed', function () {
    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $this->brand->id,
        'points_percent' => 3.0,
        'is_active' => true,
    ]);

    $cart = Cart::create(['customer_id' => $this->customer->id, 'total' => 1000]);
    $cart->items()->create([
        'product_id' => $this->product->id,
        'packets_quantity' => 10,
        'piece_quantity' => 0,
    ]);

    $this->actingAs($this->customer, 'customer');
    $order = $this->placeOrderServices->placeOrder($cart->load('items.product', 'customer'));
    expect($this->customer->fresh()->rating_points)->toBe(30);

    $orderItem = $order->items()->firstOrFail();

    // First partial return: 3 packets (300 EGP) => 9 points deducted
    $returns1 = $this->orderServices->returnItems($order, [[
        'order_item' => $orderItem,
        'product_id' => $this->product->id,
        'packets_quantity' => 3,
        'packet_price' => 100,
        'piece_quantity' => 0,
        'piece_price' => 10,
        'return_reason' => 'Damaged',
    ]]);

    expect($returns1->first()->deducted_points)->toBe(9)
        ->and($this->customer->fresh()->rating_points)->toBe(21);

    // Final return of remaining 7 packets => exact remaining 21 points deducted
    $returns2 = $this->orderServices->returnItems($order, [[
        'order_item' => $orderItem,
        'product_id' => $this->product->id,
        'packets_quantity' => 7,
        'packet_price' => 100,
        'piece_quantity' => 0,
        'piece_price' => 10,
        'return_reason' => 'Wrong item',
    ]]);

    expect($returns2->first()->deducted_points)->toBe(21)
        ->and($this->customer->fresh()->rating_points)->toBe(0);

    // Remove the first return item => restores +9 points
    Auth::login($this->admin);
    $this->orderServices->removeReturnItems($order, $returns1);

    expect($this->customer->fresh()->rating_points)->toBe(9)
        ->and($order->returnItems()->count())->toBe(1);

    $restoreTx = CustomerPointsTransaction::where('type', PointsTransactionType::RETURN_REMOVED)->firstOrFail();
    expect($restoreTx->points)->toBe(9)
        ->and($restoreTx->balance_before)->toBe(0)
        ->and($restoreTx->balance_after)->toBe(9);
});
