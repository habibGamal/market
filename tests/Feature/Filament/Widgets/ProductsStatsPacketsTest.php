<?php

use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Filament\Resources\Reports\ProductsReportResource;
use App\Filament\Widgets\ProductReportStats;
use App\Filament\Widgets\ProductsStatsOverview;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Reports\ProductReportService;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $permissions = [
        'view_product_report_product',
        'view_profits_product',
    ];

    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $user = User::factory()->create();
    $user->givePermissionTo($permissions);
    $this->actingAs($user);
});

it('casts can_sell_pieces to boolean and packet_to_piece to integer on Product', function () {
    $product = Product::factory()->create([
        'can_sell_pieces' => 1,
        'packet_to_piece' => '12',
    ])->fresh();

    expect($product->can_sell_pieces)->toBeTrue()
        ->and($product->packet_to_piece)->toBe(12);
});

it('ranks most ordered product by packet equivalents instead of pieces and handles 1-day today range', function () {
    $customer = Customer::factory()->create();

    // 5 packets * 10 pcs = 50 pcs (should win by packets)
    $packetWinner = Product::factory()->create([
        'name' => 'منتج العبوات',
        'packet_to_piece' => 10,
        'can_sell_pieces' => false,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    // 4 packets * 20 pcs = 80 pcs (more pieces, fewer packets)
    $pieceHeavy = Product::factory()->create([
        'name' => 'منتج القطع الكثيرة',
        'packet_to_piece' => 20,
        'can_sell_pieces' => true,
        'packet_price' => 100,
        'piece_price' => 5,
        'packet_cost' => 80,
    ]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'created_at' => now(),
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $packetWinner->id,
        'packets_quantity' => 5,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $pieceHeavy->id,
        'packets_quantity' => 4,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 5,
        'packet_cost' => 80,
    ]);

    livewire(ProductsStatsOverview::class, [
        'tableFilters' => [
            'report_filter' => [
                'start_date' => now()->startOfDay()->format('Y-m-d H:i:s'),
                'end_date' => now()->endOfDay()->format('Y-m-d H:i:s'),
            ],
        ],
    ])
        ->assertSuccessful()
        ->assertSee('منتج العبوات')
        ->assertSee('5');
});

it('formats packet-only and mixed quantities correctly in ProductsReportResource', function () {
    $packetOnly = Product::factory()->make([
        'can_sell_pieces' => false,
        'packet_to_piece' => 10,
    ]);
    $mixed = Product::factory()->make([
        'can_sell_pieces' => true,
        'packet_to_piece' => 10,
    ]);

    expect(ProductsReportResource::formatMovementQuantity(5.0, 50.0, $packetOnly))->toBe('5 عبوة')
        ->and(ProductsReportResource::formatMovementQuantity(2.5, 25.0, $mixed))->toBe('2.5 عبوة (25 قطعة)');
});

it('computes coalesced packet equivalents in ProductReportService', function () {
    $customer = Customer::factory()->create();
    $product = Product::factory()->create([
        'packet_to_piece' => 10,
        'can_sell_pieces' => true,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);
    $unsoldProduct = Product::factory()->create(['packet_to_piece' => 10]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 5,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    $results = app(ProductReportService::class)->getFilteredQuery(Product::query(), [
        'start_date' => now()->subDay()->format('Y-m-d H:i:s'),
        'end_date' => now()->addDay()->format('Y-m-d H:i:s'),
    ])->get()->keyBy('id');

    expect((float) $results[$product->id]->order_items_sum_total_packets)->toBe(2.5)
        ->and((float) $results[$product->id]->order_items_sum_piece_quantity)->toBe(25.0)
        ->and((float) $results[$unsoldProduct->id]->order_items_sum_total_packets)->toBe(0.0)
        ->and((float) $results[$unsoldProduct->id]->order_items_sum_piece_quantity)->toBe(0.0);
});

it('keeps badges.blade.php backwards-compatible for brand and category stats widgets', function () {
    $data = (object) [
        'total_quantity' => 120,
        'total_value' => 5000.50,
        'total_profit' => 900.25,
    ];

    $html = view('filament.pages.reports.badges', ['data' => $data])->render();

    expect($html)->toContain('120')
        ->and($html)->toContain('قطعة')
        ->and($html)->toContain('5,000.50')
        ->and($html)->toContain('900.25');
});

it('ignores piece_quantity for packet-only products in trending and most ordered stats', function () {
    $customer = Customer::factory()->create();

    // Packet-only product A with 3 packets + 50 stale pieces (must count as 3, NOT 8)
    $stalePiecesProduct = Product::factory()->create([
        'name' => 'صنف عبوات مع قطع قديمة',
        'packet_to_piece' => 10,
        'can_sell_pieces' => false,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    // Packet-only product B with 5 packets + 0 pieces (must win trending and most ordered)
    $cleanPacketsProduct = Product::factory()->create([
        'name' => 'صنف الأكثر رواجاً بالعبوة',
        'packet_to_piece' => 10,
        'can_sell_pieces' => false,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'created_at' => now(),
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $stalePiecesProduct->id,
        'packets_quantity' => 3,
        'piece_quantity' => 50,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $cleanPacketsProduct->id,
        'packets_quantity' => 5,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    livewire(ProductsStatsOverview::class, [
        'tableFilters' => [
            'report_filter' => [
                'start_date' => now()->startOfDay()->format('Y-m-d H:i:s'),
                'end_date' => now()->endOfDay()->format('Y-m-d H:i:s'),
            ],
        ],
    ])
        ->assertSuccessful()
        ->assertSee('صنف الأكثر رواجاً بالعبوة')
        ->assertSee('5');
});

it('reports packet counts and packet labels when can_sell_pieces is false', function () {
    $customer = Customer::factory()->create();

    $packetOnly = Product::factory()->create([
        'packet_to_piece' => 12,
        'can_sell_pieces' => false,
        'packet_price' => 120,
        'piece_price' => 10,
        'packet_cost' => 90,
    ]);

    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'status' => OrderStatus::DELIVERED,
        'created_at' => now(),
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $packetOnly->id,
        'packets_quantity' => 4,
        'piece_quantity' => 6,
        'packet_price' => 120,
        'piece_price' => 10,
        'packet_cost' => 90,
    ]);

    $service = app(ProductReportService::class);
    $start = now()->subDay()->format('Y-m-d H:i:s');
    $end = now()->addDay()->format('Y-m-d H:i:s');

    $results = $service->getFilteredQuery(Product::query()->where('id', $packetOnly->id), [
        'start_date' => $start,
        'end_date' => $end,
    ])->get()->keyBy('id');

    expect((float) $results[$packetOnly->id]->order_items_sum_total_packets)->toBe(4.0)
        ->and((float) $results[$packetOnly->id]->order_items_sum_piece_quantity)->toBe(0.0);

    $chartData = $service->getProductSalesChartData($packetOnly, $start, $end);
    expect((float) collect($chartData['quantities'])->sum())->toBe(4.0);

    livewire(ProductReportStats::class, [
        'record' => $packetOnly,
        'start' => $start,
        'end' => $end,
    ])
        ->assertSuccessful()
        ->assertSee('بالعبوة')
        ->assertDontSee('بالقطعة')
        ->assertSee('4');
});

it('passes supportSettings phone to Support/Index Inertia page', function () {
    Setting::updateOrCreate(
        ['key' => SettingKey::SUPPORT_PHONE->value],
        ['value' => '01012345678', 'type' => 'string']
    );
    Cache::flush();

    $this->get('/support')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Support/Index')
            ->where('supportSettings.phone', '01012345678')
        );
});
