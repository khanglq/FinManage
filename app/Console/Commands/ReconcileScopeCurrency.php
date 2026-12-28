<?php

namespace App\Console\Commands;

use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Scopes\ScopeCurrencyBackfill;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Explicit preview and apply for an operator with existing system settings permission. */
final class ReconcileScopeCurrency extends Command
{
    protected $signature = 'finmanage:currency:reconcile {scope : Finance scope ID}
        {--apply : Apply the previously inspected result}
        {--actor= : Active user ID with settings.application.update}
        {--run-key= : Unique key for replay}
        {--preview= : Base64 JSON preview from the read-only invocation}
        {--evidence= : JSON file containing documented goal currency evidence}';

    protected $description = 'Inspect or reconcile historical scope currency with an audit trail';

    public function handle(ScopeCurrencyBackfill $service): int
    {
        try {
            $id = filter_var($this->argument('scope'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (! $id) throw new \InvalidArgumentException('Invalid scope ID.');
            $scope = FinanceScope::withTrashed()->findOrFail($id);
            if (! $this->option('apply')) {
                $goalEvidence = [];
                if ($this->option('evidence')) {
                    $path = realpath((string) $this->option('evidence'));
                    if (! $path || ! is_file($path)) throw new \InvalidArgumentException('Evidence file not found.');
                    $goalEvidence = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($goalEvidence) || ! array_is_list($goalEvidence)) throw new \InvalidArgumentException('Evidence must be a JSON array.');
                }
                $this->assertEvidenceFiles($goalEvidence);
                $preview = $service->inspect($scope, $goalEvidence);
                $this->line(json_encode(['preview' => $preview, 'token' => base64_encode(json_encode($preview, JSON_THROW_ON_ERROR))],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }
            $actorId = filter_var($this->option('actor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $key = (string) $this->option('run-key');
            $encoded = base64_decode((string) $this->option('preview'), true);
            if (! $actorId || $key === '' || strlen($key) > 100 || $encoded === false) {
                throw new \InvalidArgumentException('Apply requires actor, run key and preview token.');
            }
            $actor = User::query()->where('status', 'active')->findOrFail($actorId);
            if (! $actor->can('settings.application.update')) {
                throw new \Illuminate\Auth\Access\AuthorizationException();
            }
            $preview = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($preview) || (int) ($preview['scope_id'] ?? 0) !== $id) {
                throw ValidationException::withMessages(['preview' => __('lang.scope_form_stale')]);
            }
            $this->assertEvidenceFiles($preview['goal_evidence'] ?? []);
            $result = $service->apply($scope, $actor, $key, $preview);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return $result['status'] === 'applied' ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $error) {
            $this->error($error instanceof ValidationException
                ? implode(' ', array_merge(...array_values($error->errors())))
                : $error->getMessage());

            return self::FAILURE;
        }
    }
    private function assertEvidenceFiles(array $evidence): void
    {
        foreach ($evidence as $proof) {
            $source = is_array($proof) && is_string($proof['source'] ?? null) ? realpath($proof['source']) : false;
            $expected = $proof['source_sha256'] ?? null;
            if (! $source || ! is_file($source) || ! is_string($expected)
                || ! preg_match('/^[a-f0-9]{64}$/D', $expected) || ! hash_equals($expected, hash_file('sha256', $source))) {
                throw new \InvalidArgumentException('Goal evidence is missing or has changed.');
            }
        }
    }
}
