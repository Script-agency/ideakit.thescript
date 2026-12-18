<?php

declare(strict_types=1);

namespace tests\unit\modules\telegram\infrastructure\config;

use Codeception\Test\Unit;
use InvalidArgumentException;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use TypeError;

final class TelegramHttpConfigTest extends Unit
{
    public function testDefaultsAndValidBoundaries(): void
    {
        $defaults = TelegramHttpConfig::defaults();
        self::assertSame([3000, 10000, 5, 1, 65536, 65536], [
            $defaults->connectTimeoutMs, $defaults->totalTimeoutMs,
            $defaults->lowSpeedTimeSeconds, $defaults->lowSpeedLimitBytesPerSecond,
            $defaults->maxRequestBodyBytes, $defaults->maxResponseBodyBytes,
        ]);

        $minimum = new TelegramHttpConfig(1000, 1000, 1, 1, 1, 1);
        self::assertSame(1000, $minimum->connectTimeoutMs);
        $maximum = new TelegramHttpConfig(PHP_INT_MAX, PHP_INT_MAX, intdiv(PHP_INT_MAX, 1000), 1, 1, 1);
        self::assertSame(PHP_INT_MAX, $maximum->totalTimeoutMs);
    }

    /**
     * @param array{int, int, int, int, int, int} $values
     * @dataProvider invalidLimits
     */
    public function testInvalidLimitsAreNotCorrected(array $values): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\Atelegram_http_config_invalid\z/');
        new TelegramHttpConfig(...$values);
    }

    /** @return iterable<string, array{array{int, int, int, int, int, int}}> */
    public static function invalidLimits(): iterable
    {
        foreach (['connect', 'total', 'period', 'speed', 'request', 'response'] as $index => $name) {
            foreach ([0, -1] as $value) {
                $values = [3000, 10000, 5, 1, 65536, 65536];
                $values[$index] = $value;
                yield $name . '-' . $value => [$values];
            }
        }
        yield 'connect-exceeds-total' => [[10001, 10000, 5, 1, 65536, 65536]];
        yield 'period-exceeds-total' => [[1000, 4999, 5, 1, 65536, 65536]];
        yield 'period-overflow' => [[1, PHP_INT_MAX, PHP_INT_MAX, 1, 1, 1]];
    }

    /** @dataProvider invalidTypes */
    public function testWrongTypesAreNotCoerced(mixed $value): void
    {
        $this->expectException(TypeError::class);
        new TelegramHttpConfig($value, 10000, 5, 1, 65536, 65536);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidTypes(): iterable
    {
        yield 'numeric-string' => ['3000'];
        yield 'float' => [3000.0];
        yield 'boolean' => [true];
        yield 'null' => [null];
    }
}
