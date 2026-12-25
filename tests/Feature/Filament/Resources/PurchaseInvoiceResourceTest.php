<?php

use App\Enums\InvoiceStatus;
use App\Filament\Exports\PurchaseInvoiceExporter;
use App\Filament\Resources\PurchaseInvoiceResource;
use App\Filament\Resources\PurchaseInvoiceResource\Pages\CreatePurchaseInvoice;
use App\Filament\Resources\PurchaseInvoiceResource\Pages\EditPurchaseInvoice;
use App\Filament\Resources\PurchaseInvoiceResource\Pages\ListPurchaseInvoices;
use App\Filament\Resources\PurchaseInvoiceResource\Pages\ViewPurchaseInvoice;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Tables\Actions\DeleteBulkAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Storage::fake('public');

    $permissions = [
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
        'delete_purchase::invoice',
        'delete_any_purchase::invoice',
    ];

    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $user = User::factory()->create();
    $user->givePermissionTo($permissions);
    $this->actingAs($user);
});

it('can render the index page', function () {
    livewire(ListPurchaseInvoices::class)
        ->assertSuccessful();
});

it('can render the create page', function () {
    livewire(CreatePurchaseInvoice::class)
        ->assertSuccessful();
});

it('can render the edit page', function () {
    $record = PurchaseInvoice::factory()->create(
        [
            'status' => InvoiceStatus::DRAFT,
        ]
    );

    livewire(EditPurchaseInvoice::class, ['record' => $record->getRouteKey()])
        ->assertStatus(200);
});

it('can render the view page', function () {
    $record = PurchaseInvoice::factory()->create();

    livewire(ViewPurchaseInvoice::class, ['record' => $record->getRouteKey()])
        ->assertSuccessful();
});

it('has column', function (string $column) {
    livewire(ListPurchaseInvoices::class)
        ->assertTableColumnExists($column);
})->with([
            'id',
            'total',
            'status',
            'officer.name',
            'created_at',
            'updated_at'
        ]);

it('can render column', function (string $column) {
    livewire(ListPurchaseInvoices::class)
        ->assertCanRenderTableColumn($column);
})->with([
            'id',
            'total',
            'status',
            'officer.name',
            'created_at',
            'updated_at'
        ]);

it('can sort column', function (string $column) {
    $records = PurchaseInvoice::factory(5)->create();
    livewire(ListPurchaseInvoices::class)
        ->sortTable($column)
        ->assertCanSeeTableRecords($records->sortBy($column), inOrder: true)
        ->sortTable($column, 'desc')
        ->assertCanSeeTableRecords($records->sortByDesc($column), inOrder: true);
})->with([
            'id',
            'total',
            'created_at',
            'updated_at'
        ]);

it('can search column', function (string $column) {
    $records = PurchaseInvoice::factory(5)->create();

    $value = $records->first()->{$column};

    livewire(ListPurchaseInvoices::class)
        ->searchTable($value)
        ->assertCanSeeTableRecords($records->where($column, $value))
        ->assertCanNotSeeTableRecords($records->where($column, '!=', $value));
})->with(['id']);

it('can create a record', function () {
    $supplier = Supplier::factory()->create();
    $record = PurchaseInvoice::factory()->make(
        [
            'status' => InvoiceStatus::DRAFT,
            'supplier_id' => $supplier->id,
        ]
    );
    $product = Product::factory()->create();

    $items = [
        [
            'product_id' => $product->id,
            'product_name' => $product->name,
            'packets_quantity' => 5,
            'piece_quantity' => 0,
            'packet_cost' => 100,
            'total' => 500,
        ]
    ];

    $total = array_sum(array_column($items, 'total'));

    livewire(CreatePurchaseInvoice::class)
        ->set('data.items', null)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'status' => $record->status,
            'items' => $items,
        ])
        ->assertActionExists('create')
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas(PurchaseInvoice::class, [
        'supplier_id' => $supplier->id,
        'total' => $total,
        'status' => $record->status,
    ]);

    $invoice = PurchaseInvoice::latest()->first();
    $this->assertDatabaseHas('purchase_invoice_items', [
        'purchase_invoice_id' => $invoice->id,
        'product_id' => $product->id,
        'packets_quantity' => 5,
        'piece_quantity' => 0,
        'packet_cost' => 100,
    ]);
});

it('can update a record', function () {
    $record = PurchaseInvoice::factory()->create([
        'status' => InvoiceStatus::DRAFT,
    ]);

    $product1 = Product::factory()->create();
    $product2 = Product::factory()->create();

    $items = [
        [
            'product_id' => $product1->id,
            'product_name' => $product1->name,
            'packets_quantity' => 5,
            'piece_quantity' => 0,
            'packet_cost' => 100,
            'total' => 500,
        ],
        [
            'product_id' => $product2->id,
            'product_name' => $product2->name,
            'packets_quantity' => 3,
            'piece_quantity' => 0,
            'packet_cost' => 200,
            'total' => 600,
        ]
    ];

    $total = array_sum(array_column($items, 'total'));

    livewire(EditPurchaseInvoice::class, ['record' => $record->getRouteKey()])
        ->fillForm([
            'total' => $total,
            'status' => $record->status,
            'items' => $items,
        ])
        ->assertActionExists('save')
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas(PurchaseInvoice::class, [
        'id' => $record->id,
        'total' => $total,
        'status' => $record->status,
    ]);

    foreach ($items as $item) {
        $this->assertDatabaseHas('purchase_invoice_items', [
            'purchase_invoice_id' => $record->id,
            'product_id' => $item['product_id'],
            'packets_quantity' => $item['packets_quantity'],
            'packet_cost' => $item['packet_cost'],
        ]);
    }
});

it('can delete a record', function () {
    $record = PurchaseInvoice::factory()->create(
        [
            'status' => InvoiceStatus::DRAFT,
        ]
    );

    livewire(EditPurchaseInvoice::class, ['record' => $record->getRouteKey()])
        ->assertActionExists('delete')
        ->callAction(DeleteAction::class);

    $this->assertModelMissing($record);
});

it('cannot delete a record if status is closed', function () {
    $record = PurchaseInvoice::factory()->create([
        'status' => InvoiceStatus::CLOSED,
    ]);

    livewire(ListPurchaseInvoices::class, ['record' => $record->getRouteKey()])
        ->assertActionDoesNotExist('delete');

    $this->assertModelExists($record);
});

it('cannot edit a record if status is closed', function () {
    $record = PurchaseInvoice::factory()->create([
        'status' => InvoiceStatus::CLOSED,
    ]);

    livewire(EditPurchaseInvoice::class, ['record' => $record->getRouteKey()])
        ->assertStatus(403);
});

it('has export action', function () {
    livewire(ListPurchaseInvoices::class)
        ->assertTableActionExists('export');
});


it('correctly calculates totals', function () {
    $supplier = Supplier::factory()->create();
    $product1 = Product::factory()->create();
    $product2 = Product::factory()->create();

    $items = [
        [
            'product_id' => $product1->id,
            'product_name' => $product1->name,
            'packets_quantity' => 5,
            'piece_quantity' => 0,
            'packet_cost' => 100,
            'total' => 500,
        ],
        [
            'product_id' => $product2->id,
            'product_name' => $product2->name,
            'packets_quantity' => 3,
            'piece_quantity' => 0,
            'packet_cost' => 200,
            'total' => 600,
        ]
    ];

    livewire(CreatePurchaseInvoice::class)
        ->set('data.items', null)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'items' => $items,
            'status' => InvoiceStatus::DRAFT,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = PurchaseInvoice::latest()->first();
    $this->assertEquals(1100, $invoice->total); // 500 + 600
});

it('calculates total packets accessors and formats print template safely (T11)', function () {
    $product = Product::factory()->create(['packet_to_piece' => 10]);
    $invoice = PurchaseInvoice::factory()->create(['status' => InvoiceStatus::DRAFT]);

    PurchaseInvoiceItem::create([
        'purchase_invoice_id' => $invoice->id,
        'product_id' => $product->id,
        'packets_quantity' => 3,
        'piece_quantity' => 5,
        'packet_cost' => 100,
    ]);

    PurchaseInvoiceItem::create([
        'purchase_invoice_id' => $invoice->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_cost' => 100,
    ]);

    $invoice->load('items.product');

    expect($invoice->total_packets)->toBe(5)
        ->and($invoice->total_pieces)->toBe(5)
        ->and($invoice->total_equivalent_packets)->toBe(5.5)
        ->and($invoice->formatted_total_packets)->toBe('5 عبوة و 5 قطعة');

    auth()->logout();
    $template = $invoice->printTemplate();

    expect($template->getInfos())->toMatchArray([
        'المسؤول' => '-',
        'إجمالي العبوات' => '5 عبوة و 5 قطعة',
    ]);
});

it('formats total packets without loose pieces when piece quantity is zero (T11)', function () {
    $product = Product::factory()->create(['packet_to_piece' => 12]);
    $invoice = PurchaseInvoice::factory()->create(['status' => InvoiceStatus::DRAFT]);

    PurchaseInvoiceItem::create([
        'purchase_invoice_id' => $invoice->id,
        'product_id' => $product->id,
        'packets_quantity' => 4,
        'piece_quantity' => 0,
        'packet_cost' => 50,
    ]);

    expect($invoice->fresh()->formatted_total_packets)->toBe('4 عبوة');
});

it('renders and sorts total packets column on index and displays formatted count in infolist (T11)', function () {
    $user = User::factory()->create();
    foreach ([
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
        'delete_purchase::invoice',
    ] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
    $user->givePermissionTo([
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
        'delete_purchase::invoice',
    ]);
    $this->actingAs($user);

    $product = Product::factory()->create(['packet_to_piece' => 10]);
    $small = PurchaseInvoice::factory()->create(['status' => InvoiceStatus::DRAFT]);
    $large = PurchaseInvoice::factory()->create(['status' => InvoiceStatus::DRAFT]);

    PurchaseInvoiceItem::create([
        'purchase_invoice_id' => $small->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 3,
        'packet_cost' => 50,
    ]);

    PurchaseInvoiceItem::create([
        'purchase_invoice_id' => $large->id,
        'product_id' => $product->id,
        'packets_quantity' => 8,
        'piece_quantity' => 0,
        'packet_cost' => 50,
    ]);

    livewire(ListPurchaseInvoices::class)
        ->assertTableColumnExists('items_sum_packets_quantity')
        ->assertCanRenderTableColumn('items_sum_packets_quantity')
        ->sortTable('items_sum_packets_quantity')
        ->assertCanSeeTableRecords([$small, $large], inOrder: true)
        ->sortTable('items_sum_packets_quantity', 'desc')
        ->assertCanSeeTableRecords([$large, $small], inOrder: true);

    livewire(ViewPurchaseInvoice::class, ['record' => $small->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('2 عبوة و 3 قطعة');

    $exporterColumnNames = collect(PurchaseInvoiceExporter::getColumns())
        ->map(fn ($column) => $column->getName())
        ->all();

    expect($exporterColumnNames)->toContain('items_sum_packets_quantity', 'items_sum_piece_quantity');
});

it('preserves explicit total when creating purchase invoice without items attribute and handles null product', function () {
    $invoice = PurchaseInvoice::factory()->create([
        'total' => 321.50,
        'status' => InvoiceStatus::DRAFT,
    ]);

    expect((float) $invoice->total)->toBe(321.50);

    $supplier = Supplier::factory()->create();
    $officer = User::factory()->create();

    $withInvalidItem = PurchaseInvoice::create([
        'supplier_id' => $supplier->id,
        'officer_id' => $officer->id,
        'status' => InvoiceStatus::DRAFT,
        'items' => [
            ['product_id' => 999999, 'packets_quantity' => 2, 'piece_quantity' => 0, 'packet_cost' => 50],
        ],
    ]);

    expect((float) $withInvalidItem->total)->toBe(0.0);
});

it('exposes draft and close header actions without createAnother and supports empty draft creation (T12)', function () {
    $user = User::factory()->create();
    foreach ([
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
        'delete_purchase::invoice',
    ] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
    $user->givePermissionTo([
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
        'delete_purchase::invoice',
    ]);
    $this->actingAs($user);

    $supplier = Supplier::factory()->create();

    $component = livewire(CreatePurchaseInvoice::class)
        ->assertActionExists('create')
        ->assertActionExists('createAndClose')
        ->assertActionDoesNotExist('createAnother')
        ->fillForm([
            'supplier_id' => $supplier->id,
            'items' => [],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = PurchaseInvoice::latest()->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->status)->toBe(InvoiceStatus::DRAFT)
        ->and((float) $invoice->total)->toBe(0.0)
        ->and($invoice->officer_id)->toBe($user->id);

    $component->assertRedirect(PurchaseInvoiceResource::getUrl('edit', ['record' => $invoice]));
});

it('blocks createAndClose confirmation modal when items are empty or zero quantity (T12)', function () {
    $user = User::factory()->create();
    foreach ([
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
    ] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
    $user->givePermissionTo([
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
    ]);
    $this->actingAs($user);

    $supplier = Supplier::factory()->create();
    $product = Product::factory()->create(['packet_to_piece' => 10]);

    livewire(CreatePurchaseInvoice::class)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'items' => [],
        ])
        ->mountAction('createAndClose')
        ->assertActionNotMounted('createAndClose');

    livewire(CreatePurchaseInvoice::class)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'packets_quantity' => 0,
                    'piece_quantity' => 0,
                    'packet_cost' => 100,
                ],
            ],
        ])
        ->mountAction('createAndClose')
        ->assertActionNotMounted('createAndClose');

    expect(PurchaseInvoice::count())->toBe(0);
});

it('closes purchase invoice via createAndClose and unmounts modal on validation error (T12)', function () {
    $user = User::factory()->create();
    foreach ([
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
    ] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
    $user->givePermissionTo([
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
    ]);
    $this->actingAs($user);

    $supplier = Supplier::factory()->create();
    $product = Product::factory()->create(['packet_to_piece' => 10]);
    $items = [
        [
            'product_id' => $product->id,
            'product_name' => $product->name,
            'packets_quantity' => 2,
            'piece_quantity' => 5,
            'packet_cost' => 100,
        ],
    ];

    livewire(CreatePurchaseInvoice::class)
        ->fillForm([
            'supplier_id' => null,
            'items' => $items,
        ])
        ->callAction('createAndClose')
        ->assertHasFormErrors(['supplier_id'])
        ->assertActionNotMounted('createAndClose');

    $component = livewire(CreatePurchaseInvoice::class)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'items' => $items,
        ])
        ->callAction('createAndClose')
        ->assertHasNoFormErrors();

    $invoice = PurchaseInvoice::latest()->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->status)->toBe(InvoiceStatus::CLOSED)
        ->and((float) $invoice->total)->toBe(250.0);

    $component->assertRedirect(PurchaseInvoiceResource::getUrl('view', ['record' => $invoice]));
});

it('keeps draft on edit save even with past dates and closes via saveAndClose (T12)', function () {
    $user = User::factory()->create();
    foreach ([
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
        'delete_purchase::invoice',
    ] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
    $user->givePermissionTo([
        'view_any_purchase::invoice',
        'view_purchase::invoice',
        'create_purchase::invoice',
        'update_purchase::invoice',
        'delete_purchase::invoice',
    ]);
    $this->actingAs($user);

    $product = Product::factory()->create(['packet_to_piece' => 10]);
    $invoice = PurchaseInvoice::factory()->create([
        'status' => InvoiceStatus::DRAFT,
        'execution_date' => now()->subDays(5)->toDateString(),
        'payment_date' => now()->subDays(3)->toDateString(),
    ]);

    PurchaseInvoiceItem::create([
        'purchase_invoice_id' => $invoice->id,
        'product_id' => $product->id,
        'packets_quantity' => 3,
        'piece_quantity' => 0,
        'packet_cost' => 100,
    ]);

    livewire(EditPurchaseInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertActionExists('save')
        ->assertActionExists('saveAndClose')
        ->fillForm([
            'status' => InvoiceStatus::CLOSED->value,
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNoRedirect();

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::DRAFT);

    livewire(EditPurchaseInvoice::class, ['record' => $invoice->getRouteKey()])
        ->callAction('saveAndClose')
        ->assertHasNoFormErrors()
        ->assertRedirect(PurchaseInvoiceResource::getUrl('view', ['record' => $invoice]));

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::CLOSED);
});
