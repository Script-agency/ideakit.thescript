<?php

declare(strict_types=1);

namespace tests\unit\modules\telegram\infrastructure\api;

use Codeception\Test\Unit;
use GuzzleHttp\Psr7\HttpFactory;
use InvalidArgumentException;
use modules\telegram\application\dto\SendTelegramMessage;
use modules\telegram\application\enum\TelegramApiFailureReason;
use modules\telegram\application\enum\TelegramApiOutcome;
use modules\telegram\infrastructure\api\TelegramBotApiResponseDecoder;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class TelegramBotApiResponseDecoderTest extends Unit
{
    public function testConfirmedMessageReturnsOnlyTheMatchingReceipt(): void
    {
        $response = $this->response('{"ok":true,"result":{"message_id":17,"chat":{"id":-123,"title":"private-marker"},"text":"private-marker"}}');
        try {
            $receipt = $this->decoder()->sendMessage($response, new SendTelegramMessage('test-bot', '-123', 'text'));
            self::assertSame(TelegramApiOutcome::DELIVERED, $receipt->outcome);
            self::assertSame(17, $receipt->messageId);
            self::assertTrue(array_keys(get_object_vars($receipt)) === ['outcome', 'messageId', 'reason', 'retryAfterSeconds']);
            self::assertStringNotContainsString('private-marker', json_encode($receipt, JSON_THROW_ON_ERROR));
        } finally {
            $response->getBody()->close();
        }
    }

    public function testSupportedIntegerLimitsRemainExact(): void
    {
        $response = $this->response('{"ok":true,"result":{"message_id":9223372036854775807,"chat":{"id":-9223372036854775808}}}');
        try {
            $receipt = $this->decoder()->sendMessage($response, new SendTelegramMessage('test-bot', '-9223372036854775808', 'text'));
            self::assertSame(TelegramApiOutcome::DELIVERED, $receipt->outcome);
            self::assertSame(PHP_INT_MAX, $receipt->messageId);
        } finally {
            $response->getBody()->close();
        }
    }

    /** @dataProvider invalidMessageResults */
    public function testMessageRequiresStrictIntegerIdsAndMatchingChat(string $result): void
    {
        $response = $this->response('{"ok":true,"result":' . $result . '}');
        try {
            $receipt = $this->decoder()->sendMessage($response, new SendTelegramMessage('test-bot', '123', 'text'));
            self::assertSame(TelegramApiOutcome::UNKNOWN, $receipt->outcome);
            self::assertSame(TelegramApiFailureReason::INVALID_RESPONSE, $receipt->reason);
            self::assertNull($receipt->messageId);
        } finally {
            $response->getBody()->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidMessageResults(): iterable
    {
        yield 'non-object' => ['[]'];
        yield 'missing-id' => ['{"chat":{"id":123}}'];
        foreach (['0', '-1', '"17"', '17.0', '17e0', '9223372036854775808'] as $index => $id) {
            yield 'message-id-' . $index => ['{"message_id":' . $id . ',"chat":{"id":123}}'];
        }
        yield 'missing-chat' => ['{"message_id":17}'];
        yield 'non-object-chat' => ['{"message_id":17,"chat":[]}'];
        foreach (['0', '124', '"123"', '123.0', '123e0', '9223372036854775808'] as $index => $id) {
            yield 'chat-id-' . $index => ['{"message_id":17,"chat":{"id":' . $id . '}}'];
        }
    }

    /** @dataProvider callbackResults */
    public function testCallbackRequiresBooleanTrue(string $json, bool $delivered): void
    {
        $response = $this->response($json);
        try {
            $receipt = $this->decoder()->answerCallbackQuery($response);
            self::assertSame($delivered ? TelegramApiOutcome::DELIVERED : TelegramApiOutcome::UNKNOWN, $receipt->outcome);
            self::assertSame($delivered ? null : TelegramApiFailureReason::INVALID_RESPONSE, $receipt->reason);
        } finally {
            $response->getBody()->close();
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function callbackResults(): iterable
    {
        yield 'true' => ['{"ok":true,"result":true,"extra":"ignored"}', true];
        yield 'missing' => ['{"ok":true}', false];
        foreach (['"true"', '1', '{}', 'false', 'null'] as $index => $value) {
            yield 'not-true-' . $index => ['{"ok":true,"result":' . $value . '}', false];
        }
    }

    /** @dataProvider invalidEnvelopes */
    public function testMalformedEnvelopeHasNoConfirmedEffect(string $json): void
    {
        $response = $this->response($json);
        try {
            $receipt = $this->decoder()->answerCallbackQuery($response);
            self::assertSame(TelegramApiOutcome::UNKNOWN, $receipt->outcome);
            self::assertSame(TelegramApiFailureReason::INVALID_RESPONSE, $receipt->reason);
        } finally {
            $response->getBody()->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidEnvelopes(): iterable
    {
        yield 'empty' => [''];
        yield 'syntax' => ['{"ok":'];
        yield 'array' => ['[]'];
        yield 'null' => ['null'];
        yield 'missing-ok' => ['{"result":true}'];
        yield 'string-ok' => ['{"ok":"true","result":true}'];
        yield 'numeric-ok' => ['{"ok":1,"result":true}'];
        yield 'invalid-utf8' => ["{\"ok\":true,\"result\":true,\"x\":\"\xFF\"}"];
        yield 'too-deep' => ['{"ok":true,"result":true,"x":' . str_repeat('[', 33) . '0' . str_repeat(']', 33) . '}'];
        yield 'contradictory-success' => ['{"ok":true,"result":true,"error_code":400}'];
        yield 'contradictory-refusal' => ['{"ok":false,"error_code":400,"result":true}'];
        yield 'incomplete-refusal' => ['{"ok":false}'];
        yield 'invalid-error-code' => ['{"ok":false,"error_code":"400"}'];
        yield 'invalid-description' => ['{"ok":false,"error_code":400,"description":[]}'];
    }

    /** @dataProvider refusals */
    public function testRefusalIsUnknownWithoutProviderDetails(int $status, string $json): void
    {
        $response = $this->response($json, $status);
        try {
            $receipt = $this->decoder()->answerCallbackQuery($response);
            self::assertSame(TelegramApiOutcome::UNKNOWN, $receipt->outcome);
            self::assertSame(TelegramApiFailureReason::RESPONSE_NOT_CONFIRMED, $receipt->reason);
            self::assertNull($receipt->retryAfterSeconds);
            self::assertStringNotContainsString('private-marker', json_encode($receipt, JSON_THROW_ON_ERROR));
        } finally {
            $response->getBody()->close();
        }
    }

    /** @return iterable<string, array{int, string}> */
    public static function refusals(): iterable
    {
        yield 'valid-api-refusal' => [200, '{"ok":false,"error_code":429,"description":"private-marker","parameters":{"retry_after":120}}'];
        foreach ([302, 400, 401, 403, 429, 500] as $status) {
            yield 'http-' . $status => [$status, '{"ok":true,"result":true}'];
        }
    }

    /**
     * @param string|list<string> $value
     * @dataProvider invalidHeaders
     */
    public function testUnsupportedHeadersCannotConfirmDelivery(string $name, string|array $value): void
    {
        $response = $this->response('{"ok":true,"result":true}')->withHeader($name, $value);
        try {
            self::assertSame(TelegramApiFailureReason::INVALID_RESPONSE, $this->decoder()->answerCallbackQuery($response)->reason);
        } finally {
            $response->getBody()->close();
        }
    }

    /** @return iterable<string, array{string, string|list<string>}> */
    public static function invalidHeaders(): iterable
    {
        yield 'html' => ['Content-Type', 'text/html'];
        yield 'wrong-charset' => ['Content-Type', 'application/json; charset=iso-8859-1'];
        yield 'multiple-types' => ['Content-Type', ['application/json', 'application/json']];
        yield 'compressed' => ['Content-Encoding', 'gzip'];
        yield 'multiple-encodings' => ['Content-Encoding', ['identity', 'identity']];
        yield 'partial' => ['Content-Length', '999'];
    }

    public function testFullBodyBudgetAndAllowedJsonCharset(): void
    {
        $json = '{"ok":true,"result":true}';
        $response = $this->response($json)->withHeader('Content-Type', 'Application/JSON; charset="UTF-8"')
            ->withHeader('Content-Encoding', 'identity')->withHeader('Content-Length', (string) strlen($json));
        try {
            self::assertSame(TelegramApiOutcome::DELIVERED, (new TelegramBotApiResponseDecoder(strlen($json)))->answerCallbackQuery($response)->outcome);
            $response->getBody()->rewind();
            self::assertSame(TelegramApiFailureReason::INVALID_RESPONSE, (new TelegramBotApiResponseDecoder(strlen($json) - 1))->answerCallbackQuery($response)->reason);
        } finally {
            $response->getBody()->close();
        }
    }

    public function testReadFailureAndNonProgressDoNotEscapeOrHang(): void
    {
        foreach ([true, false] as $throw) {
            $body = $this->createMock(StreamInterface::class);
            $body->method('isReadable')->willReturn(true);
            $body->method('eof')->willReturn(false);
            $body->expects(self::once())->method('read')->willReturnCallback(static function () use ($throw): string {
                if ($throw) {
                    throw new RuntimeException('private-marker');
                }

                return '';
            });
            $response = $this->response('')->withBody($body);
            self::assertSame(TelegramApiFailureReason::INVALID_RESPONSE, $this->decoder()->answerCallbackQuery($response)->reason);
        }
    }

    public function testClosedOrAlreadyConsumedBodyIsNotAccepted(): void
    {
        $response = $this->response('{"ok":true,"result":true}');
        $response->getBody()->read(1);
        self::assertSame(TelegramApiFailureReason::INVALID_RESPONSE, $this->decoder()->answerCallbackQuery($response)->reason);
        $response->getBody()->close();
        self::assertSame(TelegramApiFailureReason::INVALID_RESPONSE, $this->decoder()->answerCallbackQuery($response)->reason);
    }

    public function testDecoderRejectsNonPositiveBudget(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('telegram_bot_api_response_limit_invalid');
        new TelegramBotApiResponseDecoder(0);
    }

    private function decoder(): TelegramBotApiResponseDecoder
    {
        return new TelegramBotApiResponseDecoder(TelegramHttpConfig::defaults()->maxResponseBodyBytes);
    }

    private function response(string $json, int $status = 200): ResponseInterface
    {
        $factory = new HttpFactory();

        return $factory->createResponse($status)->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream($json));
    }
}
