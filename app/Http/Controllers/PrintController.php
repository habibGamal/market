<?php

namespace App\Http\Controllers;

use App\Enums\PrintableModel;
use App\Services\PrintTemplateService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class PrintController extends Controller
{
    public function show(PrintableModel $type, int $id, PrintTemplateService $service): View
    {
        $record = $this->findRecord($type, $id);

        Gate::authorize('view', $record);

        return $service->printPage($record);
    }

    public function pdf(PrintableModel $type, int $id, PrintTemplateService $service): View
    {
        abort_unless($type->supportsPdf(), 404);

        $record = $this->findRecord($type, $id);

        Gate::authorize('view', $record);

        return $service->printPagePdf($record);
    }

    private function findRecord(PrintableModel $type, int $id): Model
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = $type->modelClass();

        return $modelClass::query()->findOrFail($id);
    }
}
