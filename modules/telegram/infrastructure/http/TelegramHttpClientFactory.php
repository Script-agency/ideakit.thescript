<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\http;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\PrepareBodyMiddleware;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;

final class TelegramHttpClientFactory
{
    public function __construct(
        private readonly TelegramHttpConfig $config,
        private readonly UriInterface $origin,
        private readonly StreamFactoryInterface $streams,
    ) {
    }

    public function create(): ClientInterface
    {
        $guard = new TelegramHttpRequestGuard($this->config, $this->origin);
        $client = new Client([
            'handler' => new PrepareBodyMiddleware(new CurlHandler(['handle_factory' => new CurlFactory(0)])),
            'connect_timeout' => $this->config->connectTimeoutMs / 1000,
            'timeout' => $this->config->totalTimeoutMs / 1000,
            'verify' => true, 'allow_redirects' => false, 'http_errors' => false,
            'decode_content' => false, 'proxy' => '', 'cookies' => false,
            'auth' => null, 'debug' => false, 'expect' => false,
            'curl' => [
                CURLOPT_LOW_SPEED_LIMIT => $this->config->lowSpeedLimitBytesPerSecond,
                CURLOPT_LOW_SPEED_TIME => $this->config->lowSpeedTimeSeconds,
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
            ],
        ]);

        return new class ($client, $guard, $this->streams, $this->config->maxResponseBodyBytes) implements ClientInterface {
            public function __construct(
                private readonly Client $client,
                private readonly TelegramHttpRequestGuard $guard,
                private readonly StreamFactoryInterface $streams,
                private readonly int $responseLimit,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $prepared = $this->guard->prepare($request)
                    ->withProtocolVersion('1.1')
                    ->withoutHeader('Expect')
                    ->withHeader('Accept-Encoding', 'identity');
                $sink = null;
                try {
                    $sink = new BoundedResponseStream($this->streams->createStream(), $this->responseLimit);
                    $response = $this->client->send($prepared, ['sink' => $sink, 'synchronous' => true]);
                    $this->closeOwned($prepared->getBody());

                    return $response;
                } catch (Throwable $failure) {
                    $this->closeOwned($prepared->getBody(), $failure);
                    if ($sink !== null) {
                        $this->closeOwned($sink, $failure);
                    }
                    throw $failure;
                }
            }

            private function closeOwned(StreamInterface $stream, ?Throwable $primary = null): void
            {
                try {
                    $stream->close();
                } catch (RuntimeException $failure) {
                    if ($primary === null) {
                        throw TelegramHttpResponseException::invalidStream($failure);
                    }
                }
            }
        };
    }
}
