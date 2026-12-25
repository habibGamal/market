<?php

use App\Filament\Resources\Reports\DailyReportResource;
use App\Filament\Widgets\DailyReportStats;
use App\Models\User;
use App\Providers\Filament\CustomGlobalSearchProvider;
use Filament\Facades\Filament;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Permission::firstOrCreate(['name' => 'view_daily_report_expense::type', 'guard_name' => 'web']);

    $user = User::factory()->create();
    $user->givePermissionTo('view_daily_report_expense::type');
    $this->actingAs($user);
});

it('hides DailyReportResource from navigation and blocks access even with permission', function () {
    expect(DailyReportResource::shouldRegisterNavigation())->toBeFalse()
        ->and(DailyReportResource::canViewAny())->toBeFalse();
});

it('hides DailyReportStats widget', function () {
    expect(DailyReportStats::canView())->toBeFalse();
});

it('excludes hidden and unauthorized resources from CustomGlobalSearchProvider', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $provider = new CustomGlobalSearchProvider();
    $results = $provider->getResults('التقرير اليومي');

    $categories = $results?->getCategories() ?? [];

    expect($categories)->not->toHaveKey(DailyReportResource::getPluralModelLabel());
});
