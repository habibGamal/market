<?php

namespace App\Http\Controllers;

use App\Models\Area;
use App\Models\Brand;
use App\Models\Order;
use App\Services\IssueNoteServices;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class DraftIssueNotePrintController extends Controller
{
    public const CACHE_PREFIX = 'draft_issue_note_print:';

    public function __invoke(Request $request, IssueNoteServices $issueNoteServices): View
    {
        $user = $request->user();

        abort_unless(
            $user && (
                $user->can('print_draft_issue::note')
                || $user->can('create_issue::note')
                || $user->can('view_any_issue::note')
            ),
            403
        );

        $payload = [];
        $token = $request->query('token');

        if (is_string($token) && $token !== '') {
            $cached = Cache::get(self::CACHE_PREFIX . $token);

            if (! is_array($cached)) {
                abort(404, 'انتهت صلاحية رابط طباعة المسودة. يرجى إعادة المحاولة.');
            }

            if (isset($cached['user_id']) && (int) $cached['user_id'] !== (int) $user->id) {
                abort(403);
            }

            $payload = $cached;
        }

        $orderIds = $this->normalizeIds($payload['orders'] ?? $request->query('orders'));
        $requestedAreaIds = $this->normalizeIds($payload['area_ids'] ?? $request->query('area_ids'));
        $brandIds = $this->normalizeIds($payload['brand_ids'] ?? $request->query('brand_ids'));
        $rawCutoff = $payload['cutoff_time'] ?? $request->query('cutoff_time');
        $cutoffTime = $this->normalizeCutoffTime(is_string($rawCutoff) ? $rawCutoff : null);

        $asOfUtc = null;
        if ($cutoffTime !== null) {
            $cairoToday = Carbon::now('Africa/Cairo')->toDateString();
            $format = strlen($cutoffTime) === 5 ? 'Y-m-d H:i' : 'Y-m-d H:i:s';
            $asOfUtc = Carbon::createFromFormat($format, "{$cairoToday} {$cutoffTime}", 'Africa/Cairo')->utc();
        }

        // Enforce user area scoping
        $userAreaIds = $user->areas()->pluck('areas.id')->map(fn ($id) => (int) $id)->all();
        $effectiveAreaIds = $requestedAreaIds;

        if (! empty($userAreaIds)) {
            $effectiveAreaIds = ! empty($requestedAreaIds)
                ? array_values(array_intersect($requestedAreaIds, $userAreaIds))
                : $userAreaIds;
        }

        $query = Order::query()
            ->todayPreMidnight($asOfUtc)
            ->with(['customer.area', 'items.product.brand']);

        if (! empty($orderIds)) {
            $query->whereIn('id', $orderIds);
        }

        if (! empty($userAreaIds) || ! empty($requestedAreaIds)) {
            $query->whereHas('customer', function ($customerQuery) use ($effectiveAreaIds): void {
                $customerQuery->whereIn('area_id', $effectiveAreaIds);
            });
        }

        if (! empty($brandIds)) {
            $query->whereHas('items.product', function ($productQuery) use ($brandIds): void {
                $productQuery->whereIn('brand_id', $brandIds);
            });
        }

        $orders = $query->orderBy('id')->get();
        $showCosts = $user->can('show_costs_issue::note');

        $draft = $issueNoteServices->buildPreMidnightDraftData($orders, [
            'brand_ids' => $brandIds,
            'area_ids' => $effectiveAreaIds,
            'cutoff_time' => $cutoffTime,
            'show_costs' => $showCosts,
            'generated_by' => $user,
            'log_activity' => true,
        ]);

        $areaNames = ! empty($effectiveAreaIds)
            ? Area::query()->whereIn('id', $effectiveAreaIds)->orderBy('name')->pluck('name')->all()
            : [];

        $brandNames = ! empty($brandIds)
            ? Brand::query()->whereIn('id', $brandIds)->orderBy('name')->pluck('name')->all()
            : [];

        return view('print_draft_issue_note', [
            'draft' => $draft,
            'showCosts' => $showCosts,
            'areaNames' => $areaNames,
            'brandNames' => $brandNames,
            'generatedByName' => $user->name ?? '-',
        ]);
    }

    /**
     * @return array<int, int>
     */
    protected function normalizeIds(mixed $input): array
    {
        if ($input === null || $input === '') {
            return [];
        }

        if (is_string($input)) {
            $input = explode(',', $input);
        } elseif (! is_array($input)) {
            $input = [$input];
        }

        return collect($input)
            ->map(fn ($id) => (int) trim((string) $id))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    protected function normalizeCutoffTime(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $trimmed)) {
            return null;
        }

        return $trimmed;
    }
}
