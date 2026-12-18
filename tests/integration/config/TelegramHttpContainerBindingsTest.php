<?php

declare(strict_types=1);

namespace tests\integration\config;

use Codeception\Test\Unit;
use Symfony\Component\Process\Process;
use tests\fixtures\platform\PlatformTestEnvironment;

final class TelegramHttpContainerBindingsTest extends Unit
{
    /** @dataProvider applications */
    public function testHttpGraphIsLazyLocalAndIsolated(string $application): void
    {
        $environment = array_replace(
            array_fill_keys(array_keys(array_merge($_SERVER, $_ENV, getenv())), false),
            PlatformTestEnvironment::applicationEnvironment(),
            ['COOKIE_VALIDATION_KEY' => 'synthetic-cookie-key'],
        );
        $process = new Process([
            PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0',
            dirname(__DIR__, 2) . '/fixtures/telegram/http/bootstrap.php', $application,
        ], dirname(__DIR__, 3), $environment, null, 10);
        $process->run();

        self::assertSame(0, $process->getExitCode(), 'http_probe_exit');
        self::assertTrue($process->getOutput() === "http_probe_ok\n", 'unexpected_http_probe_stdout');
        self::assertTrue($process->getErrorOutput() === '', 'unexpected_http_probe_stderr');
    }

    /** @return iterable<string, array{string}> */
    public static function applications(): iterable
    {
        yield 'web' => ['web'];
        yield 'console' => ['console'];
    }
}
