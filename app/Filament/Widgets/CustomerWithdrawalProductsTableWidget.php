<?php

namespace App\Filament\Widgets;

use App\Filament\Exports\CustomerWithdrawalProductsExporter;
use App\Models\Customer;
use App\Models\Product;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Filament\Tables;
use Filament\Tables\Actions\ExportAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

class CustomerWithdrawalProductsTableWidget extends BaseWidget
{
    protected int | string | array $columnSpan = 'full';

    protected static ?string $heading = 'تفاصيل الأصناف المسحوبة';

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

        return $table
            ->query(function () use ($service): Builder {
                if (! $this->record instanceof Customer) {
                    return Product::query()->whereRaw('1 = 0');
                }

                $filters = $service->parseFilters($this->filterState, auth()->user());

                return $service->getCustomerProductsQuery($this->record, $filters);
            })
            ->defaultSort('net_total', 'desc')
            ->columns([
                TextColumn::make('name')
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
                TextColumn::make('orders_count')
                    ->label('الفواتير')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('gross_qty')
                    ->label('المسحوب')
                    ->getStateUsing(fn (Product $record): string => $service->formatQuantity(
                        (int) ($record->gross_packets ?? 0),
                        (int) ($record->gross_pieces ?? 0),
                    )),
                TextColumn::make('return_qty')
                    ->label('المرتجع')
                    ->getStateUsing(fn (Product $record): string => $service->formatQuantity(
                        (int) ($record->return_packets ?? 0),
                        (int) ($record->return_pieces ?? 0),
                    ))
                    ->color(fn (Product $record): ?string => ((int) ($record->return_packets ?? 0) > 0 || (int) ($record->return_pieces ?? 0) > 0) ? 'danger' : null),
                TextColumn::make('net_qty')
                    ->label('صافي الكمية')
                    ->getStateUsing(fn (Product $record): string => $service->formatQuantity(
                        (int) ($record->net_packets ?? 0),
                        (int) ($record->net_pieces ?? 0),
                    ))
                    ->weight('semibold'),
                TextColumn::make('gross_total')
                    ->label('إجمالي المسحوبات')
                    ->money('EGP')
                    ->sortable(),
                TextColumn::make('prorated_discount')
                    ->label('الخصم النسبي')
                    ->money('EGP')
                    ->sortable(),
                TextColumn::make('return_total')
                    ->label('قيمة المرتجعات')
                    ->money('EGP')
                    ->color(fn ($state): ?string => (float) $state > 0 ? 'danger' : null)
                    ->sortable(),
                TextColumn::make('cancelled_total')
                    ->label('قيمة الملغى')
                    ->money('EGP')
                    ->tooltip('للعلم فقط — لا يُخصم من صافي المسحوبات')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                TextColumn::make('net_total')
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
            ])
            ->headerActions([
                ExportAction::make()
                    ->label('تصدير الأصناف')
                    ->exporter(CustomerWithdrawalProductsExporter::class),
            ])
            ->emptyStateHeading('لا توجد أصناف مسحوبة')
            ->emptyStateDescription('لا توجد حركات أصناف مطابقة للفترة والفلاتر المحددة.');
    }
}
