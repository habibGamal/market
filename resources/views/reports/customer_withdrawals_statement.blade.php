<!DOCTYPE html>
<html lang="ar" dir="rtl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>كشف مسحوبات العميل — {{ $customer->name }}</title>
    <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700;800&display=swap');

        @page {
            size: A4;
            margin: 10mm;
        }

        body {
            font-family: 'Tajawal', sans-serif;
            direction: rtl;
            text-align: right;
            color: #1f2937;
            background-color: #f3f4f6;
            line-height: 1.45;
        }

        @media print {
            .no-print {
                display: none !important;
            }

            body {
                background-color: #ffffff;
                margin: 0;
                padding: 0;
            }

            .print-container {
                box-shadow: none !important;
                border-radius: 0 !important;
                padding: 0 !important;
                max-width: none !important;
            }

            thead {
                display: table-header-group;
            }

            tr {
                break-inside: avoid;
                page-break-inside: avoid;
            }

            .keep-together {
                break-inside: avoid;
                page-break-inside: avoid;
            }
        }
    </style>
</head>

<body class="p-4">
    <div class="no-print max-w-5xl mx-auto mb-4 flex items-center justify-between">
        <div class="text-sm text-gray-600">كشف حساب تفصيلي لمسحوبات العميل جاهز للطباعة.</div>
        <div class="flex gap-2">
            <button onclick="window.print()"
                class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2 rounded-lg font-semibold shadow-sm">
                طباعة الكشف / حفظ PDF
            </button>
            <button onclick="window.close()"
                class="bg-white hover:bg-gray-100 text-gray-700 border border-gray-300 px-4 py-2 rounded-lg">
                إغلاق
            </button>
        </div>
    </div>

    <div class="print-container max-w-5xl mx-auto bg-white rounded-xl shadow-md p-6">
        {{-- Header --}}
        <div class="flex items-start justify-between border-b pb-3 mb-4">
            <div>
                <h1 class="text-2xl font-extrabold text-blue-700">كشف مسحوبات عميل</h1>
                <p class="text-xs text-gray-500 mt-1">
                    تاريخ الطباعة: <strong>{{ $printedAtCairo }}</strong> (القاهرة)
                    &nbsp;|&nbsp; طُبع بواسطة: <strong>{{ $printedBy }}</strong>
                </p>
            </div>
            <img src="/icon512_maskable.png" alt="Sindbad Logo" class="w-14 h-14 object-contain">
        </div>

        {{-- Customer Info Grid --}}
        <div class="keep-together grid grid-cols-2 md:grid-cols-3 gap-2 bg-gray-50 border rounded-lg p-3 mb-4 text-xs">
            <div><span class="text-gray-500">اسم العميل:</span> <strong>{{ $customer->name }}</strong></div>
            <div><span class="text-gray-500">رقم الهاتف:</span> <strong>{{ $customer->phone }}</strong></div>
            <div><span class="text-gray-500">نوع النشاط:</span> <strong>{{ $customer->businessType?->name ?? '-' }}</strong></div>
            <div><span class="text-gray-500">المحافظة:</span> <strong>{{ $customer->gov?->name ?? '-' }}</strong></div>
            <div><span class="text-gray-500">المدينة:</span> <strong>{{ $customer->city?->name ?? '-' }}</strong></div>
            <div><span class="text-gray-500">المنطقة:</span> <strong>{{ $customer->area?->name ?? '-' }}</strong></div>
            <div class="col-span-2 md:col-span-3"><span class="text-gray-500">العنوان:</span> <strong>{{ $customer->address }}</strong></div>
        </div>

        {{-- Filters --}}
        <div class="flex flex-wrap gap-2 mb-3 text-xs">
            @foreach ($filterBadges as $badge)
                <span class="bg-gray-100 border border-gray-200 rounded-full px-3 py-1">{{ $badge }}</span>
            @endforeach
        </div>

        {{-- Period KPI Summary --}}
        <div class="keep-together grid grid-cols-2 md:grid-cols-{{ $canViewProfits ? '4' : '3' }} gap-2 mb-5 text-xs">
            <div class="bg-gray-50 border rounded-lg p-2.5">
                <div class="text-gray-500">عدد الطلبات</div>
                <div class="text-base font-bold">{{ number_format($summary['orders_count']) }}</div>
            </div>
            <div class="bg-gray-50 border rounded-lg p-2.5">
                <div class="text-gray-500">صافي الكمية</div>
                <div class="text-base font-bold">{{ $summary['net_qty_display'] }}</div>
            </div>
            <div class="bg-gray-50 border rounded-lg p-2.5">
                <div class="text-gray-500">إجمالي المسحوبات</div>
                <div class="text-base font-bold">{{ number_format($summary['gross_withdrawals'], 2) }} ج.م</div>
            </div>
            <div class="bg-yellow-50 border border-yellow-200 rounded-lg p-2.5">
                <div class="text-yellow-700">الخصومات</div>
                <div class="text-base font-bold text-yellow-800">{{ number_format($summary['total_discounts'], 2) }} ج.م</div>
            </div>
            <div class="bg-red-50 border border-red-200 rounded-lg p-2.5">
                <div class="text-red-700">المرتجعات</div>
                <div class="text-base font-bold text-red-800">{{ number_format($summary['total_returns'], 2) }} ج.م</div>
            </div>
            <div class="bg-gray-50 border rounded-lg p-2.5">
                <div class="text-gray-500">الملغى (للعلم فقط)</div>
                <div class="text-base font-bold text-gray-600">{{ number_format($summary['total_cancelled'], 2) }} ج.م</div>
            </div>
            <div class="bg-green-50 border border-green-300 rounded-lg p-2.5">
                <div class="text-green-700">صافي المسحوبات</div>
                <div class="text-base font-extrabold text-green-900">{{ number_format($summary['net_withdrawals'], 2) }} ج.م</div>
            </div>
            @if ($canViewProfits)
                <div class="bg-blue-50 border border-blue-200 rounded-lg p-2.5">
                    <div class="text-blue-700">صافي الربح ({{ number_format($summary['net_profit_percent'], 2) }}%)</div>
                    <div class="text-base font-bold text-blue-900">{{ number_format($summary['net_profit'], 2) }} ج.م</div>
                </div>
            @endif
        </div>

        {{-- Invoices Ledger --}}
        <h2 class="text-base font-bold text-gray-800 mb-2">أولاً: سجل الفواتير ({{ number_format($orders->count()) }})</h2>
        @if ($orders->isEmpty())
            <div class="border border-dashed rounded-lg p-4 text-center text-gray-500 text-xs mb-6">
                لا توجد فواتير مطابقة للفترة المحددة.
            </div>
        @else
            <table class="min-w-full border border-gray-300 text-xs mb-6">
                <thead>
                    <tr class="bg-gray-100">
                        <th class="border px-2 py-1.5 text-center">رقم الطلب</th>
                        <th class="border px-2 py-1.5 text-center">التاريخ (القاهرة)</th>
                        <th class="border px-2 py-1.5 text-center">الحالة</th>
                        <th class="border px-2 py-1.5 text-right">المندوب</th>
                        <th class="border px-2 py-1.5 text-center">صافي الكمية</th>
                        <th class="border px-2 py-1.5 text-center">الإجمالي</th>
                        <th class="border px-2 py-1.5 text-center">الخصم</th>
                        <th class="border px-2 py-1.5 text-center">المرتجعات</th>
                        <th class="border px-2 py-1.5 text-center">الصافي</th>
                        @if ($canViewProfits)
                            <th class="border px-2 py-1.5 text-center">صافي الربح</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($orders as $order)
                        <tr>
                            <td class="border px-2 py-1 text-center font-semibold">#{{ $order->id }}</td>
                            <td class="border px-2 py-1 text-center">{{ $order->created_at?->copy()->setTimezone('Africa/Cairo')->format('Y-m-d h:i A') ?? '-' }}</td>
                            <td class="border px-2 py-1 text-center">{{ $order->status?->getLabel() ?? '-' }}</td>
                            <td class="border px-2 py-1">{{ $order->driver?->name ?? '-' }}</td>
                            <td class="border px-2 py-1 text-center">{{ $service->formatQuantity((int) $order->net_packets_qty, (int) $order->net_pieces_qty) }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((float) $order->gross_total, 2) }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((float) $order->effective_discount, 2) }}</td>
                            <td class="border px-2 py-1 text-center text-red-700">{{ number_format((float) $order->ledger_returns_total, 2) }}</td>
                            <td class="border px-2 py-1 text-center font-bold text-green-800">{{ number_format((float) $order->ledger_net_total, 2) }}</td>
                            @if ($canViewProfits)
                                <td class="border px-2 py-1 text-center">{{ number_format((float) $order->ledger_net_profit, 2) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="bg-gray-100 font-bold">
                        <td colspan="5" class="border px-2 py-1.5 text-right">الإجمالي</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($orders->sum(fn ($r) => (float) $r->gross_total), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($orders->sum(fn ($r) => (float) $r->effective_discount), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-red-700">{{ number_format($orders->sum(fn ($r) => (float) $r->ledger_returns_total), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-green-900">{{ number_format($orders->sum(fn ($r) => (float) $r->ledger_net_total), 2) }}</td>
                        @if ($canViewProfits)
                            <td class="border px-2 py-1.5 text-center">{{ number_format($orders->sum(fn ($r) => (float) $r->ledger_net_profit), 2) }}</td>
                        @endif
                    </tr>
                </tfoot>
            </table>
        @endif

        {{-- Products Breakdown --}}
        <h2 class="text-base font-bold text-gray-800 mb-2">ثانياً: تفاصيل الأصناف ({{ number_format($products->count()) }})</h2>
        @if ($products->isEmpty())
            <div class="border border-dashed rounded-lg p-4 text-center text-gray-500 text-xs">
                لا توجد أصناف مسحوبة مطابقة للفترة المحددة.
            </div>
        @else
            <table class="min-w-full border border-gray-300 text-xs">
                <thead>
                    <tr class="bg-gray-100">
                        <th class="border px-2 py-1.5 text-right">المنتج</th>
                        <th class="border px-2 py-1.5 text-right">العلامة التجارية</th>
                        <th class="border px-2 py-1.5 text-right">الفئة</th>
                        <th class="border px-2 py-1.5 text-center">المسحوب</th>
                        <th class="border px-2 py-1.5 text-center">المرتجع</th>
                        <th class="border px-2 py-1.5 text-center">صافي الكمية</th>
                        <th class="border px-2 py-1.5 text-center">الإجمالي</th>
                        <th class="border px-2 py-1.5 text-center">الخصم النسبي</th>
                        <th class="border px-2 py-1.5 text-center">المرتجعات</th>
                        <th class="border px-2 py-1.5 text-center">الصافي</th>
                        @if ($canViewProfits)
                            <th class="border px-2 py-1.5 text-center">صافي الربح</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($products as $product)
                        <tr>
                            <td class="border px-2 py-1">{{ $product->name }}</td>
                            <td class="border px-2 py-1">{{ $product->brand_name ?? '-' }}</td>
                            <td class="border px-2 py-1">{{ $product->category_name ?? '-' }}</td>
                            <td class="border px-2 py-1 text-center">{{ $service->formatQuantity((int) $product->gross_packets, (int) $product->gross_pieces) }}</td>
                            <td class="border px-2 py-1 text-center text-red-700">{{ $service->formatQuantity((int) $product->return_packets, (int) $product->return_pieces) }}</td>
                            <td class="border px-2 py-1 text-center font-semibold">{{ $service->formatQuantity((int) $product->net_packets, (int) $product->net_pieces) }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((float) $product->gross_total, 2) }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((float) $product->prorated_discount, 2) }}</td>
                            <td class="border px-2 py-1 text-center text-red-700">{{ number_format((float) $product->return_total, 2) }}</td>
                            <td class="border px-2 py-1 text-center font-bold text-green-800">{{ number_format((float) $product->net_total, 2) }}</td>
                            @if ($canViewProfits)
                                <td class="border px-2 py-1 text-center">{{ number_format((float) $product->net_profit, 2) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="bg-gray-100 font-bold">
                        <td colspan="6" class="border px-2 py-1.5 text-right">الإجمالي</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($products->sum(fn ($r) => (float) $r->gross_total), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($products->sum(fn ($r) => (float) $r->prorated_discount), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-red-700">{{ number_format($products->sum(fn ($r) => (float) $r->return_total), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-green-900">{{ number_format($products->sum(fn ($r) => (float) $r->net_total), 2) }}</td>
                        @if ($canViewProfits)
                            <td class="border px-2 py-1.5 text-center">{{ number_format($products->sum(fn ($r) => (float) $r->net_profit), 2) }}</td>
                        @endif
                    </tr>
                </tfoot>
            </table>
        @endif

        <p class="text-xs text-gray-500 mt-4">
            المعادلة المحاسبية: صافي المسحوبات = المسحوبات الإجمالية - الخصومات - المرتجعات · الملغى ({{ number_format($summary['total_cancelled'], 2) }} ج.م) للعلم فقط.
        </p>

        {{-- Signature Lines --}}
        <div class="keep-together grid grid-cols-2 gap-12 mt-10 pt-4 text-sm">
            <div class="text-center">
                <div class="font-bold text-gray-700 mb-10">المحاسب المسؤول</div>
                <div class="border-b border-dashed border-gray-500 mx-8"></div>
            </div>
            <div class="text-center">
                <div class="font-bold text-gray-700 mb-10">توقيع العميل</div>
                <div class="border-b border-dashed border-gray-500 mx-8"></div>
            </div>
        </div>
    </div>
</body>

</html>
