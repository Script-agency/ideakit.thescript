<?php

declare(strict_types=1);

namespace tests\unit\modules\telegram\infrastructure\http;

use Codeception\Test\Unit;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\HttpFactory;
use modules\telegram\infrastructure\http\BoundedResponseStream;
use modules\telegram\infrastructure\http\TelegramHttpResponseException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class BoundedResponseStreamTest extends Unit
{
    public function testLimitIsEnforcedBeforeWritingExcessBytes(): void
    {
        $underlying = (new HttpFactory())->createStream();
        $stream = $this->bounded($underlying, 4);
        self::assertSame(2, $stream->write('ab'));
        self::assertSame(2, $stream->write('cd'));
        try {
            $stream->write('private-excess');
            self::fail('response_limit_expected');
        } catch (TelegramHttpResponseException $failure) {
            self::assertInstanceOf(ClientExceptionInterface::class, $failure);
            self::assertSame('telegram_http_response_too_large', $failure->getMessage());
        }
        $underlying->rewind();
        self::assertSame('abcd', $underlying->getContents());
    }

    public function testSeekingDoesNotResetTheWriteBudgetAndDetachExposesNoResource(): void
    {
        $stream = $this->bounded((new HttpFactory())->createStream(), 4);
        $stream->write('abcd');
        $stream->rewind();
        try {
            $stream->write('x');
            self::fail('response_limit_expected');
        } catch (TelegramHttpResponseException) {
            self::assertSame('abcd', $stream->getContents());
        }
        self::assertNull($stream->detach());
        self::assertFalse($stream->isWritable());
        self::assertFalse($stream->isReadable());
    }

    public function testSparseSeekCannotBypassTheStorageLimit(): void
    {
        $resource = tmpfile();
        self::assertIsResource($resource, 'temporary_stream_unavailable');
        $underlying = (new HttpFactory())->createStreamFromResource($resource);
        try {
            $stream = $this->bounded($underlying, 4);
            $stream->seek(4);
            $stream->write('x');
            self::fail('response_limit_expected');
        } catch (TelegramHttpResponseException $failure) {
            self::assertSame('telegram_http_response_too_large', $failure->getMessage());
            self::assertSame(0, $underlying->getSize());
        } finally {
            $underlying->close();
        }
    }

    /** @dataProvider writeFailures */
    public function testFailedWriteIsNotAcceptedAsComplete(bool $partial): void
    {
        $cause = new RuntimeException('synthetic-private-stream-error');
        $underlying = FnStream::decorate((new HttpFactory())->createStream(), [
            'write' => static fn (string $text): int => $partial ? 1 : throw $cause,
        ]);
        $stream = $this->bounded($underlying, 4);
        try {
            $stream->write('abcd');
            self::fail('response_write_failure_expected');
        } catch (TelegramHttpResponseException $failure) {
            self::assertSame('telegram_http_response_stream_invalid', $failure->getMessage());
            if (!$partial) {
                self::assertSame($cause, $failure->getPrevious());
            }
        }
        $this->expectException(TelegramHttpResponseException::class);
        $stream->write('x');
    }

    /** @return iterable<string, array{bool}> */
    public static function writeFailures(): iterable
    {
        yield 'partial' => [true];
        yield 'exception' => [false];
    }

    private function bounded(StreamInterface $stream, int $limit): StreamInterface
    {
        return new BoundedResponseStream($stream, $limit);
    }
}
