<!DOCTYPE html>
<html lang="ar" dir="rtl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تقرير تفاصيل مسحوبات العملاء</title>
    <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700;800&display=swap');

        @page {
            size: A4 landscape;
            margin: 8mm;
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
    @php
        $modeLabel = match ($mode) {
            'invoices' => 'تفاصيل الفواتير',
            'products' => 'تفاصيل الأصناف',
            default => 'ملخص العملاء',
        };
    @endphp

    <div class="no-print max-w-7xl mx-auto mb-4 flex items-center justify-between">
        <div class="text-sm text-gray-600">تقرير جاهز للطباعة بصيغة أفقية (A4 Landscape).</div>
        <div class="flex gap-2">
            <button onclick="window.print()"
                class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2 rounded-lg font-semibold shadow-sm">
                طباعة / حفظ PDF
            </button>
            <button onclick="window.close()"
                class="bg-white hover:bg-gray-100 text-gray-700 border border-gray-300 px-4 py-2 rounded-lg">
                إغلاق
            </button>
        </div>
    </div>

    <div class="print-container max-w-7xl mx-auto bg-white rounded-xl shadow-md p-5">
        {{-- Header --}}
        <div class="flex items-start justify-between border-b pb-3 mb-4">
            <div>
                <h1 class="text-2xl font-extrabold text-blue-700">تقرير تفاصيل مسحوبات العملاء — {{ $modeLabel }}</h1>
                <p class="text-xs text-gray-500 mt-1">
                    تاريخ الطباعة: <strong>{{ $printedAtCairo }}</strong> (القاهرة)
                    &nbsp;|&nbsp; طُبع بواسطة: <strong>{{ $printedBy }}</strong>
                </p>
            </div>
            <img src="/icon512_maskable.png" alt="Sindbad Logo" class="w-14 h-14 object-contain">
        </div>

        {{-- Filters --}}
        <div class="flex flex-wrap gap-2 mb-3 text-xs">
            @foreach ($filterBadges as $badge)
                <span class="bg-gray-100 border border-gray-200 rounded-full px-3 py-1">{{ $badge }}</span>
            @endforeach
        </div>

        <p class="text-xs text-gray-500 mb-4">
            المعادلة المحاسبية: <strong>صافي المسحوبات = إجمالي المسحوبات - الخصومات - المرتجعات</strong> ·
            الملغى معروض للعلم فقط ولا يُخصم مرتين
            @if ($filters['has_product_filter'])
                · الخصومات موزعة نسبياً حسب حصة الأصناف المصفّاة من كل فاتورة
            @endif
        </p>

        {{-- KPI Cards --}}
        <div class="keep-together grid grid-cols-2 md:grid-cols-{{ $canViewProfits ? '7' : '6' }} gap-2 mb-4 text-xs">
            <div class="bg-gray-50 border rounded-lg p-2.5">
                <div class="text-gray-500">العملاء</div>
                <div class="text-base font-bold">{{ number_format($stats['customers_count']) }}</div>
            </div>
            <div class="bg-gray-50 border rounded-lg p-2.5">
                <div class="text-gray-500">الطلبات</div>
                <div class="text-base font-bold">{{ number_format($stats['total_orders']) }}</div>
            </div>
            <div class="bg-gray-50 border rounded-lg p-2.5">
                <div class="text-gray-500">الإجمالي</div>
                <div class="text-base font-bold">{{ number_format($stats['gross_withdrawals'], 2) }}</div>
            </div>
            <div class="bg-yellow-50 border border-yellow-200 rounded-lg p-2.5">
                <div class="text-yellow-700">الخصومات</div>
                <div class="text-base font-bold text-yellow-800">{{ number_format($stats['total_discounts'], 2) }}</div>
            </div>
            <div class="bg-red-50 border border-red-200 rounded-lg p-2.5">
                <div class="text-red-700">المرتجعات</div>
                <div class="text-base font-bold text-red-800">{{ number_format($stats['total_returns'], 2) }}</div>
            </div>
            <div class="bg-green-50 border border-green-300 rounded-lg p-2.5">
                <div class="text-green-700">صافي المسحوبات</div>
                <div class="text-base font-extrabold text-green-900">{{ number_format($stats['net_withdrawals'], 2) }}</div>
            </div>
            @if ($canViewProfits)
                <div class="bg-blue-50 border border-blue-200 rounded-lg p-2.5">
                    <div class="text-blue-700">صافي الربح</div>
                    <div class="text-base font-bold text-blue-900">{{ number_format($stats['net_profit'], 2) }}</div>
                </div>
            @endif
        </div>

        @if ($rows->isEmpty())
            <div class="border-2 border-dashed border-gray-300 rounded-xl p-10 text-center text-gray-500">
                لا توجد بيانات مطابقة للفلاتر المحددة.
            </div>
        @elseif ($mode === 'invoices')
            <table class="min-w-full border border-gray-300 text-xs">
                <thead>
                    <tr class="bg-gray-100">
                        <th class="border px-2 py-1.5 text-center">#</th>
                        <th class="border px-2 py-1.5 text-center">رقم الطلب</th>
                        <th class="border px-2 py-1.5 text-right">العميل</th>
                        <th class="border px-2 py-1.5 text-right">المنطقة</th>
                        <th class="border px-2 py-1.5 text-center">التاريخ (القاهرة)</th>
                        <th class="border px-2 py-1.5 text-center">الحالة</th>
                        <th class="border px-2 py-1.5 text-center">صافي الكمية</th>
                        <th class="border px-2 py-1.5 text-center">الإجمالي</th>
                        <th class="border px-2 py-1.5 text-center">الخصم</th>
                        <th class="border px-2 py-1.5 text-center">المرتجعات</th>
                        <th class="border px-2 py-1.5 text-center">الملغى</th>
                        <th class="border px-2 py-1.5 text-center">الصافي</th>
                        @if ($canViewProfits)
                            <th class="border px-2 py-1.5 text-center">صافي الربح</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $i => $order)
                        <tr class="{{ $i % 2 === 1 ? 'bg-gray-50' : '' }}">
                            <td class="border px-2 py-1 text-center">{{ $i + 1 }}</td>
                            <td class="border px-2 py-1 text-center font-semibold">#{{ $order->id }}</td>
                            <td class="border px-2 py-1">{{ $order->customer?->name ?? '-' }}</td>
                            <td class="border px-2 py-1">{{ $order->customer?->area?->name ?? '-' }}</td>
                            <td class="border px-2 py-1 text-center">{{ $order->created_at?->copy()->setTimezone('Africa/Cairo')->format('Y-m-d h:i A') ?? '-' }}</td>
                            <td class="border px-2 py-1 text-center">{{ $order->status?->getLabel() ?? '-' }}</td>
                            <td class="border px-2 py-1 text-center">{{ $service->formatQuantity((int) $order->net_packets_qty, (int) $order->net_pieces_qty) }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((float) $order->gross_total, 2) }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((float) $order->effective_discount, 2) }}</td>
                            <td class="border px-2 py-1 text-center text-red-700">{{ number_format((float) $order->ledger_returns_total, 2) }}</td>
                            <td class="border px-2 py-1 text-center text-gray-500">{{ number_format((float) $order->cancelled_total, 2) }}</td>
                            <td class="border px-2 py-1 text-center font-bold text-green-800">{{ number_format((float) $order->ledger_net_total, 2) }}</td>
                            @if ($canViewProfits)
                                <td class="border px-2 py-1 text-center">{{ number_format((float) $order->ledger_net_profit, 2) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="bg-gray-100 font-bold">
                        <td colspan="7" class="border px-2 py-1.5 text-right">الإجمالي</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($rows->sum(fn ($r) => (float) $r->gross_total), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($rows->sum(fn ($r) => (float) $r->effective_discount), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-red-700">{{ number_format($rows->sum(fn ($r) => (float) $r->ledger_returns_total), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-gray-500">{{ number_format($rows->sum(fn ($r) => (float) $r->cancelled_total), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-green-900">{{ number_format($rows->sum(fn ($r) => (float) $r->ledger_net_total), 2) }}</td>
                        @if ($canViewProfits)
                            <td class="border px-2 py-1.5 text-center">{{ number_format($rows->sum(fn ($r) => (float) $r->ledger_net_profit), 2) }}</td>
                        @endif
                    </tr>
                </tfoot>
            </table>
        @elseif ($mode === 'products')
            <table class="min-w-full border border-gray-300 text-xs">
                <thead>
                    <tr class="bg-gray-100">
                        <th class="border px-2 py-1.5 text-center">#</th>
                        <th class="border px-2 py-1.5 text-right">المنتج</th>
                        <th class="border px-2 py-1.5 text-right">العلامة التجارية</th>
                        <th class="border px-2 py-1.5 text-right">الفئة</th>
                        <th class="border px-2 py-1.5 text-center">الفواتير</th>
                        <th class="border px-2 py-1.5 text-center">المسحوب</th>
                        <th class="border px-2 py-1.5 text-center">المرتجع</th>
                        <th class="border px-2 py-1.5 text-center">صافي الكمية</th>
                        <th class="border px-2 py-1.5 text-center">الإجمالي</th>
                        <th class="border px-2 py-1.5 text-center">الخصم النسبي</th>
                        <th class="border px-2 py-1.5 text-center">المرتجعات</th>
                        <th class="border px-2 py-1.5 text-center">الملغى</th>
                        <th class="border px-2 py-1.5 text-center">الصافي</th>
                        @if ($canViewProfits)
                            <th class="border px-2 py-1.5 text-center">صافي الربح</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $i => $product)
                        <tr class="{{ $i % 2 === 1 ? 'bg-gray-50' : '' }}">
                            <td class="border px-2 py-1 text-center">{{ $i + 1 }}</td>
                            <td class="border px-2 py-1">{{ $product->name }}</td>
                            <td class="border px-2 py-1">{{ $product->brand_name ?? '-' }}</td>
                            <td class="border px-2 py-1">{{ $product->category_name ?? '-' }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((int) $product->orders_count) }}</td>
                            <td class="border px-2 py-1 text-center">{{ $service->formatQuantity((int) $product->gross_packets, (int) $product->gross_pieces) }}</td>
                            <td class="border px-2 py-1 text-center text-red-700">{{ $service->formatQuantity((int) $product->return_packets, (int) $product->return_pieces) }}</td>
                            <td class="border px-2 py-1 text-center font-semibold">{{ $service->formatQuantity((int) $product->net_packets, (int) $product->net_pieces) }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((float) $product->gross_total, 2) }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((float) $product->prorated_discount, 2) }}</td>
                            <td class="border px-2 py-1 text-center text-red-700">{{ number_format((float) $product->return_total, 2) }}</td>
                            <td class="border px-2 py-1 text-center text-gray-500">{{ number_format((float) $product->cancelled_total, 2) }}</td>
                            <td class="border px-2 py-1 text-center font-bold text-green-800">{{ number_format((float) $product->net_total, 2) }}</td>
                            @if ($canViewProfits)
                                <td class="border px-2 py-1 text-center">{{ number_format((float) $product->net_profit, 2) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="bg-gray-100 font-bold">
                        <td colspan="8" class="border px-2 py-1.5 text-right">الإجمالي</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($rows->sum(fn ($r) => (float) $r->gross_total), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($rows->sum(fn ($r) => (float) $r->prorated_discount), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-red-700">{{ number_format($rows->sum(fn ($r) => (float) $r->return_total), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-gray-500">{{ number_format($rows->sum(fn ($r) => (float) $r->cancelled_total), 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-green-900">{{ number_format($rows->sum(fn ($r) => (float) $r->net_total), 2) }}</td>
                        @if ($canViewProfits)
                            <td class="border px-2 py-1.5 text-center">{{ number_format($rows->sum(fn ($r) => (float) $r->net_profit), 2) }}</td>
                        @endif
                    </tr>
                </tfoot>
            </table>
        @else
            <table class="min-w-full border border-gray-300 text-xs">
                <thead>
                    <tr class="bg-gray-100">
                        <th class="border px-2 py-1.5 text-center">#</th>
                        <th class="border px-2 py-1.5 text-right">العميل</th>
                        <th class="border px-2 py-1.5 text-center">الهاتف</th>
                        <th class="border px-2 py-1.5 text-right">المنطقة</th>
                        <th class="border px-2 py-1.5 text-right">نوع النشاط</th>
                        <th class="border px-2 py-1.5 text-center">الطلبات</th>
                        <th class="border px-2 py-1.5 text-center">صافي الكمية</th>
                        <th class="border px-2 py-1.5 text-center">الإجمالي</th>
                        <th class="border px-2 py-1.5 text-center">الخصومات</th>
                        <th class="border px-2 py-1.5 text-center">المرتجعات</th>
                        <th class="border px-2 py-1.5 text-center">الملغى</th>
                        <th class="border px-2 py-1.5 text-center">الصافي</th>
                        @if ($canViewProfits)
                            <th class="border px-2 py-1.5 text-center">صافي الربح</th>
                            <th class="border px-2 py-1.5 text-center">% الربح</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $i => $row)
                        <tr class="{{ $i % 2 === 1 ? 'bg-gray-50' : '' }}">
                            <td class="border px-2 py-1 text-center">{{ $i + 1 }}</td>
                            <td class="border px-2 py-1">{{ $row->name }}</td>
                            <td class="border px-2 py-1 text-center">{{ $row->phone }}</td>
                            <td class="border px-2 py-1">{{ $row->area?->name ?? '-' }}</td>
                            <td class="border px-2 py-1">{{ $row->businessType?->name ?? '-' }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((int) $row->orders_count) }}</td>
                            <td class="border px-2 py-1 text-center">{{ $service->formatQuantity((int) $row->net_packets_qty, (int) $row->net_pieces_qty) }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((float) $row->gross_withdrawals, 2) }}</td>
                            <td class="border px-2 py-1 text-center">{{ number_format((float) $row->total_discounts, 2) }}</td>
                            <td class="border px-2 py-1 text-center text-red-700">{{ number_format((float) $row->total_returns, 2) }}</td>
                            <td class="border px-2 py-1 text-center text-gray-500">{{ number_format((float) $row->total_cancelled, 2) }}</td>
                            <td class="border px-2 py-1 text-center font-bold text-green-800">{{ number_format((float) $row->net_withdrawals, 2) }}</td>
                            @if ($canViewProfits)
                                <td class="border px-2 py-1 text-center">{{ number_format((float) $row->net_profit, 2) }}</td>
                                <td class="border px-2 py-1 text-center">{{ number_format((float) $row->net_profit_percent, 2) }}%</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="bg-gray-100 font-bold">
                        <td colspan="5" class="border px-2 py-1.5 text-right">الإجمالي</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($stats['total_orders']) }}</td>
                        <td class="border px-2 py-1.5 text-center">-</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($stats['gross_withdrawals'], 2) }}</td>
                        <td class="border px-2 py-1.5 text-center">{{ number_format($stats['total_discounts'], 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-red-700">{{ number_format($stats['total_returns'], 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-gray-500">{{ number_format($stats['total_cancelled'], 2) }}</td>
                        <td class="border px-2 py-1.5 text-center text-green-900">{{ number_format($stats['net_withdrawals'], 2) }}</td>
                        @if ($canViewProfits)
                            <td class="border px-2 py-1.5 text-center">{{ number_format($stats['net_profit'], 2) }}</td>
                            <td class="border px-2 py-1.5 text-center">{{ number_format($stats['net_profit_percent'], 2) }}%</td>
                        @endif
                    </tr>
                </tfoot>
            </table>
        @endif
    </div>
</body>

</html>
