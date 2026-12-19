<?php

namespace App\Http\Controllers;

use App\Models\Area;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Services\Reports\CustomerWithdrawalsReportService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerWithdrawalsReportPrintController extends Controller
{
    public function index(Request $request, CustomerWithdrawalsReportService $service): View
    {
        $user = $request->user();
        abort_unless($user && $user->can('view_report_customer_withdrawals_customer', Customer::class), 403);

        $mode = (string) $request->query('mode', 'summary');
        if (! in_array($mode, ['summary', 'invoices', 'products'], true)) {
            $mode = 'summary';
        }

        $filters = $service->parseFilters($request->query(), $user);
        $canViewProfits = $user->can('view_profits_customer', Customer::class);

        $summaryQuery = $service->applySummaryQuery(
            Customer::query()
                ->withoutGlobalScopes([SoftDeletingScope::class])
                ->with(['area:id,name', 'businessType:id,name']),
            $filters,
            applyTrashed: true
        );

        $stats = $service->getSummaryStats($summaryQuery);

        $rows = match ($mode) {
            'invoices' => $service->getMultiCustomerOrdersQuery($filters)
                ->orderByDesc('orders.created_at')
                ->orderByDesc('orders.id')
                ->get(),
            'products' => $service->getMultiCustomerProductsQuery($filters)
                ->orderByDesc('net_total')
                ->get(),
            default => $summaryQuery
                ->orderByDesc('net_withdrawals')
                ->get(),
        };

        return view('reports.customer_withdrawals', [
            'mode' => $mode,
            'filters' => $filters,
            'stats' => $stats,
            'rows' => $rows,
            'canViewProfits' => $canViewProfits,
            'filterBadges' => $this->buildFilterBadges($filters),
            'service' => $service,
            'printedAtCairo' => Carbon::now(CustomerWithdrawalsReportService::TIMEZONE)->format('Y-m-d h:i:s A'),
            'printedBy' => $user->name ?? '-',
        ]);
    }

    public function customer(Request $request, int $customer, CustomerWithdrawalsReportService $service): View
    {
        $user = $request->user();
        abort_unless($user && $user->can('view_report_customer_withdrawals_customer', Customer::class), 403);

        $customerModel = Customer::query()
            ->withTrashed()
            ->with(['area:id,name', 'gov:id,name', 'city:id,name', 'businessType:id,name'])
            ->findOrFail($customer);

        $userAreaIds = $user->areas()->pluck('areas.id')->map(fn ($id) => (int) $id)->all();
        if (! empty($userAreaIds) && ! in_array((int) $customerModel->area_id, $userAreaIds, true)) {
            abort(403);
        }

        $filters = $service->parseFilters($request->query(), $user);
        $canViewProfits = $user->can('view_profits_customer', Customer::class);

        $summary = $service->getCustomerPeriodSummary($customerModel, $filters);
        $orders = $service->getCustomerOrdersQuery($customerModel, $filters)
            // Qualify columns because Order::driver() is a HasOneThrough join against driver_tasks
            ->with(['driver' => fn ($q) => $q->select('users.id', 'users.name')])
            ->orderByDesc('orders.created_at')
            ->orderByDesc('orders.id')
            ->get();
        $products = $service->getCustomerProductsQuery($customerModel, $filters)
            ->orderByDesc('net_total')
            ->get();

        return view('reports.customer_withdrawals_statement', [
            'customer' => $customerModel,
            'filters' => $filters,
            'summary' => $summary,
            'orders' => $orders,
            'products' => $products,
            'canViewProfits' => $canViewProfits,
            'filterBadges' => $this->buildFilterBadges($filters),
            'service' => $service,
            'printedAtCairo' => Carbon::now(CustomerWithdrawalsReportService::TIMEZONE)->format('Y-m-d h:i:s A'),
            'printedBy' => $user->name ?? '-',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, string>
     */
    protected function buildFilterBadges(array $filters): array
    {
        $badges = [
            "الفترة: {$filters['period_label']} ({$filters['start_date']} إلى {$filters['end_date']})",
            'أساس المرتجعات: ' . ($filters['return_date_basis'] === CustomerWithdrawalsReportService::BASIS_RETURN_DATE
                ? 'تاريخ المرتجع'
                : 'تاريخ الطلب'),
        ];

        if ($filters['effective_area_ids'] !== null) {
            $names = ! empty($filters['effective_area_ids'])
                ? Area::query()->whereIn('id', $filters['effective_area_ids'])->orderBy('name')->pluck('name')->all()
                : [];
            $badges[] = 'المناطق: ' . (! empty($names) ? implode('، ', $names) : 'لا توجد');
        }

        if (! empty($filters['brand_id'])) {
            $names = Brand::query()->whereIn('id', $filters['brand_id'])->orderBy('name')->pluck('name')->all();
            $badges[] = 'العلامات التجارية: ' . implode('، ', $names);
        }

        if (! empty($filters['category_id'])) {
            $names = Category::query()->whereIn('id', $filters['category_id'])->orderBy('name')->pluck('name')->all();
            $badges[] = 'الفئات: ' . implode('، ', $names);
        }

        return $badges;
    }
}
