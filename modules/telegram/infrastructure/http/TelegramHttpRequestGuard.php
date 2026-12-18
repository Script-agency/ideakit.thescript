<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\http;

use GuzzleHttp\Psr7\HttpFactory;
use InvalidArgumentException;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;

final class TelegramHttpRequestGuard
{
    /** @throws InvalidArgumentException */
    public function __construct(
        private readonly TelegramHttpConfig $config,
        private readonly UriInterface $origin,
    ) {
        if (!in_array(strtolower($origin->getScheme()), ['http', 'https'], true)
            || $origin->getHost() === '' || $origin->getUserInfo() !== ''
            || !in_array($origin->getPath(), ['', '/'], true)
            || $origin->getQuery() !== '' || $origin->getFragment() !== '') {
            throw new InvalidArgumentException('telegram_http_origin_invalid');
        }
    }

    /** @throws TelegramHttpRequestException */
    public function prepare(RequestInterface $request): RequestInterface
    {
        $this->validateDestination($request);
        try {
            return $this->prepareBody($request);
        } catch (TelegramHttpRequestException $failure) {
            throw $failure;
        } catch (RuntimeException $failure) {
            throw TelegramHttpRequestException::invalidBody($request, $failure);
        }
    }

    private function validateDestination(RequestInterface $request): void
    {
        $uri = $request->getUri();
        if (strtolower($uri->getScheme()) !== strtolower($this->origin->getScheme())
            || strtolower($uri->getHost()) !== strtolower($this->origin->getHost())
            || $this->port($uri) !== $this->port($this->origin)
            || $uri->getUserInfo() !== '') {
            throw TelegramHttpRequestException::invalidDestination($request);
        }

        $host = $request->getHeader('Host');
        $pattern = '/\A' . preg_quote($uri->getHost(), '/') . '(?::([0-9]{1,5}))?\z/iD';
        if (count($host) !== 1 || preg_match($pattern, $host[0], $matches) !== 1) {
            throw TelegramHttpRequestException::invalidDestination($request);
        }
        $hostPort = isset($matches[1]) ? (int) $matches[1] : $this->defaultPort($uri);
        if ($hostPort !== $this->port($uri)) {
            throw TelegramHttpRequestException::invalidDestination($request);
        }
    }

    private function port(UriInterface $uri): int
    {
        return $uri->getPort() ?? $this->defaultPort($uri);
    }

    private function defaultPort(UriInterface $uri): int
    {
        return strtolower($uri->getScheme()) === 'https' ? 443 : 80;
    }

    private function prepareBody(RequestInterface $request): RequestInterface
    {
        $body = $request->getBody();
        $size = $body->getSize();
        if ($size === null || $size < 0 || !$body->isReadable() || !$body->isSeekable()
            || !in_array($body->getMetadata('uri'), ['php://temp', 'php://memory'], true)
            || $body->tell() !== 0) {
            throw TelegramHttpRequestException::invalidBody($request);
        }
        if ($size > $this->config->maxRequestBodyBytes) {
            throw TelegramHttpRequestException::bodyTooLarge($request);
        }

        $readFailed = true;
        try {
            $content = $this->readBody($body, $size);
            $readFailed = false;
        } finally {
            try {
                $body->rewind();
            } catch (RuntimeException $failure) {
                // Ошибка восстановления позиции не должна скрывать первоначальный отказ чтения.
                if (!$readFailed) {
                    throw $failure;
                }
            }
        }

        return $request->withBody((new HttpFactory())->createStream($content))
            ->withoutHeader('Transfer-Encoding')
            ->withHeader('Content-Length', (string) $size);
    }

    private function readBody(StreamInterface $body, int $size): string
    {
        $content = '';
        while (strlen($content) < $size) {
            $length = min(8192, $size - strlen($content));
            $part = $body->read($length);
            if ($part === '' || strlen($part) > $length) {
                throw new RuntimeException('telegram_http_body_invalid');
            }
            $content .= $part;
        }
        if ($body->read(1) !== '') {
            throw new RuntimeException('telegram_http_body_invalid');
        }

        return $content;
    }
}
