<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\TestCase;

final class UpgradeCliTest extends TestCase
{
    /** @return array{int, string, string} */
    private function invoke(?string $argument, array $overrides = []): array
    {
        $root = dirname(__DIR__, 3);
        $script = $root.'/tools/upgrade.php';
        self::assertFileExists($script, 'The OSS upgrade entry point must exist.');
        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'stderr',
        ], $overrides);
        $command = [PHP_BINARY, $script];
        if ($argument !== null) $command[] = $argument;
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    public function test_help_succeeds_without_connecting_to_the_database(): void
    {
        [$code, $out] = $this->invoke('--help');
        self::assertSame(0, $code);
        self::assertStringContainsString('--check', $out);
    }

    public function test_unknown_option_is_rejected_without_starting_upgrade(): void
    {
        [$code] = $this->invoke('--unsupported');
        self::assertSame(2, $code);
    }

    public function test_yes_cannot_skip_confirmation(): void
    {
        [$code] = $this->invoke('--yes');
        self::assertSame(2, $code);
    }

    public function test_check_refuses_unverified_sqlite_database_without_using_real_database(): void
    {
        [$code, $out, $err] = $this->invoke('--check');
        self::assertSame(2, $code);
        self::assertStringContainsString('sqlite', strtolower($out.$err));
    }

    public function test_upgrade_refuses_a_noninteractive_session_before_connecting(): void
    {
        [$code, $out, $err] = $this->invoke(null);
        self::assertSame(2, $code);
        self::assertStringContainsString('interactive', strtolower($out.$err));
    }

    public function test_custom_cached_configuration_is_rejected_before_database_access(): void
    {
        [$code, $out, $err] = $this->invoke('--check', ['APP_CONFIG_CACHE' => 'a-custom-cache-path']);
        self::assertSame(2, $code);
        self::assertStringContainsString('cached configuration', strtolower($out.$err));
    }
}
