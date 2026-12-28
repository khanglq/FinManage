<?php

namespace App\Services\Finance;

use App\Models\Setting;
use App\Services\ApplicationSettings;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CurrencyCatalog
{
    public const SCALES = ['VND' => 0, 'USD' => 2];

    /** @return list<array{code: string, scale: int, enabled: bool}> */
    public function entries(Setting $catalog): array
    {
        $entries = $catalog->value;
        $seen = [];
        if (! is_array($entries) || ! array_is_list($entries) || count($entries) !== count(self::SCALES)) {
            throw ValidationException::withMessages(['currency' => __('lang.currency_catalog_invalid')]);
        }
        foreach ($entries as $entry) {
            $code = $entry['code'] ?? null;
            if (! is_string($code) || isset($seen[$code]) || ! isset(self::SCALES[$code])
                || ($entry['scale'] ?? null) !== self::SCALES[$code] || ! is_bool($entry['enabled'] ?? null)) {
                throw ValidationException::withMessages(['currency' => __('lang.currency_catalog_invalid')]);
            }
            $seen[$code] = true;
        }

        return $entries;
    }

    /** Clients may change flags but never define codes or precision. */
    public function save(int $version, array $changes, ?array $flags, ?Closure $storeLogo = null): void
    {
        DB::transaction(function () use ($version, $changes, $flags, $storeLogo): void {
            // The first statement claims the shared version, including on SQLite.
            $query = Setting::whereNull('user_id')->where('key', 'currency_catalog');
            if ((clone $query)->where('version', $version)->increment('version') !== 1) {
                throw ValidationException::withMessages(['catalog_version' => __('lang.currency_catalog_stale')]);
            }
            $catalog = $query->lockForUpdate()->sole();
            $application = Setting::whereNull('user_id')->where('key', 'application')->lockForUpdate()->first()
                ?? new Setting(['key' => 'application']);
            $entries = $this->entries($catalog);
            foreach ($entries as $i => $entry) {
                if ($flags !== null) {
                    $entries[$i]['enabled'] = (bool) $flags[$entry['code']];
                }
            }
            $this->assertEnabled($entries, $changes['currency']);
            if ($storeLogo) {
                $changes['logo'] = $storeLogo();
            }
            $catalog->value = $entries;
            $catalog->save();
            $application->value = app(ApplicationSettings::class)->withDefaults($changes + ($application->value ?? []));
            $application->version = $catalog->version;
            $application->save();
        });
    }

    /** Only creation and scope settings screens need the list of available currencies. */
    public function options(): ?array
    {
        $settings = Setting::whereNull('user_id')->whereIn('key', ['currency_catalog', 'application'])->get()->keyBy('key');
        $catalog = $settings->get('currency_catalog');
        if (! $catalog) {
            return null;
        }
        $application = app(ApplicationSettings::class)->withDefaults($settings->get('application')?->value ?? []);

        return [
            'default' => $application['currency'],
            'enabled' => array_values(array_column(array_filter($this->entries($catalog), fn ($entry) => $entry['enabled']), 'code')),
        ];
    }

    /** Resolve under the scope creator's transaction, in the same lock order as save(). */
    public function forNewScope(?string $requested = null): string
    {
        $catalog = Setting::whereNull('user_id')->where('key', 'currency_catalog')->sharedLock()->sole();
        $code = $requested;
        if ($code === null) {
            $app = Setting::whereNull('user_id')->where('key', 'application')->sharedLock()->first();
            $code = app(ApplicationSettings::class)->withDefaults($app?->value ?? [])['currency'];
        }
        $this->assertEnabled($this->entries($catalog), $code);

        return $code;
    }

    public function assertEnabled(array $entries, string $code): void
    {
        foreach ($entries as $entry) {
            if ($entry['code'] === $code && $entry['enabled']) {
                return;
            }
        }

        throw ValidationException::withMessages(['currency' => __('lang.currency_must_be_enabled')]);
    }
}
