<?php

use App\Enums\DriverStatus;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\ReturnOrderStatus;
use App\Models\CancelledOrderItem;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\DriverTask;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReturnOrderItem;
use App\Models\ReturnPurchaseInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DriverServices;
use App\Services\OrderServices;
use App\Services\Reports\OrdersByCustomersReportService;
use App\Services\ReturnPurchaseInvoiceServices;
use App\Services\StockServices;
use Illuminate\Support\Facades\Auth;

beforeEach(function () {
    Warehouse::query()->firstOrCreate(
        ['id' => 1],
        ['name' => 'Main Warehouse', 'address' => 'Test Address'],
    );
});

// ---------------------------------------------------------------------------
// Bug M1: ReturnPurchaseInvoiceObserver::creating() piece_quantity & guards
// ---------------------------------------------------------------------------

test('M1: return purchase invoice observer calculates total including piece_quantity on creation', function () {
    $officer = User::factory()->create();
    $supplier = Supplier::factory()->create();
    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_cost' => 100,
    ]);

    $mixedInvoice = ReturnPurchaseInvoice::create([
        'officer_id' => $officer->id,
        'supplier_id' => $supplier->id,
        'status' => InvoiceStatus::DRAFT,
        'items' => [
            [
                'product_id' => $product->id,
                'packets_quantity' => 2,
                'piece_quantity' => 5,
                'packet_cost' => 100,
            ],
        ],
    ]);

    expect((float) $mixedInvoice->fresh()->total)->toBe(250.0);

    $piecesOnlyInvoice = ReturnPurchaseInvoice::create([
        'officer_id' => $officer->id,
        'supplier_id' => $supplier->id,
        'status' => InvoiceStatus::DRAFT,
        'items' => [
            [
                'product_id' => $product->id,
                'packets_quantity' => 0,
                'piece_quantity' => 5,
                'packet_cost' => 100,
            ],
        ],
    ]);

    expect((float) $piecesOnlyInvoice->fresh()->total)->toBe(50.0);
});

test('M1: return purchase invoice observer handles missing product and missing items attribute', function () {
    $officer = User::factory()->create();
    $supplier = Supplier::factory()->create();

    $unknownProductInvoice = ReturnPurchaseInvoice::create([
        'officer_id' => $officer->id,
        'supplier_id' => $supplier->id,
        'status' => InvoiceStatus::DRAFT,
        'items' => [
            [
                'product_id' => 999999,
                'packets_quantity' => 3,
                'piece_quantity' => 4,
                'packet_cost' => 100,
            ],
        ],
    ]);

    expect((float) $unknownProductInvoice->fresh()->total)->toBe(0.0);

    $explicitTotalInvoice = ReturnPurchaseInvoice::create([
        'officer_id' => $officer->id,
        'supplier_id' => $supplier->id,
        'status' => InvoiceStatus::DRAFT,
        'total' => 125.00,
    ]);

    expect((float) $explicitTotalInvoice->fresh()->total)->toBe(125.0);

    $defaultTotalInvoice = ReturnPurchaseInvoice::create([
        'officer_id' => $officer->id,
        'supplier_id' => $supplier->id,
        'status' => InvoiceStatus::DRAFT,
    ]);

    expect((float) $defaultTotalInvoice->fresh()->total)->toBe(0.0);
});

// ---------------------------------------------------------------------------
// Bug M4: OrdersByCustomersReportService discount & cancels chart model
// ---------------------------------------------------------------------------

test('M4: orders by customers report subtracts discounts from total_profit', function () {
    $customer = Customer::factory()->create();
    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_cost' => 70,
        'packet_price' => 100,
        'piece_price' => 10,
    ]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'discount' => 40,
    ]);

    // 10 packets: total = 1000, cost = 700, profit = 300
    $order->items()->create([
        'product_id' => $product->id,
        'packets_quantity' => 10,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_quantity' => 0,
        'piece_price' => 10,
    ]);

    // 1 packet returned: total = 120, cost = 70, profit = 50
    ReturnOrderItem::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 1,
        'packet_price' => 120,
        'packet_cost' => 70,
        'piece_quantity' => 0,
        'piece_price' => 12,
        'return_reason' => 'Damaged',
        'status' => ReturnOrderStatus::PENDING,
    ]);

    $service = app(OrdersByCustomersReportService::class);
    $row = $service->getFilteredQuery(
        Customer::query()->whereKey($customer->id),
        [
            'start_date' => now()->subDay(),
            'end_date' => now()->addDay(),
        ],
    )->first();

    expect($row)->not->toBeNull();
    // 300 (items profit) - 50 (returns profit) - 40 (discount) = 210
    expect((float) $row->total_profit)->toBe(210.0);
});

test('M4: customer cancels chart queries CancelledOrderItem instead of ReturnOrderItem', function () {
    $officer = User::factory()->create();
    $customer = Customer::factory()->create();
    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_cost' => 50,
        'packet_price' => 100,
        'piece_price' => 10,
    ]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::PENDING,
    ]);

    ReturnOrderItem::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 1,
        'packet_price' => 120,
        'packet_cost' => 50,
        'piece_quantity' => 0,
        'piece_price' => 12,
        'return_reason' => 'Wrong item',
        'status' => ReturnOrderStatus::PENDING,
    ]);

    CancelledOrderItem::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 3,
        'packet_price' => 90,
        'packet_cost' => 50,
        'piece_quantity' => 0,
        'piece_price' => 9,
        'officer_id' => $officer->id,
        'notes' => 'Customer cancelled',
    ]);

    $service = app(OrdersByCustomersReportService::class);
    $start = now()->startOfDay();
    $end = now()->endOfDay();

    $cancelsChart = $service->getCustomerCancelsChartData($customer, $start, $end);
    $returnsChart = $service->getCustomerReturnsChartData($customer, $start, $end);

    expect((float) $cancelsChart['totals']->sum())->toBe(270.0)
        ->and((float) $returnsChart['totals']->sum())->toBe(120.0);
});

// ---------------------------------------------------------------------------
// Bug M5: DriverServices::deliverOrder() clears stale returnItems relation
// ---------------------------------------------------------------------------

test('M5: deliverOrder credits driver balance with net total even when returnItems was pre-loaded', function () {
    $driver = Driver::factory()->create();
    Auth::login($driver);

    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_cost' => 70,
        'packet_price' => 100,
        'piece_price' => 10,
    ]);

    $stockServices = app(StockServices::class);
    $stockServices->addTo($product, ['2025-02-12' => 100]);

    $order = Order::factory()->create([
        'status' => OrderStatus::PENDING,
        'discount' => 0,
    ]);

    DriverTask::factory()->create([
        'order_id' => $order->id,
        'driver_id' => $driver->id,
        'status' => DriverStatus::PENDING,
    ]);

    $orderServices = app(OrderServices::class);
    $orderItems = $orderServices->addOrderItems($order, [
        [
            'product_id' => $product->id,
            'packets_quantity' => 10,
            'packet_price' => 100,
            'packet_cost' => 70,
            'piece_quantity' => 0,
            'piece_price' => 10,
        ],
    ]);

    // Pre-load returnItems so the cached collection is empty before deliverOrder() inserts returns
    $order = $order->fresh()->load('returnItems');
    expect($order->relationLoaded('returnItems'))->toBeTrue()
        ->and($order->returnItems)->toHaveCount(0);

    $driverServices = app(DriverServices::class);
    $driverServices->deliverOrder($order, $orderItems, [
        [
            'item_id' => $orderItems->first()->id,
            'packets_quantity' => 7, // 3 packets (300 EGP) returned automatically
            'piece_quantity' => 0,
        ],
    ]);

    expect((float) $driver->account->fresh()->balance)->toBe(700.0)
        ->and($order->fresh()->status)->toBe(OrderStatus::DELIVERED);

    $this->assertDatabaseHas('driver_balance_trackers', [
        'driver_id' => $driver->id,
        'related_model_id' => $order->id,
        'amount' => 700.00,
    ]);
});

// ---------------------------------------------------------------------------
// Bug Q1: StockServices::unavailable() validation & getReservedQuantitiesSafe()
// ---------------------------------------------------------------------------

test('Q1: unavailable throws on missing or deleted release_date and keeps invoice draft', function () {
    $officer = User::factory()->create();
    $supplier = Supplier::factory()->create();
    $product = Product::factory()->create(['packet_to_piece' => 10]);

    $stockServices = app(StockServices::class);
    $stockServices->addTo($product, ['2025-02-12' => 20]);

    expect(fn () => $stockServices->unavailable($product, ['2025-01-01' => 5]))
        ->toThrow(\Exception::class, 'التواريخ غير صحيحة');

    $invoice = ReturnPurchaseInvoice::create([
        'officer_id' => $officer->id,
        'supplier_id' => $supplier->id,
        'status' => InvoiceStatus::DRAFT,
        'total' => 0,
    ]);

    $invoice->items()->create([
        'product_id' => $product->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_cost' => 100,
        'release_date' => '2025-01-01',
    ]);

    expect(fn () => app(ReturnPurchaseInvoiceServices::class)->processReturnPurchaseInvoice($invoice->fresh(['items.product'])))
        ->toThrow(\Exception::class, 'التواريخ غير صحيحة');

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::DRAFT);
    $this->assertDatabaseHas('stock_items', [
        'product_id' => $product->id,
        'release_date' => '2025-02-12',
        'unavailable_quantity' => 0,
    ]);
});

test('Q1: getReservedQuantitiesSafe returns FIFO batches and shortage without throwing', function () {
    $product = Product::factory()->create();
    $stockServices = app(StockServices::class);
    $stockServices->addTo($product, [
        '2025-02-10' => 10,
        '2025-02-20' => 15,
    ]);
    $stockServices->reserve($product, 12);

    $exact = $stockServices->getReservedQuantitiesSafe($product, 12);
    expect($exact)->toBe([
        'batches' => [
            '2025-02-10' => 10,
            '2025-02-20' => 2,
        ],
        'shortage' => 0,
    ]);

    $withShortage = $stockServices->getReservedQuantitiesSafe($product, 17);
    expect($withShortage)->toBe([
        'batches' => [
            '2025-02-10' => 10,
            '2025-02-20' => 2,
        ],
        'shortage' => 5,
    ]);
});

// ---------------------------------------------------------------------------
// Bug Q2: OrderServices::cancelledItems() bounds & fresh items()->count()
// ---------------------------------------------------------------------------

test('Q2: cancelledItems rejects over-cancellation and negative quantities without touching stock', function () {
    $officer = User::factory()->create();
    Auth::login($officer);

    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_cost' => 50,
        'packet_price' => 100,
        'piece_price' => 10,
    ]);

    $stockServices = app(StockServices::class);
    $stockServices->addTo($product, ['2025-02-12' => 50]);
    $stockServices->reserve($product, 20);

    $order = Order::factory()->create(['status' => OrderStatus::PENDING]);
    $orderItem = $order->items()->create([
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'packet_price' => 100,
        'packet_cost' => 50,
        'piece_quantity' => 0,
        'piece_price' => 10,
    ]);

    $orderServices = app(OrderServices::class);

    expect(fn () => $orderServices->cancelledItems($order, [[
        'order_item_id' => $orderItem->id,
        'product_id' => $product->id,
        'packets_quantity' => 5,
        'packet_price' => 100,
        'piece_quantity' => 0,
        'piece_price' => 10,
        'notes' => 'Over cancel',
    ]]))->toThrow(\Exception::class, 'لا يمكن إلغاء كمية أكبر من المتاحة');

    expect(fn () => $orderServices->cancelledItems($order, [[
        'order_item_id' => $orderItem->id,
        'product_id' => $product->id,
        'packets_quantity' => -1,
        'packet_price' => 100,
        'piece_quantity' => 0,
        'piece_price' => 10,
        'notes' => 'Negative cancel',
    ]]))->toThrow(\Exception::class, 'لا يمكن إلغاء كمية سالبة');

    expect($orderItem->fresh()->packets_quantity)->toBe(2)
        ->and(CancelledOrderItem::count())->toBe(0);

    $this->assertDatabaseHas('stock_items', [
        'product_id' => $product->id,
        'reserved_quantity' => 20,
    ]);
});

test('Q2: cancelledItems marks order CANCELLED using fresh DB count when items relation is pre-loaded', function () {
    $officer = User::factory()->create();
    Auth::login($officer);

    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_cost' => 50,
        'packet_price' => 100,
        'piece_price' => 10,
    ]);

    $stockServices = app(StockServices::class);
    $stockServices->addTo($product, ['2025-02-12' => 50]);
    $stockServices->reserve($product, 20);

    $order = Order::factory()->create(['status' => OrderStatus::PENDING]);
    $orderItem = $order->items()->create([
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'packet_price' => 100,
        'packet_cost' => 50,
        'piece_quantity' => 0,
        'piece_price' => 10,
    ]);

    DriverTask::factory()->create([
        'order_id' => $order->id,
        'driver_id' => Driver::factory()->create()->id,
        'status' => DriverStatus::PENDING,
    ]);

    // Pre-load items relation so $order->items stays stale after delete
    $order->load('items');
    expect($order->items)->toHaveCount(1);

    app(OrderServices::class)->cancelledItems($order, [[
        'order_item' => $orderItem,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'packet_price' => 100,
        'piece_quantity' => 0,
        'piece_price' => 10,
        'notes' => 'Full cancel',
    ]]);

    expect($order->fresh()->status)->toBe(OrderStatus::CANCELLED)
        ->and($order->driverTask()->exists())->toBeFalse();

    $this->assertDatabaseMissing('order_items', ['id' => $orderItem->id]);
    $this->assertDatabaseHas('stock_items', [
        'product_id' => $product->id,
        'reserved_quantity' => 0,
    ]);
});

// ---------------------------------------------------------------------------
// OrderServices::returnItems() validation & duplicate product tracking
// ---------------------------------------------------------------------------

test('returnItems rejects negative quantities and duplicate product_id rows exceeding available quantity', function () {
    $officer = User::factory()->create();
    Auth::login($officer);

    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_cost' => 50,
        'packet_price' => 100,
        'piece_price' => 10,
    ]);

    $stockServices = app(StockServices::class);
    $stockServices->addTo($product, ['2025-02-12' => 50]);
    $stockServices->reserve($product, 20);

    $order = Order::factory()->create(['status' => OrderStatus::DELIVERED]);
    $orderItem = $order->items()->create([
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'packet_price' => 100,
        'packet_cost' => 50,
        'piece_quantity' => 0,
        'piece_price' => 10,
    ]);

    $orderServices = app(OrderServices::class);

    expect(fn () => $orderServices->returnItems($order, [[
        'order_item' => $orderItem,
        'product_id' => $product->id,
        'packets_quantity' => -1,
        'packet_price' => 100,
        'piece_quantity' => 0,
        'piece_price' => 10,
        'return_reason' => 'Damaged',
    ]]))->toThrow(\Exception::class, 'لا يمكن إرجاع كمية سالبة');

    expect(fn () => $orderServices->returnItems($order, [[
        'order_item' => $orderItem,
        'product_id' => $product->id,
        'packets_quantity' => 0,
        'packet_price' => 100,
        'piece_quantity' => -1,
        'piece_price' => 10,
        'return_reason' => 'Damaged',
    ]]))->toThrow(\Exception::class, 'لا يمكن إرجاع كمية سالبة');

    expect(fn () => $orderServices->returnItems($order, [
        [
            'order_item' => $orderItem,
            'product_id' => $product->id,
            'packets_quantity' => 2,
            'packet_price' => 100,
            'piece_quantity' => 0,
            'piece_price' => 10,
            'return_reason' => 'Damaged',
        ],
        [
            'order_item' => $orderItem,
            'product_id' => $product->id,
            'packets_quantity' => 1,
            'packet_price' => 100,
            'piece_quantity' => 0,
            'piece_price' => 10,
            'return_reason' => 'Duplicate row',
        ],
    ]))->toThrow(\Exception::class, 'الكمية المطلوبة للإرجاع غير متوفرة');

    expect(ReturnOrderItem::count())->toBe(0);
});
