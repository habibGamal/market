<?php

namespace App\Filament\Resources\ReturnPurchaseInvoiceResource\Pages;

use App\Enums\InvoiceStatus;
use App\Filament\Resources\ReturnPurchaseInvoiceResource;
use App\Filament\Traits\HasDraftAndCloseEditActions;
use App\Models\ReturnPurchaseInvoice;
use App\Services\ReturnPurchaseInvoiceServices;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditReturnPurchaseInvoice extends EditRecord
{
    use HasDraftAndCloseEditActions;

    protected static string $resource = ReturnPurchaseInvoiceResource::class;

    protected function getCloseModalDescription(): string
    {
        return 'هل أنت متأكد من حفظ وإقفال فاتورة مرتجع المشتريات؟ سيتم تحويل الكميات المحددة إلى غير متاحة في المخزن ولن يمكنك تعديل الفاتورة بعد الإقفال.';
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        // Phase 1: persist draft header and recalculated total matching just-saved repeater items.
        $draftData = $data;
        $draftData['status'] = InvoiceStatus::DRAFT->value;

        $record->unsetRelation('items');
        $record->update($draftData);

        if (! $this->closing) {
            return $record;
        }

        // Phase 2: lock row and process stock unavailability atomically so failures keep draft total in sync.
        try {
            DB::transaction(function () use ($record): void {
                $locked = ReturnPurchaseInvoice::query()
                    ->whereKey($record->getKey())
                    ->lockForUpdate()
                    ->with('items.product')
                    ->firstOrFail();

                if ($locked->closed) {
                    return;
                }

                $locked->update(['status' => InvoiceStatus::CLOSED]);

                app(ReturnPurchaseInvoiceServices::class)->processReturnPurchaseInvoice(
                    $locked->fresh(['items.product'])
                );
            });

            $record->refresh();
        } catch (\Exception $e) {
            $record->refresh();
            $this->data['status'] = InvoiceStatus::DRAFT->value;

            Notification::make()
                ->danger()
                ->title('خطأ في إقفال المرتجع (تم حفظ التعديلات كمسودة)')
                ->body($e->getMessage())
                ->send();

            $this->halt();
        }

        return $record;
    }
}
