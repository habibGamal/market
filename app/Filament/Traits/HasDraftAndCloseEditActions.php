<?php

namespace App\Filament\Traits;

use App\Enums\InvoiceStatus;
use Filament\Actions;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

trait HasDraftAndCloseEditActions
{
    protected bool $closing = false;

    protected function getHeaderActions(): array
    {
        return [
            $this->getSaveFormAction()
                ->label('حفظ كمسودة')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->formId('form'),
            $this->getSaveAndCloseAction(),
            Actions\DeleteAction::make(),
            printAction(Actions\Action::make('print')),
        ];
    }

    protected function getFormActions(): array
    {
        return [];
    }

    protected function getSaveAndCloseAction(): Actions\Action
    {
        return Actions\Action::make('saveAndClose')
            ->label('حفظ وإقفال')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('تأكيد إقفال الفاتورة')
            ->modalDescription(fn (): string => $this->getCloseModalDescription())
            ->modalSubmitActionLabel('نعم، حفظ وإقفال')
            ->mountUsing(fn (Actions\Action $action) => $this->validateCanClose($action))
            ->action(fn () => $this->saveAndClose());
    }

    protected function getCloseModalDescription(): string
    {
        return 'هل أنت متأكد من حفظ وإقفال الفاتورة؟ لن يمكنك تعديلها بعد الإقفال.';
    }

    /**
     * Cancel opening the confirmation modal if items are empty or have zero total quantity.
     */
    protected function validateCanClose(Actions\Action $action): void
    {
        $items = collect($this->data['items'] ?? [])
            ->filter(fn ($item) => is_array($item) && filled($item['product_id'] ?? null));

        if ($items->isEmpty()) {
            Notification::make()
                ->warning()
                ->title('لا يمكن إقفال الفاتورة')
                ->body('يجب إضافة صنف واحد على الأقل قبل إقفال الفاتورة.')
                ->send();

            $action->cancel();
        }

        $hasInvalidQuantity = $items->contains(function (array $item): bool {
            $packets = (float) ($item['packets_quantity'] ?? 0);
            $pieces = (float) ($item['piece_quantity'] ?? 0);

            return $packets < 0 || $pieces < 0 || ($packets + $pieces) <= 0;
        });

        if ($hasInvalidQuantity) {
            Notification::make()
                ->warning()
                ->title('لا يمكن إقفال الفاتورة')
                ->body('تأكد من أن جميع الأصناف تحتوي على كمية أكبر من صفر قبل الإقفال.')
                ->send();

            $action->cancel();
        }
    }

    public function saveAndClose(): void
    {
        $this->closing = true;

        try {
            $this->save();
        } catch (ValidationException $exception) {
            // Filament v3.2 keeps confirmation modals mounted on ValidationException.
            $this->unmountAction();

            throw $exception;
        } finally {
            $this->closing = false;
        }
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['status'] = $this->closing
            ? InvoiceStatus::CLOSED->value
            : InvoiceStatus::DRAFT->value;

        return $data;
    }

    protected function getSavedNotificationTitle(): ?string
    {
        if ($this->record?->closed) {
            return 'تم حفظ وإقفال الفاتورة بنجاح';
        }

        return 'تم حفظ المسودة بنجاح';
    }

    protected function getRedirectUrl(): ?string
    {
        if (! $this->record?->closed) {
            return null;
        }

        $resource = static::getResource();

        if ($resource::hasPage('view') && $resource::canView($this->record)) {
            return $resource::getUrl('view', ['record' => $this->record]);
        }

        return $resource::getUrl('index');
    }
}
