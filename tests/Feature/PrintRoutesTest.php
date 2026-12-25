<?php

use App\Enums\PrintableModel;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\DriverTask;
use App\Models\IssueNote;
use App\Models\Order;
use App\Models\PurchaseInvoice;
use App\Models\ReceiptNote;
use App\Models\ReturnPurchaseInvoice;
use App\Models\StockCounting;
use App\Models\User;
use App\Models\Waste;
use Filament\Actions\Action;
use Spatie\Permission\Models\Permission;

function grantWebPermission(User $user, string $permission): void
{
    $model = Permission::firstOrCreate([
        'name' => $permission,
        'guard_name' => 'web',
    ]);

    $user->givePermissionTo($model);
}

function createPrintableRecord(PrintableModel $type)
{
    return match ($type) {
        PrintableModel::ORDER => Order::factory()->create(),
        PrintableModel::ISSUE_NOTE => IssueNote::factory()->create(),
        PrintableModel::PURCHASE_INVOICE => PurchaseInvoice::factory()->create(),
        PrintableModel::RECEIPT_NOTE => ReceiptNote::factory()->create(),
        PrintableModel::RETURN_PURCHASE_INVOICE => ReturnPurchaseInvoice::factory()->create(),
        PrintableModel::STOCK_COUNTING => StockCounting::factory()->create(),
        PrintableModel::WASTE => Waste::factory()->create(),
    };
}

function viewPermissionFor(PrintableModel $type): string
{
    return match ($type) {
        PrintableModel::ORDER => 'view_order',
        PrintableModel::ISSUE_NOTE => 'view_issue::note',
        PrintableModel::PURCHASE_INVOICE => 'view_purchase::invoice',
        PrintableModel::RECEIPT_NOTE => 'view_receipt::note',
        PrintableModel::RETURN_PURCHASE_INVOICE => 'view_return::purchase::invoice',
        PrintableModel::STOCK_COUNTING => 'view_stock::counting',
        PrintableModel::WASTE => 'view_waste',
    };
}

test('guests and storefront customers cannot access print routes', function () {
    $order = Order::factory()->create();

    $this->get(route('print', ['type' => PrintableModel::ORDER->value, 'id' => $order->id]))
        ->assertRedirect();

    $this->get(route('print.pdf', ['type' => PrintableModel::ORDER->value, 'id' => $order->id]))
        ->assertRedirect();

    $customer = Customer::factory()->create();

    $this->actingAs($customer, 'customer')
        ->get(route('print', ['type' => PrintableModel::ORDER->value, 'id' => $order->id]))
        ->assertRedirect();

    $this->actingAs($customer, 'customer')
        ->get(route('print.pdf', ['type' => PrintableModel::ORDER->value, 'id' => $order->id]))
        ->assertRedirect();
});

test('unknown slug, FQCN, and non-numeric id return 404', function () {
    $admin = User::factory()->create();
    grantWebPermission($admin, 'view_order');
    $order = Order::factory()->create();

    $this->actingAs($admin)
        ->get('/print/unknown-type/' . $order->id)
        ->assertNotFound();

    $this->actingAs($admin)
        ->get('/print/App%5CModels%5COrder/' . $order->id)
        ->assertNotFound();

    expect(fn () => $this->actingAs($admin)->get('/print/App\\Models\\Order/' . $order->id))
        ->toThrow(\Symfony\Component\HttpFoundation\Exception\BadRequestException::class);

    $this->actingAs($admin)
        ->get('/print/order/not-a-number')
        ->assertNotFound();

    $this->actingAs($admin)
        ->get('/print-pdf/unknown-type/' . $order->id)
        ->assertNotFound();
});

test('non-order printable models return 404 on print-pdf route', function (PrintableModel $type) {
    $admin = User::factory()->create();
    grantWebPermission($admin, viewPermissionFor($type));
    $record = createPrintableRecord($type);

    $this->actingAs($admin)
        ->get(route('print.pdf', ['type' => $type->value, 'id' => $record->id]))
        ->assertNotFound();
})->with([
    'issue-note' => PrintableModel::ISSUE_NOTE,
    'purchase-invoice' => PrintableModel::PURCHASE_INVOICE,
    'receipt-note' => PrintableModel::RECEIPT_NOTE,
    'return-purchase-invoice' => PrintableModel::RETURN_PURCHASE_INVOICE,
    'stock-counting' => PrintableModel::STOCK_COUNTING,
    'waste' => PrintableModel::WASTE,
]);

test('admin authorization is enforced for all 7 printable models', function (PrintableModel $type) {
    $record = createPrintableRecord($type);

    $unauthorizedAdmin = User::factory()->create();
    $this->actingAs($unauthorizedAdmin)
        ->get(route('print', ['type' => $type->value, 'id' => $record->id]))
        ->assertForbidden();

    if ($type->supportsPdf()) {
        $this->actingAs($unauthorizedAdmin)
            ->get(route('print.pdf', ['type' => $type->value, 'id' => $record->id]))
            ->assertForbidden();
    }

    $authorizedAdmin = User::factory()->create();
    grantWebPermission($authorizedAdmin, viewPermissionFor($type));

    $this->actingAs($authorizedAdmin)
        ->get(route('print', ['type' => $type->value, 'id' => $record->id]))
        ->assertOk();

    if ($type->supportsPdf()) {
        $this->actingAs($authorizedAdmin)
            ->get(route('print.pdf', ['type' => $type->value, 'id' => $record->id]))
            ->assertOk();
    }
})->with(PrintableModel::cases());

test('assigned driver can print and print-pdf their order while unassigned driver gets 403', function () {
    $assignedDriver = Driver::factory()->create();
    $unassignedDriver = Driver::factory()->create();
    $order = Order::factory()->create();

    DriverTask::factory()->create([
        'order_id' => $order->id,
        'driver_id' => $assignedDriver->id,
    ]);

    $this->actingAs($assignedDriver)
        ->get(route('print', ['type' => PrintableModel::ORDER->value, 'id' => $order->id]))
        ->assertOk();

    $this->actingAs($assignedDriver)
        ->get(route('print.pdf', ['type' => PrintableModel::ORDER->value, 'id' => $order->id]))
        ->assertOk();

    $this->actingAs($unassignedDriver)
        ->get(route('print', ['type' => PrintableModel::ORDER->value, 'id' => $order->id]))
        ->assertForbidden();

    $this->actingAs($unassignedDriver)
        ->get(route('print.pdf', ['type' => PrintableModel::ORDER->value, 'id' => $order->id]))
        ->assertForbidden();
});

test('driver is blocked from all 6 non-order printable documents', function (PrintableModel $type) {
    $driver = Driver::factory()->create();
    $record = createPrintableRecord($type);

    $this->actingAs($driver)
        ->get(route('print', ['type' => $type->value, 'id' => $record->id]))
        ->assertForbidden();
})->with([
    'issue-note' => PrintableModel::ISSUE_NOTE,
    'purchase-invoice' => PrintableModel::PURCHASE_INVOICE,
    'receipt-note' => PrintableModel::RECEIPT_NOTE,
    'return-purchase-invoice' => PrintableModel::RETURN_PURCHASE_INVOICE,
    'stock-counting' => PrintableModel::STOCK_COUNTING,
    'waste' => PrintableModel::WASTE,
]);

test('print helpers generate slug-based urls without backslashes', function () {
    $order = Order::factory()->create();

    $printUrl = printAction(Action::make('print'))->record($order)->getUrl();
    $pdfUrl = printPdfAction(Action::make('printPdf'))->record($order)->getUrl();

    expect($printUrl)->toBe(route('print', ['type' => 'order', 'id' => $order->id]));
    expect($pdfUrl)->toBe(route('print.pdf', ['type' => 'order', 'id' => $order->id]));
    expect($printUrl)->not->toContain('\\')->not->toContain('%5C')->not->toContain('%5c');
    expect($pdfUrl)->not->toContain('\\')->not->toContain('%5C')->not->toContain('%5c');

    expect(PrintableModel::fromModel($order))->toBe(PrintableModel::ORDER);
    expect(PrintableModel::tryFromClass(User::class))->toBeNull();
    expect(PrintableModel::tryFromClass(null))->toBeNull();
});
