<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;

class ApplicationSettings
{
    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        if (! Schema::hasTable('settings')) {
            return $this->withDefaults([]);
        }

        $application = Setting::query()
            ->whereNull('user_id')
            ->where('key', 'application')
            ->first()
            ?->value ?? [];

        return $this->withDefaults($application);
    }

    /**
     * @param  array<string, mixed>  $application
     * @return array<string, mixed>
     */
    public function withDefaults(array $application): array
    {
        $application += [
            'company' => config('app.name', 'FinManage'),
            'currency' => config('finmanage.currency', 'VND'),
            'amount_decimals' => config('finmanage.amount_decimals', 3),
            'date_format' => 'Y-m-d',
            'language' => 'vi',
            'logo' => null,
        ];

        return $application;
    }

    public function logoUrl(?string $logo): ?string
    {
        return $logo ? asset('upload/'.$logo) : null;
    }

}
