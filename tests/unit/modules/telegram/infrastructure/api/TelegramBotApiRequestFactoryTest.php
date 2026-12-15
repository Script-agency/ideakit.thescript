<?php

declare(strict_types=1);

namespace tests\unit\modules\telegram\infrastructure\api;

use Codeception\Test\Unit;
use GuzzleHttp\Psr7\HttpFactory;
use InvalidArgumentException;
use modules\telegram\application\dto\AnswerTelegramCallback;
use modules\telegram\application\dto\SendTelegramMessage;
use modules\telegram\application\dto\TelegramReplyMarkup;
use modules\telegram\infrastructure\api\TelegramBotApiRequestFactory;
use modules\telegram\infrastructure\config\TelegramBotApiConfig;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

final class TelegramBotApiRequestFactoryTest extends Unit
{
    /** @dataProvider markups */
    public function testSendMessageKeepsPreparedTextAndNestedMarkup(?TelegramReplyMarkup $markup): void
    {
        $text = "  <b>Тест &amp; 🧪</b>\nhttps://example.invalid/a/b";
        $request = $this->factory()->sendMessage(new SendTelegramMessage('test-bot', '-9223372036854775808', $text, $markup));
        try {
            $this->assertRequest($request, 'sendMessage');
            $expected = ['chat_id' => '-9223372036854775808', 'text' => $text, 'parse_mode' => 'HTML'];
            if ($markup !== null) {
                $expected['reply_markup'] = $markup->toArray();
            }
            $this->assertBody($request, $expected);
        } finally {
            $request->getBody()->close();
        }
    }

    /** @return iterable<string, array{?TelegramReplyMarkup}> */
    public static function markups(): iterable
    {
        yield 'none' => [null];
        yield 'reply' => [TelegramReplyMarkup::fromArray([
            'keyboard' => [[['text' => 'Следующая идея']]],
            'resize_keyboard' => true,
            'one_time_keyboard' => false,
            'is_persistent' => true,
        ])];
        yield 'inline' => [TelegramReplyMarkup::fromArray([
            'inline_keyboard' => [[['text' => 'Детали', 'callback_data' => 'synthetic_callback_A-z09']]],
        ])];
    }

    /** @dataProvider callbackTexts */
    public function testCallbackPreservesNullEmptyTextFalseAndZero(?string $text, bool $showAlert): void
    {
        $request = $this->factory()->answerCallbackQuery(new AnswerTelegramCallback('test-bot', 'synthetic-callback', $text, $showAlert));
        try {
            $this->assertRequest($request, 'answerCallbackQuery');
            $expected = ['callback_query_id' => 'synthetic-callback', 'show_alert' => $showAlert, 'cache_time' => 0];
            if ($text !== null) {
                $expected['text'] = $text;
            }
            $this->assertBody($request, $expected);
        } finally {
            $request->getBody()->close();
        }
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function callbackTexts(): iterable
    {
        yield 'absent' => [null, false];
        yield 'empty' => ['', false];
        yield 'text-and-alert' => ["  <буквально> &amp; 🧪\n", true];
    }

    /** @dataProvider operations */
    public function testDifferentBotIsRejectedLocally(bool $callback): void
    {
        $psr17 = new HttpFactory();
        $requests = $this->createMock(RequestFactoryInterface::class);
        $requests->expects(self::never())->method('createRequest');
        $streams = $this->createMock(StreamFactoryInterface::class);
        $streams->expects(self::never())->method('createStream');
        $factory = new TelegramBotApiRequestFactory(
            new TelegramBotApiConfig('test-bot', '123:synthetic_A-z09'),
            TelegramHttpConfig::defaults(),
            $psr17->createUri('https://api.telegram.org'),
            $requests,
            $streams,
        );
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\Atelegram_bot_api_request_rejected\z/');
        if ($callback) {
            $factory->answerCallbackQuery(new AnswerTelegramCallback('other-bot', 'synthetic-callback'));
        } else {
            $factory->sendMessage(new SendTelegramMessage('other-bot', '1', 'text'));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function operations(): iterable
    {
        yield 'message' => [false];
        yield 'callback' => [true];
    }

    public function testFullJsonByteBudgetIsInclusiveAndSharedByBothOperations(): void
    {
        $message = new SendTelegramMessage('test-bot', '1', '<b>я🧪</b>');
        $expected = '{"chat_id":"1","text":"<b>я🧪</b>","parse_mode":"HTML"}';
        $size = strlen($expected);
        $request = $this->factory($size)->sendMessage($message);
        try {
            self::assertTrue($request->getBody()->getContents() === $expected, 'body_at_budget_changed');
        } finally {
            $request->getBody()->close();
        }

        foreach ([false, true] as $callback) {
            try {
                if ($callback) {
                    $this->factory(1)->answerCallbackQuery(new AnswerTelegramCallback('test-bot', 'synthetic-callback'));
                } else {
                    $this->factory($size - 1)->sendMessage($message);
                }
                self::fail('oversized_request_accepted');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('telegram_bot_api_request_rejected', $exception->getMessage());
                self::assertNull($exception->getPrevious());
            }
        }
    }

    public function testEachCallOwnsAnIndependentStreamAndUsesTheInjectedOrigin(): void
    {
        $factory = $this->factory(null, 'http://127.0.0.1:19000');
        $message = new SendTelegramMessage('test-bot', '1', 'first');
        $first = $factory->sendMessage($message);
        $second = $factory->answerCallbackQuery(new AnswerTelegramCallback('test-bot', 'synthetic-callback'));
        $third = $factory->sendMessage($message);
        try {
            self::assertTrue(
                (string) $first->getUri() === 'http://127.0.0.1:19000/bot123:synthetic_A-z09/sendMessage',
                'trusted_origin_not_used',
            );
            self::assertNotSame($first->getBody(), $third->getBody());
            self::assertTrue($first->getBody()->getContents() === $third->getBody()->getContents(), 'body_changed_between_calls');
            $first->getBody()->close();
            self::assertTrue($second->getBody()->isReadable() && $third->getBody()->isReadable(), 'stream_ownership_shared');
            self::assertSame(0, $second->getBody()->tell());
        } finally {
            $first->getBody()->close();
            $second->getBody()->close();
            $third->getBody()->close();
        }
    }

    public function testUnattachedBodyIsClosedWithoutReplacingTheOriginalFailure(): void
    {
        $psr17 = new HttpFactory();
        $body = $psr17->createStream();
        $failure = new RuntimeException('synthetic_request_failure');
        $request = $this->createMock(RequestInterface::class);
        $request->method('withHeader')->willReturnSelf();
        $request->method('withBody')->willThrowException($failure);
        $requests = $this->createMock(RequestFactoryInterface::class);
        $requests->method('createRequest')->willReturn($request);
        $streams = $this->createMock(StreamFactoryInterface::class);
        $streams->method('createStream')->willReturn($body);
        $factory = new TelegramBotApiRequestFactory(
            new TelegramBotApiConfig('test-bot', '123:synthetic_A-z09'),
            TelegramHttpConfig::defaults(),
            $psr17->createUri('https://api.telegram.org'),
            $requests,
            $streams,
        );
        try {
            $factory->sendMessage(new SendTelegramMessage('test-bot', '1', 'text'));
            self::fail('request_failure_hidden');
        } catch (RuntimeException $exception) {
            self::assertTrue($failure === $exception, 'request_failure_replaced');
            self::assertFalse($body->isReadable(), 'unattached_body_not_closed');
        } finally {
            $body->close();
        }
    }

    private function factory(?int $budget = null, string $origin = 'https://api.telegram.org'): TelegramBotApiRequestFactory
    {
        $http = TelegramHttpConfig::defaults();
        if ($budget !== null) {
            $http = new TelegramHttpConfig(
                $http->connectTimeoutMs,
                $http->totalTimeoutMs,
                $http->lowSpeedTimeSeconds,
                $http->lowSpeedLimitBytesPerSecond,
                $budget,
                $http->maxResponseBodyBytes,
            );
        }
        $psr17 = new HttpFactory();

        return new TelegramBotApiRequestFactory(
            new TelegramBotApiConfig('test-bot', '123:synthetic_A-z09'),
            $http,
            $psr17->createUri($origin),
            $psr17,
            $psr17,
        );
    }

    private function assertRequest(RequestInterface $request, string $method): void
    {
        self::assertSame('POST', $request->getMethod());
        self::assertTrue(
            (string) $request->getUri() === 'https://api.telegram.org/bot123:synthetic_A-z09/' . $method,
            'request_uri_changed',
        );
        self::assertSame(['application/json'], $request->getHeader('Content-Type'));
        self::assertSame(['application/json'], $request->getHeader('Accept'));
        self::assertSame(0, $request->getBody()->tell());
        self::assertTrue($request->getBody()->isReadable() && $request->getBody()->isSeekable(), 'body_not_owned_seekable_stream');
    }

    /** @param array<string, mixed> $expected */
    private function assertBody(RequestInterface $request, array $expected): void
    {
        $raw = $request->getBody()->getContents();
        self::assertSame(strlen($raw), $request->getBody()->getSize());
        self::assertTrue(json_decode($raw, true, 16, JSON_THROW_ON_ERROR) === $expected, 'json_fields_changed');
        self::assertTrue(
            $raw === json_encode($expected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 16),
            'json_encoding_changed',
        );
    }
}
