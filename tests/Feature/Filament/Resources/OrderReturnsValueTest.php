<?php

use App\Enums\OrderStatus;
use App\Enums\ReturnOrderStatus;
use App\Filament\Exports\DriversReportTasksExporter;
use App\Filament\Exports\OrderExporter;
use App\Filament\Exports\OrdersReportExporter;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\Reports\OrdersByCustomersReportResource\Pages\ViewOrdersByCustomersReport;
use App\Filament\Resources\Reports\OrdersByCustomersReportResource\RelationManagers\OrdersRelationManager;
use App\Filament\Resources\Reports\OrdersReportResource\Pages\ListOrdersReports;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReturnOrderItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $permissions = [
        'view_any_order',
        'view_order',
        'view_report_order',
        'view_profits_order',
    ];

    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $user = User::factory()->create();
    $user->givePermissionTo($permissions);
    $this->actingAs($user);
});

it('calculates returns_total and net_total accurately without double-counting discount', function () {
    $customer = Customer::factory()->create();
    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 1000,
        'discount' => 100,
    ]);

    ReturnOrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
        'status' => ReturnOrderStatus::PENDING,
    ]);

    // Ensure raw total stays 1000 for this unit/feature assertion regardless of observers
    DB::table('orders')->where('id', $order->id)->update(['total' => 1000, 'discount' => 100]);
    $order = $order->fresh(['returnItems']);

    expect($order->returns_total)->toBe(200.0)
        ->and((float) $order->net_total)->toBe(700.0);
});

it('exposes returns_total on customer order index and show Inertia responses', function () {
    $customer = Customer::factory()->create();
    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 1000,
        'discount' => 100,
    ]);

    ReturnOrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
        'status' => ReturnOrderStatus::PENDING,
    ]);

    DB::table('orders')->where('id', $order->id)->update(['total' => 1000, 'discount' => 100]);

    $this->actingAs($customer, 'customer')
        ->get(route('orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Orders/Show')
            ->where('order.returns_total', fn ($value) => (float) $value === 200.0)
            ->where('order.discount', fn ($value) => (float) $value === 100.0)
            ->where('order.net_total', fn ($value) => (float) $value === 700.0)
        );

    $this->actingAs($customer, 'customer')
        ->get(route('orders.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Orders/Index')
            ->where('orders.0.returns_total', fn ($value) => (float) $value === 200.0)
        );
});

it('displays and sorts returns_total and netTotal safely in OrderResource and OrdersReportResource', function () {
    $customer = Customer::factory()->create();
    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 1000,
        'discount' => 50,
    ]);

    ReturnOrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
        'status' => ReturnOrderStatus::PENDING,
    ]);

    livewire(ListOrders::class)
        ->assertSuccessful()
        ->assertTableColumnExists('returns_total')
        ->sortTable('returns_total', 'desc')
        ->assertSuccessful()
        ->sortTable('netTotal', 'desc')
        ->assertSuccessful();

    $ordersReportTest = livewire(ListOrdersReports::class)
        ->assertSuccessful()
        ->assertTableColumnExists('returns_total')
        ->assertTableColumnExists('notes')
        ->assertSee('100.00')
        ->sortTable('returns_total', 'desc')
        ->assertSuccessful()
        ->sortTable('netTotal', 'desc')
        ->assertSuccessful()
        ->sortTable('netProfit', 'desc')
        ->assertSuccessful()
        ->sortTable('net_profit_percent', 'desc')
        ->assertSuccessful();

    $columnNames = array_keys($ordersReportTest->instance()->getTable()->getColumns());
    expect(array_search('returns_total', $columnNames, true))
        ->toBeLessThan(array_search('profit', $columnNames, true));
});

it('displays and sorts returns_total accurately in OrdersByCustomers OrdersRelationManager', function () {
    $customer = Customer::factory()->create();
    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 1000,
        'discount' => 50,
    ]);

    ReturnOrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
        'status' => ReturnOrderStatus::PENDING,
    ]);

    livewire(OrdersRelationManager::class, [
        'ownerRecord' => $customer,
        'pageClass' => ViewOrdersByCustomersReport::class,
    ])
        ->assertSuccessful()
        ->assertTableColumnExists('returns_total')
        ->assertSee('200.00')
        ->sortTable('returns_total', 'desc')
        ->assertSuccessful()
        ->sortTable('netTotal', 'desc')
        ->assertSuccessful();
});

it('includes returns_total columns in order exporters', function () {
    $orderExportColumns = collect(OrderExporter::getColumns())->map->getName()->all();
    $ordersReportColumns = collect(OrdersReportExporter::getColumns())->map->getName()->all();
    $driverTasksColumns = collect(DriversReportTasksExporter::getColumns())->map->getName()->all();

    expect($orderExportColumns)->toContain('returns_total')
        ->and($ordersReportColumns)->toContain('returns_total', 'netTotal')
        ->and($driverTasksColumns)->toContain('order.returns_total');
});
