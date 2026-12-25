<?php

namespace App\Filament\Resources;

use App\Enums\OrderStatus;
use App\Filament\Exports\OrderExporter;
use App\Filament\Resources\OrderResource\Pages;
use App\Filament\Resources\OrderResource\RelationManagers;
use App\Models\Driver;
use App\Models\Order;
use App\Services\DriverServices;
use BezhanSalleh\FilamentShield\Contracts\HasShieldPermissions;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Filament\Forms\Components\DateTimePicker;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;

class OrderResource extends Resource implements HasShieldPermissions
{
    protected static ?string $model = Order::class;

    protected static ?string $navigationGroup = 'إدارة المبيعات';
    protected static ?int $navigationSort = 1;
    protected static ?string $navigationIcon = 'heroicon-o-shopping-cart';
    protected static ?string $modelLabel = 'طلب';
    protected static ?string $pluralModelLabel = 'الطلبات';

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('معلومات الطلب')
                    ->schema([
                        TextEntry::make('id')
                            ->label('رقم الطلب'),
                        TextEntry::make('total')
                            ->label('المجموع')
                            ->money('EGP'),
                        TextEntry::make('returns_total')
                            ->label('قيمة المرتجعات')
                            ->money('EGP')
                            ->color(fn ($state): ?string => (float) $state > 0 ? 'danger' : null),
                        TextEntry::make('netTotal')
                            ->label('الصافي')
                            ->money('EGP')
                            ->tooltip('إجمالي الطلب بعد خصم المرتجعات والخصومات'),
                        TextEntry::make('profit')
                            ->label('الربح')
                            ->money('EGP')
                            ->visible(fn() => auth()->user()->can('view_profits_order')),
                        TextEntry::make('netProfit')
                            ->label('صافي الربح')
                            ->money('EGP')
                            ->tooltip('صافي الربح بعد خصم المرتجعات والخصومات')
                            ->visible(fn() => auth()->user()->can('view_profits_order')),
                        TextEntry::make('status')
                            ->label('حالة الطلب')
                            ->badge(),
                        TextEntry::make('brands')
                            ->label('الشركات')
                            ->getStateUsing(function (Order $record) {
                                return $record->items()
                                    ->join('products', 'order_items.product_id', '=', 'products.id')
                                    ->join('brands', 'products.brand_id', '=', 'brands.id')
                                    ->distinct('brands.id')
                                    ->pluck('brands.name')
                                    ->join('، ');
                            }),
                        TextEntry::make('notes')
                            ->label('ملاحظات'),
                        TextEntry::make('created_at')
                            ->label('تاريخ الإنشاء')
                            ->dateTime(),
                        TextEntry::make('updated_at')
                            ->label('آخر تحديث')
                            ->dateTime(),
                    ])->columns(3),

                Section::make('معلومات العميل')
                    ->schema([
                        TextEntry::make('customer.name')
                            ->label('اسم العميل'),
                        TextEntry::make('customer.phone')
                            ->label('رقم الهاتف'),
                        TextEntry::make('customer.email')
                            ->label('البريد الإلكتروني'),
                        TextEntry::make('customer.area.name')
                            ->label('المنطقة'),
                        TextEntry::make('customer.address')
                            ->label('العنوان')
                            ->columnSpanFull(),
                    ])->columns(3),

                Section::make('معلومات التوصيل')
                    ->schema([
                        TextEntry::make('driver.name')
                            ->label('اسم مندوب التسليم'),
                        TextEntry::make('driver.phone')
                            ->label('رقم هاتف مندوب التسليم'),
                        TextEntry::make('delivery_date')
                            ->label('تاريخ التوصيل')
                            ->dateTime(),
                    ])->columns(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query) {
                $query->withCount([
                    'items as brands_count' => function ($query) {
                        $query->join('products', 'order_items.product_id', '=', 'products.id')
                            ->distinct()
                            ->select(\DB::raw('COUNT(DISTINCT products.brand_id)'));
                    }
                ])
                    ->addSelect([
                        'returns_total' => \App\Models\ReturnOrderItem::selectRaw('COALESCE(SUM(total), 0)')
                            ->whereColumn('order_id', 'orders.id'),
                    ])
                    ->with('returnItems');
            })
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('رقم الطلب')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('customer.name')
                    ->label('اسم العميل')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('customer.phone')
                    ->label('رقم الهاتف')
                    ->searchable(),
                Tables\Columns\TextColumn::make('customer.area.name')
                    ->label('المنطقة')
                    ->sortable(),
                Tables\Columns\TextColumn::make('driver.name')
                    ->label('مندوب التسليم')
                    ->sortable(),
                Tables\Columns\TextColumn::make('total')
                    ->label('المجموع')
                    ->money('EGP')
                    ->sortable(),
                Tables\Columns\TextColumn::make('returns_total')
                    ->label('قيمة المرتجعات')
                    ->money('EGP')
                    ->color(fn ($state): ?string => (float) $state > 0 ? 'danger' : null)
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderBy('returns_total', $direction);
                    }),
                Tables\Columns\TextColumn::make('netTotal')
                    ->label('الصافي')
                    ->money('EGP')
                    ->tooltip('إجمالي الطلب بعد خصم المرتجعات والخصومات')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
                        return $query->orderByRaw(
                            "(orders.total - COALESCE((SELECT SUM(total) FROM return_order_items WHERE return_order_items.order_id = orders.id), 0) - orders.discount) {$dir}"
                        );
                    }),
                Tables\Columns\TextColumn::make('brands_count')
                    ->label('عدد الشركات')
                    ->sortable()
                    ->tooltip('عدد الشركات المختلفة في الطلب'),
                Tables\Columns\TextColumn::make('status')
                    ->label('الحالة')
                    ->sortable()
                    ->badge(),
                Tables\Columns\TextColumn::make('notes')
                    ->label('ملاحظات')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('تاريخ الإنشاء')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->multiple()
                    ->options(OrderStatus::class),
                SelectFilter::make('customer.area_id')
                    ->label('المنطقة')
                    ->multiple()
                    ->relationship('customer.area', 'name'),
                Filter::make('created_at')
                    ->form([
                        DateTimePicker::make('created_from')
                            ->format('Y-m-d H:i')
                            ->label('من تاريخ'),
                        DateTimePicker::make('created_until')
                            ->format('Y-m-d H:i')
                            ->label('إلى تاريخ'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        // dd($data);
                        return $query
                            ->when(
                                $data['created_from'],
                                fn(Builder $query, $date): Builder => $query->where('created_at', '>=', $date),
                            )
                            ->when(
                                $data['created_until'],
                                fn(Builder $query, $date): Builder => $query->where('created_at', '<=', $date),
                            );
                    })
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
            ])
            ->headerActions([
                Tables\Actions\Action::make('printPreMidnightDraft')
                    ->label('مسودة إذن صرف (قبل منتصف الليل)')
                    ->icon('heroicon-o-printer')
                    ->color('warning')
                    ->visible(function (): bool {
                        $user = auth()->user();

                        return (bool) $user && (
                            $user->can('print_draft_issue::note')
                            || $user->can('create_issue::note')
                            || $user->can('view_any_issue::note')
                        );
                    })
                    ->modalHeading('طباعة مسودة إذن صرف قبل منتصف الليل')
                    ->modalDescription('لا تقوم هذه المسودة بخصم المخزون أو تغيير حالة الطلبات.')
                    ->modalSubmitActionLabel('فتح المسودة للطباعة')
                    ->form([
                        Forms\Components\Select::make('area_ids')
                            ->label('المناطق')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->options(function (): array {
                                $user = auth()->user();
                                $query = \App\Models\Area::query()->orderBy('name');
                                $userAreaIds = $user?->areas()->pluck('areas.id')->all() ?? [];

                                if (! empty($userAreaIds)) {
                                    $query->whereIn('id', $userAreaIds);
                                }

                                return $query->pluck('name', 'id')->all();
                            })
                            ->helperText('اتركه فارغاً لتضمين جميع المناطق المتاحة لك'),
                        Forms\Components\Select::make('brand_ids')
                            ->label('العلامات التجارية')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->options(fn (): array => \App\Models\Brand::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->helperText('اتركه فارغاً لتضمين جميع العلامات التجارية'),
                        Forms\Components\TimePicker::make('cutoff_time')
                            ->label('وقت القطع (بتوقيت القاهرة)')
                            ->seconds(false)
                            ->helperText('اتركه فارغاً لتضمين جميع طلبات اليوم حتى لحظة الطباعة'),
                    ])
                    ->action(function (array $data, $livewire): void {
                        $params = array_filter([
                            'area_ids' => ! empty($data['area_ids']) ? array_values($data['area_ids']) : null,
                            'brand_ids' => ! empty($data['brand_ids']) ? array_values($data['brand_ids']) : null,
                            'cutoff_time' => filled($data['cutoff_time'] ?? null) ? $data['cutoff_time'] : null,
                        ], fn ($value) => $value !== null);

                        $url = route('issue-notes.pre-midnight-draft.print', $params);

                        $livewire->js('window.open(' . \Illuminate\Support\Js::from($url) . ', "_blank");');

                        Notification::make()
                            ->title('تم تجهيز مسودة إذن الصرف للطباعة')
                            ->body('إذا لم تُفتح نافذة الطباعة تلقائياً، استخدم الزر أدناه.')
                            ->warning()
                            ->actions([
                                \Filament\Notifications\Actions\Action::make('openDraft')
                                    ->label('فتح المسودة')
                                    ->url($url, shouldOpenInNewTab: true),
                            ])
                            ->send();
                    }),
                Tables\Actions\ExportAction::make()
                    ->label('تصدير')
                    ->exporter(OrderExporter::class),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\ExportBulkAction::make()
                        ->exporter(OrderExporter::class),
                    Tables\Actions\BulkAction::make('assignToDriver')
                        ->label('تعيين مندوب تسليم')
                        ->icon('heroicon-o-truck')
                        ->form([
                            Forms\Components\Select::make('driver_id')
                                ->label('مندوب التسليم')
                                ->options(Driver::driversOnly()->select(['id', 'name'])->get()->pluck('name', 'id'))
                                ->required()
                        ])
                        ->action(function ($records, array $data, $action) {
                            $filteredRecords = $records->filter(
                                fn($order) => $order->isAssinalbeToDriver
                            );

                            if ($filteredRecords->count() !== $records->count()) {
                                $action->failureNotification(
                                    Notification::make()
                                        ->title(
                                            'لا يمكن تعيين مندوب تسليم للطلبات المحددة'
                                        )
                                        ->danger()
                                        ->send()
                                )->halt()->failure();
                            }
                            app(DriverServices::class)->assignOrdersToDriver($records, $data['driver_id']);
                        })
                        ->deselectRecordsAfterCompletion()
                        ->requiresConfirmation()
                        ->modalHeading('تعيين مندوب تسليم للطلبات المحددة')
                        ->modalSubmitActionLabel('تعيين'),

                    Tables\Actions\BulkAction::make('printPreMidnightDraftBulk')
                        ->label('طباعة مسودة إذن صرف للمحدد')
                        ->icon('heroicon-o-printer')
                        ->color('warning')
                        ->visible(function (): bool {
                            $user = auth()->user();

                            return (bool) $user && (
                                $user->can('print_draft_issue::note')
                                || $user->can('create_issue::note')
                                || $user->can('view_any_issue::note')
                            );
                        })
                        ->action(function ($records, $livewire): void {
                            $eligibleIds = $records
                                ->filter(fn (Order $order) => $order->isPreMidnightDraftEligible)
                                ->pluck('id')
                                ->map(fn ($id) => (int) $id)
                                ->unique()
                                ->values()
                                ->all();

                            if (empty($eligibleIds)) {
                                Notification::make()
                                    ->title('لا توجد طلبات مؤهلة للطباعة كمسودة')
                                    ->body('يجب أن تكون الطلبات المحددة من اليوم (بتوقيت القاهرة)، بحالة قيد الانتظار، وبدون إذن صرف.')
                                    ->danger()
                                    ->send();

                                return;
                            }

                            $skippedCount = $records->count() - count($eligibleIds);

                            if (count($eligibleIds) > 100) {
                                $token = (string) \Illuminate\Support\Str::uuid();
                                \Illuminate\Support\Facades\Cache::put(
                                    \App\Http\Controllers\DraftIssueNotePrintController::CACHE_PREFIX . $token,
                                    [
                                        'orders' => $eligibleIds,
                                        'user_id' => auth()->id(),
                                    ],
                                    now()->addMinutes(30)
                                );
                                $url = route('issue-notes.pre-midnight-draft.print', ['token' => $token]);
                            } else {
                                $url = route('issue-notes.pre-midnight-draft.print', ['orders' => implode(',', $eligibleIds)]);
                            }

                            $livewire->js('window.open(' . \Illuminate\Support\Js::from($url) . ', "_blank");');

                            $body = 'تم تجهيز المسودة لعدد ' . count($eligibleIds) . ' طلب.';
                            if ($skippedCount > 0) {
                                $body .= ' تم استبعاد ' . $skippedCount . ' طلب غير مؤهل.';
                            }

                            Notification::make()
                                ->title('تم تجهيز مسودة إذن الصرف للطباعة')
                                ->body($body)
                                ->warning()
                                ->actions([
                                    \Filament\Notifications\Actions\Action::make('openDraft')
                                        ->label('فتح المسودة')
                                        ->url($url, shouldOpenInNewTab: true),
                                ])
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    Tables\Actions\BulkAction::make('createIssueNote')
                        ->label('إنشاء اذن صرف')
                        ->icon('heroicon-o-document-text')
                        ->action(function ($records, $action) {
                            $filteredRecords = $records->filter(
                                fn($order) => $order->isAbleToMakeIssueNote
                            );

                            if ($filteredRecords->count() !== $records->count()) {
                                $action->failureNotification(
                                    Notification::make()
                                        ->title(
                                            'لا يمكن إنشاء إذن صرف للطلبات المحددة'
                                        )
                                        ->danger()
                                        ->send()
                                )->halt()->failure();
                            }

                            $issueNote = \App\Models\IssueNote::create([
                                'officer_id' => auth()->id(),
                                'status' => \App\Enums\InvoiceStatus::DRAFT,
                                'note_type' => \App\Enums\IssueNoteType::ORDERS,
                                'total' => 0,
                            ]);

                            app(\App\Services\IssueNoteServices::class)
                                ->fromOrders($issueNote, $records);
                            $records->fresh()->each(fn($order) => notifyCustomerWithOrderStatus($order));
                            return redirect()->to(IssueNoteResource::getUrl('edit', ['record' => $issueNote]));
                        })
                        ->deselectRecordsAfterCompletion()
                        ->requiresConfirmation()
                        ->modalHeading('إنشاء اذن صرف للطلبات المحددة')
                        ->modalSubmitActionLabel('إنشاء'),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ItemsRelationManager::class,
            RelationManagers\ReturnItemsRelationManager::class,
            RelationManagers\CancelledItemsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'view' => Pages\ViewOrder::route('/{record}'),
        ];
    }

    public static function getPermissionPrefixes(): array
    {
        return [
            'view',
            'view_any',
            'create',
            'update',
            'delete',
            'delete_any',
            'view_report',
            'view_profits',
        ];
    }
}
