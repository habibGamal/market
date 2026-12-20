<?php

namespace App\Filament\Resources\Reports;

use App\Enums\OrderStatus;
use App\Filament\Exports\CustomerWithdrawalsSummaryExporter;
use App\Filament\Resources\Reports\CustomerWithdrawalsReportResource\Pages;
use App\Filament\Resources\Reports\CustomerWithdrawalsReportResource\Pages\ListCustomerWithdrawalsReports;
use App\Filament\Widgets\CustomerWithdrawalsStatsOverview;
use App\Models\Area;
use App\Models\Brand;
use App\Models\BusinessType;
use App\Models\Category;
use App\Models\City;
use App\Models\Customer;
use App\Models\Gov;
use App\Models\Product;
use App\Services\Reports\CustomerWithdrawalsReportService;
use BezhanSalleh\FilamentShield\Contracts\HasShieldPermissions;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\ExportAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Js;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerWithdrawalsReportResource extends Resource implements HasShieldPermissions
{
    protected static ?string $model = Customer::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static ?string $navigationGroup = 'إدارة المبيعات';

    protected static ?int $navigationSort = 12;

    protected static ?string $slug = 'reports/customer-withdrawals';

    protected static ?string $modelLabel = 'تفاصيل مسحوبات عميل';

    protected static ?string $pluralModelLabel = 'تفاصيل مسحوبات العملاء';

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('view_report_customer_withdrawals_customer', Customer::class) ?? false;
    }

    public static function canView(Model $record): bool
    {
        return auth()->user()?->can('view_report_customer_withdrawals_customer', Customer::class) ?? false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        $service = app(CustomerWithdrawalsReportService::class);
        $canViewProfits = fn (): bool => auth()->user()?->can('view_profits_customer', Customer::class) ?? false;

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['area:id,name', 'businessType:id,name']))
            ->defaultSort('net_withdrawals', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label('العميل')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('customers.name', 'like', "%{$search}%"))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('customers.name', $direction)),
                TextColumn::make('phone')
                    ->label('رقم الهاتف')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('customers.phone', 'like', "%{$search}%"))
                    ->toggleable(),
                TextColumn::make('area.name')
                    ->label('المنطقة')
                    ->placeholder('-')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderBy(
                            Area::select('name')->whereColumn('areas.id', 'customers.area_id')->limit(1),
                            $direction
                        )),
                TextColumn::make('businessType.name')
                    ->label('نوع النشاط')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('orders_count')
                    ->label('عدد الطلبات')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('net_qty')
                    ->label('صافي الكمية')
                    ->getStateUsing(fn (Customer $record): string => $service->formatQuantity(
                        (int) ($record->net_packets_qty ?? 0),
                        (int) ($record->net_pieces_qty ?? 0),
                    )),
                TextColumn::make('gross_withdrawals')
                    ->label('إجمالي المسحوبات')
                    ->money('EGP')
                    ->sortable(),
                TextColumn::make('total_discounts')
                    ->label('الخصومات')
                    ->money('EGP')
                    ->sortable(),
                TextColumn::make('total_returns')
                    ->label('المرتجعات')
                    ->money('EGP')
                    ->color(fn ($state): ?string => (float) $state > 0 ? 'danger' : null)
                    ->sortable(),
                TextColumn::make('total_cancelled')
                    ->label('الملغى')
                    ->money('EGP')
                    ->tooltip('للعلم فقط — لا يُخصم من صافي المسحوبات')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                TextColumn::make('net_withdrawals')
                    ->label('صافي المسحوبات')
                    ->money('EGP')
                    ->weight('bold')
                    ->color('success')
                    ->sortable(),
                TextColumn::make('net_profit')
                    ->label('صافي الربح')
                    ->money('EGP')
                    ->visible($canViewProfits)
                    ->sortable(),
                TextColumn::make('net_profit_percent')
                    ->label('نسبة صافي الربح')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 2) . '%')
                    ->visible($canViewProfits)
                    ->sortable(),
                TextColumn::make('last_order_at')
                    ->label('آخر طلب')
                    ->placeholder('-')
                    ->formatStateUsing(fn ($state): string => $state
                        ? Carbon::parse($state)->setTimezone(CustomerWithdrawalsReportService::TIMEZONE)->format('Y-m-d h:i A')
                        : '-')
                    ->sortable(),
            ])
            ->filters([
                Filter::make('report_filter')
                    ->columnSpanFull()
                    ->form([
                        Forms\Components\Grid::make([
                            'default' => 1,
                            'sm' => 2,
                            'lg' => 3,
                        ])
                            ->schema([
                                Forms\Components\Select::make('date_range')
                                    ->label('الفترة')
                                    ->options(CustomerWithdrawalsReportService::dateRangeOptions())
                                    ->default(CustomerWithdrawalsReportService::RANGE_THIS_MONTH)
                                    ->live(),
                                Forms\Components\DatePicker::make('start_date')
                                    ->label('من تاريخ (القاهرة)')
                                    ->visible(fn (Get $get): bool => $get('date_range') === CustomerWithdrawalsReportService::RANGE_CUSTOM),
                                Forms\Components\DatePicker::make('end_date')
                                    ->label('إلى تاريخ (القاهرة)')
                                    ->visible(fn (Get $get): bool => $get('date_range') === CustomerWithdrawalsReportService::RANGE_CUSTOM),
                                Forms\Components\Select::make('return_date_basis')
                                    ->label('أساس تاريخ المرتجعات')
                                    ->options(CustomerWithdrawalsReportService::returnDateBasisOptions())
                                    ->default(CustomerWithdrawalsReportService::BASIS_ORDER_DATE),
                                Forms\Components\Select::make('status')
                                    ->label('حالات الطلب')
                                    ->multiple()
                                    ->options(OrderStatus::toSelectArray())
                                    ->helperText('اتركه فارغاً لاستخدام الافتراضي (غير الملغاة)'),
                                Forms\Components\Select::make('customer_id')
                                    ->label('العميل')
                                    ->multiple()
                                    ->searchable()
                                    ->getSearchResultsUsing(function (string $search): array {
                                        $query = Customer::query()
                                            ->withTrashed()
                                            ->where(function (Builder $q) use ($search): void {
                                                $q->where('name', 'like', "%{$search}%")
                                                    ->orWhere('phone', 'like', "%{$search}%");
                                            });

                                        $userAreaIds = auth()->user()?->areas()->pluck('areas.id')->all() ?? [];
                                        if (! empty($userAreaIds)) {
                                            $query->whereIn('area_id', $userAreaIds);
                                        }

                                        return $query->limit(50)->pluck('name', 'id')->all();
                                    })
                                    ->getOptionLabelsUsing(function (array $values): array {
                                        $query = Customer::query()
                                            ->withTrashed()
                                            ->whereIn('id', $values);

                                        $userAreaIds = auth()->user()?->areas()->pluck('areas.id')->all() ?? [];
                                        if (! empty($userAreaIds)) {
                                            $query->whereIn('area_id', $userAreaIds);
                                        }

                                        return $query->pluck('name', 'id')->all();
                                    }),
                                Forms\Components\Select::make('area_id')
                                    ->label('المنطقة')
                                    ->multiple()
                                    ->searchable()
                                    ->preload()
                                    ->options(function (): array {
                                        $user = auth()->user();
                                        $query = Area::query()->orderBy('name');
                                        $userAreaIds = $user?->areas()->pluck('areas.id')->all() ?? [];
                                        if (! empty($userAreaIds)) {
                                            $query->whereIn('id', $userAreaIds);
                                        }

                                        return $query->pluck('name', 'id')->all();
                                    }),
                                Forms\Components\Select::make('gov_id')
                                    ->label('المحافظة')
                                    ->multiple()
                                    ->searchable()
                                    ->preload()
                                    ->options(fn (): array => Gov::query()->orderBy('name')->pluck('name', 'id')->all()),
                                Forms\Components\Select::make('city_id')
                                    ->label('المدينة')
                                    ->multiple()
                                    ->searchable()
                                    ->preload()
                                    ->options(fn (): array => City::query()->orderBy('name')->pluck('name', 'id')->all()),
                                Forms\Components\Select::make('business_type_id')
                                    ->label('نوع النشاط')
                                    ->multiple()
                                    ->searchable()
                                    ->preload()
                                    ->options(fn (): array => BusinessType::query()->orderBy('name')->pluck('name', 'id')->all()),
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
                    ->baseQuery(function (Builder $query, array $data, $livewire) use ($service): Builder {
                        $activeTab = $livewire instanceof ListCustomerWithdrawalsReports
                            ? ($livewire->activeTab ?? CustomerWithdrawalsReportService::TAB_WITHDRAWING)
                            : CustomerWithdrawalsReportService::TAB_ALL;

                        $filters = $service->parseFilters(
                            array_merge($data, ['tab' => $activeTab]),
                            auth()->user()
                        );

                        return $service->applySummaryQuery($query, $filters);
                    })
                    ->indicateUsing(function (array $data) use ($service): array {
                        $filters = $service->parseFilters($data, auth()->user());
                        $indicators = [
                            Indicator::make('الفترة: ' . $service->formatPeriodLabel($filters))
                                ->removable(false),
                        ];

                        if ($filters['return_date_basis'] === CustomerWithdrawalsReportService::BASIS_RETURN_DATE) {
                            $indicators[] = Indicator::make('أساس المرتجعات: تاريخ المرتجع');
                        }

                        if (! empty($filters['brand_id'])) {
                            $indicators[] = Indicator::make('علامات تجارية: ' . count($filters['brand_id']));
                        }

                        if (! empty($filters['category_id'])) {
                            $indicators[] = Indicator::make('فئات: ' . count($filters['category_id']));
                        }

                        if (! empty($filters['product_id'])) {
                            $indicators[] = Indicator::make('منتجات: ' . count($filters['product_id']));
                        }

                        if (! empty($filters['area_id'])) {
                            $indicators[] = Indicator::make('مناطق: ' . count($filters['area_id']));
                        }

                        return $indicators;
                    }),
                TrashedFilter::make()
                    ->label('العملاء المحذوفون'),
            ])
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns([
                'default' => 1,
                'sm' => 2,
                'lg' => 3,
            ])
            ->headerActions([
                ExportAction::make()
                    ->label('تصدير الملخص')
                    ->exporter(CustomerWithdrawalsSummaryExporter::class),
                Tables\Actions\Action::make('exportDetailedCsv')
                    ->label('تصدير CSV تفصيلي')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->modalHeading('تصدير ملف CSV تفصيلي (UTF-8)')
                    ->modalSubmitActionLabel('تحميل الملف')
                    ->form([
                        Forms\Components\Radio::make('mode')
                            ->label('مستوى التفصيل')
                            ->options([
                                'invoices' => 'الفواتير (فاتورة بفاتورة)',
                                'products' => 'الأصناف (حسب المنتج)',
                            ])
                            ->default('invoices')
                            ->required(),
                    ])
                    ->action(function (array $data, $livewire) use ($service): StreamedResponse {
                        $filters = static::resolveFiltersFromLivewire($livewire);
                        $canViewProfits = auth()->user()?->can('view_profits_customer', Customer::class) ?? false;

                        if ($data['mode'] === 'products') {
                            return $service->streamProductsCsv($filters, $canViewProfits);
                        }

                        return $service->streamInvoicesCsv($filters, $canViewProfits);
                    }),
                Tables\Actions\Action::make('printReport')
                    ->label('طباعة / PDF')
                    ->icon('heroicon-o-printer')
                    ->color('primary')
                    ->modalHeading('طباعة تقرير تفاصيل مسحوبات العملاء')
                    ->modalSubmitActionLabel('فتح للطباعة')
                    ->form([
                        Forms\Components\Radio::make('mode')
                            ->label('نوع التقرير المطبوع')
                            ->options([
                                'summary' => 'ملخص العملاء',
                                'invoices' => 'تفاصيل الفواتير',
                                'products' => 'تفاصيل الأصناف',
                            ])
                            ->default('summary')
                            ->required(),
                    ])
                    ->action(function (array $data, $livewire) use ($service): void {
                        $filters = static::resolveFiltersFromLivewire($livewire);
                        $params = array_merge(['mode' => $data['mode']], $service->toQueryParams($filters));
                        $url = route('reports.customer-withdrawals.print', $params);

                        $livewire->js('window.open(' . Js::from($url) . ', "_blank");');

                        Notification::make()
                            ->title('تم تجهيز التقرير للطباعة')
                            ->body('إذا لم تُفتح نافذة الطباعة تلقائياً، اضغط على الزر أدناه.')
                            ->success()
                            ->actions([
                                \Filament\Notifications\Actions\Action::make('openReport')
                                    ->label('فتح التقرير')
                                    ->url($url, shouldOpenInNewTab: true),
                            ])
                            ->send();
                    }),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->label('التفاصيل')
                    ->url(function (Customer $record, $livewire) use ($service): string {
                        $filters = static::resolveFiltersFromLivewire($livewire);
                        $params = array_merge(['record' => $record->getKey()], $service->toQueryParams($filters));

                        return static::getUrl('view', $params);
                    }),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function resolveFiltersFromLivewire(mixed $livewire): array
    {
        $service = app(CustomerWithdrawalsReportService::class);
        $raw = is_array($livewire->tableFilters['report_filter'] ?? null)
            ? $livewire->tableFilters['report_filter']
            : [];

        $trashedRaw = $livewire->tableFilters['trashed']['value'] ?? null;
        $trashed = match ($trashedRaw) {
            '1' => 'with',
            '0' => 'only',
            default => '',
        };

        $tab = $livewire instanceof ListCustomerWithdrawalsReports
            ? ($livewire->activeTab ?? CustomerWithdrawalsReportService::TAB_WITHDRAWING)
            : CustomerWithdrawalsReportService::TAB_WITHDRAWING;

        return $service->parseFilters(array_merge($raw, [
            'trashed' => $trashed,
            'tab' => $tab,
        ]), auth()->user());
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getWidgets(): array
    {
        return [
            CustomerWithdrawalsStatsOverview::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomerWithdrawalsReports::route('/'),
            'view' => Pages\ViewCustomerWithdrawalsReport::route('/{record}'),
        ];
    }

    public static function getPermissionPrefixes(): array
    {
        return [];
    }
}
