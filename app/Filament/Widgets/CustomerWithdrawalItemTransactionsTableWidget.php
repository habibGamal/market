<?php

namespace App\Filament\Widgets;

use App\Enums\OrderStatus;
use App\Filament\Exports\CustomerWithdrawalItemTransactionsExporter;
use App\Filament\Resources\OrderResource;
use App\Models\Customer;
use App\Models\OrderItem;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Carbon\Carbon;
use Filament\Tables\Actions\ExportAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

class CustomerWithdrawalItemTransactionsTableWidget extends BaseWidget
{
    protected int | string | array $columnSpan = 'full';

    protected static ?string $heading = 'تفاصيل الأصناف (حسب كل طلب)';

    public ?Model $record = null;

    /**
     * @var array<string, mixed>
     */
    public array $filterState = [];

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
            ->query(function () use ($service): Builder {
                if (! $this->record instanceof Customer) {
                    return OrderItem::query()->whereRaw('1 = 0');
                }

                $filters = $service->parseFilters($this->filterState, auth()->user());

                return $service->getCustomerItemTransactionsQuery($this->record, $filters);
            })
            ->defaultSort('order_created_at', 'desc')
            ->columns([
                TextColumn::make('order_id')
                    ->label('رقم الطلب')
                    ->prefix('#')
                    ->url(fn (OrderItem $record): ?string => $canViewOrder
                        ? OrderResource::getUrl('view', ['record' => $record->order_id])
                        : null)
                    ->openUrlInNewTab()
                    ->color($canViewOrder ? 'primary' : null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('order_items.order_id', $search))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('order_items.order_id', $direction)),
                TextColumn::make('order_created_at')
                    ->label('تاريخ الطلب (القاهرة)')
                    ->formatStateUsing(fn ($state): string => $state
                        ? Carbon::parse($state)->setTimezone(CustomerWithdrawalsReportService::TIMEZONE)->format('Y-m-d h:i A')
                        : '-')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderBy('orders.created_at', $direction)
                        ->orderBy('order_items.id', $direction)),
                TextColumn::make('order_status')
                    ->label('حالة الطلب')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => OrderStatus::tryFrom((string) $state)?->getLabel() ?? (string) ($state ?? '-'))
                    ->color(fn ($state): string | array | null => OrderStatus::tryFrom((string) $state)?->getColor())
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('orders.status', $direction)),
                TextColumn::make('product_name')
                    ->label('المنتج')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('products.name', 'like', "%{$search}%"))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('products.name', $direction)),
                TextColumn::make('brand_name')
                    ->label('العلامة التجارية')
                    ->placeholder('-')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('brands.name', 'like', "%{$search}%"))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('brands.name', $direction)),
                TextColumn::make('category_name')
                    ->label('الفئة')
                    ->placeholder('-')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('categories.name', 'like', "%{$search}%"))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('categories.name', $direction)),
                TextColumn::make('qty')
                    ->label('الكمية')
                    ->getStateUsing(fn (OrderItem $record): string => $service->formatQuantity(
                        (int) ($record->packets_quantity ?? 0),
                        (int) ($record->piece_quantity ?? 0),
                    ))
                    ->weight('semibold'),
                TextColumn::make('packet_price')
                    ->label('سعر العبوة')
                    ->money('EGP')
                    ->sortable(),
                TextColumn::make('piece_price')
                    ->label('سعر القطعة')
                    ->money('EGP')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                TextColumn::make('total')
                    ->label('الإجمالي')
                    ->money('EGP')
                    ->weight('bold')
                    ->color('success')
                    ->sortable(),
                TextColumn::make('profit')
                    ->label('الربح')
                    ->money('EGP')
                    ->visible($canViewProfits)
                    ->sortable(),
            ])
            ->headerActions([
                ExportAction::make()
                    ->label('تصدير تفاصيل الأصناف')
                    ->exporter(CustomerWithdrawalItemTransactionsExporter::class),
            ])
            ->emptyStateHeading('لا توجد حركات أصناف')
            ->emptyStateDescription('لا توجد حركات أصناف مطابقة للفترة والفلاتر المحددة.');
    }
}
