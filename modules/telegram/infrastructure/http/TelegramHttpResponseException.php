<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\http;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

final class TelegramHttpResponseException extends RuntimeException implements ClientExceptionInterface
{
    private function __construct(string $reason, ?RuntimeException $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }

    public static function tooLarge(): self
    {
        return new self('telegram_http_response_too_large');
    }

    public static function invalidStream(?RuntimeException $previous = null): self
    {
        return new self('telegram_http_response_stream_invalid', $previous);
    }
}
