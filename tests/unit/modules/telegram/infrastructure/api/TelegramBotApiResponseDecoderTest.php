<?php

declare(strict_types=1);

namespace tests\unit\modules\telegram\infrastructure\api;

use Codeception\Test\Unit;
use GuzzleHttp\Psr7\HttpFactory;
use InvalidArgumentException;
use modules\telegram\application\dto\SendTelegramMessage;
use modules\telegram\application\dto\TelegramMessageSendResult;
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

    /** @dataProvider commonFailures */
    public function testCommonFailurePolicy(
        int $status,
        string $json,
        TelegramApiOutcome $outcome,
        string $reason,
        ?int $delay,
    ): void {
        foreach ([false, true] as $callback) {
            $response = $this->response($json, $status);
            try {
                $receipt = $callback
                    ? $this->decoder()->answerCallbackQuery($response)
                    : $this->decoder()->sendMessage($response, new SendTelegramMessage('test-bot', '123', 'text'));
                self::assertSame($outcome, $receipt->outcome);
                self::assertSame($reason, $receipt->reason?->value);
                self::assertSame($delay, $receipt->retryAfterSeconds);
                if ($receipt instanceof TelegramMessageSendResult) {
                    self::assertNull($receipt->messageId);
                }
                self::assertStringNotContainsString('private-marker', json_encode($receipt, JSON_THROW_ON_ERROR));
            } finally {
                $response->getBody()->close();
            }
        }
    }

    /** @return iterable<string, array{int, string, TelegramApiOutcome, string, ?int}> */
    public static function commonFailures(): iterable
    {
        foreach ([400 => 'request_rejected', 401 => 'authentication_rejected', 403 => 'access_denied',
            404 => 'endpoint_not_found', 500 => 'server_failure', 599 => 'server_failure',
            409 => 'response_not_confirmed', 422 => 'response_not_confirmed',
        ] as $status => $reason) {
            yield 'code-' . $status => [$status, '{"ok":false,"error_code":' . $status . ',"description":"private-marker"}',
                $status < 405 ? TelegramApiOutcome::PERMANENT : TelegramApiOutcome::UNKNOWN, $reason, null];
        }
        yield 'rate-without-parameters' => [429, '{"ok":false,"error_code":429}', TelegramApiOutcome::RETRYABLE, 'rate_limited', null];
        yield 'rate-empty-parameters' => [429, '{"ok":false,"error_code":429,"parameters":{}}', TelegramApiOutcome::RETRYABLE, 'rate_limited', null];
        foreach ([1, 120, PHP_INT_MAX] as $delay) {
            yield 'rate-delay-' . $delay => [429, '{"ok":false,"error_code":429,"parameters":{"retry_after":' . $delay . '}}',
                TelegramApiOutcome::RETRYABLE, 'rate_limited', $delay];
        }
        foreach (['null', '0', '-1', '"120"', 'true', '1.5', '1e2', '9223372036854775808'] as $index => $delay) {
            yield 'invalid-delay-' . $index => [429, '{"ok":false,"error_code":429,"parameters":{"retry_after":' . $delay . '}}',
                TelegramApiOutcome::UNKNOWN, 'invalid_response', null];
        }
        foreach (['[]', 'null', '"private-marker"'] as $index => $parameters) {
            yield 'invalid-parameters-' . $index => [429, '{"ok":false,"error_code":429,"parameters":' . $parameters . '}',
                TelegramApiOutcome::UNKNOWN, 'invalid_response', null];
        }
        yield 'delay-on-other-code' => [400, '{"ok":false,"error_code":400,"parameters":{"retry_after":120}}',
            TelegramApiOutcome::UNKNOWN, 'invalid_response', null];
        yield 'valid-api-refusal' => [200, '{"ok":false,"error_code":429,"description":"private-marker","parameters":{"retry_after":120}}',
            TelegramApiOutcome::UNKNOWN, 'response_not_confirmed', null];
        yield 'http-json-mismatch' => [403, '{"ok":false,"error_code":429}', TelegramApiOutcome::UNKNOWN, 'response_not_confirmed', null];
        yield 'malformed-json-on-error' => [429, '{"ok":', TelegramApiOutcome::UNKNOWN, 'invalid_response', null];
        yield 'invalid-error-code' => [429, '{"ok":false,"error_code":"429"}', TelegramApiOutcome::UNKNOWN, 'invalid_response', null];
        yield 'invalid-description-on-error' => [500, '{"ok":false,"error_code":500,"description":[]}', TelegramApiOutcome::UNKNOWN, 'invalid_response', null];
        yield 'structure-before-status' => [403, '{"ok":false,"error_code":429,"result":true}', TelegramApiOutcome::UNKNOWN, 'invalid_response', null];
        foreach ([302, 400, 401, 403, 429, 500] as $status) {
            yield 'success-on-error-' . $status => [$status, '{"ok":true,"result":true}', TelegramApiOutcome::UNKNOWN, 'response_not_confirmed', null];
        }
    }

    /**
     * @param array{string, string} $messageExpected
     * @param array{string, string} $callbackExpected
     * @dataProvider specialFailures
     */
    public function testSpecialFailureRequiresExactDescriptionAndMethod(
        int $status,
        int $errorCode,
        string $description,
        array $messageExpected,
        array $callbackExpected,
    ): void {
        $json = json_encode([
            'ok' => false, 'error_code' => $errorCode, 'description' => $description,
            'extra' => 'private-marker', 'token' => 'synthetic-private-token',
        ], JSON_THROW_ON_ERROR);
        foreach ([false, true] as $callback) {
            $response = $this->response($json, $status);
            try {
                $receipt = $callback
                    ? $this->decoder()->answerCallbackQuery($response)
                    : $this->decoder()->sendMessage($response, new SendTelegramMessage('test-bot', '123', 'text'));
                self::assertSame($callback ? $callbackExpected : $messageExpected, [$receipt->outcome->value, $receipt->reason?->value]);
                self::assertNull($receipt->retryAfterSeconds);
                if ($receipt instanceof TelegramMessageSendResult) {
                    self::assertNull($receipt->messageId);
                }
                $serialized = json_encode($receipt, JSON_THROW_ON_ERROR);
                self::assertTrue(
                    !str_contains($serialized, $description) && !str_contains($serialized, 'private-marker')
                    && !str_contains($serialized, 'synthetic-private-token'),
                    'unsafe_api_failure_result',
                );
            } finally {
                $response->getBody()->close();
            }
        }
    }

    /** @return iterable<string, array{int, int, string, array{string, string}, array{string, string}}> */
    public static function specialFailures(): iterable
    {
        $blocked = 'Forbidden: bot was blocked by the user';
        $deactivated = 'Forbidden: user is deactivated';
        $invalidCallback = 'Bad Request: query is too old and response timeout expired or query ID is invalid';
        $denied = ['PERMANENT', 'access_denied'];
        $rejected = ['PERMANENT', 'request_rejected'];
        $authentication = ['PERMANENT', 'authentication_rejected'];
        $unknown = ['UNKNOWN', 'response_not_confirmed'];
        yield 'blocked' => [403, 403, $blocked, ['BLOCKED', 'bot_blocked'], $denied];
        yield 'deactivated' => [403, 403, $deactivated, ['PERMANENT', 'user_deactivated'], ['PERMANENT', 'user_deactivated']];
        yield 'expired-callback' => [400, 400, $invalidCallback, $rejected, ['PERMANENT', 'callback_expired_or_invalid']];
        foreach (['blocked' => $blocked, 'deactivated' => $deactivated, 'callback' => $invalidCallback] as $name => $description) {
            $code = $name === 'callback' ? 400 : 403;
            $expected = $code === 400 ? $rejected : $denied;
            foreach ([strtolower($description), ' ' . $description, $description . ' private-marker'] as $index => $different) {
                yield $name . '-different-' . $index => [$code, $code, $different, $expected, $expected];
            }
        }
        yield 'blocked-text-with-400' => [400, 400, $blocked, $rejected, $rejected];
        yield 'blocked-text-with-401' => [401, 401, $blocked, $authentication, $authentication];
        yield 'blocked-text-with-mismatch' => [403, 401, $blocked, $unknown, $unknown];
        yield 'deactivated-text-with-400' => [400, 400, $deactivated, $rejected, $rejected];
        yield 'callback-text-with-403' => [403, 403, $invalidCallback, $denied, $denied];
    }

    public function testHttpRetryAfterDoesNotReplaceVerifiedTelegramParameters(): void
    {
        foreach ([['not-json', TelegramApiOutcome::UNKNOWN, 'invalid_response'],
            ['{"ok":false,"error_code":429}', TelegramApiOutcome::RETRYABLE, 'rate_limited'],
        ] as [$json, $outcome, $reason]) {
            $response = $this->response($json, 429)->withHeader('Retry-After', '120');
            try {
                $receipt = $this->decoder()->answerCallbackQuery($response);
                self::assertSame($outcome, $receipt->outcome);
                self::assertSame($reason, $receipt->reason?->value);
                self::assertNull($receipt->retryAfterSeconds);
            } finally {
                $response->getBody()->close();
            }
        }
    }

    public function testNonSeekableErrorBodyIsConsumedOnceWithoutRewind(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('isReadable')->willReturn(true);
        $body->method('isSeekable')->willReturn(false);
        $body->method('eof')->willReturn(true);
        $body->expects(self::exactly(2))->method('read')->willReturnOnConsecutiveCalls(
            '{"ok":false,"error_code":429,"parameters":{"retry_after":120}}',
            '',
        );
        $body->expects(self::never())->method('rewind');
        $body->expects(self::never())->method('seek');
        $body->expects(self::never())->method('getContents');
        $response = $this->response('', 429)->withBody($body);
        try {
            $receipt = $this->decoder()->answerCallbackQuery($response);
            self::assertSame(TelegramApiOutcome::RETRYABLE, $receipt->outcome);
            self::assertSame('rate_limited', $receipt->reason?->value);
            self::assertSame(120, $receipt->retryAfterSeconds);
        } finally {
            $body->close();
        }
    }

    /**
     * @param string|list<string> $value
     * @dataProvider invalidHeaders
     */
    public function testUnsupportedHeadersCannotConfirmDelivery(string $name, string|array $value): void
    {
        foreach ([200, 429] as $status) {
            $response = $this->response('{"ok":true,"result":true}', $status)->withHeader($name, $value);
            try {
                self::assertSame(TelegramApiFailureReason::INVALID_RESPONSE, $this->decoder()->answerCallbackQuery($response)->reason);
            } finally {
                $response->getBody()->close();
            }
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
        foreach ([['{"ok":true,"result":true}', 200, TelegramApiOutcome::DELIVERED],
            ['{"ok":false,"error_code":429}', 429, TelegramApiOutcome::RETRYABLE],
        ] as [$json, $status, $outcome]) {
            $response = $this->response($json, $status)->withHeader('Content-Type', 'Application/JSON; charset="UTF-8"')
                ->withHeader('Content-Encoding', 'identity')->withHeader('Content-Length', (string) strlen($json));
            try {
                self::assertSame($outcome, (new TelegramBotApiResponseDecoder(strlen($json)))->answerCallbackQuery($response)->outcome);
                $response->getBody()->rewind();
                self::assertSame(TelegramApiFailureReason::INVALID_RESPONSE, (new TelegramBotApiResponseDecoder(strlen($json) - 1))->answerCallbackQuery($response)->reason);
            } finally {
                $response->getBody()->close();
            }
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
