<x-filament-panels::page
    @class([
        'fi-resource-view-record-page',
        'fi-resource-' . str_replace('/', '-', $this->getResource()::getSlug()),
        'fi-resource-record-' . $record->getKey(),
    ])
>
    {{ $this->infolist }}

    <div class="max-w-full overflow-x-auto pb-1">
        <x-filament::tabs label="أقسام تقرير مسحوبات العميل">
            <x-filament::tabs.item
                :active="$this->activeTab === 'aggregated_items'"
                icon="heroicon-m-squares-2x2"
                wire:click="setActiveTab('aggregated_items')"
            >
                الأصناف المجمّعة
            </x-filament::tabs.item>

            <x-filament::tabs.item
                :active="$this->activeTab === 'detailed_items'"
                icon="heroicon-m-list-bullet"
                wire:click="setActiveTab('detailed_items')"
            >
                تفاصيل الأصناف
            </x-filament::tabs.item>

            <x-filament::tabs.item
                :active="$this->activeTab === 'orders'"
                icon="heroicon-m-document-text"
                wire:click="setActiveTab('orders')"
            >
                سجل الفواتير
            </x-filament::tabs.item>
        </x-filament::tabs>
    </div>

    <div class="min-w-0">
        @if ($this->activeTab === 'aggregated_items')
            @livewire(\App\Filament\Widgets\CustomerWithdrawalProductsTableWidget::class, [
                'record' => $record,
                'filterState' => $this->getRawFilterState(),
            ], key('cw-products-' . $record->getKey()))
        @elseif ($this->activeTab === 'detailed_items')
            @livewire(\App\Filament\Widgets\CustomerWithdrawalItemTransactionsTableWidget::class, [
                'record' => $record,
                'filterState' => $this->getRawFilterState(),
            ], key('cw-items-' . $record->getKey()))
        @elseif ($this->activeTab === 'orders')
            @livewire(\App\Filament\Resources\Reports\CustomerWithdrawalsReportResource\RelationManagers\CustomerWithdrawalOrdersRelationManager::class, [
                'ownerRecord' => $record,
                'pageClass' => static::class,
                'filterState' => $this->getRawFilterState(),
            ], key('cw-orders-' . $record->getKey()))
        @endif
    </div>
</x-filament-panels::page>
