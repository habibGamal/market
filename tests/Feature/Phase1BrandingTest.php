<?php

use App\Enums\SettingKey;
use App\Filament\Driver\Resources\OrderResource;
use App\Models\Driver;
use App\Models\Setting;
use App\Providers\Filament\DriverPanelProvider;
use Database\Seeders\SettingsSeeder;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Illuminate\Support\Facades\Cache;

it('uses Sindbad as the default app name in config', function () {
    $config = require config_path('app.php');

    expect($config['name'])->toBeString();
    expect(file_get_contents(config_path('app.php')))->toContain("env('APP_NAME', 'Sindbad')");
});

it('syncs resources/js/manifest.json with public/manifest.json branding', function () {
    $publicManifest = json_decode(file_get_contents(public_path('manifest.json')), true);
    $jsManifest = json_decode(file_get_contents(resource_path('js/manifest.json')), true);

    expect($jsManifest['theme_color'])->toBe('#f8602e')
        ->and($jsManifest['background_color'])->toBe('#0c0c0c')
        ->and($jsManifest['name'])->toBe('Sindbad')
        ->and($jsManifest['short_name'])->toBe('sindbad')
        ->and($jsManifest['description'])->toBe('Ecommerce b2b')
        ->and($jsManifest['id'])->toBe('com.sind-bad')
        ->and($jsManifest)->toBe($publicManifest);
});

it('configures DriverPanelProvider brand name from settings with Sindbad fallback', function () {
    Cache::forget('settings.' . SettingKey::APP_NAME->value);
    Setting::where('key', SettingKey::APP_NAME->value)->delete();

    $provider = new DriverPanelProvider(app());
    $panel = $provider->panel(Panel::make());

    expect($panel->getBrandName())->toBe('Sindbad');
});

it('seeds app_name idempotently and migrates legacy Market value', function () {
    $this->seed(SettingsSeeder::class);

    expect(Setting::where('key', SettingKey::APP_NAME->value)->value('value'))->toBe('Sindbad');

    Setting::where('key', SettingKey::APP_NAME->value)->update(['value' => 'Market']);
    Cache::put('settings.' . SettingKey::APP_NAME->value, 'Market', 3600);

    $this->seed(SettingsSeeder::class);

    expect(Setting::where('key', SettingKey::APP_NAME->value)->value('value'))->toBe('Sindbad')
        ->and(Cache::has('settings.' . SettingKey::APP_NAME->value))->toBeFalse();

    // Ensure custom values are preserved on repeated runs
    Setting::where('key', SettingKey::APP_NAME->value)->update(['value' => 'Custom Brand']);
    $this->seed(SettingsSeeder::class);

    expect(Setting::where('key', SettingKey::APP_NAME->value)->value('value'))->toBe('Custom Brand');
});

it('removes the dashboard page from DriverPanelProvider and redirects drivers directly to orders', function () {
    $provider = new DriverPanelProvider(app());
    $panel = $provider->panel(Panel::make());

    expect($panel->getPages())->not->toContain(Dashboard::class);

    $driver = Driver::create([
        'name' => 'Driver Test',
        'email' => 'driver.redirect.' . uniqid() . '@sindbad.test',
        'password' => bcrypt('password'),
        'email_verified_at' => now(),
    ]);

    $ordersUrl = OrderResource::getUrl('index', panel: 'driver');

    $this->actingAs($driver, 'web')
        ->get('/driver')
        ->assertRedirect($ordersUrl);

    $this->actingAs($driver, 'web')
        ->get($ordersUrl)
        ->assertOk()
        ->assertDontSee('لوحة التحكم');
});
