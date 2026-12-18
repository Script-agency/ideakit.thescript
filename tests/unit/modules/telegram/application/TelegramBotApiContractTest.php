<?php

declare(strict_types=1);

namespace tests\unit\modules\telegram\application;

use Codeception\Test\Unit;
use InvalidArgumentException;
use modules\telegram\application\dto\AnswerTelegramCallback;
use modules\telegram\application\dto\SendTelegramMessage;
use modules\telegram\application\dto\TelegramCallbackAnswerResult;
use modules\telegram\application\dto\TelegramMessageSendResult;
use modules\telegram\application\dto\TelegramReplyMarkup;
use modules\telegram\application\enum\TelegramApiFailureReason;
use modules\telegram\infrastructure\content\ConfiguredDemoIdeaProvider;
use modules\telegram\infrastructure\transport\callback\CallbackSigningKeys;
use modules\telegram\infrastructure\transport\callback\CodecTelegramCallbackEncoder;
use modules\telegram\infrastructure\transport\callback\TelegramCallbackCodec;
use modules\telegram\presentation\keyboard\TelegramKeyboardFactory;
use modules\telegram\presentation\message\TelegramMessageRenderer;

final class TelegramBotApiContractTest extends Unit
{
    public function testPreparedContentAndKeyboardSnapshotsRemainUnchanged(): void
    {
        $card = (new ConfiguredDemoIdeaProvider())->first();
        $text = (new TelegramMessageRenderer())->card($card)->text();
        $keyboards = new TelegramKeyboardFactory(new CodecTelegramCallbackEncoder(
            new TelegramCallbackCodec(CallbackSigningKeys::fromBase64(base64_encode(str_repeat('K', 32)))),
        ));
        foreach ([$keyboards->browsing(), $keyboards->forCard(
            $card,
            'test-bot',
            '019d0000-0000-7000-8000-000000000101',
        )] as $keyboard) {
            $snapshot = TelegramReplyMarkup::fromArray($keyboard->toArray());
            $message = new SendTelegramMessage('test-bot', '123', $text, $snapshot);
            self::assertTrue($text === $message->htmlText, 'prepared_text_changed');
            self::assertTrue($keyboard->toArray() === $message->replyMarkup?->toArray(), 'keyboard_snapshot_changed');
        }
    }

    /** @dataProvider chatIds */
    public function testMessageKeepsCanonicalBigintAndPreparedText(string $chatId): void
    {
        $text = "  <b>Текст &amp; 🧪</b>\n" . str_repeat('x', 4097);
        $message = new SendTelegramMessage(str_repeat('я', 64), $chatId, $text);
        self::assertSame($chatId, $message->chatId);
        self::assertSame($text, $message->htmlText);
        self::assertNull($message->replyMarkup);
    }

    /** @return iterable<string, array{string}> */
    public static function chatIds(): iterable
    {
        yield 'positive' => ['1'];
        yield 'negative' => ['-1'];
        yield 'maximum' => ['9223372036854775807'];
        yield 'minimum' => ['-9223372036854775808'];
    }

    /** @dataProvider invalidMessages */
    public function testInvalidMessageHasOnlySafeFailure(string $botKey, string $chatId, string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_send_telegram_message');
        new SendTelegramMessage($botKey, $chatId, $text);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidMessages(): iterable
    {
        foreach (['', ' bot', "bot\n", str_repeat('я', 65), "\xFF"] as $index => $bot) {
            yield 'bot-' . $index => [$bot, '1', 'text'];
        }
        foreach (['0', '-0', '01', '-01', '+1', '1e2', '1.0', '9223372036854775808',
            '-9223372036854775809', '10000000000000000000', "1\n"] as $index => $id) {
            yield 'chat-' . $index => ['test-bot', $id, 'text'];
        }
        yield 'empty-text' => ['test-bot', '1', ''];
        yield 'invalid-utf8-text' => ['test-bot', '1', "\xFF"];
    }

    /** @dataProvider callbackTexts */
    public function testCallbackPreservesOptionalTextAndAlert(?string $text, bool $showAlert): void
    {
        $id = str_repeat('я', 128);
        $answer = $text === null && !$showAlert
            ? new AnswerTelegramCallback('test-bot', $id)
            : new AnswerTelegramCallback('test-bot', $id, $text, $showAlert);
        self::assertTrue(
            [$id, $text, $showAlert] === [$answer->callbackQueryId, $answer->text, $answer->showAlert],
            'callback_snapshot_changed',
        );
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function callbackTexts(): iterable
    {
        yield 'absent' => [null, false];
        yield 'empty' => ['', false];
        yield 'bmp-boundary' => [str_repeat('я', 200), true];
        yield 'non-bmp-boundary' => [str_repeat('🧪', 100), false];
        yield 'literal-text' => ["  <literal>&amp;\n", true];
    }

    /** @dataProvider invalidCallbacks */
    public function testInvalidCallbackHasOnlySafeFailure(string $botKey, string $id, ?string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_answer_telegram_callback');
        new AnswerTelegramCallback($botKey, $id, $text);
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function invalidCallbacks(): iterable
    {
        yield 'invalid-bot' => [' bot', 'query', null];
        yield 'empty-id' => ['test-bot', '', null];
        yield 'long-id' => ['test-bot', str_repeat('x', 257), null];
        yield 'invalid-id-utf8' => ['test-bot', "\xFF", null];
        yield 'long-bmp-text' => ['test-bot', 'query', str_repeat('я', 201)];
        yield 'long-non-bmp-text' => ['test-bot', 'query', str_repeat('🧪', 101)];
        yield 'invalid-text-utf8' => ['test-bot', 'query', "\xFF"];
    }

    public function testMarkupSnapshotDoesNotRetainReferencesAndKeepsCallbackBoundary(): void
    {
        $label = 'Кнопка';
        $callback = str_repeat('🧪', 16);
        $source = ['inline_keyboard' => [[['text' => &$label, 'callback_data' => &$callback]]]];
        $snapshot = TelegramReplyMarkup::fromArray($source);
        $label = 'Изменено';
        $callback = 'changed';
        self::assertSame(['inline_keyboard' => [[[
            'text' => 'Кнопка', 'callback_data' => str_repeat('🧪', 16),
        ]]]], $snapshot->toArray());
    }

    /** @dataProvider invalidMarkups */
    public function testInvalidMarkupIsRejectedWithoutItsContent(mixed $markup): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_telegram_reply_markup');
        TelegramReplyMarkup::fromArray($markup);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidMarkups(): iterable
    {
        $button = ['text' => 'Кнопка', 'callback_data' => 'callback'];
        yield 'empty' => [[]];
        yield 'both-kinds' => [['inline_keyboard' => [[$button]], 'keyboard' => [[['text' => 'Кнопка']]]]];
        yield 'unknown-kind' => [['force_reply' => true]];
        yield 'extra-option' => [['inline_keyboard' => [[$button]], 'chat_id' => '1']];
        yield 'empty-rows' => [['inline_keyboard' => []]];
        yield 'empty-row' => [['inline_keyboard' => [[]]]];
        yield 'not-list' => [['inline_keyboard' => ['row' => [$button]]]];
        yield 'not-button' => [['inline_keyboard' => [[new \stdClass()]]]];
        yield 'url-button' => [['inline_keyboard' => [[['text' => 'Кнопка', 'url' => 'https://example.test']]]]];
        yield 'extra-button-field' => [['inline_keyboard' => [[array_merge($button, ['url' => 'https://example.test'])]]]];
        yield 'empty-label' => [['inline_keyboard' => [[array_replace($button, ['text' => ''])]]]];
        yield 'invalid-label-utf8' => [['inline_keyboard' => [[array_replace($button, ['text' => "\xFF"])]]]];
        foreach (['', str_repeat('x', 65), "\xFF"] as $index => $data) {
            yield 'invalid-callback-' . $index => [['inline_keyboard' => [[array_replace($button, ['callback_data' => $data])]]]];
        }
        yield 'missing-flags' => [['keyboard' => [[['text' => 'Кнопка']]]]];
        yield 'invalid-flag' => [[
            'keyboard' => [[['text' => 'Кнопка']]], 'resize_keyboard' => 1,
            'one_time_keyboard' => false, 'is_persistent' => true,
        ]];
        yield 'inline-button-in-reply' => [[
            'keyboard' => [[$button]], 'resize_keyboard' => true,
            'one_time_keyboard' => false, 'is_persistent' => true,
        ]];
    }

    /**
     * @param callable(): (TelegramMessageSendResult|TelegramCallbackAnswerResult) $create
     * @dataProvider results
     */
    public function testResultsKeepOnlyConsistentSafeReceipt(
        callable $create,
        string $outcome,
        ?int $messageId,
        ?string $reason,
        ?int $delay,
    ): void {
        $result = $create();
        $fields = [
            'outcome' => $result->outcome->value,
            'reason' => $result->reason?->value,
            'retryAfterSeconds' => $result->retryAfterSeconds,
        ];
        if ($result instanceof TelegramMessageSendResult) {
            $fields['messageId'] = $result->messageId;
        }
        $expected = ['outcome' => $outcome, 'reason' => $reason, 'retryAfterSeconds' => $delay];
        if ($messageId !== null || $result instanceof TelegramMessageSendResult) {
            $expected['messageId'] = $messageId;
        }
        self::assertSame($expected, $fields);
        self::assertCount(count($expected), get_object_vars($result));
    }

    /** @return iterable<string, array{callable(): (TelegramMessageSendResult|TelegramCallbackAnswerResult), string, ?int, ?string, ?int}> */
    public static function results(): iterable
    {
        yield 'message-delivered' => [static fn () => TelegramMessageSendResult::delivered(PHP_INT_MAX), 'DELIVERED', PHP_INT_MAX, null, null];
        yield 'message-retryable' => [static fn () => TelegramMessageSendResult::retryable(TelegramApiFailureReason::TRANSPORT_FAILURE, 1), 'RETRYABLE', null, 'transport_failure', 1];
        yield 'message-retryable-no-delay' => [static fn () => TelegramMessageSendResult::retryable(TelegramApiFailureReason::RESPONSE_NOT_CONFIRMED), 'RETRYABLE', null, 'response_not_confirmed', null];
        yield 'message-permanent' => [static fn () => TelegramMessageSendResult::permanent(TelegramApiFailureReason::LOCAL_REQUEST_REJECTED), 'PERMANENT', null, 'local_request_rejected', null];
        yield 'message-blocked' => [static fn () => TelegramMessageSendResult::blocked(TelegramApiFailureReason::RESPONSE_NOT_CONFIRMED), 'BLOCKED', null, 'response_not_confirmed', null];
        yield 'message-unknown' => [static fn () => TelegramMessageSendResult::unknown(TelegramApiFailureReason::INVALID_RESPONSE), 'UNKNOWN', null, 'invalid_response', null];
        yield 'callback-delivered' => [static fn () => TelegramCallbackAnswerResult::delivered(), 'DELIVERED', null, null, null];
        yield 'callback-retryable' => [static fn () => TelegramCallbackAnswerResult::retryable(TelegramApiFailureReason::TRANSPORT_FAILURE, 1), 'RETRYABLE', null, 'transport_failure', 1];
        yield 'callback-retryable-no-delay' => [static fn () => TelegramCallbackAnswerResult::retryable(TelegramApiFailureReason::RESPONSE_NOT_CONFIRMED), 'RETRYABLE', null, 'response_not_confirmed', null];
        yield 'callback-permanent' => [static fn () => TelegramCallbackAnswerResult::permanent(TelegramApiFailureReason::LOCAL_REQUEST_REJECTED), 'PERMANENT', null, 'local_request_rejected', null];
        yield 'callback-unknown' => [static fn () => TelegramCallbackAnswerResult::unknown(TelegramApiFailureReason::INVALID_RESPONSE), 'UNKNOWN', null, 'invalid_response', null];
    }

    /** @dataProvider invalidResults */
    public function testInvalidReceiptHasOnlySafeFailure(callable $create, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);
        $create();
    }

    /** @return iterable<string, array{callable(): mixed, string}> */
    public static function invalidResults(): iterable
    {
        foreach ([0, -1] as $value) {
            yield 'message-id-' . $value => [static fn () => TelegramMessageSendResult::delivered($value), 'invalid_telegram_message_send_result'];
            yield 'message-delay-' . $value => [static fn () => TelegramMessageSendResult::retryable(TelegramApiFailureReason::TRANSPORT_FAILURE, $value), 'invalid_telegram_message_send_result'];
            yield 'callback-delay-' . $value => [static fn () => TelegramCallbackAnswerResult::retryable(TelegramApiFailureReason::TRANSPORT_FAILURE, $value), 'invalid_telegram_callback_answer_result'];
        }
    }
}
