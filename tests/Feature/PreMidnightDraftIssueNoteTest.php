<?php

use App\Enums\InvoiceStatus;
use App\Enums\IssueNoteType;
use App\Enums\OrderStatus;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Http\Controllers\DraftIssueNotePrintController;
use App\Models\Area;
use App\Models\Brand;
use App\Models\City;
use App\Models\Customer;
use App\Models\Gov;
use App\Models\IssueNote;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StockItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\IssueNoteServices;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 1, 15, 18, 0, 0, 'Africa/Cairo')->utc());
    $this->warehouse = Warehouse::factory()->create(['id' => 1]);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('scopeTodayPreMidnight and accessor respect Cairo midnight boundary and order status', function () {
    // 2026-01-15 00:00 Cairo = 2026-01-14 22:00 UTC (winter EET +02:00)
    $justBeforeCairoMidnight = Order::factory()->create([
        'status' => OrderStatus::PENDING,
        'issue_note_id' => null,
        'created_at' => Carbon::create(2026, 1, 14, 21, 59, 59, 'UTC'),
    ]);

    $atCairoMidnight = Order::factory()->create([
        'status' => OrderStatus::PENDING,
        'issue_note_id' => null,
        'created_at' => Carbon::create(2026, 1, 14, 22, 0, 0, 'UTC'),
    ]);

    $todayAfternoon = Order::factory()->create([
        'status' => OrderStatus::PENDING,
        'issue_note_id' => null,
        'created_at' => Carbon::create(2026, 1, 15, 14, 0, 0, 'Africa/Cairo')->utc(),
    ]);

    $preparingOrder = Order::factory()->create([
        'status' => OrderStatus::PREPARING,
        'issue_note_id' => null,
        'created_at' => Carbon::now('Africa/Cairo')->utc(),
    ]);

    $issueNote = IssueNote::factory()->create([
        'status' => InvoiceStatus::DRAFT,
        'note_type' => IssueNoteType::ORDERS,
    ]);
    $issuedOrder = Order::factory()->create([
        'status' => OrderStatus::PENDING,
        'issue_note_id' => $issueNote->id,
        'created_at' => Carbon::now('Africa/Cairo')->utc(),
    ]);

    $eligibleIds = Order::query()->todayPreMidnight()->pluck('id')->all();

    expect($eligibleIds)->toContain($atCairoMidnight->id, $todayAfternoon->id)
        ->not->toContain($justBeforeCairoMidnight->id, $preparingOrder->id, $issuedOrder->id);

    expect($atCairoMidnight->isPreMidnightDraftEligible)->toBeTrue()
        ->and($todayAfternoon->isPreMidnightDraftEligible)->toBeTrue()
        ->and($justBeforeCairoMidnight->isPreMidnightDraftEligible)->toBeFalse()
        ->and($preparingOrder->isPreMidnightDraftEligible)->toBeFalse()
        ->and($issuedOrder->isPreMidnightDraftEligible)->toBeFalse();
});

test('buildPreMidnightDraftData performs non-throwing FIFO allocation, flags shortages, sorts rows, and preserves orders', function () {
    $brandA = Brand::factory()->create(['name' => 'Alpha Brand']);
    $brandB = Brand::factory()->create(['name' => 'Beta Brand']);

    $product1 = Product::factory()->create([
        'name' => 'Sugar',
        'brand_id' => $brandA->id,
        'packet_to_piece' => 10,
        'packet_cost' => 100,
    ]);

    $product2 = Product::factory()->create([
        'name' => 'Oil',
        'brand_id' => $brandB->id,
        'packet_to_piece' => 10,
        'packet_cost' => 200,
    ]);

    // FIFO batches for product1: 15 reserved on day 1, 10 reserved on day 2 (need 30 -> shortage of 5)
    StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $product1->id,
        'piece_quantity' => 20,
        'reserved_quantity' => 15,
        'unavailable_quantity' => 0,
        'release_date' => '2026-01-01',
    ]);
    StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $product1->id,
        'piece_quantity' => 10,
        'reserved_quantity' => 10,
        'unavailable_quantity' => 0,
        'release_date' => '2026-01-05',
    ]);

    // Fully reserved stock for product2 (need 10)
    StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $product2->id,
        'piece_quantity' => 10,
        'reserved_quantity' => 10,
        'unavailable_quantity' => 0,
        'release_date' => '2026-01-02',
    ]);

    $order = Order::factory()->create([
        'status' => OrderStatus::PENDING,
        'issue_note_id' => null,
        'created_at' => Carbon::now('Africa/Cairo')->utc(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product1->id,
        'packets_quantity' => 3,
        'piece_quantity' => 0,
        'packet_price' => 120,
        'piece_price' => 12,
        'packet_cost' => 100,
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product2->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_price' => 220,
        'piece_price' => 22,
        'packet_cost' => 200,
    ]);

    // Non-eligible order must be ignored defensively
    $oldOrder = Order::factory()->create([
        'status' => OrderStatus::PENDING,
        'issue_note_id' => null,
        'created_at' => Carbon::now('Africa/Cairo')->subDay()->utc(),
    ]);

    $user = User::factory()->create();

    $draft = app(IssueNoteServices::class)->buildPreMidnightDraftData(
        collect([$order, $oldOrder]),
        ['show_costs' => true, 'generated_by' => $user]
    );

    // Order remains PENDING & unissued, zero issue_notes created
    expect($order->fresh()->status)->toBe(OrderStatus::PENDING)
        ->and($order->fresh()->issue_note_id)->toBeNull()
        ->and(IssueNote::count())->toBe(0);

    // Rows sorted by brand_name ASC, product_name ASC, release_date ASC (shortage row last for Sugar)
    expect($draft['rows'])->toHaveCount(4)
        ->and($draft['rows'][0]['product_id'])->toBe($product1->id)
        ->and($draft['rows'][0]['release_date'])->toBe('2026-01-01')
        ->and($draft['rows'][0]['allocated_pieces'])->toBe(15)
        ->and($draft['rows'][0]['has_shortage'])->toBeFalse()
        ->and($draft['rows'][1]['product_id'])->toBe($product1->id)
        ->and($draft['rows'][1]['release_date'])->toBe('2026-01-05')
        ->and($draft['rows'][1]['allocated_pieces'])->toBe(10)
        ->and($draft['rows'][2]['product_id'])->toBe($product1->id)
        ->and($draft['rows'][2]['has_shortage'])->toBeTrue()
        ->and($draft['rows'][2]['shortage_pieces'])->toBe(5)
        ->and($draft['rows'][3]['product_id'])->toBe($product2->id)
        ->and($draft['rows'][3]['allocated_pieces'])->toBe(10);

    expect($draft['totals']['orders_count'])->toBe(1)
        ->and($draft['totals']['shortage_rows_count'])->toBe(1)
        ->and($draft['totals']['total_shortage_pieces'])->toBe(5)
        ->and($draft['totals']['total_cost'])->toBe(450.0);

    // Spatie activity audit logged
    expect(Activity::where('log_name', 'issue_note')->count())->toBe(1);

    // When show_costs is false, cost fields are nulled
    $noCostDraft = app(IssueNoteServices::class)->buildPreMidnightDraftData(
        collect([$order]),
        ['show_costs' => false, 'brand_ids' => [$brandA->id], 'log_activity' => false]
    );
    expect($noCostDraft['rows'])->toHaveCount(3)
        ->and($noCostDraft['rows'][0]['packet_cost'])->toBeNull()
        ->and($noCostDraft['rows'][0]['line_cost'])->toBeNull()
        ->and($noCostDraft['totals']['total_cost'])->toBeNull();
});

test('draft print controller enforces permissions, area scoping, token cache, cutoff time, and cost visibility', function () {
    $gov = Gov::factory()->create();
    $city = City::factory()->for($gov)->create();
    $areaA = Area::factory()->for($city)->create(['name' => 'Area A']);
    $areaB = Area::factory()->for($city)->create(['name' => 'Area B']);

    $customerA = Customer::factory()->create(['gov_id' => $gov->id, 'city_id' => $city->id, 'area_id' => $areaA->id]);
    $customerB = Customer::factory()->create(['gov_id' => $gov->id, 'city_id' => $city->id, 'area_id' => $areaB->id]);

    $product = Product::factory()->create(['name' => 'Secret Cost Product', 'packet_to_piece' => 10, 'packet_cost' => 123.45]);

    $orderA = Order::factory()->create([
        'customer_id' => $customerA->id,
        'status' => OrderStatus::PENDING,
        'created_at' => Carbon::create(2026, 1, 15, 10, 0, 0, 'Africa/Cairo')->utc(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $orderA->id,
        'product_id' => $product->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_price' => 150,
        'piece_price' => 15,
        'packet_cost' => 123.45,
    ]);

    $orderALate = Order::factory()->create([
        'customer_id' => $customerA->id,
        'status' => OrderStatus::PENDING,
        'created_at' => Carbon::create(2026, 1, 15, 17, 0, 0, 'Africa/Cairo')->utc(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $orderALate->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 150,
        'piece_price' => 15,
        'packet_cost' => 123.45,
    ]);

    $orderB = Order::factory()->create([
        'customer_id' => $customerB->id,
        'status' => OrderStatus::PENDING,
        'created_at' => Carbon::create(2026, 1, 15, 10, 0, 0, 'Africa/Cairo')->utc(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $orderB->id,
        'product_id' => $product->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_price' => 150,
        'piece_price' => 15,
        'packet_cost' => 123.45,
    ]);

    // Unauthorized user gets 403
    $unauthorized = User::factory()->create();
    $this->actingAs($unauthorized)
        ->get(route('issue-notes.pre-midnight-draft.print'))
        ->assertForbidden();

    // User scoped to Area A with print_draft_issue::note (no show_costs_issue::note)
    Permission::findOrCreate('print_draft_issue::note');
    $user = User::factory()->create();
    $user->givePermissionTo('print_draft_issue::note');
    $user->areas()->attach($areaA->id);

    $response = $this->actingAs($user)
        ->get(route('issue-notes.pre-midnight-draft.print', [
            'area_ids' => [$areaA->id, $areaB->id],
            'cutoff_time' => '12:00',
        ]));

    $response->assertOk()
        ->assertSee('مسودة - قبل منتصف الليل')
        ->assertSee('th.cellIndex', false)
        ->assertSee('#' . $orderA->id)
        ->assertDontSee('#' . $orderALate->id)
        ->assertDontSee('#' . $orderB->id)
        ->assertDontSee('123.45');

    // Token cache support + cross-user rejection
    $token = (string) Str::uuid();
    Cache::put(DraftIssueNotePrintController::CACHE_PREFIX . $token, [
        'orders' => [$orderA->id, $orderB->id],
        'user_id' => $user->id,
    ], now()->addMinutes(30));

    $this->actingAs($user)
        ->get(route('issue-notes.pre-midnight-draft.print', ['token' => $token]))
        ->assertOk()
        ->assertSee('#' . $orderA->id)
        ->assertDontSee('#' . $orderB->id);

    $otherAuthorized = User::factory()->create();
    $otherAuthorized->givePermissionTo('print_draft_issue::note');
    $this->actingAs($otherAuthorized)
        ->get(route('issue-notes.pre-midnight-draft.print', ['token' => $token]))
        ->assertForbidden();
});

test('ListOrders registers today_pre_midnight tab', function () {
    $page = new ListOrders();
    $tabs = $page->getTabs();

    expect($tabs)->toHaveKey('today_pre_midnight');
});

test('buildPreMidnightDraftData sorts Arabic product names using ArabicSorter', function () {
    $brand = Brand::factory()->create(['name' => 'العلامة']);

    $tea = Product::factory()->create(['name' => 'شاي', 'brand_id' => $brand->id, 'packet_to_piece' => 10]);
    $indomie = Product::factory()->create(['name' => 'إندومي', 'brand_id' => $brand->id, 'packet_to_piece' => 10]);
    $rice = Product::factory()->create(['name' => 'أرز', 'brand_id' => $brand->id, 'packet_to_piece' => 10]);

    $order = Order::factory()->create([
        'status' => OrderStatus::PENDING,
        'issue_note_id' => null,
        'created_at' => Carbon::now('Africa/Cairo')->utc(),
    ]);

    foreach ([$tea, $indomie, $rice] as $product) {
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'packets_quantity' => 1,
            'piece_quantity' => 0,
            'packet_price' => 50,
            'piece_price' => 5,
            'packet_cost' => 40,
        ]);
    }

    $draft = app(IssueNoteServices::class)->buildPreMidnightDraftData(
        collect([$order]),
        ['log_activity' => false]
    );

    expect(array_column($draft['rows'], 'product_name'))
        ->toBe(['أرز', 'إندومي', 'شاي']);
});
