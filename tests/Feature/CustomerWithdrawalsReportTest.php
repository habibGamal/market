<?php

use App\Enums\OrderStatus;
use App\Enums\ReturnOrderStatus;
use App\Filament\Exports\CustomerWithdrawalItemTransactionsExporter;
use App\Filament\Exports\CustomerWithdrawalOrdersExporter;
use App\Filament\Exports\CustomerWithdrawalProductsExporter;
use App\Filament\Exports\CustomerWithdrawalsSummaryExporter;
use App\Filament\Resources\Reports\CustomerWithdrawalsReportResource;
use App\Filament\Resources\Reports\CustomerWithdrawalsReportResource\Pages\ListCustomerWithdrawalsReports;
use App\Filament\Resources\Reports\CustomerWithdrawalsReportResource\Pages\ViewCustomerWithdrawalsReport;
use App\Models\Area;
use App\Models\Brand;
use App\Models\CancelledOrderItem;
use App\Models\Category;
use App\Models\City;
use App\Models\Customer;
use App\Models\Gov;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ReturnOrderItem;
use App\Models\User;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Carbon\Carbon;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 1, 20, 12, 0, 0, 'Africa/Cairo')->utc());
    $this->service = app(CustomerWithdrawalsReportService::class);
    $this->gov = Gov::factory()->create();
    $this->city = City::factory()->for($this->gov)->create();
    $this->areaA = Area::factory()->for($this->city)->create(['name' => 'Area A']);
    $this->areaB = Area::factory()->for($this->city)->create(['name' => 'Area B']);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('computes exact net withdrawals and net profit without double-deducting cancellations', function () {
    $customer = Customer::factory()->create([
        'gov_id' => $this->gov->id,
        'city_id' => $this->city->id,
        'area_id' => $this->areaA->id,
    ]);

    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
    ]);

    // Order total = 1000, discount = 100, items profit = 300
    // Returns = 200 (2 packets), returns profit = 60
    // Cancelled = 150 (informational only; already removed from order_items)
    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 1000,
        'discount' => 100,
        'created_at' => Carbon::create(2026, 1, 10, 12, 0, 0, 'Africa/Cairo')->utc(),
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 10,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
    ]);

    ReturnOrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
        'status' => ReturnOrderStatus::PENDING,
        'created_at' => Carbon::create(2026, 1, 12, 12, 0, 0, 'Africa/Cairo')->utc(),
    ]);

    CancelledOrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 1,
        'piece_quantity' => 5,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
        'created_at' => Carbon::create(2026, 1, 11, 12, 0, 0, 'Africa/Cairo')->utc(),
    ]);

    $filters = $this->service->parseFilters(['date_range' => 'this_month']);
    $query = $this->service->applySummaryQuery(
        Customer::query()->withoutGlobalScopes([SoftDeletingScope::class]),
        $filters
    );

    $row = $query->firstWhere('customers.id', $customer->id);
    expect($row)->not->toBeNull()
        ->and((int) $row->orders_count)->toBe(1)
        ->and((float) $row->gross_withdrawals)->toBe(1000.0)
        ->and((float) $row->total_discounts)->toBe(100.0)
        ->and((float) $row->total_returns)->toBe(200.0)
        ->and((float) $row->total_cancelled)->toBe(150.0)
        ->and((float) $row->net_withdrawals)->toBe(700.0)
        ->and((float) $row->net_profit)->toBe(140.0)
        ->and(round((float) $row->net_profit_percent, 2))->toBe(20.0);

    $stats = $this->service->getSummaryStats($query);
    expect($stats['gross_withdrawals'])->toBe(1000.0)
        ->and($stats['total_discounts'])->toBe(100.0)
        ->and($stats['total_returns'])->toBe(200.0)
        ->and($stats['total_cancelled'])->toBe(150.0)
        ->and($stats['net_withdrawals'])->toBe(700.0)
        ->and($stats['net_profit'])->toBe(140.0);
});

test('prorates order discount accurately when brand filter is active and reconciles across views', function () {
    $brandA = Brand::factory()->create(['name' => 'Brand A']);
    $brandB = Brand::factory()->create(['name' => 'Brand B']);
    $category = Category::factory()->create();

    $productA = Product::factory()->create([
        'brand_id' => $brandA->id,
        'category_id' => $category->id,
        'packet_to_piece' => 10,
        'packet_price' => 100,
        'packet_cost' => 80,
        'piece_price' => 10,
    ]);
    $productB = Product::factory()->create([
        'brand_id' => $brandB->id,
        'category_id' => $category->id,
        'packet_to_piece' => 10,
        'packet_price' => 100,
        'packet_cost' => 75,
        'piece_price' => 10,
    ]);

    $customer = Customer::factory()->create([
        'gov_id' => $this->gov->id,
        'city_id' => $this->city->id,
        'area_id' => $this->areaA->id,
    ]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 1000,
        'discount' => 100,
        'created_at' => Carbon::create(2026, 1, 10, 12, 0, 0, 'Africa/Cairo')->utc(),
    ]);

    // Brand A: 600 (60%), Brand B: 400 (40%)
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $productA->id,
        'packets_quantity' => 6,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 80,
        'piece_price' => 10,
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $productB->id,
        'packets_quantity' => 4,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 75,
        'piece_price' => 10,
    ]);

    $filtersA = $this->service->parseFilters(['date_range' => 'this_month', 'brand_id' => [$brandA->id]]);
    $summaryA = $this->service->getCustomerPeriodSummary($customer, $filtersA);
    $orderRowA = $this->service->getCustomerOrdersQuery($customer, $filtersA)->first();
    $productRowA = $this->service->getCustomerProductsQuery($customer, $filtersA)->first();

    expect($summaryA['gross_withdrawals'])->toBe(600.0)
        ->and($summaryA['total_discounts'])->toBe(60.0)
        ->and($summaryA['net_withdrawals'])->toBe(540.0)
        ->and((float) $orderRowA->effective_discount)->toBe(60.0)
        ->and((float) $orderRowA->ledger_net_total)->toBe(540.0)
        ->and((float) $productRowA->prorated_discount)->toBe(60.0)
        ->and((float) $productRowA->net_total)->toBe(540.0);

    $filtersB = $this->service->parseFilters(['date_range' => 'this_month', 'brand_id' => [$brandB->id]]);
    $summaryB = $this->service->getCustomerPeriodSummary($customer, $filtersB);

    expect($summaryB['total_discounts'])->toBe(40.0)
        ->and($summaryB['net_withdrawals'])->toBe(360.0)
        ->and($summaryA['total_discounts'] + $summaryB['total_discounts'])->toBe(100.0);
});

test('respects Cairo timezone date boundaries and return_date_basis reconciliation', function () {
    $customer = Customer::factory()->create([
        'gov_id' => $this->gov->id,
        'city_id' => $this->city->id,
        'area_id' => $this->areaA->id,
    ]);
    $product = Product::factory()->create(['packet_to_piece' => 10, 'packet_price' => 100, 'packet_cost' => 80]);

    // 2026-01-19 22:30 UTC = 2026-01-20 00:30 Cairo (MUST be included in "today")
    $todayOrder = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 200,
        'discount' => 0,
        'created_at' => Carbon::create(2026, 1, 19, 22, 30, 0, 'UTC'),
    ]);
    OrderItem::factory()->create([
        'order_id' => $todayOrder->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 80,
        'piece_price' => 10,
    ]);

    // Order placed last month, returned this month
    $oldOrder = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 500,
        'discount' => 50,
        'created_at' => Carbon::create(2025, 12, 15, 12, 0, 0, 'Africa/Cairo')->utc(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $oldOrder->id,
        'product_id' => $product->id,
        'packets_quantity' => 5,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 80,
        'piece_price' => 10,
    ]);
    ReturnOrderItem::factory()->create([
        'order_id' => $oldOrder->id,
        'product_id' => $product->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 80,
        'piece_price' => 10,
        'status' => ReturnOrderStatus::PENDING,
        'created_at' => Carbon::create(2026, 1, 20, 9, 0, 0, 'Africa/Cairo')->utc(),
    ]);

    $orderDateBasis = $this->service->parseFilters([
        'date_range' => 'today',
        'return_date_basis' => CustomerWithdrawalsReportService::BASIS_ORDER_DATE,
    ]);
    $summaryOrderBasis = $this->service->getCustomerPeriodSummary($customer, $orderDateBasis);
    expect($summaryOrderBasis['gross_withdrawals'])->toBe(200.0)
        ->and($summaryOrderBasis['total_returns'])->toBe(0.0)
        ->and($summaryOrderBasis['net_withdrawals'])->toBe(200.0);

    $returnDateBasis = $this->service->parseFilters([
        'date_range' => 'today',
        'return_date_basis' => CustomerWithdrawalsReportService::BASIS_RETURN_DATE,
    ]);
    $summaryReturnBasis = $this->service->getCustomerPeriodSummary($customer, $returnDateBasis);
    $ordersSum = $this->service->getCustomerOrdersQuery($customer, $returnDateBasis)->get()->sum(fn ($o) => (float) $o->ledger_net_total);
    $productsSum = $this->service->getCustomerProductsQuery($customer, $returnDateBasis)->get()->sum(fn ($p) => (float) $p->net_total);

    expect($summaryReturnBasis['gross_withdrawals'])->toBe(200.0)
        ->and($summaryReturnBasis['total_discounts'])->toBe(0.0)
        ->and($summaryReturnBasis['total_returns'])->toBe(100.0)
        ->and($summaryReturnBasis['net_withdrawals'])->toBe(100.0)
        ->and($ordersSum)->toBe(100.0)
        ->and($productsSum)->toBe(100.0);
});

test('enforces report permissions, area scoping, profit gating, CSV BOM, and exporter user checks', function () {
    $customerA = Customer::factory()->create([
        'name' => 'Customer In Area A',
        'gov_id' => $this->gov->id,
        'city_id' => $this->city->id,
        'area_id' => $this->areaA->id,
    ]);
    $customerB = Customer::factory()->create([
        'name' => 'Customer In Area B',
        'gov_id' => $this->gov->id,
        'city_id' => $this->city->id,
        'area_id' => $this->areaB->id,
    ]);

    $product = Product::factory()->create(['packet_to_piece' => 10, 'packet_price' => 100, 'packet_cost' => 60]);
    foreach ([$customerA, $customerB] as $customer) {
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::DELIVERED,
            'total' => 100,
            'discount' => 0,
            'created_at' => Carbon::now('Africa/Cairo')->utc(),
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'packets_quantity' => 1,
            'piece_quantity' => 0,
            'packet_price' => 100,
            'packet_cost' => 60,
            'piece_price' => 10,
        ]);
    }

    $unauthorized = User::factory()->create();
    $this->actingAs($unauthorized)
        ->get(route('reports.customer-withdrawals.print'))
        ->assertForbidden();

    Permission::findOrCreate('view_report_customer_withdrawals_customer');
    Permission::findOrCreate('view_profits_customer');

    $restrictedUser = User::factory()->create();
    $restrictedUser->givePermissionTo('view_report_customer_withdrawals_customer');
    $restrictedUser->areas()->attach($this->areaA->id);

    $this->actingAs($restrictedUser)
        ->get(route('reports.customer-withdrawals.print', ['mode' => 'summary']))
        ->assertOk()
        ->assertSee('Customer In Area A')
        ->assertDontSee('Customer In Area B')
        ->assertDontSee('صافي الربح');

    // Direct statement access outside user's area must 403
    $this->actingAs($restrictedUser)
        ->get(route('reports.customer-withdrawals.customer.print', ['customer' => $customerB->id]))
        ->assertForbidden();

    // CSV stream starts with UTF-8 BOM and hides profit header when unauthorized
    $filters = $this->service->parseFilters(['date_range' => 'this_month'], $restrictedUser);
    $csvResponse = $this->service->streamSummaryCsv($filters, false);
    ob_start();
    $csvResponse->sendContent();
    $csvOutput = ob_get_clean();
    expect(str_starts_with($csvOutput, "\xEF\xBB\xBF"))->toBeTrue()
        ->and($csvOutput)->toContain('Customer In Area A')
        ->and($csvOutput)->not->toContain('Customer In Area B')
        ->and($csvOutput)->not->toContain('صافي الربح');

    // Exporters evaluate $this->export->user (queue safe, no auth()->user() dependency)
    $privilegedUser = User::factory()->create();
    $privilegedUser->givePermissionTo(['view_report_customer_withdrawals_customer', 'view_profits_customer']);

    $restrictedExport = new Export();
    $restrictedExport->setRelation('user', $restrictedUser);

    $privilegedExport = new Export();
    $privilegedExport->setRelation('user', $privilegedUser);

    expect((new CustomerWithdrawalsSummaryExporter($restrictedExport, [], []))->canViewProfits())->toBeFalse()
        ->and((new CustomerWithdrawalsSummaryExporter($privilegedExport, [], []))->canViewProfits())->toBeTrue()
        ->and((new CustomerWithdrawalOrdersExporter($restrictedExport, [], []))->canViewProfits())->toBeFalse()
        ->and((new CustomerWithdrawalOrdersExporter($privilegedExport, [], []))->canViewProfits())->toBeTrue()
        ->and((new CustomerWithdrawalProductsExporter($restrictedExport, [], []))->canViewProfits())->toBeFalse()
        ->and((new CustomerWithdrawalProductsExporter($privilegedExport, [], []))->canViewProfits())->toBeTrue()
        ->and((new CustomerWithdrawalItemTransactionsExporter($restrictedExport, [], []))->canViewProfits())->toBeFalse()
        ->and((new CustomerWithdrawalItemTransactionsExporter($privilegedExport, [], []))->canViewProfits())->toBeTrue();
});

test('supports all_time range, clean period label, and keeps fully cancelled orders in total_cancelled by default', function () {
    $customer = Customer::factory()->create([
        'gov_id' => $this->gov->id,
        'city_id' => $this->city->id,
        'area_id' => $this->areaA->id,
    ]);
    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
    ]);

    // Order placed 2 years ago
    $oldOrder = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 300,
        'discount' => 0,
        'created_at' => Carbon::create(2024, 5, 10, 12, 0, 0, 'Africa/Cairo')->utc(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $oldOrder->id,
        'product_id' => $product->id,
        'packets_quantity' => 3,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
    ]);

    // Order placed this month
    $recentOrder = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 200,
        'discount' => 0,
        'created_at' => Carbon::create(2026, 1, 10, 12, 0, 0, 'Africa/Cairo')->utc(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $recentOrder->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
    ]);

    // Fully cancelled order this month
    $cancelledOrder = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::CANCELLED,
        'total' => 0,
        'discount' => 0,
        'created_at' => Carbon::create(2026, 1, 11, 12, 0, 0, 'Africa/Cairo')->utc(),
    ]);
    CancelledOrderItem::factory()->create([
        'order_id' => $cancelledOrder->id,
        'product_id' => $product->id,
        'packets_quantity' => 4,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
        'created_at' => Carbon::create(2026, 1, 11, 12, 0, 0, 'Africa/Cairo')->utc(),
    ]);

    // All-time includes both historical and recent orders plus cancelled info
    $allTimeFilters = $this->service->parseFilters(['date_range' => CustomerWithdrawalsReportService::RANGE_ALL_TIME]);
    $allTimeSummary = $this->service->getCustomerPeriodSummary($customer, $allTimeFilters);

    expect($allTimeFilters['is_all_time'])->toBeTrue()
        ->and($this->service->formatPeriodLabel($allTimeFilters))->toBe('كل الفترات')
        ->and($allTimeSummary['orders_count'])->toBe(2)
        ->and($allTimeSummary['gross_withdrawals'])->toBe(500.0)
        ->and($allTimeSummary['total_cancelled'])->toBe(400.0)
        ->and($allTimeSummary['net_withdrawals'])->toBe(500.0);

    // Passing defaultStatuses() explicitly is treated as implicit so fully cancelled orders remain in total_cancelled
    $defaultExplicitFilters = $this->service->parseFilters([
        'date_range' => CustomerWithdrawalsReportService::RANGE_THIS_MONTH,
        'status' => CustomerWithdrawalsReportService::defaultStatuses(),
    ]);
    $defaultSummary = $this->service->getCustomerPeriodSummary($customer, $defaultExplicitFilters);

    expect($defaultExplicitFilters['status_explicit'])->toBeFalse()
        ->and($defaultSummary['gross_withdrawals'])->toBe(200.0)
        ->and($defaultSummary['total_cancelled'])->toBe(400.0);

    // Explicitly selecting only DELIVERED restricts total_cancelled to DELIVERED orders
    $deliveredOnlyFilters = $this->service->parseFilters([
        'date_range' => CustomerWithdrawalsReportService::RANGE_THIS_MONTH,
        'status' => [OrderStatus::DELIVERED->value],
    ]);
    expect($deliveredOnlyFilters['status_explicit'])->toBeTrue()
        ->and($this->service->getCustomerPeriodSummary($customer, $deliveredOnlyFilters)['total_cancelled'])->toBe(0.0);
});

test('returns detailed item transactions reconciling with aggregated products and streams CSV via lazy()', function () {
    $brandA = Brand::factory()->create(['name' => 'Brand A']);
    $brandB = Brand::factory()->create(['name' => 'Brand B']);
    $productA = Product::factory()->create(['name' => 'Tea Item', 'brand_id' => $brandA->id, 'packet_to_piece' => 10, 'packet_price' => 100, 'packet_cost' => 80]);
    $productB = Product::factory()->create(['name' => 'Coffee Item', 'brand_id' => $brandB->id, 'packet_to_piece' => 10, 'packet_price' => 150, 'packet_cost' => 100]);

    $customer = Customer::factory()->create([
        'name' => 'Tabbed Customer',
        'gov_id' => $this->gov->id,
        'city_id' => $this->city->id,
        'area_id' => $this->areaA->id,
    ]);

    $order1 = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 350,
        'discount' => 0,
        'created_at' => Carbon::create(2026, 1, 5, 10, 0, 0, 'Africa/Cairo')->utc(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $order1->id,
        'product_id' => $productA->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 80,
        'piece_price' => 10,
    ]);
    OrderItem::factory()->create([
        'order_id' => $order1->id,
        'product_id' => $productB->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_price' => 150,
        'packet_cost' => 100,
        'piece_price' => 15,
    ]);

    $order2 = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 300,
        'discount' => 0,
        'created_at' => Carbon::create(2026, 1, 15, 10, 0, 0, 'Africa/Cairo')->utc(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $order2->id,
        'product_id' => $productA->id,
        'packets_quantity' => 3,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 80,
        'piece_price' => 10,
    ]);

    $filters = $this->service->parseFilters(['date_range' => CustomerWithdrawalsReportService::RANGE_THIS_MONTH]);
    $txRows = $this->service->getCustomerItemTransactionsQuery($customer, $filters)->get();
    $aggRows = $this->service->getCustomerProductsQuery($customer, $filters)->get();

    expect($txRows)->toHaveCount(3)
        ->and((float) $txRows->sum('total'))->toBe((float) $aggRows->sum('gross_total'))
        ->and((float) $txRows->sum('total'))->toBe(650.0);

    $brandAFilters = $this->service->parseFilters(['date_range' => CustomerWithdrawalsReportService::RANGE_THIS_MONTH, 'brand_id' => [$brandA->id]]);
    expect($this->service->getCustomerItemTransactionsQuery($customer, $brandAFilters)->get())->toHaveCount(2);

    // Verify all 4 CSV streamers execute cleanly with lazy() and UTF-8 BOM
    foreach ([
        $this->service->streamSummaryCsv($filters, false),
        $this->service->streamInvoicesCsv($filters, false, $customer),
        $this->service->streamProductsCsv($filters, false, $customer),
        $this->service->streamItemTransactionsCsv($filters, false, $customer),
    ] as $csvResponse) {
        ob_start();
        $csvResponse->sendContent();
        $out = ob_get_clean();
        expect(str_starts_with($out, "\xEF\xBB\xBF"))->toBeTrue()
            ->and($out)->not->toContain('صافي الربح')
            ->and($out)->not->toContain('الربح');
    }

    // Check sanitizeCsvCell formula escaping
    $sanitize = new ReflectionMethod($this->service, 'sanitizeCsvCell');
    $sanitize->setAccessible(true);
    expect($sanitize->invoke($this->service, "+cmd|' /C calc'!A0"))->toBe("'+cmd|' /C calc'!A0")
        ->and($sanitize->invoke($this->service, '-2+3+cmd|calc'))->toBe("'-2+3+cmd|calc")
        ->and($sanitize->invoke($this->service, '-50.00'))->toBe('-50.00')
        ->and($sanitize->invoke($this->service, '100.00'))->toBe('100.00')
        ->and($sanitize->invoke($this->service, '-'))->toBe('-');
});

test('ViewCustomerWithdrawalsReport defaults to this_month and aggregated_items tab and switches tabs cleanly', function () {
    Permission::findOrCreate('view_report_customer_withdrawals_customer');
    Permission::findOrCreate('view_profits_customer');

    $user = User::factory()->create();
    $user->givePermissionTo(['view_report_customer_withdrawals_customer', 'view_profits_customer']);
    $this->actingAs($user, 'web');

    $customer = Customer::factory()->create([
        'name' => 'UI Tab Customer',
        'gov_id' => $this->gov->id,
        'city_id' => $this->city->id,
        'area_id' => $this->areaA->id,
    ]);

    $page = livewire(ViewCustomerWithdrawalsReport::class, ['record' => $customer->getRouteKey()])
        ->assertSuccessful()
        ->assertSet('date_range', CustomerWithdrawalsReportService::RANGE_THIS_MONTH)
        ->assertSet('activeTab', ViewCustomerWithdrawalsReport::TAB_AGGREGATED_ITEMS)
        ->assertSee('تفاصيل مسحوبات العميل')
        ->assertSee('تصدير CSV')
        ->assertSee('الأصناف المجمّعة')
        ->assertSee('تفاصيل الأصناف')
        ->assertSee('سجل الفواتير')
        ->call('setActiveTab', ViewCustomerWithdrawalsReport::TAB_DETAILED_ITEMS)
        ->assertSet('activeTab', ViewCustomerWithdrawalsReport::TAB_DETAILED_ITEMS)
        ->call('setActiveTab', ViewCustomerWithdrawalsReport::TAB_ORDERS)
        ->assertSet('activeTab', ViewCustomerWithdrawalsReport::TAB_ORDERS);

    $page->assertActionExists('exportInvoicesCsv')
        ->assertActionExists('exportProductsCsv')
        ->assertActionExists('exportItemTransactionsCsv');
});

test('scopes customer_id filter autocomplete results to user authorized areas', function () {
    Permission::findOrCreate('view_report_customer_withdrawals_customer');

    $customerA = Customer::factory()->create([
        'name' => 'Scoped Match Alpha',
        'gov_id' => $this->gov->id,
        'city_id' => $this->city->id,
        'area_id' => $this->areaA->id,
    ]);
    $customerB = Customer::factory()->create([
        'name' => 'Scoped Match Beta',
        'gov_id' => $this->gov->id,
        'city_id' => $this->city->id,
        'area_id' => $this->areaB->id,
    ]);

    $restrictedUser = User::factory()->create();
    $restrictedUser->givePermissionTo('view_report_customer_withdrawals_customer');
    $restrictedUser->areas()->attach($this->areaA->id);
    $this->actingAs($restrictedUser, 'web');

    $component = livewire(ListCustomerWithdrawalsReports::class)->assertSuccessful();
    $filter = $component->instance()->getTable()->getFilter('report_filter');
    $form = $filter->getForm();
    $customerSelect = collect($form->getFlatComponents(withHidden: true))
        ->first(fn ($field) => method_exists($field, 'getName') && $field->getName() === 'customer_id');

    expect($customerSelect)->not->toBeNull();
    $results = $customerSelect->getSearchResults('Scoped Match');
    expect($results)->toHaveKey($customerA->id)
        ->and($results)->not->toHaveKey($customerB->id);

    $customerSelect->state([$customerA->id, $customerB->id]);
    $labels = $customerSelect->getOptionLabels();
    expect($labels)->toHaveKey($customerA->id)
        ->and($labels)->not->toHaveKey($customerB->id);
});
