<?php

declare(strict_types=1);

namespace tests\integration\config;

use Codeception\Test\Unit;
use Symfony\Component\Process\Process;
use tests\fixtures\platform\PlatformTestEnvironment;

final class TelegramApiContainerBindingsTest extends Unit
{
    /** @dataProvider compositions */
    public function testLazyApiCompositionInRealApplication(string $application, string $scenario): void
    {
        $environment = array_replace(
            array_fill_keys(array_keys(array_merge($_SERVER, $_ENV, getenv())), false),
            PlatformTestEnvironment::applicationEnvironment(),
            ['COOKIE_VALIDATION_KEY' => 'synthetic-cookie-key', 'TELEGRAM_BOT_KEY' => 'test-bot'],
        );
        if (in_array($scenario, ['bootstrap-invalid', 'invalid', 'precedence'], true)) {
            $environment['TELEGRAM_BOT_TOKEN'] = 'synthetic-invalid-token';
        } elseif (in_array($scenario, ['valid', 'shadow-null'], true)) {
            $environment['TELEGRAM_BOT_TOKEN'] = '123:synthetic_api';
        }
        $process = new Process([
            PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0',
            dirname(__DIR__, 2) . '/fixtures/telegram/api/bootstrap.php', $application, $scenario,
        ], dirname(__DIR__, 3), $environment, null, 10);
        $process->run();

        self::assertSame(0, $process->getExitCode(), 'api_probe_exit');
        self::assertTrue($process->getOutput() === "api_probe_ok\n", 'unexpected_api_probe_stdout');
        self::assertTrue($process->getErrorOutput() === '', 'unexpected_api_probe_stderr');
    }

    /** @return iterable<string, array{string, string}> */
    public static function compositions(): iterable
    {
        foreach (['web', 'console'] as $application) {
            foreach (['bootstrap-missing', 'bootstrap-invalid', 'missing', 'invalid', 'valid', 'precedence', 'shadow-null'] as $scenario) {
                yield $application . '-' . $scenario => [$application, $scenario];
            }
        }
    }
}
