<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Actor-bound, expiring previews for currency conversion. */
final class CurrencyChangePreviewRegistry
{
    public function create(FinanceScope $scope, User $actor, string $destination, string $rate, array $goalEvidence = []): array
    {
        $preview = app(CurrencyChangePreview::class)->inspect($scope, $actor, $destination, $rate, $goalEvidence);
        $key = 'currency-preview:'.Str::uuid();
        $expires = CarbonImmutable::now('UTC')->addMinutes(15);
        DB::table('migration_runs')->insert([
            'run_key' => $key, 'run_type' => 'currency_preview', 'status' => 'preview', 'rule_version' => 'currency-1',
            'scope_id' => $scope->id, 'started_by_user_id' => $actor->id,
            'from_settings_version' => $preview['settings_version'], 'input_revision' => $preview['data_revision'],
            'options' => json_encode($preview, JSON_THROW_ON_ERROR),
            'preview_expires_at' => $expires->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [...$preview, 'preview_id' => $key, 'expires_at' => $expires->toISOString()];
    }

    public function readForApply(string $previewId, User $actor): array
    {
        $row = DB::table('migration_runs')->where('run_key', $previewId)->where('run_type', 'currency_preview')->first();
        if (! $row || (int) $row->started_by_user_id !== (int) $actor->id) throw new AuthorizationException();
        if ($row->status !== 'preview' || $row->rule_version !== 'currency-1'
            || ! $row->preview_expires_at || CarbonImmutable::parse($row->preview_expires_at, 'UTC')->isPast()) {
            throw ValidationException::withMessages(['preview' => __('lang.scope_change_run_invalid')]);
        }
        $old = json_decode($row->options, true, flags: JSON_THROW_ON_ERROR);
        $scope = FinanceScope::query()->findOrFail($row->scope_id);
        $current = app(CurrencyChangePreview::class)->inspect($scope, $actor, $old['to'], $old['rate'], $old['goal_evidence'] ?? []);
        if ($this->canonical($current) !== $this->canonical($old)) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        if ($current['exceptions'] !== []) {
            throw ValidationException::withMessages(['preview' => __('lang.scope_change_preview_blocked')]);
        }

        return [...$current, 'preview_id' => $previewId];
    }
    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) return $value;
        if (! array_is_list($value)) ksort($value);
        foreach ($value as $key => $child) $value[$key] = $this->canonical($child);

        return $value;
    }
}
