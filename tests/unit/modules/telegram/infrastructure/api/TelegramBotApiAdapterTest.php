<?php

declare(strict_types=1);

namespace tests\unit\modules\telegram\infrastructure\api;

use Codeception\Test\Unit;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\HttpFactory;
use InvalidArgumentException;
use modules\telegram\application\dto\AnswerTelegramCallback;
use modules\telegram\application\dto\SendTelegramMessage;
use modules\telegram\application\enum\TelegramApiFailureReason;
use modules\telegram\application\enum\TelegramApiOutcome;
use modules\telegram\infrastructure\api\TelegramBotApiAdapter;
use modules\telegram\infrastructure\api\TelegramBotApiRequestFactory;
use modules\telegram\infrastructure\api\TelegramBotApiResponseDecoder;
use modules\telegram\infrastructure\config\TelegramBotApiConfig;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use TypeError;

final class TelegramBotApiAdapterTest extends Unit
{
    public function testSequentialOutcomesUseOneCallEachAndReleaseOwnedBodies(): void
    {
        $psr17 = new HttpFactory();
        $responses = [
            $psr17->createResponse(429)->withHeader('Content-Type', 'application/json')->withBody($psr17->createStream('{"ok":false,"error_code":429,"parameters":{"retry_after":120}}')),
            $psr17->createResponse(403)->withHeader('Content-Type', 'application/json')->withBody($psr17->createStream('{"ok":false,"error_code":403,"description":"Forbidden: bot was blocked by the user"}')),
            $psr17->createResponse()->withHeader('Content-Type', 'application/json')->withBody($psr17->createStream('{"ok":true,"result":true}')),
        ];
        $requests = [];
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::exactly(3))->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request) use (&$requests, $responses): ResponseInterface {
                $requests[] = $request;

                return $responses[count($requests) - 1];
            },
        );
        $api = $this->adapter($client);
        $limited = $api->sendMessage(new SendTelegramMessage('test-bot', '123', 'private-marker'));
        $blocked = $api->sendMessage(new SendTelegramMessage('test-bot', '123', 'next-message'));
        $answer = $api->answerCallbackQuery(new AnswerTelegramCallback('test-bot', 'synthetic-callback'));
        self::assertSame(['RETRYABLE', null, 'rate_limited', 120], [
            $limited->outcome->value, $limited->messageId, $limited->reason?->value, $limited->retryAfterSeconds,
        ]);
        self::assertSame(['BLOCKED', null, 'bot_blocked', null], [
            $blocked->outcome->value, $blocked->messageId, $blocked->reason?->value, $blocked->retryAfterSeconds,
        ]);
        self::assertSame(['DELIVERED', null, null], [
            $answer->outcome->value, $answer->reason?->value, $answer->retryAfterSeconds,
        ]);
        foreach ([...$requests, ...$responses] as $http) {
            self::assertFalse($http->getBody()->isReadable(), 'owned_body_not_closed');
        }
    }

    /** @dataProvider localRefusals */
    public function testLocalRefusalNeverCallsClient(bool $callback, bool $oversized): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('sendRequest');
        $config = $oversized ? new TelegramHttpConfig(100, 1000, 1, 1, 1, 1024) : TelegramHttpConfig::defaults();
        $api = $this->adapter($client, $config);
        $bot = $oversized ? 'test-bot' : 'other-bot';
        $receipt = $callback
            ? $api->answerCallbackQuery(new AnswerTelegramCallback($bot, 'synthetic-callback'))
            : $api->sendMessage(new SendTelegramMessage($bot, '123', 'text'));
        self::assertSame(TelegramApiOutcome::PERMANENT, $receipt->outcome);
        self::assertSame(TelegramApiFailureReason::LOCAL_REQUEST_REJECTED, $receipt->reason);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function localRefusals(): iterable
    {
        yield 'message-bot' => [false, false];
        yield 'callback-bot' => [true, false];
        yield 'message-size' => [false, true];
        yield 'callback-size' => [true, true];
    }

    public function testTransportFailureIsUnknownAndDoesNotContaminateTheNextCall(): void
    {
        $psr17 = new HttpFactory();
        $requestBody = null;
        $calls = 0;
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::exactly(2))->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request) use (&$calls, &$requestBody, $psr17): ResponseInterface {
                if (++$calls === 1) {
                    $requestBody = $request->getBody();
                    throw new ConnectException('private-marker', $request, new RuntimeException('private-marker'));
                }

                return $psr17->createResponse()->withHeader('Content-Type', 'application/json')
                    ->withBody($psr17->createStream('{"ok":true,"result":true}'));
            },
        );
        $api = $this->adapter($client);
        $receipt = $api->sendMessage(new SendTelegramMessage('test-bot', '123', 'private-marker'));
        self::assertSame(TelegramApiOutcome::UNKNOWN, $receipt->outcome);
        self::assertSame(TelegramApiFailureReason::TRANSPORT_FAILURE, $receipt->reason);
        self::assertStringNotContainsString('private-marker', json_encode($receipt, JSON_THROW_ON_ERROR));
        self::assertFalse($requestBody?->isReadable(), 'failed_request_body_not_closed');
        self::assertSame(TelegramApiOutcome::DELIVERED, $api->answerCallbackQuery(new AnswerTelegramCallback('test-bot', 'next-callback'))->outcome);
    }

    /**
     * @param class-string<RuntimeException|TypeError|InvalidArgumentException> $failureClass
     * @dataProvider programmingErrors
     */
    public function testProgrammingFailureIsNotTranslatedToTransport(string $failureClass): void
    {
        $failure = new $failureClass('synthetic_programming_failure');
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())->method('sendRequest')->willThrowException($failure);
        $this->expectException($failureClass);
        $this->expectExceptionMessageMatches('/\Asynthetic_programming_failure\z/');
        $this->adapter($client)->answerCallbackQuery(new AnswerTelegramCallback('test-bot', 'synthetic-callback'));
    }

    /** @return iterable<string, array{class-string<RuntimeException|TypeError|InvalidArgumentException>}> */
    public static function programmingErrors(): iterable
    {
        yield 'runtime' => [RuntimeException::class];
        yield 'type' => [TypeError::class];
        yield 'argument-from-client' => [InvalidArgumentException::class];
    }

    public function testCleanupFailureCannotCancelAConfirmedReceipt(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('isReadable')->willReturn(true);
        $body->method('eof')->willReturn(true);
        $body->method('read')->willReturnOnConsecutiveCalls('{"ok":true,"result":true}', '');
        $body->expects(self::once())->method('close')->willThrowException(new RuntimeException('private-marker'));
        $response = (new HttpFactory())->createResponse()->withHeader('Content-Type', 'application/json')->withBody($body);
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())->method('sendRequest')->willReturn($response);
        self::assertSame(TelegramApiOutcome::DELIVERED, $this->adapter($client)->answerCallbackQuery(new AnswerTelegramCallback('test-bot', 'synthetic-callback'))->outcome);
    }

    private function adapter(ClientInterface $client, ?TelegramHttpConfig $config = null): TelegramBotApiAdapter
    {
        $config ??= TelegramHttpConfig::defaults();
        $psr17 = new HttpFactory();

        return new TelegramBotApiAdapter($client, new TelegramBotApiRequestFactory(
            new TelegramBotApiConfig('test-bot', '123:synthetic_A-z09'),
            $config,
            $psr17->createUri('https://api.telegram.org'),
            $psr17,
            $psr17,
        ), new TelegramBotApiResponseDecoder($config->maxResponseBodyBytes));
    }
}
