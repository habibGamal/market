<?php

namespace App\Filament\Resources\Reports\CustomerWithdrawalsReportResource\Pages;

use App\Enums\OrderStatus;
use App\Filament\Resources\Reports\CustomerWithdrawalsReportResource;
use App\Filament\Resources\Reports\CustomerWithdrawalsReportResource\RelationManagers\CustomerWithdrawalOrdersRelationManager;
use App\Filament\Widgets\CustomerWithdrawalProductsTableWidget;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Js;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ViewCustomerWithdrawalsReport extends ViewRecord
{
    protected static string $resource = CustomerWithdrawalsReportResource::class;

    protected static string $view = 'filament.pages.view-customer-withdrawals-report';

    public const TAB_AGGREGATED_ITEMS = 'aggregated_items';
    public const TAB_DETAILED_ITEMS = 'detailed_items';
    public const TAB_ORDERS = 'orders';

    #[Url]
    public string $activeTab = self::TAB_AGGREGATED_ITEMS;

    #[Url]
    public string $date_range = CustomerWithdrawalsReportService::RANGE_THIS_MONTH;

    #[Url]
    public ?string $start_date = null;

    #[Url]
    public ?string $end_date = null;

    /** @var array<int, int|string> */
    #[Url]
    public array $brand_id = [];

    /** @var array<int, int|string> */
    #[Url]
    public array $category_id = [];

    /** @var array<int, int|string> */
    #[Url]
    public array $product_id = [];

    /** @var array<int, string> */
    #[Url]
    public array $status = [];

    #[Url]
    public string $return_date_basis = CustomerWithdrawalsReportService::BASIS_ORDER_DATE;

    public function mount(int | string $record): void
    {
        parent::mount($record);

        if (! in_array($this->activeTab, [self::TAB_AGGREGATED_ITEMS, self::TAB_DETAILED_ITEMS, self::TAB_ORDERS], true)) {
            $this->activeTab = self::TAB_AGGREGATED_ITEMS;
        }

        $user = auth()->user();
        $userAreaIds = $user?->areas()->pluck('areas.id')->map(fn ($id) => (int) $id)->all() ?? [];
        if (! empty($userAreaIds) && ! in_array((int) $this->record->area_id, $userAreaIds, true)) {
            abort(403);
        }
    }

    public function setActiveTab(string $tab): void
    {
        if (in_array($tab, [self::TAB_AGGREGATED_ITEMS, self::TAB_DETAILED_ITEMS, self::TAB_ORDERS], true)) {
            $this->activeTab = $tab;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getRawFilterState(): array
    {
        return [
            'date_range' => $this->date_range,
            'start_date' => $this->start_date,
            'end_date' => $this->end_date,
            'brand_id' => $this->brand_id,
            'category_id' => $this->category_id,
            'product_id' => $this->product_id,
            'status' => $this->status,
            'return_date_basis' => $this->return_date_basis,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getActiveFilters(): array
    {
        return app(CustomerWithdrawalsReportService::class)->parseFilters(
            $this->getRawFilterState(),
            auth()->user()
        );
    }

    public function getHeading(): string
    {
        return 'تفاصيل مسحوبات العميل';
    }

    public function getSubheading(): ?string
    {
        return $this->record?->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('editFilters')
                ->label('تعديل الفلاتر')
                ->icon('heroicon-o-funnel')
                ->color('gray')
                ->fillForm(fn (): array => $this->getRawFilterState())
                ->form([
                    Forms\Components\Grid::make([
                        'default' => 1,
                        'sm' => 2,
                    ])
                        ->schema([
                            Forms\Components\Select::make('date_range')
                                ->label('الفترة')
                                ->options(CustomerWithdrawalsReportService::dateRangeOptions())
                                ->required()
                                ->live(),
                            Forms\Components\Select::make('return_date_basis')
                                ->label('أساس تاريخ المرتجعات')
                                ->options(CustomerWithdrawalsReportService::returnDateBasisOptions())
                                ->required(),
                            Forms\Components\DatePicker::make('start_date')
                                ->label('من تاريخ (القاهرة)')
                                ->visible(fn (Get $get): bool => $get('date_range') === CustomerWithdrawalsReportService::RANGE_CUSTOM),
                            Forms\Components\DatePicker::make('end_date')
                                ->label('إلى تاريخ (القاهرة)')
                                ->visible(fn (Get $get): bool => $get('date_range') === CustomerWithdrawalsReportService::RANGE_CUSTOM),
                            Forms\Components\Select::make('status')
                                ->label('حالات الطلب')
                                ->multiple()
                                ->options(OrderStatus::toSelectArray())
                                ->helperText('اتركه فارغاً لاستخدام الافتراضي (غير الملغاة)'),
                            Forms\Components\Select::make('brand_id')
                                ->label('العلامة التجارية')
                                ->multiple()
                                ->searchable()
                                ->preload()
                                ->options(fn (): array => Brand::query()->orderBy('name')->pluck('name', 'id')->all()),
                            Forms\Components\Select::make('category_id')
                                ->label('الفئة')
                                ->multiple()
                                ->searchable()
                                ->preload()
                                ->options(fn (): array => Category::query()->orderBy('name')->pluck('name', 'id')->all()),
                            Forms\Components\Select::make('product_id')
                                ->label('المنتج')
                                ->multiple()
                                ->searchable()
                                ->getSearchResultsUsing(fn (string $search): array => Product::query()
                                    ->where(function (Builder $q) use ($search): void {
                                        $q->where('name', 'like', "%{$search}%")
                                            ->orWhere('barcode', 'like', "%{$search}%");
                                    })
                                    ->limit(50)
                                    ->pluck('name', 'id')
                                    ->all())
                                ->getOptionLabelsUsing(fn (array $values): array => Product::query()
                                    ->whereIn('id', $values)
                                    ->pluck('name', 'id')
                                    ->all()),
                        ]),
                ])
                ->action(function (array $data): void {
                    $this->date_range = (string) ($data['date_range'] ?? CustomerWithdrawalsReportService::RANGE_THIS_MONTH);
                    $this->start_date = filled($data['start_date'] ?? null) ? (string) $data['start_date'] : null;
                    $this->end_date = filled($data['end_date'] ?? null) ? (string) $data['end_date'] : null;
                    $this->brand_id = array_values((array) ($data['brand_id'] ?? []));
                    $this->category_id = array_values((array) ($data['category_id'] ?? []));
                    $this->product_id = array_values((array) ($data['product_id'] ?? []));
                    $this->status = array_values((array) ($data['status'] ?? []));
                    $this->return_date_basis = (string) ($data['return_date_basis'] ?? CustomerWithdrawalsReportService::BASIS_ORDER_DATE);

                    $this->dispatch('customer-withdrawals-filters-updated', filters: $this->getRawFilterState());
                }),
            Actions\Action::make('printStatement')
                ->label('طباعة كشف العميل')
                ->icon('heroicon-o-printer')
                ->color('primary')
                ->action(function (): void {
                    $service = app(CustomerWithdrawalsReportService::class);
                    $params = array_merge(
                        ['customer' => $this->record->getKey()],
                        $service->toQueryParams($this->getActiveFilters())
                    );
                    $url = route('reports.customer-withdrawals.customer.print', $params);

                    $this->js('window.open(' . Js::from($url) . ', "_blank");');

                    Notification::make()
                        ->title('تم تجهيز كشف العميل للطباعة')
                        ->body('إذا لم تُفتح نافذة الطباعة تلقائياً، اضغط على الزر أدناه.')
                        ->success()
                        ->actions([
                            \Filament\Notifications\Actions\Action::make('openStatement')
                                ->label('فتح الكشف')
                                ->url($url, shouldOpenInNewTab: true),
                        ])
                        ->send();
                }),
            Actions\ActionGroup::make([
                Actions\Action::make('exportInvoicesCsv')
                    ->label('CSV الفواتير')
                    ->icon('heroicon-o-document-text')
                    ->action(function (): StreamedResponse {
                        $service = app(CustomerWithdrawalsReportService::class);
                        $canViewProfits = auth()->user()?->can('view_profits_customer', Customer::class) ?? false;

                        return $service->streamInvoicesCsv($this->getActiveFilters(), $canViewProfits, $this->record);
                    }),
                Actions\Action::make('exportProductsCsv')
                    ->label('CSV الأصناف المجمّعة')
                    ->icon('heroicon-o-squares-2x2')
                    ->action(function (): StreamedResponse {
                        $service = app(CustomerWithdrawalsReportService::class);
                        $canViewProfits = auth()->user()?->can('view_profits_customer', Customer::class) ?? false;

                        return $service->streamProductsCsv($this->getActiveFilters(), $canViewProfits, $this->record);
                    }),
                Actions\Action::make('exportItemTransactionsCsv')
                    ->label('CSV تفاصيل الأصناف')
                    ->icon('heroicon-o-list-bullet')
                    ->action(function (): StreamedResponse {
                        $service = app(CustomerWithdrawalsReportService::class);
                        $canViewProfits = auth()->user()?->can('view_profits_customer', Customer::class) ?? false;

                        return $service->streamItemTransactionsCsv($this->getActiveFilters(), $canViewProfits, $this->record);
                    }),
            ])
                ->label('تصدير CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->button(),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        $service = app(CustomerWithdrawalsReportService::class);
        $filters = $this->getActiveFilters();
        $summary = $service->getCustomerPeriodSummary($this->record, $filters);
        $canViewProfits = auth()->user()?->can('view_profits_customer', Customer::class) ?? false;

        return $infolist
            ->schema([
                Section::make('بيانات العميل')
                    ->schema([
                        TextEntry::make('name')->label('اسم العميل'),
                        TextEntry::make('phone')->label('رقم الهاتف'),
                        TextEntry::make('whatsapp')->label('رقم الواتساب')->placeholder('-'),
                        TextEntry::make('area.name')->label('المنطقة')->placeholder('-'),
                        TextEntry::make('businessType.name')->label('نوع النشاط')->placeholder('-'),
                        TextEntry::make('address')->label('العنوان')->columnSpanFull(),
                    ])
                    ->columns([
                        'default' => 1,
                        'sm' => 2,
                        'lg' => 3,
                    ]),

                Section::make('ملخص المسحوبات — ' . $service->formatPeriodLabel($filters))
                    ->description(
                        'صافي المسحوبات = المسحوبات الإجمالية - الخصومات - المرتجعات · الملغى للعلم فقط'
                        . ($filters['has_product_filter'] ? ' · الخصومات موزعة نسبياً حسب الأصناف المحددة' : '')
                    )
                    ->schema([
                        TextEntry::make('period_orders_count')
                            ->label('عدد الطلبات')
                            ->state(number_format($summary['orders_count'])),
                        TextEntry::make('period_net_qty')
                            ->label('صافي الكمية')
                            ->state($summary['net_qty_display']),
                        TextEntry::make('period_last_order')
                            ->label('آخر طلب في الفترة')
                            ->state($summary['last_order_at'] ?? '-'),
                        TextEntry::make('period_gross')
                            ->label('إجمالي المسحوبات')
                            ->state(number_format($summary['gross_withdrawals'], 2) . ' ج.م'),
                        TextEntry::make('period_discounts')
                            ->label('الخصومات')
                            ->state(number_format($summary['total_discounts'], 2) . ' ج.م'),
                        TextEntry::make('period_returns')
                            ->label('المرتجعات')
                            ->state(number_format($summary['total_returns'], 2) . ' ج.م')
                            ->color($summary['total_returns'] > 0 ? 'danger' : null),
                        TextEntry::make('period_cancelled')
                            ->label('الملغى (للعلم فقط)')
                            ->state(number_format($summary['total_cancelled'], 2) . ' ج.م'),
                        TextEntry::make('period_net')
                            ->label('صافي المسحوبات')
                            ->state(number_format($summary['net_withdrawals'], 2) . ' ج.م')
                            ->weight('bold')
                            ->color('success'),
                        TextEntry::make('period_net_profit')
                            ->label('صافي الربح')
                            ->state(number_format($summary['net_profit'], 2) . ' ج.م (' . number_format($summary['net_profit_percent'], 2) . '%)')
                            ->visible($canViewProfits),
                    ])
                    ->columns([
                        'default' => 1,
                        'sm' => 2,
                        'lg' => 3,
                    ]),
            ]);
    }

    public function getRelationManagers(): array
    {
        return [];
    }

    protected function getFooterWidgets(): array
    {
        return [];
    }

    public function getFooterWidgetsColumns(): int | string | array
    {
        return 1;
    }
}
