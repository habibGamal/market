<?php

use App\Enums\PrintableModel;
use App\Models\Area;
use App\Models\Customer;
use App\Models\IssueNote;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\ReceiptNote;
use App\Models\ReturnOrderItem;
use App\Models\ReturnPurchaseInvoice;
use App\Models\StockCounting;
use App\Models\User;
use App\Models\Waste;

function createOrderWithProducts(array $productNames, array $orderAttributes = []): Order
{
    $order = Order::factory()->create($orderAttributes);
    $total = 0.0;

    foreach ($productNames as $name) {
        $product = Product::factory()->create([
            'name' => $name,
            'packet_to_piece' => 10,
            'packet_price' => 100,
            'piece_price' => 10,
            'packet_cost' => 80,
        ]);

        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'packets_quantity' => 1,
            'piece_quantity' => 0,
            'packet_price' => 100,
            'piece_price' => 10,
            'packet_cost' => 80,
        ]);

        $total += (float) $item->total;
    }

    if (! array_key_exists('total', $orderAttributes)) {
        $order->update(['total' => $total]);
    }

    return $order->fresh(['items.product', 'customer.area', 'returnItems']);
}

test('sorts printed items alphabetically on both 58mm and PDF templates (T5)', function () {
    $order = createOrderWithProducts(['شاي', 'آيس كريم', 'بسكويت', 'إندومي', 'أرز']);

    $expectedOrder = ['أرز', 'إندومي', 'آيس كريم', 'بسكويت', 'شاي'];

    $pdfTemplate = $order->printTemplatePdf();
    $pdfNames = array_map(fn (array $row) => $row[0], $pdfTemplate->getItems());
    expect($pdfNames)->toBe($expectedOrder);

    $receiptTemplate = $order->printTemplate();
    $receiptNames = array_map(
        fn (array $entry) => $entry['item'][0][0],
        $receiptTemplate->getItemsWithHeaders()
    );
    expect($receiptNames)->toBe($expectedOrder);
});

test('shows discount breakdown when discount is positive and hides it when zero (T4)', function () {
    // Discount only
    $discountOnlyOrder = createOrderWithProducts(['أرز'], [
        'total' => 1000,
        'discount' => 100,
    ]);

    $pdfDiscountOnly = $discountOnlyOrder->printTemplatePdf();
    expect($pdfDiscountOnly->hasDiscount())->toBeTrue();
    expect($pdfDiscountOnly->getSubtotal())->toBe(1000.0);
    expect($pdfDiscountOnly->getDiscount())->toBe(100.0);
    expect($pdfDiscountOnly->getTotal())->toBe(900.0);

    $pdfHtml = view($pdfDiscountOnly->getLayout(), ['template' => $pdfDiscountOnly])->render();
    expect($pdfHtml)
        ->toContain('الإجمالي قبل الخصم')
        ->toContain('1,000.00 جنيه')
        ->toContain('الخصم')
        ->toContain('-100.00 جنيه')
        ->toContain('الصافي')
        ->toContain('900 جنيه');

    $receiptDiscountOnly = $discountOnlyOrder->printTemplate();
    $receiptHtml = view($receiptDiscountOnly->getLayout(), ['template' => $receiptDiscountOnly])->render();
    expect($receiptHtml)
        ->toContain('الإجمالي قبل الخصم')
        ->toContain('1,000.00')
        ->toContain('الخصم')
        ->toContain('-100.00')
        ->toContain('الصافي')
        ->toContain('900');

    // Discount + returns (subtotal must reconcile with displayed net item rows)
    $product = Product::factory()->create([
        'name' => 'سكر',
        'packet_to_piece' => 10,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);
    $mixedOrder = Order::factory()->create([
        'total' => 1000,
        'discount' => 100,
    ]);
    OrderItem::factory()->create([
        'order_id' => $mixedOrder->id,
        'product_id' => $product->id,
        'packets_quantity' => 10,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);
    ReturnOrderItem::factory()->create([
        'order_id' => $mixedOrder->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    $mixedPdf = $mixedOrder->fresh(['items.product', 'customer.area', 'returnItems'])->printTemplatePdf();
    expect($mixedPdf->hasDiscount())->toBeTrue();
    expect($mixedPdf->getSubtotal())->toBe(800.0);
    expect($mixedPdf->getDiscount())->toBe(100.0);
    expect($mixedPdf->getTotal())->toBe(700.0);

    // Zero discount string ("0.00") must NOT trigger discount block
    $zeroDiscountOrder = createOrderWithProducts(['زيت'], [
        'total' => 500,
        'discount' => '0.00',
    ]);
    $zeroPdf = $zeroDiscountOrder->printTemplatePdf();
    expect($zeroPdf->hasDiscount())->toBeFalse();
    $zeroPdfHtml = view($zeroPdf->getLayout(), ['template' => $zeroPdf])->render();
    expect($zeroPdfHtml)
        ->toContain('المجموع الكلي')
        ->not->toContain('الإجمالي قبل الخصم')
        ->not->toContain('الخصم:');

    $zeroReceipt = $zeroDiscountOrder->printTemplate();
    $zeroReceiptHtml = view($zeroReceipt->getLayout(), ['template' => $zeroReceipt])->render();
    expect($zeroReceiptHtml)
        ->toContain('المجموع الكلي')
        ->not->toContain('الإجمالي قبل الخصم')
        ->not->toContain('الخصم:');
});

test('applies float-safe ceiling rounding only on opt-in order templates and handles zero total (T6 / M6)', function () {
    $noiseTemplate = printTemplate()
        ->title('اختبار')
        ->total(50.00000000000001)
        ->roundTotalUp()
        ->currency('جنيه')
        ->itemHeaders(['المنتج'])
        ->items([]);

    // validate() must not throw when items is an empty array
    $noiseTemplate->validate();

    expect($noiseTemplate->getRoundedTotal())->toBe(50.0);
    expect($noiseTemplate->getFormattedTotal())->toBe('50 جنيه');

    $noisePdfHtml = view('print_template', ['template' => $noiseTemplate])->render();
    expect($noisePdfHtml)->toContain('50 جنيه')->not->toContain('51 جنيه');

    $noise58Html = view('print_58mm_template', ['template' => $noiseTemplate])->render();
    expect($noise58Html)->toContain('<span>50</span>')->not->toContain('<span>51</span>');

    $fractionalTemplate = printTemplate()
        ->title('اختبار')
        ->total(50.01)
        ->roundTotalUp()
        ->currency('جنيه');
    expect($fractionalTemplate->getRoundedTotal())->toBe(51.0);
    expect($fractionalTemplate->getFormattedTotal())->toBe('51 جنيه');

    // Fully returned order -> net total 0.0 and items = []
    $product = Product::factory()->create([
        'name' => 'أرز',
        'packet_to_piece' => 10,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);
    $returnedOrder = Order::factory()->create([
        'total' => 200,
        'discount' => 0,
    ]);
    OrderItem::factory()->create([
        'order_id' => $returnedOrder->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);
    ReturnOrderItem::factory()->create([
        'order_id' => $returnedOrder->id,
        'product_id' => $product->id,
        'packets_quantity' => 2,
        'piece_quantity' => 0,
        'packet_price' => 100,
        'piece_price' => 10,
        'packet_cost' => 80,
    ]);

    $zeroPdf = $returnedOrder->fresh(['items.product', 'customer.area', 'returnItems'])->printTemplatePdf();
    $zeroPdf->validate();
    expect($zeroPdf->getItems())->toBe([]);
    expect($zeroPdf->getTotal())->toBe(0.0);
    expect(view($zeroPdf->getLayout(), ['template' => $zeroPdf])->render())
        ->toContain('المجموع الكلي')
        ->toContain('0 جنيه');

    $zeroReceipt = $returnedOrder->printTemplate();
    $zeroReceipt->validate();
    expect(view($zeroReceipt->getLayout(), ['template' => $zeroReceipt])->render())
        ->toContain('المجموع الكلي')
        ->toContain('<span>0</span>');

    // PurchaseInvoice must stay unrounded (updateQuietly bypasses observer recalculation on empty items)
    $this->actingAs(User::factory()->create());
    $purchaseInvoice = PurchaseInvoice::factory()->create();
    $purchaseInvoice->updateQuietly(['total' => 123.45]);
    $purchaseTemplate = $purchaseInvoice->fresh()->printTemplate();
    expect($purchaseTemplate->shouldRoundTotalUp())->toBeFalse();
    expect($purchaseTemplate->getFormattedTotal())->toBe('123.45');
    expect(view($purchaseTemplate->getLayout(), ['template' => $purchaseTemplate])->render())
        ->toContain('123.45')
        ->not->toContain('<span>124</span>');
});

test('renders compact A4 PDF layout with 2-column grid and address spanning last odd row (T7)', function () {
    $area = Area::factory()->create(['name' => 'مدينة نصر']);
    $customer = Customer::factory()->create([
        'area_id' => $area->id,
        'address' => '15 شارع عباس العقاد',
    ]);
    $order = createOrderWithProducts(['أرز'], ['customer_id' => $customer->id]);

    $template = $order->printTemplatePdf();
    $infos = $template->getInfos();
    $keys = array_keys($infos);

    expect($keys)->toHaveCount(7);
    expect($keys[6])->toBe('العنوان');
    expect($infos['المنطقة'])->toBe('مدينة نصر');
    expect($infos['العنوان'])->toBe('15 شارع عباس العقاد');

    $html = view($template->getLayout(), ['template' => $template])->render();
    expect($html)
        ->toContain('@page')
        ->toContain('size: A4;')
        ->toContain('margin: 8mm 10mm;')
        ->toContain('display: table-header-group;')
        ->toContain('grid-template-columns: repeat(2, minmax(0, 1fr));')
        ->toContain('.info-row:last-child:nth-child(odd)')
        ->toContain('position: static;')
        ->not->toContain('position: absolute;')
        // Interactive column click sort script remains intact
        ->toContain("th.classList.contains('sortable')");
});

test('non-order printable models handle missing authenticated user safely', function (PrintableModel $type) {
    auth()->logout();

    $record = match ($type) {
        PrintableModel::ISSUE_NOTE => IssueNote::factory()->create(),
        PrintableModel::RECEIPT_NOTE => ReceiptNote::factory()->create(),
        PrintableModel::RETURN_PURCHASE_INVOICE => ReturnPurchaseInvoice::factory()->create(),
        PrintableModel::STOCK_COUNTING => StockCounting::factory()->create(),
        PrintableModel::WASTE => Waste::factory()->create(),
    };

    expect($record->printTemplate()->getInfos()['المسؤول'])->toBe('-');
})->with([
    'issue-note' => PrintableModel::ISSUE_NOTE,
    'receipt-note' => PrintableModel::RECEIPT_NOTE,
    'return-purchase-invoice' => PrintableModel::RETURN_PURCHASE_INVOICE,
    'stock-counting' => PrintableModel::STOCK_COUNTING,
    'waste' => PrintableModel::WASTE,
]);
