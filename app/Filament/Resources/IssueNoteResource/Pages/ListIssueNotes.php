<?php

namespace App\Filament\Resources\IssueNoteResource\Pages;

use App\Filament\Resources\IssueNoteResource;
use App\Models\ReturnPurchaseInvoice;
use App\Models\Waste;
use App\Services\IssueNoteServices;
use App\Models\IssueNote;
use App\Enums\IssueNoteType;
use App\Enums\InvoiceStatus;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Js;

class ListIssueNotes extends ListRecords
{
    protected static string $resource = IssueNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
            Actions\Action::make('printPreMidnightDraft')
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
                    Select::make('area_ids')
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
                    Select::make('brand_ids')
                        ->label('العلامات التجارية')
                        ->multiple()
                        ->searchable()
                        ->preload()
                        ->options(fn (): array => \App\Models\Brand::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->helperText('اتركه فارغاً لتضمين جميع العلامات التجارية'),
                    TimePicker::make('cutoff_time')
                        ->label('وقت القطع (بتوقيت القاهرة)')
                        ->seconds(false)
                        ->helperText('اتركه فارغاً لتضمين جميع طلبات اليوم حتى لحظة الطباعة'),
                ])
                ->action(function (array $data): void {
                    $params = array_filter([
                        'area_ids' => ! empty($data['area_ids']) ? array_values($data['area_ids']) : null,
                        'brand_ids' => ! empty($data['brand_ids']) ? array_values($data['brand_ids']) : null,
                        'cutoff_time' => filled($data['cutoff_time'] ?? null) ? $data['cutoff_time'] : null,
                    ], fn ($value) => $value !== null);

                    $url = route('issue-notes.pre-midnight-draft.print', $params);

                    $this->js('window.open(' . Js::from($url) . ', "_blank");');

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
            Actions\Action::make('createFromReturnPurchase')
                ->label('انشاء من مرتجع مشتريات')
                ->modalHeading('انشاء اذن صرف من مرتجع مشتريات')
                ->icon('heroicon-o-arrow-uturn-left')
                ->form([
                    Select::make('return_purchase_invoice_id')
                        ->label('مرتجع المشتريات')
                        ->options(
                            ReturnPurchaseInvoice::query()
                                ->with('supplier:id,name')
                                ->whereNull('issue_note_id')
                                ->where('status', InvoiceStatus::CLOSED)
                                ->get()
                                ->mapWithKeys(function ($invoice) {
                                    $supplierName = $invoice->supplier?->name ?? '';
                                    return [
                                        $invoice->id => $supplierName ? "{$supplierName} - #{$invoice->id}" : "#{$invoice->id}",
                                    ];
                                })
                        )
                        ->searchable()
                        ->required()
                ])
                ->action(function (array $data, IssueNoteServices $services): void {
                    $returnPurchaseInvoice = ReturnPurchaseInvoice::query()
                        ->where('id', $data['return_purchase_invoice_id'])
                        ->firstOrFail();

                    // Create new issue note
                    $issueNote = IssueNote::create([
                        'note_type' => IssueNoteType::RETURN_PURCHASES,
                        'status' => InvoiceStatus::DRAFT,
                        'total' => $returnPurchaseInvoice->total,
                        'officer_id' => auth()->id(),
                    ]);

                    // Fill issue note with return purchase invoice items
                    $services->fromReturnPurchaseInvoice($issueNote, $returnPurchaseInvoice);

                    redirect(IssueNoteResource::getUrl('edit', ['record' => $issueNote->id]));
                }),
            Actions\Action::make('createFromWaste')
                ->label('انشاء من الهالك')
                ->modalHeading('انشاء اذن صرف من الهالك')
                ->icon('heroicon-o-trash')
                ->form([
                    Select::make('waste_id')
                        ->label('الهالك')
                        ->options(
                            Waste::query()
                                ->whereNull('issue_note_id')
                                ->where('status', InvoiceStatus::CLOSED)
                                ->get()
                                ->pluck('id', 'id')
                                ->map(fn($id) => "#{$id}")
                        )
                        ->searchable()
                        ->required()
                ])
                ->action(function (array $data, IssueNoteServices $services): void {
                    $waste = Waste::query()
                        ->where('id', $data['waste_id'])
                        ->firstOrFail();
                    // Create new issue note
                    $issueNote = IssueNote::create([
                        'note_type' => IssueNoteType::WASTE,
                        'status' => InvoiceStatus::DRAFT,
                        'total' => $waste->total,
                        'officer_id' => auth()->id(),
                    ]);

                    // Fill issue note with waste items
                    $services->fromWaste($issueNote, $waste);
                }),
        ];
    }
}
