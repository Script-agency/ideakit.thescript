<?php

declare(strict_types=1);

namespace tests\integration\modules\telegram\infrastructure\http;

use Codeception\Test\Unit;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\HttpFactory;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use modules\telegram\infrastructure\http\TelegramHttpClientFactory;
use modules\telegram\infrastructure\http\TelegramHttpRequestException;
use modules\telegram\infrastructure\http\TelegramHttpResponseException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Process\Process;
use tests\fixtures\platform\PlatformTestEnvironment;
use tests\fixtures\telegram\http\LocalHttpServer;
use yii\BaseYii;

final class TelegramHttpClientTest extends Unit
{
    private ?LocalHttpServer $server = null;

    protected function _after(): void
    {
        $this->server?->stop();
        $this->server = null;
    }

    public function testPostIsCompleteAndClientConstructionDoesNotConnect(): void
    {
        $client = $this->client();
        self::assertSame(0, $this->server->snapshot()['connections']);
        $text = "{\"text\":\"Синтетический текст 🧪 &\"}\n";
        $request = $this->request('/ok', $text)->withHeader('X-Synthetic', 'synthetic-header')
            ->withHeader('Expect', '100-continue');
        $response = $client->sendRequest($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $response->getBody()->tell());
        self::assertSame('synthetic-response', $response->getBody()->getContents());
        $stats = $this->server->snapshot();
        self::assertSame(1, $stats['requests']);
        self::assertTrue(hash_equals(hash('sha256', $text), $stats['body_hash']));
        self::assertTrue(hash_equals(hash('sha256', 'synthetic-header'), $stats['header_hash']));
        self::assertTrue($stats['identity']);
        self::assertFalse($stats['expect']);
        self::assertSame(0, $request->getBody()->tell());
    }

    /** @dataProvider statusCodes */
    public function testErrorStatusesAndRedirectAreResponsesWithoutRetry(int $status): void
    {
        $client = $this->client();
        $path = $status === 302 ? '/redirect' : '/status' . $status;
        $started = hrtime(true);
        $response = $client->sendRequest($this->request($path)->withHeader('Expect', '100-continue'));
        self::assertSame($status, $response->getStatusCode());
        self::assertLessThan(3, (hrtime(true) - $started) / 1e9);
        self::assertSame($status === 302 ? 'synthetic-response' : 'status-' . $status, $response->getBody()->getContents());
        $stats = $this->server->snapshot();
        self::assertSame(1, $stats['requests']);
        self::assertSame(0, $stats['redirected']);
    }

    /** @return iterable<string, array{int}> */
    public static function statusCodes(): iterable
    {
        foreach ([302, 400, 417, 429, 500] as $status) {
            yield (string) $status => [$status];
        }
    }

    /** @dataProvider rejectedRequests */
    public function testRejectedRequestDoesNotConnect(string $scenario): void
    {
        $client = $this->client();
        $request = match ($scenario) {
            'origin' => (new HttpFactory())->createRequest('POST', 'http://127.0.0.1:1/ok'),
            'host' => $this->request('/ok')->withHeader('Host', 'elsewhere.invalid'),
            default => $this->request('/ok', str_repeat('r', 65537)),
        };
        try {
            $client->sendRequest($request);
            self::fail('request_failure_expected');
        } catch (TelegramHttpRequestException) {
            self::assertSame(0, $this->server->snapshot()['connections']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function rejectedRequests(): iterable
    {
        yield 'origin' => ['origin'];
        yield 'host' => ['host'];
        yield 'body' => ['body'];
    }

    /** @dataProvider responseSizes */
    public function testResponseLimitIsIndependentOfFraming(string $framing, int $size): void
    {
        $client = $this->client(new TelegramHttpConfig(500, 3000, 1, 1, 65536, 32));
        $request = $this->request('/' . $framing . '/' . $size);
        try {
            $response = $client->sendRequest($request);
            self::assertSame(32, $size);
            self::assertSame(str_repeat('r', 32), $response->getBody()->getContents());
        } catch (TelegramHttpResponseException $failure) {
            self::assertSame(33, $size);
            self::assertSame('telegram_http_response_too_large', $failure->getMessage());
        }
        self::assertSame('synthetic-response', $client->sendRequest($this->request('/ok'))->getBody()->getContents());
        self::assertSame(2, $this->server->snapshot()['requests']);
    }

    /** @return iterable<string, array{string, int}> */
    public static function responseSizes(): iterable
    {
        foreach (['length', 'no-length', 'chunked'] as $framing) {
            foreach ([32, 33] as $size) {
                yield $framing . '-' . $size => [$framing, $size];
            }
        }
    }

    public function testLimitStopsReceivingBeforeTheResponseIsComplete(): void
    {
        $client = $this->client(new TelegramHttpConfig(500, 3000, 1, 1, 65536, 32));
        $started = hrtime(true);
        try {
            $client->sendRequest($this->request('/overflow-open'));
            self::fail('response_limit_expected');
        } catch (TelegramHttpResponseException $failure) {
            self::assertSame('telegram_http_response_too_large', $failure->getMessage());
            self::assertLessThan(1.5, (hrtime(true) - $started) / 1e9);
        }
    }

    public function testCompressedResponseIsReturnedAsRawLimitedBytes(): void
    {
        $client = $this->client();
        $response = $client->sendRequest($this->request('/gzip'));
        self::assertSame('gzip', $response->getHeaderLine('Content-Encoding'));
        self::assertSame(gzencode('synthetic-compressed-response'), $response->getBody()->getContents());
        $limited = $this->client(new TelegramHttpConfig(500, 3000, 1, 1, 65536, 16));
        $this->expectException(TelegramHttpResponseException::class);
        $limited->sendRequest($this->request('/gzip'));
    }

    /** @dataProvider timeoutScenarios */
    public function testTimeoutBoundsTheRealTransfer(string $scenario, int $totalMs, float $minimum, float $maximum): void
    {
        $client = $this->client(new TelegramHttpConfig(300, $totalMs, 1, 1, 65536, 65536));
        $started = hrtime(true);
        try {
            $client->sendRequest($this->request('/' . $scenario));
            self::fail('network_timeout_expected');
        } catch (NetworkExceptionInterface) {
            $elapsed = (hrtime(true) - $started) / 1e9;
            self::assertGreaterThanOrEqual($minimum, $elapsed);
            self::assertLessThan($maximum, $elapsed);
        }
    }

    /** @return iterable<string, array{string, int, float, float}> */
    public static function timeoutScenarios(): iterable
    {
        yield 'low-speed' => ['stall', 3000, 0.7, 2.5];
        yield 'total-despite-progress' => ['trickle', 1500, 1.0, 2.5];
    }

    /** @dataProvider lostResponses */
    public function testLostResponseDoesNotReplayPost(string $scenario, bool $prime): void
    {
        $client = $this->client();
        if ($prime) {
            self::assertSame(200, $client->sendRequest($this->request('/prime'))->getStatusCode());
        }
        try {
            $client->sendRequest($this->request('/' . $scenario, 'synthetic-effect'));
            self::fail('incomplete_response_expected');
        } catch (ClientExceptionInterface) {
            $stats = $this->server->snapshot();
            self::assertSame($prime ? 2 : 1, $stats['requests']);
            self::assertSame($prime ? 2 : 1, $stats['connections']);
        }
        self::assertSame(200, $client->sendRequest($this->request('/ok'))->getStatusCode());
        self::assertSame($prime ? 3 : 2, $this->server->snapshot()['requests']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function lostResponses(): iterable
    {
        yield 'no-response' => ['drop-empty', false];
        yield 'partial-response' => ['drop-partial', false];
        yield 'after-keep-alive' => ['drop-empty', true];
    }

    public function testUntrustedTlsIsRejectedByTheSameClient(): void
    {
        $this->server = new LocalHttpServer(true);
        $context = stream_context_create(['ssl' => [
            'cafile' => $this->server->certificatePath(), 'verify_peer' => true,
            'verify_peer_name' => true, 'peer_name' => '127.0.0.1',
        ]]);
        $connection = stream_socket_client(str_replace('https:', 'tls:', $this->server->origin()), $errno, $error, 2, STREAM_CLIENT_CONNECT, $context);
        self::assertTrue(is_resource($connection), 'local_tls_fixture_not_ready');
        try {
            fwrite($connection, "GET /ok HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
            stream_set_timeout($connection, 2);
            self::assertTrue(str_contains((string) fread($connection, 1024), '200 Synthetic'));
        } finally {
            fclose($connection);
        }
        try {
            $this->client()->sendRequest($this->request('/ok'));
            self::fail('tls_verification_failure_expected');
        } catch (RequestException $failure) {
            self::assertSame(CURLE_SSL_CACERT, $failure->getHandlerContext()['errno'] ?? null);
            $stats = $this->server->snapshot();
            self::assertSame(1, $stats['requests']);
            self::assertSame(2, $stats['connections']);
        }
    }

    public function testSensitiveExchangeDoesNotWriteDiagnostics(): void
    {
        $marker = 'synthetic-private-http-marker';
        if (getenv('TELEGRAM_HTTP_PRIVACY_CHILD') !== '1') {
            $environment = array_replace(
                array_fill_keys(array_keys(getenv()), false),
                PlatformTestEnvironment::applicationEnvironment(),
                PlatformTestEnvironment::databaseEnvironment(),
                ['TELEGRAM_HTTP_PRIVACY_CHILD' => '1'],
            );
            $process = new Process([
                PHP_BINARY, 'vendor/bin/codecept', 'run', 'integration',
                'tests/integration/modules/telegram/infrastructure/http/TelegramHttpClientTest.php:testSensitiveExchangeDoesNotWriteDiagnostics',
                '--no-colors',
            ], dirname(__DIR__, 6), $environment, null, 20);
            $process->run();
            self::assertTrue($process->isSuccessful(), 'http_privacy_probe_failed');
            self::assertTrue(!str_contains($process->getOutput() . $process->getErrorOutput(), $marker), 'http_privacy_output_failed');

            return;
        }
        $client = $this->client();
        $before = count(BaseYii::getLogger()->messages);
        $response = $client->sendRequest($this->request('/ok/' . $marker, $marker)->withHeader('X-Synthetic', $marker));
        self::assertSame(200, $response->getStatusCode());
        try {
            $client->sendRequest($this->request('/drop-empty/' . $marker, $marker)->withHeader('X-Synthetic', $marker));
            self::fail('incomplete_response_expected');
        } catch (ClientExceptionInterface) {
            self::assertTrue(count(BaseYii::getLogger()->messages) === $before, 'http_privacy_log_failed');
        }
    }

    private function client(?TelegramHttpConfig $config = null): ClientInterface
    {
        $this->server ??= new LocalHttpServer();
        $factory = new HttpFactory();

        return (new TelegramHttpClientFactory($config ?? TelegramHttpConfig::defaults(), $factory->createUri($this->server->origin()), $factory))->create();
    }

    private function request(string $path, string $body = ''): RequestInterface
    {
        $factory = new HttpFactory();

        return $factory->createRequest('POST', $this->server->origin() . $path)
            ->withHeader('Content-Type', 'application/json')->withBody($factory->createStream($body));
    }
}
