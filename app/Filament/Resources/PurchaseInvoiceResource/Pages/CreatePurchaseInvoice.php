<?php

namespace App\Filament\Resources\PurchaseInvoiceResource\Pages;

use App\Filament\Resources\PurchaseInvoiceResource;
use App\Filament\Traits\HasDraftAndCloseCreateActions;
use Filament\Resources\Pages\CreateRecord;

class CreatePurchaseInvoice extends CreateRecord
{
    use HasDraftAndCloseCreateActions;

    protected static string $resource = PurchaseInvoiceResource::class;
}
