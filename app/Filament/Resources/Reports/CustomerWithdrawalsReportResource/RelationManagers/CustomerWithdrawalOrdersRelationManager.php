<?php

namespace App\Filament\Resources\Reports\CustomerWithdrawalsReportResource\RelationManagers;

use App\Filament\Exports\CustomerWithdrawalOrdersExporter;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Actions\ExportAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

class CustomerWithdrawalOrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'orders';

    protected static ?string $title = 'سجل الفواتير';

    protected static ?string $modelLabel = 'فاتورة';

    protected static ?string $pluralModelLabel = 'سجل الفواتير';

    /**
     * @var array<string, mixed>
     */
    public array $filterState = [];

    public function mount(): void
    {
        parent::mount();

        // Preserve filterState passed by the tabbed view page when mounting after filter edits
        if (empty($this->filterState)) {
            $this->filterState = [
                'date_range' => request()->query('date_range', CustomerWithdrawalsReportService::RANGE_THIS_MONTH),
                'start_date' => request()->query('start_date'),
                'end_date' => request()->query('end_date'),
                'brand_id' => (array) request()->query('brand_id', []),
                'category_id' => (array) request()->query('category_id', []),
                'product_id' => (array) request()->query('product_id', []),
                'status' => (array) request()->query('status', []),
                'return_date_basis' => request()->query('return_date_basis', CustomerWithdrawalsReportService::BASIS_ORDER_DATE),
            ];
        }
    }

    #[On('customer-withdrawals-filters-updated')]
    public function onFiltersUpdated(array $filters): void
    {
        $this->filterState = $filters;
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        $service = app(CustomerWithdrawalsReportService::class);
        $canViewProfits = auth()->user()?->can('view_profits_customer') ?? false;
        $canViewOrder = auth()->user()?->can('view_order') ?? false;

        return $table
            ->modifyQueryUsing(function (Builder $query) use ($service): Builder {
                $filters = $service->parseFilters($this->filterState, auth()->user());

                // Qualify columns because Order::driver() is a HasOneThrough join against driver_tasks
                return $service->applyOrdersLedgerToQuery(
                    $query->with(['driver' => fn ($q) => $q->select('users.id', 'users.name')]),
                    $filters
                );
            })
            ->defaultSort('orders.created_at', 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label('رقم الطلب')
                    ->prefix('#')
                    ->url(fn (Order $record): ?string => $canViewOrder
                        ? OrderResource::getUrl('view', ['record' => $record->id])
                        : null)
                    ->openUrlInNewTab()
                    ->color($canViewOrder ? 'primary' : null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('orders.id', $search))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('orders.id', $direction)),
                TextColumn::make('created_at')
                    ->label('تاريخ الطلب (القاهرة)')
                    ->formatStateUsing(fn ($state): string => $state
                        ? \Carbon\Carbon::parse($state)->setTimezone(CustomerWithdrawalsReportService::TIMEZONE)->format('Y-m-d h:i A')
                        : '-')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('orders.created_at', $direction)),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('orders.status', $direction)),
                TextColumn::make('driver.name')
                    ->label('مندوب التسليم')
                    ->placeholder('-'),
                TextColumn::make('items_qty')
                    ->label('صافي الكمية')
                    ->getStateUsing(fn (Order $record): string => $service->formatQuantity(
                        (int) ($record->net_packets_qty ?? 0),
                        (int) ($record->net_pieces_qty ?? 0),
                    )),
                TextColumn::make('gross_total')
                    ->label('إجمالي المسحوبات')
                    ->money('EGP')
                    ->sortable(),
                TextColumn::make('effective_discount')
                    ->label('الخصم')
                    ->money('EGP')
                    ->sortable(),
                TextColumn::make('ledger_returns_total')
                    ->label('المرتجعات')
                    ->money('EGP')
                    ->color(fn ($state): ?string => (float) $state > 0 ? 'danger' : null)
                    ->sortable(),
                TextColumn::make('cancelled_total')
                    ->label('الملغى')
                    ->money('EGP')
                    ->tooltip('للعلم فقط — لا يُخصم من صافي المسحوبات')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                TextColumn::make('ledger_net_total')
                    ->label('صافي المسحوبات')
                    ->money('EGP')
                    ->weight('bold')
                    ->color('success')
                    ->sortable(),
                TextColumn::make('ledger_net_profit')
                    ->label('صافي الربح')
                    ->money('EGP')
                    ->visible($canViewProfits)
                    ->sortable(),
                TextColumn::make('notes')
                    ->label('ملاحظات')
                    ->placeholder('-')
                    ->limit(35)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                ExportAction::make()
                    ->label('تصدير الفواتير')
                    ->exporter(CustomerWithdrawalOrdersExporter::class),
            ])
            ->emptyStateHeading('لا توجد فواتير')
            ->emptyStateDescription('لا توجد فواتير مطابقة للفترة والفلاتر المحددة لهذا العميل.');
    }
}
