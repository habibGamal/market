<!DOCTYPE html>
<html lang="ar" dir="rtl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مسودة إذن صرف - قبل منتصف الليل</title>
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
            line-height: 1.5;
            position: relative;
        }

        .watermark-layer {
            position: fixed;
            inset: 0;
            pointer-events: none;
            z-index: 0;
            overflow: hidden;
            opacity: 0.08;
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 2.5rem;
            align-content: space-around;
            justify-items: center;
            transform: rotate(-28deg) scale(1.25);
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .watermark-text {
            font-size: 20px;
            font-weight: 800;
            color: #b45309;
            white-space: nowrap;
            user-select: none;
        }

        .print-container {
            position: relative;
            z-index: 1;
        }

        .draft-badge {
            border: 2px dashed #dc2626;
            background-color: #fef3c7;
            color: #92400e;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .shortage-row {
            background-color: #fef2f2 !important;
            color: #7f1d1d;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .shortage-row td {
            border-color: #fca5a5 !important;
        }

        th.sortable {
            cursor: pointer;
            user-select: none;
        }

        th.sortable::after {
            content: ' \2195';
            opacity: 0.45;
            font-size: 0.75rem;
        }

        th.sortable.asc::after {
            content: ' \25B2';
            opacity: 0.9;
        }

        th.sortable.desc::after {
            content: ' \25BC';
            opacity: 0.9;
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
                page-break-inside: avoid;
                break-inside: avoid;
            }

            .keep-together {
                break-inside: avoid;
                page-break-inside: avoid;
            }

            .page-break-before {
                page-break-before: always;
                break-before: page;
            }
        }
    </style>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const table = document.getElementById('draft-items-table');
            if (!table) return;

            const tbody = table.querySelector('tbody');
            const headers = table.querySelectorAll('th.sortable');

            headers.forEach(function (th) {
                th.addEventListener('click', function () {
                    const colIndex = th.cellIndex;
                    const isAsc = !th.classList.contains('asc');
                    headers.forEach(function (h) {
                        h.classList.remove('asc', 'desc');
                    });
                    th.classList.add(isAsc ? 'asc' : 'desc');

                    const rows = Array.from(tbody.querySelectorAll('tr'));
                    rows.sort(function (a, b) {
                        const aVal = (a.children[colIndex].getAttribute('data-sort') || a.children[colIndex].innerText || '').trim();
                        const bVal = (b.children[colIndex].getAttribute('data-sort') || b.children[colIndex].innerText || '').trim();

                        const aNum = parseFloat(aVal.replace(/,/g, ''));
                        const bNum = parseFloat(bVal.replace(/,/g, ''));

                        if (!Number.isNaN(aNum) && !Number.isNaN(bNum) && /^-?\d/.test(aVal) && /^-?\d/.test(bVal)) {
                            return isAsc ? aNum - bNum : bNum - aNum;
                        }

                        return isAsc
                            ? aVal.localeCompare(bVal, 'ar', { numeric: true })
                            : bVal.localeCompare(aVal, 'ar', { numeric: true });
                    });

                    rows.forEach(function (row, idx) {
                        const serialCell = row.querySelector('td.row-index');
                        if (serialCell) serialCell.textContent = idx + 1;
                        tbody.appendChild(row);
                    });
                });
            });
        });
    </script>
</head>

<body class="p-4 md:p-6">
    {{-- Repeating diagonal watermark --}}
    <div class="watermark-layer" aria-hidden="true">
        @for ($i = 0; $i < 18; $i++)
            <span class="watermark-text">مسودة - قبل منتصف الليل / DRAFT</span>
        @endfor
    </div>

    <div class="no-print max-w-6xl mx-auto mb-4 flex flex-wrap items-center justify-between gap-2">
        <div class="text-sm text-gray-600">
            اضغط على عنوان أي عمود لترتيب الجدول قبل الطباعة.
        </div>
        <div class="flex items-center gap-2">
            <button onclick="window.print()"
                class="bg-amber-600 hover:bg-amber-700 text-white font-semibold px-5 py-2 rounded-lg shadow-sm"
                style="background-color: #d97706;">
                طباعة المسودة / حفظ PDF
            </button>
            <button onclick="window.close()"
                class="bg-white hover:bg-gray-100 text-gray-700 border border-gray-300 px-4 py-2 rounded-lg">
                إغلاق
            </button>
        </div>
    </div>

    <div class="print-container max-w-6xl mx-auto bg-white rounded-xl shadow-md p-6">
        {{-- Header --}}
        <div class="flex flex-wrap items-start justify-between gap-4 border-b-2 border-amber-400 pb-4 mb-4" style="border-color: #f59e0b;">
            <div>
                <div class="flex flex-wrap items-center gap-3 mb-2">
                    <h1 class="text-2xl font-extrabold text-gray-900">مسودة إذن صرف</h1>
                    <span class="draft-badge inline-block px-3 py-1 rounded-md text-xs font-bold">
                        مسودة - قبل منتصف الليل / DRAFT
                    </span>
                </div>
                <p class="text-sm text-gray-600">
                    لقطة بيانات بتاريخ:
                    <strong>{{ $draft['snapshot_at_cairo']->format('Y-m-d h:i:s A') }}</strong>
                    (بتوقيت القاهرة)
                    @if ($draft['cutoff_time'])
                        &nbsp;|&nbsp; حتى الساعة: <strong>{{ $draft['cutoff_time'] }}</strong>
                    @endif
                </p>
                <p class="text-xs text-gray-500 mt-1">
                    طُبعت بواسطة: <strong>{{ $generatedByName }}</strong>
                </p>
            </div>
            <img src="/icon512_maskable.png" alt="Sindbad Logo" class="w-14 h-14 object-contain">
        </div>

        {{-- Cutoff warning notice --}}
        <div class="keep-together draft-badge rounded-lg p-3 mb-4 text-xs md:text-sm">
            <strong>تنبيه مهم:</strong>
            هذه <strong>مسودة تحضيرية غير ملزمة</strong> ولا تقوم بخصم أي كميات من المخزون أو تغيير حالة الطلبات.
            تبقى الطلبات بحالة <strong>قيد الانتظار</strong> ويمكن للعملاء الإضافة عليها أو تعديلها حتى الساعة <strong>12:00 منتصف الليل بتوقيت القاهرة</strong>.
            للاعتماد النهائي، يجب إصدار إذن الصرف الرسمي بعد منتصف الليل.
        </div>

        {{-- Applied filters --}}
        <div class="flex flex-wrap gap-2 mb-4 text-xs">
            <span class="bg-gray-100 border border-gray-200 rounded-full px-3 py-1">
                المناطق:
                <strong>{{ !empty($areaNames) ? implode('، ', $areaNames) : 'جميع المناطق المتاحة' }}</strong>
            </span>
            <span class="bg-gray-100 border border-gray-200 rounded-full px-3 py-1">
                العلامات التجارية:
                <strong>{{ !empty($brandNames) ? implode('، ', $brandNames) : 'الكل' }}</strong>
            </span>
        </div>

        {{-- KPI Cards --}}
        <div class="keep-together grid grid-cols-2 md:grid-cols-{{ $showCosts ? '5' : '4' }} gap-3 mb-5">
            <div class="bg-gray-50 border border-gray-200 rounded-lg p-3">
                <div class="text-xs text-gray-500">عدد الطلبات</div>
                <div class="text-xl font-bold text-gray-900">{{ number_format($draft['totals']['orders_count']) }}</div>
            </div>
            <div class="bg-gray-50 border border-gray-200 rounded-lg p-3">
                <div class="text-xs text-gray-500">عدد الأصناف</div>
                <div class="text-xl font-bold text-gray-900">{{ number_format($draft['totals']['products_count']) }}</div>
            </div>
            <div class="bg-gray-50 border border-gray-200 rounded-lg p-3">
                <div class="text-xs text-gray-500">الكميات المخصصة</div>
                <div class="text-base font-bold text-gray-900">
                    {{ number_format($draft['totals']['total_packets']) }} عبوة
                    @if ($draft['totals']['total_pieces'] > 0)
                        / {{ number_format($draft['totals']['total_pieces']) }} قطعة
                    @endif
                </div>
            </div>
            <div class="{{ $draft['totals']['has_shortages'] ? 'bg-red-50 border-red-300' : 'bg-green-50 border-green-200' }} border rounded-lg p-3">
                <div class="text-xs {{ $draft['totals']['has_shortages'] ? 'text-red-700' : 'text-green-700' }}">حالات العجز / غير المحجوز</div>
                <div class="text-xl font-bold {{ $draft['totals']['has_shortages'] ? 'text-red-700' : 'text-green-700' }}">
                    {{ number_format($draft['totals']['shortage_rows_count']) }}
                    @if ($draft['totals']['total_shortage_pieces'] > 0)
                        <span class="text-xs font-medium">({{ number_format($draft['totals']['total_shortage_pieces']) }} قطعة)</span>
                    @endif
                </div>
            </div>
            @if ($showCosts)
                <div class="bg-blue-50 border border-blue-200 rounded-lg p-3">
                    <div class="text-xs text-blue-700">إجمالي التكلفة التقديرية</div>
                    <div class="text-lg font-bold text-blue-900">{{ number_format((float) $draft['totals']['total_cost'], 2) }} ج.م</div>
                </div>
            @endif
        </div>

        @if (empty($draft['rows']))
            <div class="border-2 border-dashed border-gray-300 rounded-xl p-10 text-center text-gray-500 my-6">
                <div class="text-lg font-bold mb-2">لا توجد طلبات مؤهلة للطباعة كمسودة</div>
                <p class="text-sm">
                    لا توجد طلبات اليوم (بتوقيت القاهرة) بحالة "قيد الانتظار" وبدون إذن صرف مطابقة للفلاتر والمناطق المحددة.
                </p>
            </div>
        @else
            {{-- Items table --}}
            <div class="overflow-x-auto mb-6">
                <table id="draft-items-table" class="min-w-full border border-gray-300 text-xs">
                    <thead>
                        <tr class="bg-gray-100 text-gray-800">
                            <th class="border border-gray-300 px-2 py-2 text-center">#</th>
                            <th class="sortable border border-gray-300 px-2 py-2 text-right">العلامة التجارية</th>
                            <th class="sortable border border-gray-300 px-2 py-2 text-right">المنتج</th>
                            <th class="sortable border border-gray-300 px-2 py-2 text-center">تاريخ الإنتاج</th>
                            <th class="sortable border border-gray-300 px-2 py-2 text-center">العبوات</th>
                            <th class="sortable border border-gray-300 px-2 py-2 text-center">القطع</th>
                            <th class="sortable border border-gray-300 px-2 py-2 text-center">إجمالي القطع</th>
                            <th class="sortable border border-gray-300 px-2 py-2 text-center">المخزون الحالي</th>
                            <th class="sortable border border-gray-300 px-2 py-2 text-center">عدد الطلبات</th>
                            @if ($showCosts)
                                <th class="sortable border border-gray-300 px-2 py-2 text-center">تكلفة العبوة</th>
                                <th class="sortable border border-gray-300 px-2 py-2 text-center">إجمالي التكلفة</th>
                            @endif
                            <th class="sortable border border-gray-300 px-2 py-2 text-center">الحالة</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($draft['rows'] as $index => $row)
                            @php
                                $isShortage = $row['has_shortage'];
                                $rowPieces = $isShortage ? $row['shortage_pieces'] : $row['allocated_pieces'];
                            @endphp
                            <tr class="{{ $isShortage ? 'shortage-row font-semibold' : ($index % 2 === 1 ? 'bg-gray-50' : 'bg-white') }}">
                                <td class="row-index border border-gray-300 px-2 py-1.5 text-center">{{ $index + 1 }}</td>
                                <td class="border border-gray-300 px-2 py-1.5" data-sort="{{ $row['brand_name'] }}">{{ $row['brand_name'] }}</td>
                                <td class="border border-gray-300 px-2 py-1.5" data-sort="{{ $row['product_name'] }}">
                                    {{ $row['product_name'] }}
                                    @if ($row['barcode'] && $row['barcode'] !== '-')
                                        <span class="block text-gray-400 font-normal" style="font-size: 10px;">{{ $row['barcode'] }}</span>
                                    @endif
                                </td>
                                <td class="border border-gray-300 px-2 py-1.5 text-center" data-sort="{{ $row['release_date'] ?? '9999-12-31' }}">
                                    {{ $row['release_date_label'] }}
                                </td>
                                <td class="border border-gray-300 px-2 py-1.5 text-center" data-sort="{{ $row['packets_quantity'] }}">
                                    {{ number_format($row['packets_quantity']) }}
                                </td>
                                <td class="border border-gray-300 px-2 py-1.5 text-center" data-sort="{{ $row['piece_quantity'] }}">
                                    {{ number_format($row['piece_quantity']) }}
                                </td>
                                <td class="border border-gray-300 px-2 py-1.5 text-center" data-sort="{{ $rowPieces }}">
                                    {{ number_format($rowPieces) }}
                                </td>
                                <td class="border border-gray-300 px-2 py-1.5 text-center" data-sort="{{ $row['current_stock_pieces'] }}">
                                    {{ $row['current_stock_display'] }}
                                </td>
                                <td class="border border-gray-300 px-2 py-1.5 text-center" data-sort="{{ $row['order_count'] }}">
                                    {{ number_format($row['order_count']) }}
                                </td>
                                @if ($showCosts)
                                    <td class="border border-gray-300 px-2 py-1.5 text-center" data-sort="{{ $row['packet_cost'] }}">
                                        {{ number_format((float) $row['packet_cost'], 2) }}
                                    </td>
                                    <td class="border border-gray-300 px-2 py-1.5 text-center" data-sort="{{ $row['line_cost'] }}">
                                        {{ number_format((float) $row['line_cost'], 2) }}
                                    </td>
                                @endif
                                <td class="border border-gray-300 px-2 py-1.5 text-center" data-sort="{{ $isShortage ? '1' : '0' }}">
                                    @if ($isShortage)
                                        <span class="inline-block bg-red-600 text-white px-2 py-0.5 rounded text-xs">
                                            عجز ({{ number_format($row['shortage_pieces']) }} ق)
                                        </span>
                                    @else
                                        <span class="inline-block bg-green-100 text-green-800 px-2 py-0.5 rounded text-xs">
                                            متاح
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Included Orders Appendix --}}
            <div class="keep-together border-t pt-4 mt-6">
                <h2 class="text-base font-bold text-gray-800 mb-3">
                    ملحق الطلبات المشمولة ({{ number_format($draft['totals']['orders_count']) }} طلب)
                </h2>
                <table class="min-w-full border border-gray-300 text-xs">
                    <thead>
                        <tr class="bg-gray-100 text-gray-800">
                            <th class="border border-gray-300 px-2 py-1.5 text-center">رقم الطلب</th>
                            <th class="border border-gray-300 px-2 py-1.5 text-right">العميل</th>
                            <th class="border border-gray-300 px-2 py-1.5 text-center">الهاتف</th>
                            <th class="border border-gray-300 px-2 py-1.5 text-right">المنطقة</th>
                            <th class="border border-gray-300 px-2 py-1.5 text-center">الوقت (القاهرة)</th>
                            <th class="border border-gray-300 px-2 py-1.5 text-center">الأصناف</th>
                            <th class="border border-gray-300 px-2 py-1.5 text-center">الإجمالي</th>
                            <th class="border border-gray-300 px-2 py-1.5 text-right">ملاحظات</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($draft['orders'] as $order)
                            <tr>
                                <td class="border border-gray-300 px-2 py-1 text-center font-semibold">#{{ $order['id'] }}</td>
                                <td class="border border-gray-300 px-2 py-1">{{ $order['customer_name'] }}</td>
                                <td class="border border-gray-300 px-2 py-1 text-center">{{ $order['customer_phone'] }}</td>
                                <td class="border border-gray-300 px-2 py-1">{{ $order['area_name'] }}</td>
                                <td class="border border-gray-300 px-2 py-1 text-center">{{ $order['created_at_cairo'] }}</td>
                                <td class="border border-gray-300 px-2 py-1 text-center">{{ $order['items_count'] }}</td>
                                <td class="border border-gray-300 px-2 py-1 text-center">{{ number_format($order['total'], 2) }}</td>
                                <td class="border border-gray-300 px-2 py-1">{{ $order['notes'] ?: '-' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        {{-- Signature Lines --}}
        <div class="keep-together grid grid-cols-2 gap-12 mt-10 pt-4 text-sm">
            <div class="text-center">
                <div class="font-bold text-gray-700 mb-10">أمين المخزن</div>
                <div class="border-b border-dashed border-gray-500 mx-8"></div>
                <div class="text-xs text-gray-500 mt-1">الاسم / التوقيع</div>
            </div>
            <div class="text-center">
                <div class="font-bold text-gray-700 mb-10">المراجع</div>
                <div class="border-b border-dashed border-gray-500 mx-8"></div>
                <div class="text-xs text-gray-500 mt-1">الاسم / التوقيع</div>
            </div>
        </div>
    </div>
</body>

</html>
