<?php

declare(strict_types=1);

namespace tests\unit\modules\telegram\infrastructure\http;

use Codeception\Test\Unit;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\NoSeekStream;
use InvalidArgumentException;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use modules\telegram\infrastructure\http\TelegramHttpRequestException;
use modules\telegram\infrastructure\http\TelegramHttpRequestGuard;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

final class TelegramHttpRequestGuardTest extends Unit
{
    private HttpFactory $factory;
    private TelegramHttpRequestGuard $guard;

    protected function _before(): void
    {
        $this->factory = new HttpFactory();
        $this->guard = new TelegramHttpRequestGuard(
            TelegramHttpConfig::defaults(),
            $this->factory->createUri('https://api.telegram.org'),
        );
    }

    /** @dataProvider validDestinations */
    public function testEquivalentOriginsReachDownstreamOnce(string $uri, string $host): void
    {
        $request = $this->request($uri)->withHeader('Host', $host);
        $calls = [];
        $this->dispatch($request, $calls);
        self::assertCount(1, $calls);
        self::assertSame((string) $request->getUri(), (string) $calls[0]->getUri());
    }

    /** @return iterable<string, array{string, string}> */
    public static function validDestinations(): iterable
    {
        yield 'canonical' => ['https://api.telegram.org/botSynthetic/method', 'api.telegram.org'];
        yield 'case-and-default-port' => ['https://API.TELEGRAM.ORG:443/method', 'API.TELEGRAM.ORG:443'];
    }

    /**
     * @param list<string> $host
     * @dataProvider invalidDestinations
     */
    public function testInvalidDestinationNeverReachesDownstream(string $uri, array $host): void
    {
        $request = $this->request($uri)->withoutHeader('Host');
        if ($host !== []) {
            $request = $request->withHeader('Host', $host);
        }
        $this->assertRejected($request, 'telegram_http_destination_invalid');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function invalidDestinations(): iterable
    {
        yield 'host-prefix' => ['https://api.telegram.org.invalid/method', ['api.telegram.org.invalid']];
        yield 'protocol' => ['http://api.telegram.org/method', ['api.telegram.org']];
        yield 'port' => ['https://api.telegram.org:8443/method', ['api.telegram.org:8443']];
        yield 'userinfo' => ['https://synthetic-user:synthetic-secret@api.telegram.org/method', ['api.telegram.org']];
        yield 'host-override' => ['https://api.telegram.org/method', ['elsewhere.invalid']];
        yield 'host-port' => ['https://api.telegram.org/method', ['api.telegram.org:80']];
        yield 'host-userinfo' => ['https://api.telegram.org/method', ['synthetic-user@api.telegram.org']];
        yield 'multiple-hosts' => ['https://api.telegram.org/method', ['api.telegram.org', 'api.telegram.org']];
        yield 'combined-hosts' => ['https://api.telegram.org/method', ['api.telegram.org, api.telegram.org']];
        yield 'missing-host' => ['https://api.telegram.org/method', []];
        yield 'relative' => ['/method', ['api.telegram.org']];
    }

    public function testExplicitLoopbackOriginIsNotAProductionFallback(): void
    {
        $request = $this->request('http://127.0.0.1:12345/method');
        $this->assertRejected($request, 'telegram_http_destination_invalid');
        $guard = new TelegramHttpRequestGuard(
            TelegramHttpConfig::defaults(),
            $this->factory->createUri('http://127.0.0.1:12345'),
        );
        self::assertSame('127.0.0.1:12345', $guard->prepare($request)->getHeaderLine('Host'));
        $this->expectException(TelegramHttpRequestException::class);
        $guard->prepare($request->withHeader('Host', '127.0.0.1'));
    }

    /** @dataProvider invalidOrigins */
    public function testInvalidTrustedOriginIsRejected(string $origin): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\Atelegram_http_origin_invalid\z/');
        new TelegramHttpRequestGuard(TelegramHttpConfig::defaults(), $this->factory->createUri($origin));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidOrigins(): iterable
    {
        yield 'relative' => ['/method'];
        yield 'unsupported-scheme' => ['ftp://api.telegram.org'];
        yield 'credentials' => ['https://synthetic-secret@api.telegram.org'];
        yield 'path' => ['https://api.telegram.org/method'];
        yield 'query' => ['https://api.telegram.org?synthetic-secret'];
        yield 'fragment' => ['https://api.telegram.org#synthetic-secret'];
    }

    /** @dataProvider bodySizes */
    public function testCompleteBodyAndFramingArePreparedWithoutChangingOwner(string $text): void
    {
        $size = strlen($text);
        $stream = $this->factory->createStream($text);
        $request = $this->request()->withBody($stream)
            ->withHeader('Content-Length', ['1', '999999'])
            ->withHeader('Transfer-Encoding', 'chunked');
        $prepared = $this->guard->prepare($request);
        self::assertSame($text, $prepared->getBody()->getContents());
        self::assertSame((string) $size, $prepared->getHeaderLine('Content-Length'));
        self::assertFalse($prepared->hasHeader('Transfer-Encoding'));
        self::assertNotSame($stream, $prepared->getBody());
        $prepared->getBody()->close();
        self::assertSame(0, $stream->tell());
        self::assertSame($text, $stream->getContents());
        self::assertSame(['1', '999999'], $request->getHeader('Content-Length'));
        self::assertTrue($request->hasHeader('Transfer-Encoding'));
    }

    /** @return iterable<string, array{string}> */
    public static function bodySizes(): iterable
    {
        yield 'empty' => [''];
        yield 'limit' => [str_repeat('&', 65536)];
        yield 'original-bytes' => ["{\"text\":\"Синтетический текст 🧪 & < >\"}\n"];
    }

    /** @dataProvider invalidBodies */
    public function testInvalidBodyNeverReachesDownstream(string $scenario): void
    {
        $stream = $this->factory->createStream($scenario === 'oversized' ? str_repeat('x', 65537) : 'test');
        $reason = 'telegram_http_body_invalid';
        switch ($scenario) {
            case 'oversized':
                $reason = 'telegram_http_request_too_large';
                break;
            case 'cursor':
                $stream->read(1);
                break;
            case 'unknown-size':
                $stream = FnStream::decorate($stream, ['getSize' => static fn (): ?int => null]);
                break;
            case 'negative-size':
                $stream = FnStream::decorate($stream, ['getSize' => static fn (): int => -1]);
                break;
            case 'nonseekable':
                $stream = new NoSeekStream($stream);
                break;
            case 'unreadable':
                $stream = FnStream::decorate($stream, ['isReadable' => static fn (): bool => false]);
                break;
            case 'file':
                $stream = FnStream::decorate($stream, ['getMetadata' => static fn (): string => '/synthetic/file']);
                break;
            case 'size-underreported':
                $stream = FnStream::decorate($stream, ['getSize' => static fn (): int => 1]);
                break;
            case 'size-overreported':
                $stream = FnStream::decorate($stream, ['getSize' => static fn (): int => 5]);
                break;
            case 'detached':
                $stream->close();
                break;
        }
        $this->assertRejected($this->request()->withBody($stream)->withHeader('Content-Length', '0'), $reason);
        if (in_array($scenario, ['size-underreported', 'size-overreported'], true)) {
            self::assertSame(0, $stream->tell());
        }
        if ($scenario === 'cursor') {
            self::assertSame(1, $stream->tell());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBodies(): iterable
    {
        foreach ([
            'oversized', 'cursor', 'unknown-size', 'negative-size', 'nonseekable', 'unreadable',
            'file', 'size-underreported', 'size-overreported', 'detached',
        ] as $scenario) {
            yield $scenario => [$scenario];
        }
    }

    /** @dataProvider rewindFailures */
    public function testReadFailureRetainsPrivateCauseDuringCleanup(bool $rewindFails): void
    {
        $cause = new RuntimeException('synthetic-private-body-and-secret');
        $body = $this->factory->createStream('test');
        $operations = [
            'read' => static function (int $length) use ($body, $cause): string {
                $body->read(1);
                throw $cause;
            },
        ];
        if ($rewindFails) {
            $operations['rewind'] = static function (): never {
                throw new RuntimeException('synthetic-cleanup-secret');
            };
        }
        $stream = FnStream::decorate($body, $operations);
        try {
            $this->guard->prepare($this->request()->withBody($stream));
            self::fail('request_failure_expected');
        } catch (TelegramHttpRequestException $failure) {
            self::assertSame('telegram_http_body_invalid', $failure->getMessage());
            self::assertSame($cause, $failure->getPrevious());
            self::assertSame($rewindFails ? 1 : 0, $stream->tell());
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function rewindFailures(): iterable
    {
        yield 'rewind-succeeds' => [false];
        yield 'rewind-fails' => [true];
    }

    public function testRewindFailureAfterReadingIsNotSuccess(): void
    {
        $cause = new RuntimeException('synthetic-cleanup-secret');
        $stream = FnStream::decorate($this->factory->createStream('test'), [
            'rewind' => static function () use ($cause): never {
                throw $cause;
            },
        ]);
        try {
            $this->guard->prepare($this->request()->withBody($stream));
            self::fail('request_failure_expected');
        } catch (TelegramHttpRequestException $failure) {
            self::assertSame('telegram_http_body_invalid', $failure->getMessage());
            self::assertSame($cause, $failure->getPrevious());
        }
    }

    public function testSequentialRequestsDoNotShareBodyState(): void
    {
        $first = $this->request()->withBody($this->factory->createStream('first'));
        $second = $this->request()->withBody($this->factory->createStream('second'));
        $this->assertRejected($first->withHeader('Host', 'elsewhere.invalid'), 'telegram_http_destination_invalid');
        $preparedFirst = $this->guard->prepare($first);
        $preparedSecond = $this->guard->prepare($second);
        self::assertSame('first', $preparedFirst->getBody()->getContents());
        self::assertSame('second', $preparedSecond->getBody()->getContents());
        self::assertSame('first', $this->guard->prepare($first)->getBody()->getContents());
    }

    private function request(string $uri = 'https://api.telegram.org/method'): RequestInterface
    {
        return $this->factory->createRequest('POST', $uri);
    }

    private function assertRejected(RequestInterface $request, string $reason): void
    {
        $calls = [];
        try {
            $this->dispatch($request, $calls);
            self::fail('request_failure_expected');
        } catch (TelegramHttpRequestException $failure) {
            self::assertInstanceOf(RequestExceptionInterface::class, $failure);
            self::assertSame($reason, $failure->getMessage());
            self::assertSame($request, $failure->getRequest());
            self::assertCount(0, $calls);
        }
    }

    /** @param list<RequestInterface> $calls */
    private function dispatch(RequestInterface $request, array &$calls): void
    {
        $prepared = $this->guard->prepare($request);
        $calls[] = $prepared;
    }
}
