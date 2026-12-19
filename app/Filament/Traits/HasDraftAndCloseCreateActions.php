<?php

namespace App\Filament\Traits;

use App\Enums\InvoiceStatus;
use Filament\Actions;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

trait HasDraftAndCloseCreateActions
{
    protected bool $closing = false;

    protected function getHeaderActions(): array
    {
        return [
            $this->getCreateFormAction()
                ->label('حفظ كمسودة')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->formId('form'),
            $this->getCreateAndCloseAction(),
            $this->getCancelFormAction()
                ->label('إلغاء'),
        ];
    }

    protected function getFormActions(): array
    {
        return [];
    }

    public static function canCreateAnother(): bool
    {
        return false;
    }

    protected function getCreateAndCloseAction(): Actions\Action
    {
        return Actions\Action::make('createAndClose')
            ->label('حفظ وإقفال')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('تأكيد إقفال الفاتورة')
            ->modalDescription(fn (): string => $this->getCloseModalDescription())
            ->modalSubmitActionLabel('نعم، حفظ وإقفال')
            ->mountUsing(fn (Actions\Action $action) => $this->validateCanClose($action))
            ->action(fn () => $this->createAndClose());
    }

    protected function getCloseModalDescription(): string
    {
        return 'هل أنت متأكد من حفظ وإقفال الفاتورة؟ لن يمكنك تعديلها بعد الإقفال.';
    }

    protected function shouldMarkClosedOnCreate(): bool
    {
        return true;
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

    public function createAndClose(): void
    {
        $this->closing = true;

        try {
            $this->create();
        } catch (ValidationException $exception) {
            // Filament v3.2 keeps confirmation modals mounted on ValidationException.
            $this->unmountAction();

            throw $exception;
        } finally {
            $this->closing = false;
        }
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['officer_id'] = auth()->id();
        $data['status'] = ($this->closing && $this->shouldMarkClosedOnCreate())
            ? InvoiceStatus::CLOSED->value
            : InvoiceStatus::DRAFT->value;

        return $data;
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        if ($this->record?->closed) {
            return 'تم حفظ وإقفال الفاتورة بنجاح';
        }

        return 'تم حفظ المسودة بنجاح';
    }

    protected function getRedirectUrl(): string
    {
        $resource = static::getResource();

        if ($this->record?->closed && $resource::hasPage('view') && $resource::canView($this->record)) {
            return $resource::getUrl('view', ['record' => $this->record]);
        }

        if ($resource::hasPage('edit') && $resource::canEdit($this->record)) {
            return $resource::getUrl('edit', ['record' => $this->record]);
        }

        return $resource::getUrl('index');
    }
}
