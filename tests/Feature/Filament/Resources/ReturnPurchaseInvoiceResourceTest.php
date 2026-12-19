<?php

use App\Enums\InvoiceStatus;
use App\Filament\Resources\ReturnPurchaseInvoiceResource;
use App\Filament\Resources\ReturnPurchaseInvoiceResource\Pages\CreateReturnPurchaseInvoice;
use App\Filament\Resources\ReturnPurchaseInvoiceResource\Pages\EditReturnPurchaseInvoice;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ReturnPurchaseInvoice;
use App\Models\ReturnPurchaseInvoiceItem;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $permissions = [
        'view_any_return::purchase::invoice',
        'view_return::purchase::invoice',
        'create_return::purchase::invoice',
        'update_return::purchase::invoice',
        'delete_return::purchase::invoice',
    ];

    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $user = User::factory()->create();
    $user->givePermissionTo($permissions);
    $this->actingAs($user);
    $this->user = $user;
    $this->warehouse = Warehouse::query()->firstOrCreate(
        ['id' => 1],
        ['name' => 'Main Warehouse', 'address' => 'Test Address'],
    );
});

it('exposes draft and close header actions and saves draft without closing or altering stock (T14)', function () {
    $supplier = Supplier::factory()->create();
    $product = Product::factory()->create(['packet_to_piece' => 10, 'packet_cost' => 100]);
    $releaseDate = now()->subDays(10)->toDateString();

    $stock = StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $product->id,
        'piece_quantity' => 50,
        'unavailable_quantity' => 0,
        'reserved_quantity' => 0,
        'release_date' => $releaseDate,
    ]);

    $component = livewire(CreateReturnPurchaseInvoice::class)
        ->assertActionExists('create')
        ->assertActionExists('createAndClose')
        ->assertActionDoesNotExist('createAnother')
        ->fillForm([
            'supplier_id' => $supplier->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'product_packet_to_piece' => 10,
                    'packets_quantity' => 2,
                    'piece_quantity' => 0,
                    'packet_cost' => 100,
                    'release_date' => $releaseDate,
                ],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = ReturnPurchaseInvoice::latest()->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->status)->toBe(InvoiceStatus::DRAFT)
        ->and($invoice->officer_id)->toBe($this->user->id)
        ->and($stock->fresh()->unavailable_quantity)->toBe(0);

    $component->assertRedirect(ReturnPurchaseInvoiceResource::getUrl('edit', ['record' => $invoice]));
});

it('creates and closes a return purchase invoice via afterCreate and marks stock unavailable (T14)', function () {
    $supplier = Supplier::factory()->create();
    $product = Product::factory()->create(['packet_to_piece' => 10, 'packet_cost' => 100]);
    $releaseDate = now()->subDays(10)->toDateString();

    $stock = StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $product->id,
        'piece_quantity' => 50,
        'unavailable_quantity' => 0,
        'reserved_quantity' => 0,
        'release_date' => $releaseDate,
    ]);

    $component = livewire(CreateReturnPurchaseInvoice::class)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'product_packet_to_piece' => 10,
                    'packets_quantity' => 2,
                    'piece_quantity' => 5,
                    'packet_cost' => 100,
                    'release_date' => $releaseDate,
                ],
            ],
        ])
        ->callAction('createAndClose')
        ->assertHasNoFormErrors();

    $invoice = ReturnPurchaseInvoice::latest()->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->status)->toBe(InvoiceStatus::CLOSED)
        ->and((float) $invoice->total)->toBe(250.0)
        ->and($stock->fresh()->unavailable_quantity)->toBe(25);

    $component->assertRedirect(ReturnPurchaseInvoiceResource::getUrl('view', ['record' => $invoice]));
});

it('keeps return purchase invoice as draft and redirects to edit when createAndClose stock fails (T14)', function () {
    $supplier = Supplier::factory()->create();
    $product = Product::factory()->create(['packet_to_piece' => 10, 'packet_cost' => 100]);
    $releaseDate = now()->subDays(10)->toDateString();

    $stock = StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $product->id,
        'piece_quantity' => 20,
        'unavailable_quantity' => 0,
        'reserved_quantity' => 0,
        'release_date' => $releaseDate,
    ]);

    $component = livewire(CreateReturnPurchaseInvoice::class)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'product_packet_to_piece' => 10,
                    'packets_quantity' => 5,
                    'piece_quantity' => 0,
                    'packet_cost' => 100,
                    'release_date' => $releaseDate,
                ],
            ],
        ])
        ->callAction('createAndClose')
        ->assertHasNoFormErrors();

    $invoice = ReturnPurchaseInvoice::latest()->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->status)->toBe(InvoiceStatus::DRAFT)
        ->and($stock->fresh()->unavailable_quantity)->toBe(0);

    $component->assertRedirect(ReturnPurchaseInvoiceResource::getUrl('edit', ['record' => $invoice]));
});

it('syncs edited draft total even when closing fails due to insufficient stock (Bug M2 / T14)', function () {
    $product = Product::factory()->create(['packet_to_piece' => 10, 'packet_cost' => 100]);
    $releaseDate = now()->subDays(5)->toDateString();

    $stock = StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $product->id,
        'piece_quantity' => 30,
        'unavailable_quantity' => 0,
        'reserved_quantity' => 0,
        'release_date' => $releaseDate,
    ]);

    $invoice = ReturnPurchaseInvoice::factory()->create([
        'status' => InvoiceStatus::DRAFT,
        'total' => 200,
    ]);

    $item = ReturnPurchaseInvoiceItem::create([
        'return_purchase_invoice_id' => $invoice->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_cost' => 100,
        'release_date' => $releaseDate,
    ]);

    livewire(EditReturnPurchaseInvoice::class, ['record' => $invoice->getRouteKey()])
        ->fillForm([
            'items' => [
                "record-{$item->id}" => [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'product_packet_to_piece' => 10,
                    'packets_quantity' => 5,
                    'piece_quantity' => 0,
                    'packet_cost' => 100,
                    'release_date' => $releaseDate,
                ],
            ],
        ])
        ->callAction('saveAndClose')
        ->assertNoRedirect();

    $invoice->refresh();
    $item->refresh();

    expect($invoice->status)->toBe(InvoiceStatus::DRAFT)
        ->and((float) $invoice->total)->toBe(500.0)
        ->and((float) $item->total)->toBe(500.0)
        ->and($stock->fresh()->unavailable_quantity)->toBe(0);
});

it('excludes out-of-stock products even when searching by name and includes inactive stocked products (Bug Q3 / T13)', function () {
    $brand = Brand::factory()->create(['name' => 'Dr. Oetker', 'is_active' => false]);

    $stockedInactive = Product::factory()->create([
        'name' => 'Alpha Stocked Item',
        'brand_id' => $brand->id,
        'is_active' => false,
        'packet_to_piece' => 10,
        'packet_cost' => 80,
    ]);

    $unavailableProduct = Product::factory()->create([
        'name' => 'Alpha Unavailable Item',
        'brand_id' => $brand->id,
        'is_active' => true,
        'packet_to_piece' => 10,
        'packet_cost' => 80,
    ]);

    StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $stockedInactive->id,
        'piece_quantity' => 25,
        'unavailable_quantity' => 5,
        'reserved_quantity' => 0,
        'release_date' => now()->subDays(12)->toDateString(),
    ]);

    StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $unavailableProduct->id,
        'piece_quantity' => 10,
        'unavailable_quantity' => 10,
        'reserved_quantity' => 0,
        'release_date' => now()->subDays(8)->toDateString(),
    ]);

    $component = livewire(CreateReturnPurchaseInvoice::class);
    $select = $component->instance()->form->getComponent('data.product_id');
    $results = $select->getSearchResults('Alpha');

    expect($results)->toHaveKey($stockedInactive->id)
        ->and($results)->not->toHaveKey($unavailableProduct->id);
});

it('bulk imports stocked products across multiple batches, skips duplicates, and preserves record keys on edit (T13)', function () {
    $brand = Brand::factory()->create(['name' => 'Brand.One', 'is_active' => false]);
    $productA = Product::factory()->create([
        'name' => 'Product A',
        'brand_id' => $brand->id,
        'is_active' => false,
        'packet_to_piece' => 10,
        'packet_cost' => 100,
    ]);
    $productB = Product::factory()->create([
        'name' => 'Product B',
        'brand_id' => $brand->id,
        'is_active' => true,
        'packet_to_piece' => 6,
        'packet_cost' => 60,
    ]);

    $batch1 = now()->subDays(20)->toDateString();
    $batch2 = now()->subDays(10)->toDateString();
    $batchB = now()->subDays(5)->toDateString();

    StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $productA->id,
        'piece_quantity' => 25,
        'unavailable_quantity' => 0,
        'reserved_quantity' => 0,
        'release_date' => $batch1,
    ]);
    StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $productA->id,
        'piece_quantity' => 12,
        'unavailable_quantity' => 2,
        'reserved_quantity' => 0,
        'release_date' => $batch2,
    ]);
    StockItem::create([
        'warehouse_id' => $this->warehouse->id,
        'product_id' => $productB->id,
        'piece_quantity' => 8,
        'unavailable_quantity' => 0,
        'reserved_quantity' => 0,
        'release_date' => $batchB,
    ]);

    $invoice = ReturnPurchaseInvoice::factory()->create(['status' => InvoiceStatus::DRAFT]);
    $existingItem = ReturnPurchaseInvoiceItem::create([
        'return_purchase_invoice_id' => $invoice->id,
        'product_id' => $productA->id,
        'packets_quantity' => 1,
        'piece_quantity' => 0,
        'packet_cost' => 100,
        'release_date' => $batch1,
    ]);

    $component = livewire(EditReturnPurchaseInvoice::class, ['record' => $invoice->getRouteKey()])
        ->callFormComponentAction('select_stock_productsAction', 'select_stock_products', [
            "brand_{$brand->id}" => [$productA->id, $productB->id],
        ]);

    $items = $component->get('data.items');

    expect($items)->toHaveKey("record-{$existingItem->id}")
        ->and($items["record-{$existingItem->id}"]['packets_quantity'])->toBe(1)
        ->and($items)->toHaveCount(3);

    $addedBatches = collect($items)
        ->map(fn (array $row) => $row['product_id'] . '_' . substr((string) $row['release_date'], 0, 10))
        ->values()
        ->all();

    expect($addedBatches)->toEqualCanonicalizing([
        "{$productA->id}_{$batch1}",
        "{$productA->id}_{$batch2}",
        "{$productB->id}_{$batchB}",
    ]);

    $batch2Row = collect($items)->first(
        fn (array $row) => (int) $row['product_id'] === $productA->id && substr((string) $row['release_date'], 0, 10) === $batch2
    );
    $batchBRow = collect($items)->first(
        fn (array $row) => (int) $row['product_id'] === $productB->id && substr((string) $row['release_date'], 0, 10) === $batchB
    );

    expect($batch2Row['packets_quantity'])->toBe(1)
        ->and($batch2Row['piece_quantity'])->toBe(0)
        ->and($batchBRow['packets_quantity'])->toBe(1)
        ->and($batchBRow['piece_quantity'])->toBe(2);
});
