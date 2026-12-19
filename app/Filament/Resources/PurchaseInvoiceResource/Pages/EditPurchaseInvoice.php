<?php

namespace App\Filament\Resources\PurchaseInvoiceResource\Pages;

use App\Filament\Resources\PurchaseInvoiceResource;
use App\Filament\Traits\HasDraftAndCloseEditActions;
use App\Filament\Traits\InvoiceLikeTrackChanges;
use Filament\Resources\Pages\EditRecord;

class EditPurchaseInvoice extends EditRecord
{
    use HasDraftAndCloseEditActions, InvoiceLikeTrackChanges;

    protected static string $resource = PurchaseInvoiceResource::class;
}
