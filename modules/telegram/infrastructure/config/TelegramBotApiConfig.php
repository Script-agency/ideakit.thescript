<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\config;

final class TelegramBotApiConfig
{
    /** @throws InvalidTelegramBotApiConfigException */
    public function __construct(public readonly string $botKey, private readonly string $token)
    {
        if (trim($botKey) !== $botKey || preg_match('/\A\S(?:.{0,62}\S)?\z/us', $botKey) !== 1
            || strlen($token) > 512 || preg_match('/\A[0-9]+:[A-Za-z0-9_-]+\z/', $token) !== 1) {
            throw new InvalidTelegramBotApiConfigException();
        }
    }

    /** @throws InvalidTelegramBotApiConfigException */
    public static function fromEnvironment(): self
    {
        return new self(self::environment('TELEGRAM_BOT_KEY'), self::environment('TELEGRAM_BOT_TOKEN'));
    }

    public function token(): string
    {
        return $this->token;
    }

    private static function environment(string $name): string
    {
        $value = array_key_exists($name, $_ENV) ? $_ENV[$name] : getenv($name);
        if (!is_string($value)) {
            throw new InvalidTelegramBotApiConfigException();
        }

        return $value;
    }
}
