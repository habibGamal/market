<?php

namespace App\Filament\Resources;

use App\Enums\InvoiceStatus;
use App\Filament\Exports\ReturnPurchaseInvoiceExporter;
use App\Filament\Interfaces\InvoiceResource;
use App\Filament\Resources\ReturnPurchaseInvoiceResource\Pages;
use App\Filament\Resources\ReturnPurchaseInvoiceResource\RelationManagers\ItemsRelationManager;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ReturnPurchaseInvoice;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Models\User;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Grid;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Awcodes\TableRepeater\Components\TableRepeater;
use Awcodes\TableRepeater\Header;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\DatePicker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReturnPurchaseInvoiceResource extends InvoiceResource
{
    protected static ?string $model = ReturnPurchaseInvoice::class;

    protected static ?string $navigationGroup = 'إدارة المشتريات';

    protected static ?string $navigationIcon = 'heroicon-o-arrow-uturn-left';

    protected static ?string $modelLabel = 'فاتورة مرتجع مشتريات';

    protected static ?string $pluralModelLabel = 'فواتير مرتجع المشتريات';

    public static function csvTitles(): array
    {
        return [
            'product_id' => 'الرقم المرجعي للمنتج',
            'product_name' => 'المنتج',
            'packets_quantity' => 'عدد العبوات',
            'piece_quantity' => 'عدد القطع',
            'packet_cost' => 'سعر العبوة',
            'release_date' => 'تاريخ الانتاج',
            'total' => 'الإجمالي',
        ];
    }

    public static function importStockProductsByBrandAction(): Actions\Action
    {
        return Actions\Action::make('select_stock_products')
            ->label('إضافة مجموعة من المنتجات')
            ->modal()
            ->form(function () {
                $brands = Brand::query()
                    ->select(['id', 'name'])
                    ->whereHas(
                        'products.stockItems',
                        fn ($query) => $query->whereColumn('piece_quantity', '>', 'unavailable_quantity')
                    )
                    ->with([
                        'products' => fn ($query) => $query
                            ->select(['id', 'name', 'brand_id', 'packet_to_piece'])
                            ->whereHas(
                                'stockItems',
                                fn ($stockQuery) => $stockQuery->whereColumn('piece_quantity', '>', 'unavailable_quantity')
                            )
                            ->withSum(
                                [
                                    'stockItems as available_pieces' => fn ($stockQuery) => $stockQuery
                                        ->whereColumn('piece_quantity', '>', 'unavailable_quantity'),
                                ],
                                DB::raw('stock_items.piece_quantity - stock_items.unavailable_quantity')
                            )
                            ->orderBy('name'),
                    ])
                    ->orderBy('name')
                    ->get();

                if ($brands->isEmpty()) {
                    return [
                        Forms\Components\Placeholder::make('no_stock')
                            ->hiddenLabel()
                            ->content('لا توجد منتجات متوفرة في المخزن حالياً.'),
                    ];
                }

                return [
                    Forms\Components\TextInput::make('brand_search')
                        ->label('بحث عن علامة تجارية أو منتج')
                        ->placeholder('اكتب اسم العلامة التجارية أو المنتج...')
                        ->prefixIcon('heroicon-o-magnifying-glass')
                        ->live(debounce: 300)
                        ->dehydrated(false)
                        ->columnSpanFull(),
                    Section::make('المنتجات المتوفرة بالمخزن')
                        ->columns(4)
                        ->schema(
                            $brands->map(function (Brand $brand) {
                                $options = [];
                                $searchableNames = [mb_strtolower($brand->name)];

                                foreach ($brand->products as $product) {
                                    $availablePieces = max(0, (int) ($product->available_pieces ?? 0));
                                    $packetToPiece = max(1, (int) $product->packet_to_piece);
                                    $packets = intdiv($availablePieces, $packetToPiece);
                                    $pieces = $availablePieces % $packetToPiece;

                                    $stockLabel = $pieces > 0
                                        ? "{$packets} عبوة و {$pieces} قطعة"
                                        : "{$packets} عبوة";

                                    $options[$product->id] = "{$product->name} ({$stockLabel})";
                                    $searchableNames[] = mb_strtolower($product->name);
                                }

                                return Section::make($brand->name)
                                    ->schema([
                                        Forms\Components\CheckboxList::make("brand_{$brand->id}")
                                            ->hiddenLabel()
                                            ->options($options)
                                            ->bulkToggleable(),
                                    ])
                                    ->collapsed()
                                    ->columnSpan(1)
                                    ->visible(function (Get $get) use ($searchableNames): bool {
                                        $search = mb_strtolower(trim((string) ($get('brand_search') ?? '')));

                                        if ($search === '') {
                                            return true;
                                        }

                                        foreach ($searchableNames as $name) {
                                            if (str_contains($name, $search)) {
                                                return true;
                                            }
                                        }

                                        return false;
                                    });
                            })->all()
                        ),
                ];
            })
            ->action(function (array $data, Get $get, Set $set): void {
                $productIds = collect($data)
                    ->flatten()
                    ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                if (empty($productIds)) {
                    return;
                }

                self::appendStockBackedProductsToItems($productIds, $get, $set);
            })
            ->modalSubmitActionLabel('إضافة المنتجات');
    }

    /**
     * Expand selected product IDs into stock-backed batch rows without mutating existing repeater keys.
     *
     * @param array<int> $productIds
     */
    protected static function appendStockBackedProductsToItems(array $productIds, Get $get, Set $set): void
    {
        $productIds = collect($productIds)
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($productIds)) {
            return;
        }

        // Load products and available batches in exactly two queries to avoid N+1 and Product::$appends overhead.
        $products = Product::query()
            ->select(['id', 'name', 'packet_cost', 'packet_to_piece'])
            ->whereIn('id', $productIds)
            ->with([
                'stockItems' => fn ($query) => $query
                    ->select(['id', 'product_id', 'piece_quantity', 'unavailable_quantity', 'release_date'])
                    ->whereColumn('piece_quantity', '>', 'unavailable_quantity')
                    ->orderBy('release_date'),
            ])
            ->get()
            ->keyBy('id');

        $existingItems = $get('items');
        if (! is_array($existingItems)) {
            $existingItems = [];
        }

        $existingKeys = [];
        foreach ($existingItems as $item) {
            if (! is_array($item) || empty($item['product_id']) || empty($item['release_date'])) {
                continue;
            }

            $normalizedDate = Carbon::parse($item['release_date'])->toDateString();
            $existingKeys[$item['product_id'] . '_' . $normalizedDate] = true;
        }

        $addedCount = 0;
        $skippedCount = 0;
        $outOfStockNames = [];

        foreach ($productIds as $productId) {
            $product = $products->get($productId);
            if (! $product) {
                continue;
            }

            if ($product->stockItems->isEmpty()) {
                $outOfStockNames[] = $product->name;
                continue;
            }

            $packetToPiece = max(1, (int) $product->packet_to_piece);

            foreach ($product->stockItems as $stockItem) {
                $availablePieces = (int) $stockItem->piece_quantity - (int) $stockItem->unavailable_quantity;
                if ($availablePieces <= 0) {
                    continue;
                }

                $releaseDate = Carbon::parse($stockItem->release_date)->toDateString();
                $dedupeKey = $product->id . '_' . $releaseDate;

                if (isset($existingKeys[$dedupeKey])) {
                    $skippedCount++;
                    continue;
                }

                $packetsQuantity = intdiv($availablePieces, $packetToPiece);
                $pieceQuantity = $availablePieces % $packetToPiece;

                $existingItems[(string) Str::uuid()] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'product_packet_to_piece' => $packetToPiece,
                    'packets_quantity' => $packetsQuantity,
                    'piece_quantity' => $pieceQuantity,
                    'packet_cost' => $product->packet_cost,
                    'release_date' => $releaseDate,
                ];

                $existingKeys[$dedupeKey] = true;
                $addedCount++;
            }
        }

        if ($addedCount > 0) {
            $set('items', $existingItems);

            $title = "تمت إضافة {$addedCount} صنف";
            if ($skippedCount > 0) {
                $title .= " (تم تخطي {$skippedCount} مكرر)";
            }

            Notification::make()
                ->success()
                ->title($title)
                ->send();
        } elseif ($skippedCount > 0 && empty($outOfStockNames)) {
            Notification::make()
                ->info()
                ->title("تم تخطي {$skippedCount} صنف مضاف مسبقاً")
                ->send();
        }

        if (! empty($outOfStockNames)) {
            Notification::make()
                ->warning()
                ->title('لا يوجد مخزون متاح')
                ->body('المنتجات التالية بدون مخزون متاح: ' . implode('، ', $outOfStockNames))
                ->send();
        }
    }

    public static function form(Form $form): Form
    {
        return $form
            ->extraAttributes([
                'x-data' => "{
                    computeItemTotal(e) {
                        const index = e.getAttribute('id').replace('data.items.','').replace('.total','');
                        const item = \$wire.data.items[index];
                        if(!item) return 0;
                        const packetCost = parseFloat(item.packet_cost || 0);
                        const packetsQuantity = parseFloat(item.packets_quantity || 0);
                        const pieceQuantity = parseFloat(item.piece_quantity || 0);
                        const packetToPiece = item.product_packet_to_piece || 1;

                        const totalPackets = packetsQuantity + (pieceQuantity / packetToPiece);
                        return (totalPackets * packetCost).toFixed(2);
                    },
                    computeInvoiceTotal() {
                        const items = Object.values(Object.assign({},\$wire.data.items));
                        return parseFloat(items.reduce((acc, item) => {
                            const packetCost = parseFloat(item.packet_cost || 0);
                            const packetsQuantity = parseFloat(item.packets_quantity || 0);
                            const pieceQuantity = parseFloat(item.piece_quantity || 0);
                            const packetToPiece = item.product_packet_to_piece || 1;

                            const totalPackets = packetsQuantity + (pieceQuantity / packetToPiece);
                            return acc + (totalPackets * packetCost);
                        }, 0)).toFixed(2);
                    }
                }",
            ])
            ->schema([
                Grid::make(4)
                    ->schema([
                        self::invoiceIdPlaceholder(),
                        self::invoiceDatePlaceholder(),
                        self::updatedAtPlaceholder(),
                        self::officerPlaceholder(),
                        self::totalPlaceholder(),
                        self::statusDisplayPlaceholder(),
                        Forms\Components\Hidden::make('status')
                            ->default(InvoiceStatus::DRAFT->value),
                        self::notesTextarea(),
                    ]),
                Section::make('بيانات المورد')
                    ->schema([
                        Select::make('supplier_id')
                            ->label('المورد')
                            ->options(function () {
                                return Supplier::all()->mapWithKeys(function ($supplier) {
                                    $label = $supplier->name;
                                    if ($supplier->company_name) {
                                        $label .= ' - ' . $supplier->company_name;
                                    }
                                    return [$supplier->id => $label];
                                });
                            })
                            ->searchable(['name', 'company_name'])
                            ->required()
                    ]),
                Section::make('المنتجات')
                    ->columns(6)
                    ->schema([
                        Select::make('product_id')
                            ->hiddenLabel()
                            ->searchable(['name', 'barcode'])
                            ->searchDebounce(200)
                            ->autofocus()
                            ->getSearchResultsUsing(
                                fn (string $search): array => Product::query()
                                    ->where(function ($query) use ($search) {
                                        $query->where('name', 'like', "%{$search}%")
                                            ->orWhere('barcode', 'like', "%{$search}%");
                                    })
                                    ->whereHas(
                                        'stockItems',
                                        fn ($query) => $query->whereColumn('piece_quantity', '>', 'unavailable_quantity')
                                    )
                                    ->limit(10)
                                    ->pluck('name', 'id')
                                    ->toArray()
                            )
                            ->dehydrated(false)
                            ->getOptionLabelUsing(fn ($value): ?string => Product::find($value)?->name)
                            ->reactive()
                            ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                                if (! $state) {
                                    return;
                                }

                                self::appendStockBackedProductsToItems([(int) $state], $get, $set);
                                $set('product_id', null);
                            })
                            ->columnSpan(4),
                        Actions::make([
                            self::importStockProductsByBrandAction(),
                        ])->columnSpan(2),
                    ]),
                TableRepeater::make('items')
                    ->label('عناصر الفاتورة')
                    ->relationship('items', fn($query) => $query->with('product:id,name,packet_to_piece'))
                    ->headers([
                        Header::make('product_name')->label('المنتج')->width('150px'),
                        Header::make('packets_quantity')->label('عدد العبوات')->width('120px'),
                        Header::make('piece_quantity')->label('عدد القطع')->width('120px'),
                        Header::make('packet_cost')->label('سعر العبوة')->width('150px'),
                        Header::make('release_date')->label('تاريخ الإنتاج')->width('150px'),
                        Header::make('total')->label('الإجمالي')->width('150px'),
                    ])
                    ->schema([
                        Forms\Components\Hidden::make('product_id'),
                        Forms\Components\Hidden::make('product_packet_to_piece')->dehydrated(false)
                            ->formatStateUsing(fn($state, $record) => $record && $record->product ? $record->product->packet_to_piece : $state),
                        Forms\Components\TextInput::make('product_name')
                            ->label('المنتج')
                            ->formatStateUsing(fn($state, $record) => $record ? $record->product_name : $state)
                            ->disabled(),
                        Forms\Components\TextInput::make('packets_quantity')
                            ->label('عدد العبوات')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->default(0),
                        Forms\Components\TextInput::make('piece_quantity')
                            ->label('عدد القطع')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->default(0),
                        Forms\Components\TextInput::make('packet_cost')
                            ->label('تكلفة العبوة')
                            ->numeric()
                            ->required()
                            ->minValue(0),
                        DatePicker::make('release_date')
                            ->label('تاريخ الإنتاج')
                            ->disabled()
                            // ->timezone('UTC')
                            ->dehydrated(true)
                            ->required(),
                        Forms\Components\TextInput::make('total')
                            ->label('الإجمالي')
                            ->disabled()
                            ->extraAlpineAttributes([
                                'wire:ignore' => true,
                                ':value' => 'computeItemTotal($el)',
                            ])
                    ])
                    ->columnSpan('full')
                    ->dehydrated(true)
                    ->defaultItems(0)
                    ->addable(false)
                    ->deletable(true)
                    ->reorderable(false)
                    ->cloneable(false)
                    ->columns(7)
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('رقم الفاتورة')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('supplier.name')
                    ->label('المورد')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('supplier.company_name')
                    ->label('اسم الشركة')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('total')
                    ->label('المجموع')
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->label('الحالة')
                    ->sortable(),
                Tables\Columns\TextColumn::make('officer.name')
                    ->label('المسؤول')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('تاريخ الإنشاء')
                    ->dateTime()
                    ->sortable(),
                Tables\Columns\TextColumn::make('notes')
                    ->label('ملاحظات')
                    ->limit(50)
                    ->searchable(),
            ])
            ->filters(static::filters())
            ->headerActions([
                Tables\Actions\ExportAction::make()
                    ->exporter(ReturnPurchaseInvoiceExporter::class),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\ViewAction::make(),
                Tables\Actions\DeleteAction::make()->action(function (ReturnPurchaseInvoice $record, $action) {
                    try {
                        $record->delete();
                    } catch (\Exception $e) {
                        \Filament\Notifications\Notification::make()
                            ->danger()
                            ->title($e->getMessage())
                            ->send();
                    }
                }),
                Tables\Actions\Action::make('view_receipt')
                    ->label('عرض إذن الصرف')
                    ->icon('heroicon-o-document')
                    ->visible(fn(ReturnPurchaseInvoice $record) => $record->issue_note_id !== null)
                    ->url(fn(ReturnPurchaseInvoice $record) => $record->issue_note_id
                        ? IssueNoteResource::getUrl('view', ['record' => $record->issue_note_id])
                        : null),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            \Filament\Infolists\Components\Actions::make([
                printAction(\Filament\Infolists\Components\Actions\Action::make('print')),
            ])->columnSpanFull()
                ->alignEnd(),
            TextEntry::make('id')
                ->label('رقم الفاتورة'),
            TextEntry::make('issue_note_id')
                ->label('إذن الصرف')
                ->formatStateUsing(fn($state) => $state ? $state : 'غير متوفر')
                ->suffixAction(
                    \Filament\Infolists\Components\Actions\Action::make('viewIssueNote')
                        ->label('عرض إذن الصرف')
                        ->url(fn($record) => $record->issue_note_id
                            ? IssueNoteResource::getUrl('view', ['record' => $record->issue_note_id])
                            : null)
                        ->icon('heroicon-m-arrow-top-right-on-square')
                        ->openUrlInNewTab()
                        ->visible(fn($record) => $record->issue_note_id !== null)
                ),
            TextEntry::make('supplier.name')
                ->label('المورد'),
            TextEntry::make('supplier.company_name')
                ->label('اسم الشركة'),
            TextEntry::make('total')
                ->label('المجموع'),
            TextEntry::make('status')
                ->badge()
                ->label('الحالة'),
            TextEntry::make('officer.name')
                ->label('المسؤول'),
            TextEntry::make('created_at')
                ->label('تاريخ الإنشاء')
                ->dateTime(),
            TextEntry::make('updated_at')
                ->label('تاريخ التحديث')
                ->dateTime(),
            TextEntry::make('notes')
                ->label('ملاحظات')
                ->columnSpanFull(),
        ])->columns(3);
    }

    public static function getRelations(): array
    {
        return [
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReturnPurchaseInvoices::route('/'),
            'create' => Pages\CreateReturnPurchaseInvoice::route('/create'),
            'edit' => Pages\EditReturnPurchaseInvoice::route('/{record}/edit'),
            'view' => Pages\ViewReturnPurchaseInvoice::route('/{record}'),
        ];
    }
}
