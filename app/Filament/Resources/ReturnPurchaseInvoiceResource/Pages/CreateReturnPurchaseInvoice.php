<?php

namespace App\Filament\Resources\ReturnPurchaseInvoiceResource\Pages;

use App\Enums\InvoiceStatus;
use App\Filament\Resources\ReturnPurchaseInvoiceResource;
use App\Filament\Traits\HasDraftAndCloseCreateActions;
use App\Services\ReturnPurchaseInvoiceServices;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\DB;

class CreateReturnPurchaseInvoice extends CreateRecord
{
    use HasDraftAndCloseCreateActions;

    protected static string $resource = ReturnPurchaseInvoiceResource::class;

    protected bool $closeFailed = false;

    protected function shouldMarkClosedOnCreate(): bool
    {
        return false;
    }

    protected function getCloseModalDescription(): string
    {
        return 'هل أنت متأكد من حفظ وإقفال فاتورة مرتجع المشتريات؟ سيتم تحويل الكميات المحددة إلى غير متاحة في المخزن ولن يمكنك تعديل الفاتورة بعد الإقفال.';
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        if ($this->closeFailed) {
            return null;
        }

        return $this->record?->closed
            ? 'تم حفظ وإقفال الفاتورة بنجاح'
            : 'تم حفظ المسودة بنجاح';
    }

    protected function afterCreate(): void
    {
        if (! $this->closing) {
            return;
        }

        try {
            DB::transaction(function (): void {
                $invoice = $this->record->fresh(['items.product']);
                $invoice->update(['status' => InvoiceStatus::CLOSED]);

                app(ReturnPurchaseInvoiceServices::class)->processReturnPurchaseInvoice(
                    $invoice->fresh(['items.product'])
                );
            });

            $this->record->refresh();
        } catch (\Exception $e) {
            $this->closeFailed = true;
            $this->record->refresh();

            Notification::make()
                ->danger()
                ->title('تم حفظ المسودة ولكن فشل الإقفال')
                ->body($e->getMessage())
                ->send();
        }
    }
}
