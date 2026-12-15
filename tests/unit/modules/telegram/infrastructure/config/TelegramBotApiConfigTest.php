<?php

declare(strict_types=1);

namespace tests\unit\modules\telegram\infrastructure\config;

use Codeception\Test\Unit;
use modules\telegram\infrastructure\config\InvalidTelegramBotApiConfigException;
use modules\telegram\infrastructure\config\TelegramBotApiConfig;

final class TelegramBotApiConfigTest extends Unit
{
    /** @dataProvider validConfiguration */
    public function testAcceptsModuleBotKeysAndTokenBoundaries(string $botKey, string $token): void
    {
        $config = new TelegramBotApiConfig($botKey, $token);
        self::assertTrue($config->botKey === $botKey, 'bot_key_changed');
        self::assertFalse(array_key_exists('token', get_object_vars($config)), 'token_is_public');
    }

    /** @return iterable<string, array{string, string}> */
    public static function validConfiguration(): iterable
    {
        yield 'minimal' => ['b', '1:x'];
        yield 'unicode-and-internal-space' => ['тест бот', '000123:synthetic_A-z09'];
        yield 'maximum' => [str_repeat('я', 64), '1:' . str_repeat('x', 510)];
    }

    /** @dataProvider invalidConfiguration */
    public function testRejectsInvalidConfigurationWithOnlySafeReason(string $botKey, string $token): void
    {
        $this->expectException(InvalidTelegramBotApiConfigException::class);
        $this->expectExceptionMessageMatches('/\Ainvalid_telegram_bot_api_config\z/');
        new TelegramBotApiConfig($botKey, $token);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidConfiguration(): iterable
    {
        foreach (['', ' bot', "bot\n", str_repeat('я', 65), "\xFF"] as $index => $botKey) {
            yield 'bot-' . $index => [$botKey, '123:synthetic'];
        }
        foreach (['', '123', ':secret', '123:', 'abc:secret', '-1:secret', '1:two:parts',
            ' 1:secret', '1:secret ', "1:secret\n", "1:se\0cret", '1:секрет', "1:\xFF",
            '1:a/b', '1:a?b', '1:a#b', '1:a%b', '1:a@b', '1:a+b', '1:' . str_repeat('x', 511),
        ] as $index => $token) {
            yield 'token-' . $index => ['test-bot', $token];
        }
    }

    public function testEnvironmentPrecedenceWithoutUnrelatedSecrets(): void
    {
        $names = ['TELEGRAM_BOT_KEY', 'TELEGRAM_BOT_TOKEN', 'TELEGRAM_WEBHOOK_SECRET',
            'TELEGRAM_CALLBACK_CURRENT_KEY', 'TELEGRAM_CALLBACK_PREVIOUS_KEY'];
        $saved = $_ENV;
        $process = array_map('getenv', $names);
        try {
            foreach ($names as $name) {
                unset($_ENV[$name]);
                putenv($name);
            }
            putenv('TELEGRAM_BOT_KEY=process-bot');
            putenv('TELEGRAM_BOT_TOKEN=1:process_synthetic');
            $config = TelegramBotApiConfig::fromEnvironment();
            self::assertSame('process-bot', $config->botKey);
            self::assertTrue($config->token() === '1:process_synthetic', 'process_token_not_used');

            $_ENV['TELEGRAM_BOT_KEY'] = 'environment-bot';
            $_ENV['TELEGRAM_BOT_TOKEN'] = '2:environment_synthetic';
            $config = TelegramBotApiConfig::fromEnvironment();
            self::assertSame('environment-bot', $config->botKey);
            self::assertTrue($config->token() === '2:environment_synthetic', 'environment_token_not_used');
        } finally {
            $_ENV = $saved;
            foreach ($names as $index => $name) {
                putenv($process[$index] === false ? $name : $name . '=' . $process[$index]);
            }
        }
    }

    /** @dataProvider invalidEnvironment */
    public function testInvalidOrMissingEnvironmentNeverFallsBack(string $name, mixed $value, bool $missing): void
    {
        $saved = $_ENV;
        $process = getenv($name);
        try {
            $_ENV['TELEGRAM_BOT_KEY'] = 'test-bot';
            $_ENV['TELEGRAM_BOT_TOKEN'] = '1:synthetic';
            if ($missing) {
                unset($_ENV[$name]);
                putenv($name);
            } else {
                putenv($name . '=' . ($name === 'TELEGRAM_BOT_KEY' ? 'fallback-bot' : '2:fallback_synthetic'));
                $_ENV[$name] = $value;
            }
            $this->expectException(InvalidTelegramBotApiConfigException::class);
            $this->expectExceptionMessageMatches('/\Ainvalid_telegram_bot_api_config\z/');
            TelegramBotApiConfig::fromEnvironment();
        } finally {
            $_ENV = $saved;
            putenv($process === false ? $name : $name . '=' . $process);
        }
    }

    /** @return iterable<string, array{string, mixed, bool}> */
    public static function invalidEnvironment(): iterable
    {
        foreach (['TELEGRAM_BOT_KEY', 'TELEGRAM_BOT_TOKEN'] as $name) {
            yield $name . '-missing' => [$name, null, true];
            foreach ([null, '', false, 1, []] as $index => $value) {
                yield $name . '-' . $index => [$name, $value, false];
            }
        }
    }
}
