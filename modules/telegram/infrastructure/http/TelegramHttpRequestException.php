<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\http;

use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

final class TelegramHttpRequestException extends RuntimeException implements RequestExceptionInterface
{
    private function __construct(
        private readonly RequestInterface $request,
        string $reason,
        ?RuntimeException $previous = null,
    ) {
        parent::__construct($reason, 0, $previous);
    }

    public static function invalidDestination(RequestInterface $request): self
    {
        return new self($request, 'telegram_http_destination_invalid');
    }

    public static function invalidBody(RequestInterface $request, ?RuntimeException $previous = null): self
    {
        return new self($request, 'telegram_http_body_invalid', $previous);
    }

    public static function bodyTooLarge(RequestInterface $request): self
    {
        return new self($request, 'telegram_http_request_too_large');
    }

    /** Запрос и цепочка причин доступны по PSR-18, но не предназначены для журналирования. */
    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
