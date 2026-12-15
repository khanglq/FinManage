<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    public function run(): void
    {
        Setting::updateOrCreate(
            ['user_id' => null, 'key' => 'application'],
            [
                'value' => [
                    'company' => 'FinManage Demo',
                    'currency' => 'VND',
                    'amount_decimals' => 3,
                    'date_format' => 'd/m/Y',
                    'language' => 'vi',
                    'logo' => 'logo_finmanage.png',
                ],
            ],
        );
    }
}
