<?php

namespace Database\Seeders;

use App\Enums\SettingKey;
use App\Models\Setting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;

class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        $setting = Setting::firstOrCreate(
            ['key' => SettingKey::APP_NAME->value],
            [
                'value' => 'Sindbad',
                'type' => SettingKey::APP_NAME->getType(),
                'group' => 'general',
                'description' => SettingKey::APP_NAME->getLabel(),
            ]
        );

        // Migrate legacy default branding without overwriting custom names
        if ($setting->value === 'Market') {
            $setting->update(['value' => 'Sindbad']);
        }

        Cache::forget('settings.' . SettingKey::APP_NAME->value);
    }
}
