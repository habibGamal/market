<?php

use App\Enums\DriverStatus;
use App\Enums\InvoiceStatus;
use App\Enums\IssueNoteType;
use App\Enums\OrderStatus;
use App\Enums\PointsTransactionType;
use App\Enums\PrintableModel;
use App\Enums\ReceiptNoteType;
use App\Enums\ReturnOrderStatus;
use App\Enums\SettingKey;
use App\Filament\Resources\PurchaseInvoiceResource;
use App\Filament\Resources\PurchaseInvoiceResource\Pages\CreatePurchaseInvoice;
use App\Filament\Resources\PurchaseInvoiceResource\Pages\EditPurchaseInvoice;
use App\Filament\Resources\Reports\DailyReportResource;
use App\Filament\Resources\Reports\ProductsReportResource;
use App\Filament\Resources\Reports\ProductsReportResource\Pages\ViewProductsReport;
use App\Filament\Resources\Reports\ProductsReportResource\RelationManagers\CancelOrderItemsRelationManager;
use App\Filament\Resources\Reports\ProductsReportResource\RelationManagers\OrderItemsRelationManager;
use App\Filament\Resources\Reports\ProductsReportResource\RelationManagers\ReceiptNoteItemsRelationManager;
use App\Filament\Resources\Reports\ProductsReportResource\RelationManagers\ReturnOrderItemsRelationManager;
use App\Filament\Resources\Reports\ProductsReportResource\RelationManagers\ReturnPurchaseItemsRelationManager;
use App\Filament\Resources\ReturnPurchaseInvoiceResource\Pages\EditReturnPurchaseInvoice;
use App\Filament\Widgets\ProductsStatsOverview;
use App\Models\Area;
use App\Models\Brand;
use App\Models\BusinessType;
use App\Models\CancelledOrderItem;
use App\Models\Cart;
use App\Models\Category;
use App\Models\City;
use App\Models\Customer;
use App\Models\CustomerPointsTransaction;
use App\Models\Driver;
use App\Models\DriverAccount;
use App\Models\DriverTask;
use App\Models\Gov;
use App\Models\IssueNote;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\RatingPointsRule;
use App\Models\ReceiptNote;
use App\Models\ReturnOrderItem;
use App\Models\ReturnPurchaseInvoice;
use App\Models\ReturnPurchaseInvoiceItem;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Providers\Filament\CustomGlobalSearchProvider;
use App\Services\CustomerPointsService;
use App\Services\DriverServices;
use App\Services\IssueNoteServices;
use App\Services\OrderServices;
use App\Services\PlaceOrderServices;
use App\Services\Reports\CustomerWithdrawalsReportService;
use App\Services\Reports\OrdersByCustomersReportService;
use App\Services\SectionService;
use App\Services\StockServices;
use Carbon\Carbon;
use Database\Seeders\SettingsSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Cache::flush();
    Storage::fake('public');

    Warehouse::query()->firstOrCreate(
        ['id' => 1],
        ['name' => 'Main Warehouse', 'address' => 'Cairo Depot'],
    );

    settings()->set(SettingKey::RATING_POINTS_PERCENT, 2.0, 'float');
    settings()->set(SettingKey::MIN_TOTAL_ORDER, 0, 'float');
    settings()->set(SettingKey::STOP_SELLING, false, 'boolean');
});

afterEach(function () {
    Carbon::setTestNow();
});

function grantPermissions(User $user, array $permissions): User
{
    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $user->givePermissionTo($permissions);

    return $user;
}

test('lifecycle 1: complete supply chain from draft purchase invoice through receipt, bulk return, safe failure, issue note, supplier visibility, and deleted batch guard', function () {
    $admin = grantPermissions(User::factory()->create(), [
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
        'delete_purchase::invoice',
        'view_any_return::purchase::invoice',
        'view_return::purchase::invoice',
        'create_return::purchase::invoice',
        'update_return::purchase::invoice',
        'delete_return::purchase::invoice',
        'view_product_report_product',
        'view_profits_product',
        'view_report_orders_customer',
        'view_supplier',
    ]);
    $driver = Driver::factory()->create();
    $this->actingAs($admin);

    $supplier = Supplier::factory()->create(['name' => 'شركة التوريد المتحدة']);
    $brand = Brand::factory()->create(['name' => 'ماركة التوريد', 'is_active' => true]);

    $productA = Product::factory()->create([
        'name' => 'سكر توريد',
        'brand_id' => $brand->id,
        'packet_to_piece' => 10,
        'packet_cost' => 100,
        'packet_price' => 120,
        'piece_price' => 12,
        'is_active' => true,
    ]);
    $productB = Product::factory()->create([
        'name' => 'زيت توريد',
        'brand_id' => $brand->id,
        'packet_to_piece' => 6,
        'packet_cost' => 60,
        'packet_price' => 75,
        'piece_price' => 12.5,
        'is_active' => true,
    ]);

    // 1. Create empty draft PurchaseInvoice via Filament
    $createComponent = livewire(CreatePurchaseInvoice::class)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'items' => [],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = PurchaseInvoice::latest('id')->firstOrFail();
    expect($invoice->status)->toBe(InvoiceStatus::DRAFT)
        ->and((float) $invoice->total)->toBe(0.0);
    $createComponent->assertRedirect(PurchaseInvoiceResource::getUrl('edit', ['record' => $invoice]));

    // 2. Edit draft with packets + loose pieces, stay on edit on Save Draft
    $items = [
        [
            'product_id' => $productA->id,
            'product_name' => $productA->name,
            'packets_quantity' => 3,
            'piece_quantity' => 5,
            'packet_cost' => 100,
        ],
        [
            'product_id' => $productB->id,
            'product_name' => $productB->name,
            'packets_quantity' => 2,
            'piece_quantity' => 3,
            'packet_cost' => 60,
        ],
    ];

    livewire(EditPurchaseInvoice::class, ['record' => $invoice->getRouteKey()])
        ->fillForm(['items' => $items])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNoRedirect();

    $invoice->refresh()->load('items.product');
    expect($invoice->status)->toBe(InvoiceStatus::DRAFT)
        ->and((float) $invoice->total)->toBe(500.0) // (3.5 * 100) + (2.5 * 60)
        ->and($invoice->formatted_total_packets)->toBe('5 عبوة و 8 قطعة');

    // 3. Save & Close purchase invoice
    livewire(EditPurchaseInvoice::class, ['record' => $invoice->getRouteKey()])
        ->callAction('saveAndClose')
        ->assertHasNoFormErrors()
        ->assertRedirect(PurchaseInvoiceResource::getUrl('view', ['record' => $invoice]));

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::CLOSED);

    // 4. Print authorization: admin sees total packets, driver gets 403
    $this->actingAs($admin)
        ->get(route('print', ['type' => PrintableModel::PURCHASE_INVOICE->value, 'id' => $invoice->id]))
        ->assertOk()
        ->assertSee('إجمالي العبوات')
        ->assertSee('5 عبوة و 8 قطعة');

    $this->actingAs($driver)
        ->get(route('print', ['type' => PrintableModel::PURCHASE_INVOICE->value, 'id' => $invoice->id]))
        ->assertForbidden();

    $this->actingAs($admin);

    // 5. Receive stock across two release_date batches for productA and one batch for productB
    $batch1 = '2026-01-05';
    $batch2 = '2026-01-15';
    $batchB = '2026-01-20';

    $receiptNote = ReceiptNote::create([
        'note_type' => ReceiptNoteType::PURCHASES,
        'status' => InvoiceStatus::DRAFT,
        'total' => 500,
        'officer_id' => $admin->id,
    ]);
    $invoice->receipt()->associate($receiptNote)->save();

    $receiptNote->items()->create([
        'product_id' => $productA->id,
        'packets_quantity' => 3,
        'piece_quantity' => 5,
        'packet_cost' => 100,
        'release_dates' => [
            ['piece_quantity' => 25, 'release_date' => $batch1],
            ['piece_quantity' => 10, 'release_date' => $batch2],
        ],
        'reference_state' => ['product' => $productA->toArray()],
        'total' => 350,
    ]);
    $receiptNote->items()->create([
        'product_id' => $productB->id,
        'packets_quantity' => 2,
        'piece_quantity' => 3,
        'packet_cost' => 60,
        'release_dates' => [
            ['piece_quantity' => 15, 'release_date' => $batchB],
        ],
        'reference_state' => ['product' => $productB->toArray()],
        'total' => 150,
    ]);

    $receiptNote->load('items');
    $receiptNote->update(['status' => InvoiceStatus::CLOSED]);

    $stockA1 = StockItem::where('product_id', $productA->id)->whereDate('release_date', $batch1)->firstOrFail();
    $stockA2 = StockItem::where('product_id', $productA->id)->whereDate('release_date', $batch2)->firstOrFail();
    $stockB1 = StockItem::where('product_id', $productB->id)->whereDate('release_date', $batchB)->firstOrFail();

    expect((int) $stockA1->piece_quantity)->toBe(25)
        ->and((int) $stockA2->piece_quantity)->toBe(10)
        ->and((int) $stockB1->piece_quantity)->toBe(15);

    // Supplier name appears in purchase movement relation manager
    livewire(ReceiptNoteItemsRelationManager::class, [
        'ownerRecord' => $productA,
        'pageClass' => ViewProductsReport::class,
    ])
        ->assertSuccessful()
        ->assertSee('شركة التوريد المتحدة');

    // 6. Bug M1: ReturnPurchaseInvoiceObserver::creating includes loose pieces in total
    $mixedReturn = ReturnPurchaseInvoice::create([
        'officer_id' => $admin->id,
        'supplier_id' => $supplier->id,
        'status' => InvoiceStatus::DRAFT,
        'items' => [
            [
                'product_id' => $productA->id,
                'packets_quantity' => 2,
                'piece_quantity' => 5,
                'packet_cost' => 100,
                'release_date' => $batch1,
            ],
        ],
    ]);
    expect((float) $mixedReturn->total)->toBe(250.0);

    // 7. Bulk stock-backed modal expands both batches without duplicating existing row
    $returnInvoice = ReturnPurchaseInvoice::create([
        'officer_id' => $admin->id,
        'supplier_id' => $supplier->id,
        'status' => InvoiceStatus::DRAFT,
        'total' => 100,
    ]);
    $existingReturnItem = ReturnPurchaseInvoiceItem::create([
        'return_purchase_invoice_id' => $returnInvoice->id,
        'product_id' => $productA->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_cost' => 100,
        'release_date' => $batch1,
    ]);

    $editReturn = livewire(EditReturnPurchaseInvoice::class, ['record' => $returnInvoice->getRouteKey()])
        ->callFormComponentAction('select_stock_productsAction', 'select_stock_products', [
            "brand_{$brand->id}" => [$productA->id, $productB->id],
        ]);

    $importedItems = $editReturn->get('data.items');
    expect($importedItems)->toHaveKey("record-{$existingReturnItem->id}")
        ->and($importedItems)->toHaveCount(3);

    $batchKeys = collect($importedItems)
        ->map(fn (array $row) => $row['product_id'] . '_' . substr((string) $row['release_date'], 0, 10))
        ->values()
        ->all();
    expect($batchKeys)->toEqualCanonicalizing([
        "{$productA->id}_{$batch1}",
        "{$productA->id}_{$batch2}",
        "{$productB->id}_{$batchB}",
    ]);

    // 8. Bug M2: over-stock edit + Save & Close keeps draft total synced and leaves stock untouched
    $returnItemCount = ReturnPurchaseInvoiceItem::where('return_purchase_invoice_id', $returnInvoice->id)->count();
    expect($returnItemCount)->toBe(1);

    livewire(EditReturnPurchaseInvoice::class, ['record' => $returnInvoice->getRouteKey()])
        ->fillForm([
            'items' => [
                "record-{$existingReturnItem->id}" => [
                    'product_id' => $productA->id,
                    'product_name' => $productA->name,
                    'product_packet_to_piece' => 10,
                    'packets_quantity' => 4, // 40 pcs > 25 pcs in batch1
                    'piece_quantity' => 0,
                    'packet_cost' => 100,
                    'release_date' => $batch1,
                ],
            ],
        ])
        ->callAction('saveAndClose')
        ->assertNoRedirect();

    expect($returnInvoice->fresh()->status)->toBe(InvoiceStatus::DRAFT)
        ->and((float) $returnInvoice->fresh()->total)->toBe(400.0)
        ->and((float) $existingReturnItem->fresh()->total)->toBe(400.0)
        ->and((int) $stockA1->fresh()->unavailable_quantity)->toBe(0);

    // 9. Valid close marks exact stock unavailable (1 packet + 5 pieces = 15 pcs)
    livewire(EditReturnPurchaseInvoice::class, ['record' => $returnInvoice->getRouteKey()])
        ->fillForm([
            'items' => [
                "record-{$existingReturnItem->id}" => [
                    'product_id' => $productA->id,
                    'product_name' => $productA->name,
                    'product_packet_to_piece' => 10,
                    'packets_quantity' => 1,
                    'piece_quantity' => 5,
                    'packet_cost' => 100,
                    'release_date' => $batch1,
                ],
            ],
        ])
        ->callAction('saveAndClose')
        ->assertHasNoFormErrors();

    expect($returnInvoice->fresh()->status)->toBe(InvoiceStatus::CLOSED)
        ->and((float) $returnInvoice->fresh()->total)->toBe(150.0)
        ->and((int) $stockA1->fresh()->unavailable_quantity)->toBe(15);

    // 10. Create & close RETURN_PURCHASES IssueNote deducts exact unavailable stock
    $issueNote = IssueNote::create([
        'note_type' => IssueNoteType::RETURN_PURCHASES,
        'status' => InvoiceStatus::DRAFT,
        'officer_id' => $admin->id,
        'total' => 0,
    ]);
    app(IssueNoteServices::class)->fromReturnPurchaseInvoice($issueNote, $returnInvoice->fresh());
    $issueNote->load('items');
    $issueNote->update(['status' => InvoiceStatus::CLOSED]);

    expect((int) $stockA1->fresh()->piece_quantity)->toBe(10)
        ->and((int) $stockA1->fresh()->unavailable_quantity)->toBe(0);

    // Supplier name appears in return purchase movement relation manager
    livewire(ReturnPurchaseItemsRelationManager::class, [
        'ownerRecord' => $productA,
        'pageClass' => ViewProductsReport::class,
    ])
        ->assertSuccessful()
        ->assertSee('شركة التوريد المتحدة');

    // 11. Bug Q1: missing/deleted release_date batch throws instead of failing silently
    expect(fn () => app(StockServices::class)->unavailable($productA, ['2025-01-01' => 5]))
        ->toThrow(\Exception::class);
});

test('lifecycle 2: complete sales cycle with loyalty hierarchy, offer discount, same-day merge, storefront points, pre-midnight draft, compact alphabetical print, and driver delivery', function () {
    Carbon::setTestNow(Carbon::create(2026, 2, 10, 15, 0, 0, 'Africa/Cairo')->utc());

    $gov = Gov::factory()->create();
    $city = City::factory()->for($gov)->create();
    $area = Area::factory()->for($city)->create(['name' => 'مدينة نصر']);
    $businessType = BusinessType::factory()->create();

    $customer = Customer::factory()->create([
        'name' => 'بقالة الأمل',
        'gov_id' => $gov->id,
        'city_id' => $city->id,
        'area_id' => $area->id,
        'business_type_id' => $businessType->id,
        'blocked' => false,
        'rating_points' => 0,
    ]);

    $vipBrand = Brand::factory()->create(['name' => 'VIP Brand', 'is_active' => true]);
    $regularBrand = Brand::factory()->create(['name' => 'Regular Brand', 'is_active' => true]);

    $parentCategory = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $childCategory = Category::factory()->create(['parent_id' => $parentCategory->id, 'is_active' => true]);
    $excludedCategory = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);
    $globalCategory = Category::factory()->create(['parent_id' => -1, 'is_active' => true]);

    // Points hierarchy: Brand 5%, Parent Category 3%, Excluded Category 0%, Global fallback 2%
    RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $vipBrand->id,
        'points_percent' => 5.0,
        'is_active' => true,
    ]);
    RatingPointsRule::create([
        'ruleable_type' => Category::class,
        'ruleable_id' => $parentCategory->id,
        'points_percent' => 3.0,
        'is_active' => true,
    ]);
    RatingPointsRule::create([
        'ruleable_type' => Category::class,
        'ruleable_id' => $excludedCategory->id,
        'points_percent' => 0.0,
        'is_active' => true,
    ]);

    // Arabic product names intentionally out of alphabetical order
    $tea = Product::factory()->create([
        'name' => 'شاي',
        'brand_id' => $vipBrand->id,
        'category_id' => $globalCategory->id,
        'packet_to_piece' => 10,
        'packet_cost' => 80,
        'packet_price' => 100,
        'piece_price' => 10,
        'is_active' => true,
        'can_sell_pieces' => true,
    ]);
    $indomie = Product::factory()->create([
        'name' => 'إندومي',
        'brand_id' => $regularBrand->id,
        'category_id' => $childCategory->id,
        'packet_to_piece' => 10,
        'packet_cost' => 70,
        'packet_price' => 100,
        'piece_price' => 10,
        'is_active' => true,
        'can_sell_pieces' => true,
    ]);
    $rice = Product::factory()->create([
        'name' => 'أرز',
        'brand_id' => $regularBrand->id,
        'category_id' => $excludedCategory->id,
        'packet_to_piece' => 10,
        'packet_cost' => 85,
        'packet_price' => 100,
        'piece_price' => 10,
        'is_active' => true,
        'can_sell_pieces' => true,
    ]);
    $iceCream = Product::factory()->create([
        'name' => 'آيس كريم',
        'brand_id' => $regularBrand->id,
        'category_id' => $globalCategory->id,
        'packet_to_piece' => 10,
        'packet_cost' => 80.30,
        'packet_price' => 100.30,
        'piece_price' => 10.03,
        'is_active' => true,
        'can_sell_pieces' => true,
    ]);

    $stockServices = app(StockServices::class);
    $stockServices->addTo($tea, [
        '2026-01-01' => 20,
        '2026-01-10' => 30,
    ]);
    $stockServices->addTo($indomie, ['2026-01-05' => 50]);
    $stockServices->addTo($rice, ['2026-01-05' => 50]);
    $stockServices->addTo($iceCream, ['2026-01-05' => 50]);

    // Active 10% offer for orders >= 500
    Offer::create([
        'name' => 'خصم 10%',
        'is_active' => true,
        'start_at' => now()->subDay(),
        'end_at' => now()->addDay(),
        'instructions' => [
            'conditions' => [
                'min_total_order' => 500,
            ],
            'discount' => [
                'type' => 'percent',
                'value' => 10,
            ],
        ],
    ]);

    // 1. Cart #1 previewOrder rolls back cleanly and estimates exact points
    $placeOrder = app(PlaceOrderServices::class);
    $cart1 = Cart::create(['customer_id' => $customer->id, 'total' => 700.30]);
    $cart1->items()->createMany([
        ['product_id' => $tea->id, 'packets_quantity' => 3, 'piece_quantity' => 0],
        ['product_id' => $indomie->id, 'packets_quantity' => 2, 'piece_quantity' => 0],
        ['product_id' => $rice->id, 'packets_quantity' => 1, 'piece_quantity' => 0],
        ['product_id' => $iceCream->id, 'packets_quantity' => 1, 'piece_quantity' => 0],
    ]);

    $this->actingAs($customer, 'customer');
    $preview = $placeOrder->previewOrder($cart1->load('items.product', 'customer'));

    // 300*5%=15, 200*3%=6, 100*0%=0, 100.30*2%=2.006 -> 23 points
    expect($preview['estimated_points'])->toBe(23)
        ->and(Order::count())->toBe(0)
        ->and($customer->fresh()->rating_points)->toBe(0)
        ->and(CustomerPointsTransaction::count())->toBe(0);

    // 2. Place Cart #1: reload fresh cart after preview rollback cleared the in-memory model total
    $order = $placeOrder->placeOrder($cart1->fresh()->load('items.product', 'customer'));
    $teaBatch1 = StockItem::where('product_id', $tea->id)->whereDate('release_date', '2026-01-01')->firstOrFail();
    $teaBatch2 = StockItem::where('product_id', $tea->id)->whereDate('release_date', '2026-01-10')->firstOrFail();

    expect(round((float) $order->total, 2))->toBe(700.30)
        ->and(round((float) $order->discount, 2))->toBe(70.03)
        ->and((int) $teaBatch1->reserved_quantity)->toBe(20)
        ->and((int) $teaBatch2->reserved_quantity)->toBe(10)
        ->and($customer->fresh()->rating_points)->toBe(23);

    $firstTx = CustomerPointsTransaction::where('customer_id', $customer->id)->firstOrFail();
    expect($firstTx->type)->toBe(PointsTransactionType::ORDER_EARNED)
        ->and($firstTx->points)->toBe(23);

    // 3. Cart #2 same Cairo day merges into same Order and awards delta points only (+5)
    $cart2 = Cart::create(['customer_id' => $customer->id, 'total' => 100.00]);
    $cart2->items()->create([
        'product_id' => $tea->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
    ]);
    $mergedOrder = $placeOrder->placeOrder($cart2->load('items.product', 'customer'));

    expect($mergedOrder->id)->toBe($order->id)
        ->and(round((float) $mergedOrder->total, 2))->toBe(800.30)
        ->and(round((float) $mergedOrder->discount, 2))->toBe(80.03)
        ->and($customer->fresh()->rating_points)->toBe(28)
        ->and(CustomerPointsTransaction::where('customer_id', $customer->id)->count())->toBe(2)
        ->and(CustomerPointsTransaction::where('customer_id', $customer->id)->latest('id')->first()->points)->toBe(5);

    // 4. Storefront /profile & /profile/points expose accurate summary and ledger (T3)
    $this->actingAs($customer, 'customer')
        ->get('/profile')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Profile/Edit')
            ->where('pointsSummary.base_percent', 2)
            ->where('pointsSummary.max_percent', 5)
            ->where('pointsSummary.active_rules_count', 3)
        );

    $this->actingAs($customer->fresh(), 'customer')
        ->get('/profile/points')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Profile/Points')
            ->where('balance', 28)
            ->where('stats.total_earned', 28)
            ->has('transactions', 2)
        );

    // 5. Pre-Midnight Draft Issue Note (T15) prints watermarked preview without mutating order or stock
    expect($mergedOrder->fresh()->isPreMidnightDraftEligible)->toBeTrue();

    $draftAdmin = grantPermissions(User::factory()->create(), ['print_draft_issue::note', 'view_order']);
    $this->actingAs($draftAdmin, 'web')
        ->get(route('issue-notes.pre-midnight-draft.print'))
        ->assertOk()
        ->assertSee('مسودة - قبل منتصف الليل')
        ->assertSee('#' . $mergedOrder->id);

    expect($mergedOrder->fresh()->status)->toBe(OrderStatus::PENDING)
        ->and($mergedOrder->fresh()->issue_note_id)->toBeNull()
        ->and(IssueNote::count())->toBe(0)
        ->and((int) $teaBatch1->fresh()->reserved_quantity)->toBe(20)
        ->and((int) $teaBatch2->fresh()->reserved_quantity)->toBe(20)
        ->and(Activity::where('log_name', 'issue_note')->count())->toBe(1);

    // 6. Backdate order to yesterday (without touching Order.php L81-112), assign driver, create & close official IssueNote
    DB::table('orders')->where('id', $mergedOrder->id)->update([
        'created_at' => Carbon::now('Africa/Cairo')->subDay()->utc()->toDateTimeString(),
    ]);
    $mergedOrder->refresh();

    $assignedDriver = Driver::factory()->create();
    $unassignedDriver = Driver::factory()->create();

    $this->actingAs($draftAdmin, 'web');
    app(DriverServices::class)->assignOrdersToDriver(collect([$mergedOrder]), $assignedDriver->id);

    $issueNote = IssueNote::create([
        'note_type' => IssueNoteType::ORDERS,
        'status' => InvoiceStatus::DRAFT,
        'officer_id' => $draftAdmin->id,
        'total' => 0,
    ]);
    app(IssueNoteServices::class)->fromOrders($issueNote, collect([$mergedOrder]));
    $issueNote->load('items');
    $issueNote->update(['status' => InvoiceStatus::CLOSED]);

    // removeFromReserve deletes depleted stock rows, so batch1 is removed once piece_quantity reaches 0
    expect($mergedOrder->fresh()->status)->toBe(OrderStatus::OUT_FOR_DELIVERY)
        ->and($teaBatch1->fresh())->toBeNull()
        ->and((int) $teaBatch2->fresh()->piece_quantity)->toBe(10)
        ->and((int) $teaBatch2->fresh()->reserved_quantity)->toBe(0);

    // 7. Printing authorization & formatting (T4, T5, T6, T7)
    $receiptHtml = $this->actingAs($assignedDriver, 'web')
        ->get(route('print', ['type' => PrintableModel::ORDER->value, 'id' => $mergedOrder->id]))
        ->assertOk()
        ->assertSee('800.30')
        ->assertSee('80.03')
        ->assertSee('721') // ceil(800.30 - 80.03 = 720.27)
        ->getContent();

    $posIceCream = mb_strpos($receiptHtml, 'آيس كريم');
    $posRice = mb_strpos($receiptHtml, 'أرز');
    $posIndomie = mb_strpos($receiptHtml, 'إندومي');
    $posTea = mb_strpos($receiptHtml, 'شاي');
    expect($posIceCream)->not->toBeFalse()
        ->and($posRice)->not->toBeFalse()
        ->and($posIndomie)->not->toBeFalse()
        ->and($posTea)->not->toBeFalse()
        ->and($posIceCream)->toBeLessThan($posTea)
        ->and($posRice)->toBeLessThan($posTea)
        ->and($posIndomie)->toBeLessThan($posTea);

    $this->actingAs($assignedDriver, 'web')
        ->get(route('print.pdf', ['type' => PrintableModel::ORDER->value, 'id' => $mergedOrder->id]))
        ->assertOk()
        ->assertSee('721')
        ->assertSee('grid-template-columns: repeat(2, minmax(0, 1fr))', false)
        ->assertSee('grid-column: span 2', false);

    $this->actingAs($unassignedDriver, 'web')
        ->get(route('print', ['type' => PrintableModel::ORDER->value, 'id' => $mergedOrder->id]))
        ->assertForbidden();

    $this->actingAs($assignedDriver, 'web')
        ->get('/print/unknown-type/' . $mergedOrder->id)
        ->assertNotFound();

    // 8. Driver delivery with pre-loaded returnItems (Bug M5) and partial return (1 packet of tea = 100.00, 5 pts)
    $orderForDelivery = Order::with('items.product', 'returnItems')->findOrFail($mergedOrder->id);
    $teaItem = $orderForDelivery->items->firstWhere('product_id', $tea->id);
    $receivedPayload = $orderForDelivery->items->map(fn (OrderItem $item) => [
        'item_id' => $item->id,
        'packets_quantity' => $item->id === $teaItem->id ? 3 : $item->packets_quantity,
        'piece_quantity' => $item->piece_quantity,
    ])->values()->all();

    $this->actingAs($assignedDriver, 'web');
    app(DriverServices::class)->deliverOrder($orderForDelivery, $orderForDelivery->items, $receivedPayload);

    $orderForDelivery->refresh();
    $driverAccount = DriverAccount::where('driver_id', $assignedDriver->id)->firstOrFail();

    // 800.30 - 100.00 return - 80.03 discount = 620.27
    expect($orderForDelivery->status)->toBe(OrderStatus::DELIVERED)
        ->and($orderForDelivery->driverTask->status)->toBe(DriverStatus::DONE)
        ->and(round((float) $driverAccount->balance, 2))->toBe(620.27)
        ->and($customer->fresh()->rating_points)->toBe(23); // 28 - 5 returned tea pts
});

test('lifecycle 3: cancellations, multi-step returns after rule change, return removal, manual clamp, report reconciliation, product stats, hidden daily report, and Sindbad branding', function () {
    Carbon::setTestNow(Carbon::create(2026, 2, 10, 14, 0, 0, 'Africa/Cairo')->utc());

    $gov = Gov::factory()->create();
    $city = City::factory()->for($gov)->create();
    $area = Area::factory()->for($city)->create(['name' => 'المعادي']);
    $businessType = BusinessType::factory()->create();

    $customer = Customer::factory()->create([
        'name' => 'سوبر ماركت سندباد',
        'gov_id' => $gov->id,
        'city_id' => $city->id,
        'area_id' => $area->id,
        'business_type_id' => $businessType->id,
        'blocked' => false,
        'rating_points' => 0,
    ]);

    $brandA = Brand::factory()->create(['name' => 'Brand Alpha', 'is_active' => true]);
    $brandB = Brand::factory()->create(['name' => 'Brand Beta', 'is_active' => true]);

    $brandARule = RatingPointsRule::create([
        'ruleable_type' => Brand::class,
        'ruleable_id' => $brandA->id,
        'points_percent' => 5.0,
        'is_active' => true,
    ]);

    $productA = Product::factory()->create([
        'name' => 'شاي ممتاز',
        'brand_id' => $brandA->id,
        'packet_to_piece' => 10,
        'packet_cost' => 70,
        'packet_price' => 100,
        'piece_price' => 10,
        'is_active' => true,
        'can_sell_pieces' => false,
    ]);
    $productB = Product::factory()->create([
        'name' => 'قهوة سريعة',
        'brand_id' => $brandB->id,
        'packet_to_piece' => 20,
        'packet_cost' => 75,
        'packet_price' => 100,
        'piece_price' => 5,
        'is_active' => true,
        'can_sell_pieces' => true,
    ]);

    $stockServices = app(StockServices::class);
    $stockServices->addTo($productA, ['2026-01-01' => 300]);
    $stockServices->addTo($productB, ['2026-01-01' => 300]);

    $placeOrder = app(PlaceOrderServices::class);
    $orderServices = app(OrderServices::class);
    $pointsService = app(CustomerPointsService::class);

    // 1. Cancellation lifecycle + Bug Q2 over-cancel guard + pre-loaded items status flip
    $cancelCart = Cart::create(['customer_id' => $customer->id, 'total' => 400.00]);
    $cancelCart->items()->create(['product_id' => $productA->id, 'packets_quantity' => 4, 'piece_quantity' => 0]);
    $this->actingAs($customer, 'customer');
    $cancelOrder = $placeOrder->placeOrder($cancelCart->load('items.product', 'customer'));
    $cancelOrderItem = $cancelOrder->items()->firstOrFail();

    $driver = Driver::factory()->create();
    DriverTask::factory()->create(['order_id' => $cancelOrder->id, 'driver_id' => $driver->id]);

    $admin = grantPermissions(User::factory()->create(), [
        'view_product_report_product',
        'view_profits_product',
        'view_report_orders_customer',
        'view_report_customer_withdrawals_customer',
        'view_profits_customer',
        'view_daily_report_expense::type',
    ]);
    $this->actingAs($admin);

    // Over-cancel throws without changing reserved stock
    expect(fn () => $orderServices->cancelledItems($cancelOrder, [[
        'order_item' => $cancelOrderItem,
        'product_id' => $productA->id,
        'packets_quantity' => 5,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
    ]]))->toThrow(\Exception::class);

    expect((int) StockItem::where('product_id', $productA->id)->value('reserved_quantity'))->toBe(40);

    // Partial cancel: 1 packet released + 5 points deducted
    $orderServices->cancelledItems($cancelOrder, [[
        'order_item' => $cancelOrderItem,
        'product_id' => $productA->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
    ]]);
    expect((int) StockItem::where('product_id', $productA->id)->value('reserved_quantity'))->toBe(30)
        ->and($customer->fresh()->rating_points)->toBe(15);

    // Full remaining cancel with pre-loaded items marks order CANCELLED and removes driverTask
    $cancelOrder->load('items');
    $orderServices->cancelledItems($cancelOrder, [[
        'order_item' => $cancelOrderItem->fresh(),
        'product_id' => $productA->id,
        'packets_quantity' => 3,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
    ]]);
    expect($cancelOrder->fresh()->status)->toBe(OrderStatus::CANCELLED)
        ->and(DriverTask::where('order_id', $cancelOrder->id)->exists())->toBeFalse()
        ->and((int) StockItem::where('product_id', $productA->id)->value('reserved_quantity'))->toBe(0)
        ->and($customer->fresh()->rating_points)->toBe(0);

    // 2. Multi-step returns after rule change (5% -> 1%) reverse snapshotted 5% points
    $returnCart = Cart::create(['customer_id' => $customer->id, 'total' => 400.00]);
    $returnCart->items()->create(['product_id' => $productA->id, 'packets_quantity' => 4, 'piece_quantity' => 0]);
    $this->actingAs($customer, 'customer');
    $returnOrder = $placeOrder->placeOrder($returnCart->load('items.product', 'customer'));
    $returnOrder->update(['discount' => 40.00, 'status' => OrderStatus::DELIVERED]);
    $returnOrderItem = $returnOrder->items()->firstOrFail();
    expect($customer->fresh()->rating_points)->toBe(20);

    // Change rule from 5% to 1%
    $brandARule->update(['points_percent' => 1.0]);
    Cache::flush();

    $this->actingAs($admin);
    $retStep1 = $orderServices->returnItems($returnOrder, [[
        'order_item' => $returnOrderItem,
        'product_id' => $productA->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'return_reason' => 'تلف',
        'status' => ReturnOrderStatus::PENDING,
    ]]);
    expect($customer->fresh()->rating_points)->toBe(15); // reversed 5 pts (5%), not 1 pt

    $retStep2 = $orderServices->returnItems($returnOrder, [[
        'order_item' => $returnOrderItem->fresh(),
        'product_id' => $productA->id,
        'packets_quantity' => 3,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'return_reason' => 'زيادة',
        'status' => ReturnOrderStatus::PENDING,
    ]]);
    expect($customer->fresh()->rating_points)->toBe(0); // exact zero residue

    // Removing Step 2 return restores exact 15 pts with RETURN_REMOVED ledger record
    $orderServices->removeReturnItems($returnOrder, $retStep2);
    expect($customer->fresh()->rating_points)->toBe(15)
        ->and(CustomerPointsTransaction::where('customer_id', $customer->id)
            ->where('type', PointsTransactionType::RETURN_REMOVED)
            ->where('points', 15)
            ->exists())->toBeTrue();

    // removePoints clamps balance at 0 (never negative)
    $pointsService->removePoints($customer->fresh(), 9999);
    expect($customer->fresh()->rating_points)->toBe(0);

    // 3. Storefront GET /orders and /orders/{id} return accurate returns_total without inflating discount (Bug M3, T18)
    DB::table('orders')->where('id', $cancelOrder->id)->update([
        'created_at' => Carbon::now('Africa/Cairo')->subMinute()->utc()->toDateTimeString(),
    ]);

    $this->actingAs($customer, 'customer')
        ->get('/orders')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Orders/Index')
            ->where('orders.0.total', fn ($v) => (float) $v === 400.0)
            ->where('orders.0.discount', fn ($v) => (float) $v === 40.0)
            ->where('orders.0.returns_total', fn ($v) => (float) $v === 100.0)
            ->where('orders.0.net_total', fn ($v) => (float) $v === 260.0)
        );

    $this->actingAs($customer, 'customer')
        ->get("/orders/{$returnOrder->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Orders/Show')
            ->where('order.returns_total', fn ($v) => (float) $v === 100.0)
            ->where('order.net_total', fn ($v) => (float) $v === 260.0)
        );

    // 4. CustomerWithdrawalsReportService exact reconciliation across Summary, Orders Ledger, Products Breakdown, Print & CSV
    $reconCustomer = Customer::factory()->create([
        'name' => 'عميل المطابقة',
        'gov_id' => $gov->id,
        'city_id' => $city->id,
        'area_id' => $area->id,
        'business_type_id' => $businessType->id,
    ]);
    $reconOrder = Order::factory()->create([
        'customer_id' => $reconCustomer->id,
        'status' => OrderStatus::DELIVERED,
        'total' => 1000,
        'discount' => 100,
        'created_at' => Carbon::now('Africa/Cairo')->utc(),
    ]);
    // 6 packets A (600, profit 180) + 4 packets B (400, profit 100)
    OrderItem::factory()->create([
        'order_id' => $reconOrder->id,
        'product_id' => $productA->id,
        'packets_quantity' => 6,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
    ]);
    OrderItem::factory()->create([
        'order_id' => $reconOrder->id,
        'product_id' => $productB->id,
        'packets_quantity' => 4,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 75,
        'piece_price' => 5,
    ]);
    // Return 2 packets A (200, profit 60)
    ReturnOrderItem::factory()->create([
        'order_id' => $reconOrder->id,
        'product_id' => $productA->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
        'status' => ReturnOrderStatus::PENDING,
        'created_at' => Carbon::now('Africa/Cairo')->utc(),
    ]);
    // Informational cancel 1 packet A (100)
    CancelledOrderItem::factory()->create([
        'order_id' => $reconOrder->id,
        'product_id' => $productA->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'packet_cost' => 70,
        'piece_price' => 10,
        'created_at' => Carbon::now('Africa/Cairo')->utc(),
    ]);

    $cwService = app(CustomerWithdrawalsReportService::class);
    $fullFilters = $cwService->parseFilters(['date_range' => 'this_month', 'customer_id' => [$reconCustomer->id]]);
    $summaryFull = $cwService->getCustomerPeriodSummary($reconCustomer, $fullFilters);
    $orderRowFull = $cwService->getCustomerOrdersQuery($reconCustomer, $fullFilters)->firstOrFail();

    // Gross 1000 - Discount 100 - Return 200 = Net 700; GrossProfit 280 - ReturnProfit 60 - Discount 100 = NetProfit 120
    expect($summaryFull['gross_withdrawals'])->toBe(1000.0)
        ->and($summaryFull['total_discounts'])->toBe(100.0)
        ->and($summaryFull['total_returns'])->toBe(200.0)
        ->and($summaryFull['total_cancelled'])->toBe(100.0)
        ->and($summaryFull['net_withdrawals'])->toBe(700.0)
        ->and($summaryFull['net_profit'])->toBe(120.0)
        ->and((float) $orderRowFull->ledger_returns_total)->toBe(200.0)
        ->and((float) $orderRowFull->ledger_net_total)->toBe(700.0)
        ->and((float) $orderRowFull->ledger_net_profit)->toBe(120.0);

    // Brand A filter prorates discount (60% of 100 = 60): 600 - 60 - 200 = 340
    $brandAFilters = $cwService->parseFilters([
        'date_range' => 'this_month',
        'customer_id' => [$reconCustomer->id],
        'brand_id' => [$brandA->id],
    ]);
    $summaryBrandA = $cwService->getCustomerPeriodSummary($reconCustomer, $brandAFilters);
    $orderRowBrandA = $cwService->getCustomerOrdersQuery($reconCustomer, $brandAFilters)->firstOrFail();
    $productRowBrandA = $cwService->getCustomerProductsQuery($reconCustomer, $brandAFilters)->firstOrFail();

    expect($summaryBrandA['total_discounts'])->toBe(60.0)
        ->and($summaryBrandA['net_withdrawals'])->toBe(340.0)
        ->and((float) $orderRowBrandA->ledger_net_total)->toBe(340.0)
        ->and((float) $productRowBrandA->net_total)->toBe(340.0);

    // Statement print 200 + UTF-8 BOM CSV
    $this->actingAs($admin, 'web')
        ->get(route('reports.customer-withdrawals.customer.print', ['customer' => $reconCustomer->id]))
        ->assertOk()
        ->assertSee('عميل المطابقة')
        ->assertSee('700.00');

    $csvResponse = $cwService->streamSummaryCsv($fullFilters, true);
    ob_start();
    $csvResponse->sendContent();
    $csv = ob_get_clean();
    expect(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeTrue()
        ->and($csv)->toContain('عميل المطابقة');

    // 5. Bug M4: OrdersByCustomersReportService subtracts both discount and return profit
    $obcQuery = app(OrdersByCustomersReportService::class)->getFilteredQuery(
        Customer::query()->whereKey($reconCustomer->id),
        [
            'start_date' => Carbon::now('Africa/Cairo')->startOfMonth()->utc()->toDateTimeString(),
            'end_date' => Carbon::now('Africa/Cairo')->endOfDay()->utc()->toDateTimeString(),
        ]
    );
    $obcRow = $obcQuery->firstOrFail();
    expect((float) $obcRow->total_profit)->toBe(120.0);

    // 6. ProductsStatsOverview (1-day today range), packet-equivalent ranking & SectionService (T8)
    $this->actingAs($admin, 'web');
    livewire(ProductsStatsOverview::class, [
        'tableFilters' => [
            'report_filter' => [
                'start_date' => now()->startOfDay()->format('Y-m-d H:i:s'),
                'end_date' => now()->endOfDay()->format('Y-m-d H:i:s'),
            ],
        ],
    ])
        ->assertSuccessful()
        ->assertSee('شاي ممتاز'); // 6+4+4=14 packets vs coffee 4 packets (80 pcs)

    expect(ProductsReportResource::formatMovementQuantity(2.5, 25.0, $productB))->toBe('2.5 عبوة (25 قطعة)');

    $sectionService = app(SectionService::class);
    $trendingMethod = new ReflectionMethod($sectionService, 'getTrendingProducts');
    $trendingMethod->setAccessible(true);
    $trendingIds = $trendingMethod->invoke($sectionService, $businessType->id)->pluck('products.id')->all();
    expect($trendingIds[0])->toBe($productA->id);

    // 7. Customer names visible across product movement relation managers (T9)
    livewire(OrderItemsRelationManager::class, ['ownerRecord' => $productA, 'pageClass' => ViewProductsReport::class])
        ->assertSuccessful()
        ->assertSee('عميل المطابقة');
    livewire(ReturnOrderItemsRelationManager::class, ['ownerRecord' => $productA, 'pageClass' => ViewProductsReport::class])
        ->assertSuccessful()
        ->assertSee('عميل المطابقة');
    livewire(CancelOrderItemsRelationManager::class, ['ownerRecord' => $productA, 'pageClass' => ViewProductsReport::class])
        ->assertSuccessful()
        ->assertSee('عميل المطابقة');

    // 8. DailyReportResource hidden even for super_admin & excluded from CustomGlobalSearchProvider (T16)
    $superAdmin = User::factory()->create();
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $superAdmin->assignRole('super_admin');
    $this->actingAs($superAdmin, 'web');

    expect(DailyReportResource::canViewAny())->toBeFalse()
        ->and(DailyReportResource::shouldRegisterNavigation())->toBeFalse();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $searchResults = (new CustomGlobalSearchProvider())->getResults('التقرير اليومي');
    expect($searchResults?->getCategories() ?? [])->not->toHaveKey(DailyReportResource::getPluralModelLabel());

    // 9. Sindbad branding seed (T1)
    $this->seed(SettingsSeeder::class);
    expect(settings(SettingKey::APP_NAME))->toBe('Sindbad');
});
