<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\ReceiptNoteType;
use App\Enums\ReturnOrderStatus;
use App\Filament\Exports\CancelOrderItemsExporter;
use App\Filament\Exports\ReceiptNoteItemsExporter;
use App\Filament\Exports\ReturnOrderItemsExporter;
use App\Filament\Resources\Reports\ProductsReportResource\Pages\ViewProductsReport;
use App\Filament\Resources\Reports\ProductsReportResource\RelationManagers\CancelOrderItemsRelationManager;
use App\Filament\Resources\Reports\ProductsReportResource\RelationManagers\OrderItemsRelationManager;
use App\Filament\Resources\Reports\ProductsReportResource\RelationManagers\ReceiptNoteItemsRelationManager;
use App\Filament\Resources\Reports\ProductsReportResource\RelationManagers\ReturnOrderItemsRelationManager;
use App\Filament\Resources\Reports\ProductsReportResource\RelationManagers\ReturnPurchaseItemsRelationManager;
use App\Models\CancelledOrderItem;
use App\Models\Customer;
use App\Models\IssueNote;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\ReceiptNote;
use App\Models\ReceiptNoteItem;
use App\Models\ReturnOrderItem;
use App\Models\ReturnPurchaseInvoice;
use App\Models\ReturnPurchaseInvoiceItem;
use App\Models\Supplier;
use App\Models\User;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $permissions = [
        'view_product_report_product',
        'view_profits_product',
        'view_report_orders_customer',
        'view_supplier',
    ];

    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $user = User::factory()->create();
    $user->givePermissionTo($permissions);
    $this->actingAs($user);
});

it('shows customer name in sales, return, and cancel product movements including soft-deleted customers', function () {
    $product = Product::factory()->create(['packet_to_piece' => 10]);
    $customer = Customer::factory()->create(['name' => 'أحمد محمود']);
    $deletedCustomer = Customer::factory()->create(['name' => 'عميل محذوف']);

    $order = Order::factory()->create(['customer_id' => $customer->id, 'status' => OrderStatus::DELIVERED]);
    $deletedOrder = Order::factory()->create(['customer_id' => $deletedCustomer->id, 'status' => OrderStatus::DELIVERED]);
    $deletedCustomer->delete();

    OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id]);
    OrderItem::factory()->create(['order_id' => $deletedOrder->id, 'product_id' => $product->id]);
    ReturnOrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'status' => ReturnOrderStatus::PENDING]);
    CancelledOrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id]);

    livewire(OrderItemsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProductsReport::class])
        ->assertSuccessful()
        ->assertTableColumnExists('order.customer.name')
        ->assertSee('أحمد محمود');

    livewire(ReturnOrderItemsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProductsReport::class])
        ->assertSuccessful()
        ->assertTableColumnExists('order.customer.name')
        ->assertSee('أحمد محمود');

    livewire(CancelOrderItemsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProductsReport::class])
        ->assertSuccessful()
        ->assertTableColumnExists('order.customer.name')
        ->assertSee('أحمد محمود');
});

it('shows supplier name in purchase and purchase-return movements and sorts safely with duplicate receipt_note_id', function () {
    $product = Product::factory()->create(['packet_to_piece' => 10]);
    $supplierA = Supplier::factory()->create(['name' => 'شركة النور']);
    $supplierB = Supplier::factory()->create(['name' => 'شركة الأمل']);

    $receiptNote = ReceiptNote::factory()->create([
        'note_type' => ReceiptNoteType::PURCHASES,
        'status' => InvoiceStatus::CLOSED,
    ]);

    // Intentionally attach two purchase invoices to verify LIMIT 1 prevents subquery cardinality errors
    PurchaseInvoice::factory()->create([
        'receipt_note_id' => $receiptNote->id,
        'supplier_id' => $supplierA->id,
        'status' => InvoiceStatus::CLOSED,
    ]);
    PurchaseInvoice::factory()->create([
        'receipt_note_id' => $receiptNote->id,
        'supplier_id' => $supplierB->id,
        'status' => InvoiceStatus::CLOSED,
    ]);

    ReceiptNoteItem::create([
        'product_id' => $product->id,
        'packets_quantity' => 5,
        'piece_quantity' => 0,
        'packet_cost' => 100,
        'receipt_note_id' => $receiptNote->id,
        'release_dates' => [['release_date' => '2026-01-01', 'piece_quantity' => 50]],
        'reference_state' => ['product' => ['packet_to_piece' => 10]],
        'total' => 500,
    ]);

    $issueNote = IssueNote::factory()->create(['status' => InvoiceStatus::CLOSED]);
    $returnPurchase = ReturnPurchaseInvoice::factory()->create([
        'supplier_id' => $supplierA->id,
        'issue_note_id' => $issueNote->id,
        'status' => InvoiceStatus::CLOSED,
    ]);
    ReturnPurchaseInvoiceItem::factory()->create([
        'return_purchase_invoice_id' => $returnPurchase->id,
        'product_id' => $product->id,
    ]);

    livewire(ReceiptNoteItemsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProductsReport::class])
        ->assertSuccessful()
        ->assertTableColumnExists('receiptNote.purchaseInvoice.supplier.name')
        ->sortTable('receiptNote.purchaseInvoice.supplier.name', 'asc')
        ->assertSuccessful();

    livewire(ReturnPurchaseItemsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProductsReport::class])
        ->assertSuccessful()
        ->assertTableColumnExists('returnPurchaseInvoice.supplier.name')
        ->assertSee('شركة النور');
});

it('exports customer and supplier names in movement exporters', function () {
    $returnColumns = collect(ReturnOrderItemsExporter::getColumns())->map->getName()->all();
    $cancelColumns = collect(CancelOrderItemsExporter::getColumns())->map->getName()->all();
    $receiptColumns = collect(ReceiptNoteItemsExporter::getColumns())->map->getName()->all();

    expect($returnColumns)->toContain('order.customer.name')
        ->and($cancelColumns)->toContain('order.customer.name')
        ->and($receiptColumns)->toContain('receiptNote.purchaseInvoice.supplier.name');
});
