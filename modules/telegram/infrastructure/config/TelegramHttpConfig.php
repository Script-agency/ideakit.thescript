<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\config;

use InvalidArgumentException;

final class TelegramHttpConfig
{
    /** @throws InvalidArgumentException */
    public function __construct(
        public readonly int $connectTimeoutMs,
        public readonly int $totalTimeoutMs,
        public readonly int $lowSpeedTimeSeconds,
        public readonly int $lowSpeedLimitBytesPerSecond,
        public readonly int $maxRequestBodyBytes,
        public readonly int $maxResponseBodyBytes,
    ) {
        if (min(
            $connectTimeoutMs,
            $totalTimeoutMs,
            $lowSpeedTimeSeconds,
            $lowSpeedLimitBytesPerSecond,
            $maxRequestBodyBytes,
            $maxResponseBodyBytes,
        ) <= 0 || $connectTimeoutMs > $totalTimeoutMs
            || $lowSpeedTimeSeconds > intdiv($totalTimeoutMs, 1000)) {
            throw new InvalidArgumentException('telegram_http_config_invalid');
        }
    }

    public static function defaults(): self
    {
        return new self(3000, 10000, 5, 1, 65536, 65536);
    }
}
