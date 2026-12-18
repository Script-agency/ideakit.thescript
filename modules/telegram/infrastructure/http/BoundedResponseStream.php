<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\http;

use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

final class BoundedResponseStream implements StreamInterface
{
    private int $written = 0;
    private bool $failed = false;

    /** @throws InvalidArgumentException */
    public function __construct(private readonly StreamInterface $stream, private readonly int $limit)
    {
        if ($limit < 1 || $stream->getSize() !== 0 || !$stream->isWritable() || $stream->tell() !== 0) {
            throw new InvalidArgumentException('telegram_http_response_stream_invalid');
        }
    }

    public function write(string $string): int
    {
        if ($this->failed) {
            throw TelegramHttpResponseException::invalidStream();
        }
        $length = strlen($string);
        if ($length > $this->limit - $this->written) {
            $this->failed = true;
            throw TelegramHttpResponseException::tooLarge();
        }
        try {
            if ($this->stream->tell() > $this->limit - $length) {
                throw TelegramHttpResponseException::tooLarge();
            }
            $written = $this->stream->write($string);
        } catch (TelegramHttpResponseException $failure) {
            $this->failed = true;
            throw $failure;
        } catch (RuntimeException $failure) {
            $this->failed = true;
            throw TelegramHttpResponseException::invalidStream($failure);
        }
        if ($written !== $length) {
            $this->failed = true;
            throw TelegramHttpResponseException::invalidStream();
        }
        $this->written += $written;

        return $written;
    }

    public function __toString(): string
    {
        try {
            return (string) $this->stream;
        } catch (Throwable) {
            // PSR-7 запрещает исключение при приведении потока к строке; getContents() сохраняет явный отказ.
            return '';
        }
    }

    public function close(): void
    {
        $this->stream->close();
    }

    /** @return null */
    public function detach(): mixed
    {
        // Ресурс не выдаётся наружу: запись в обход ограничителя недопустима.
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return $this->stream->getSize();
    }

    public function tell(): int
    {
        return $this->stream->tell();
    }

    public function eof(): bool
    {
        return $this->stream->eof();
    }

    public function isSeekable(): bool
    {
        return $this->stream->isSeekable();
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->stream->seek($offset, $whence);
    }

    public function rewind(): void
    {
        $this->stream->rewind();
    }

    public function isWritable(): bool
    {
        return $this->stream->isWritable();
    }

    public function isReadable(): bool
    {
        return $this->stream->isReadable();
    }

    public function read(int $length): string
    {
        return $this->stream->read($length);
    }

    public function getContents(): string
    {
        return $this->stream->getContents();
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $this->stream->getMetadata($key);
    }
}
