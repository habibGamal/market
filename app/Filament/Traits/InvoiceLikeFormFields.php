<?php

namespace App\Filament\Traits;
use App\Enums\InvoiceStatus;
use App\Models\Product;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

trait InvoiceLikeFormFields
{

    /**
     * Create a placeholder for the invoice ID.
     *
     * @return Placeholder
     */
    public static function invoiceIdPlaceholder(): Placeholder
    {
        return Placeholder::make('invoice_id')
            ->label('رقم الفاتورة')
            ->content(fn(?Model $record): ?string => $record?->id);
    }

    /**
     * Create a placeholder for the invoice date.
     *
     * @return Placeholder
     */
    public static function invoiceDatePlaceholder(): Placeholder
    {
        return Placeholder::make('invoice_date')
            ->label('تاريخ الفاتورة')
            ->content(fn(?Model $record): ?string => $record?->created_at?->format('Y-m-d h:i:s A'));
    }

    /**
     * Create a placeholder for the last update date.
     *
     * @return Placeholder
     */
    public static function updatedAtPlaceholder(): Placeholder
    {
        return Placeholder::make('updated_at')
            ->label('تاريخ اخر تحديث')
            ->content(fn(?Model $record): ?string => $record?->updated_at?->format('Y-m-d h:i:s A'));
    }

    /**
     * Create a placeholder for the officer responsible for the invoice.
     *
     * @return Placeholder
     */
    public static function officerPlaceholder(): Placeholder
    {
        return Placeholder::make('officer')
            ->label('المسؤول')
            ->content(auth()->user()->name);
    }

    /**
     * Create a placeholder for the total amount of the invoice.
     *
     * @param bool $showTotal
     * @return Placeholder
     */
    public static function totalPlaceholder(bool $showTotal = true): Placeholder
    {
        return Placeholder::make('total')
            ->label('المجموع')
            ->content(new HtmlString('<span x-text="computeInvoiceTotal"></span>'))
            ->visible($showTotal);
    }

    /**
     * Create a read-only placeholder displaying the total packets and pieces count.
     *
     * @param bool $show
     * @return Placeholder
     */
    public static function totalPacketsPlaceholder(bool $show = true): Placeholder
    {
        return Placeholder::make('total_packets')
            ->label('إجمالي العبوات')
            ->content(new HtmlString('<span x-text="computeTotalPackets"></span>'))
            ->visible($show);
    }

    /**
     * Create a read-only placeholder displaying the invoice status as a colored badge.
     *
     * @return Placeholder
     */
    public static function statusDisplayPlaceholder(): Placeholder
    {
        return Placeholder::make('status_display')
            ->label('الحالة')
            ->content(function (?Model $record): HtmlString {
                $status = $record?->status instanceof InvoiceStatus
                    ? $record->status
                    : (InvoiceStatus::tryFrom((string) ($record?->status ?? '')) ?? InvoiceStatus::DRAFT);

                return new HtmlString(Blade::render(
                    '<x-filament::badge :color="$color" :icon="$icon">{{ $label }}</x-filament::badge>',
                    [
                        'color' => $status->getColor(),
                        'icon' => $status->getIcon(),
                        'label' => $status->getLabel(),
                    ]
                ));
            });
    }

    /**
     * Create a select component for the invoice status.
     *
     * @return Select
     */
    public static function statusSelect(): Select
    {
        return Select::make('status')
            ->label('الحالة')
            ->options(InvoiceStatus::toSelectArray())
            ->default('draft')
            ->required();
    }

    /**
     * Create a textarea component for the invoice notes.
     *
     * @return \Filament\Forms\Components\Textarea
     */
    public static function notesTextarea(): \Filament\Forms\Components\Textarea
    {
        return \Filament\Forms\Components\Textarea::make('notes')
            ->label('ملاحظات');
    }

    /**
     * Create the header section of the invoice form.
     *
     * @param bool $showTotal
     * @return array
     */
    public static function invoiceHeader($showTotal = true): array
    {
        return [
            Grid::make(4)
                ->schema([
                    self::invoiceIdPlaceholder(),
                    self::invoiceDatePlaceholder(),
                    self::updatedAtPlaceholder(),
                    self::officerPlaceholder(),
                    self::totalPlaceholder($showTotal),
                    self::statusSelect(),
                    self::notesTextarea(),
                ]),
        ];
    }



}
