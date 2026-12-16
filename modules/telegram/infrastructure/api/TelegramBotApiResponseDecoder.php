<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\api;

use InvalidArgumentException;
use JsonException;
use modules\telegram\application\dto\SendTelegramMessage;
use modules\telegram\application\dto\TelegramCallbackAnswerResult;
use modules\telegram\application\dto\TelegramMessageSendResult;
use modules\telegram\application\enum\TelegramApiFailureReason;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use stdClass;

final class TelegramBotApiResponseDecoder
{
    /** @throws InvalidArgumentException */
    public function __construct(private readonly int $maxResponseBodyBytes)
    {
        if ($maxResponseBodyBytes < 1) {
            throw new InvalidArgumentException('telegram_bot_api_response_limit_invalid');
        }
    }

    public function sendMessage(ResponseInterface $response, SendTelegramMessage $message): TelegramMessageSendResult
    {
        $envelope = $this->decode($response);
        if ($envelope instanceof TelegramApiFailureReason) {
            return TelegramMessageSendResult::unknown($envelope);
        }
        $result = $envelope->result ?? null;
        if (!$result instanceof stdClass || !is_int($result->message_id ?? null) || $result->message_id < 1
            || !($result->chat ?? null) instanceof stdClass || !is_int($result->chat->id ?? null)
            || $result->chat->id === 0 || (string) $result->chat->id !== $message->chatId) {
            return TelegramMessageSendResult::unknown(TelegramApiFailureReason::INVALID_RESPONSE);
        }

        return TelegramMessageSendResult::delivered($result->message_id);
    }

    public function answerCallbackQuery(ResponseInterface $response): TelegramCallbackAnswerResult
    {
        $envelope = $this->decode($response);
        if ($envelope instanceof TelegramApiFailureReason) {
            return TelegramCallbackAnswerResult::unknown($envelope);
        }

        return ($envelope->result ?? null) === true
            ? TelegramCallbackAnswerResult::delivered()
            : TelegramCallbackAnswerResult::unknown(TelegramApiFailureReason::INVALID_RESPONSE);
    }

    private function decode(ResponseInterface $response): stdClass|TelegramApiFailureReason
    {
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            return TelegramApiFailureReason::RESPONSE_NOT_CONFIRMED;
        }
        if (!$this->hasJsonHeaders($response)) {
            return TelegramApiFailureReason::INVALID_RESPONSE;
        }
        $body = $this->readBody($response);
        if ($body === null || $body === '') {
            return TelegramApiFailureReason::INVALID_RESPONSE;
        }
        try {
            $envelope = json_decode($body, false, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return TelegramApiFailureReason::INVALID_RESPONSE;
        }
        if (!$envelope instanceof stdClass || !is_bool($envelope->ok ?? null)
            || (property_exists($envelope, 'description') && !is_string($envelope->description))
            || (property_exists($envelope, 'parameters') && !$envelope->parameters instanceof stdClass)) {
            return TelegramApiFailureReason::INVALID_RESPONSE;
        }
        if ($envelope->ok) {
            return property_exists($envelope, 'error_code') || property_exists($envelope, 'parameters')
                ? TelegramApiFailureReason::INVALID_RESPONSE : $envelope;
        }

        return is_int($envelope->error_code ?? null) && $envelope->error_code > 0
            && !property_exists($envelope, 'result')
            ? TelegramApiFailureReason::RESPONSE_NOT_CONFIRMED : TelegramApiFailureReason::INVALID_RESPONSE;
    }

    private function hasJsonHeaders(ResponseInterface $response): bool
    {
        $types = $response->getHeader('Content-Type');
        $encodings = $response->getHeader('Content-Encoding');

        return count($types) === 1
            && preg_match('/\Aapplication\/json(?:[ \t]*;[ \t]*charset[ \t]*=[ \t]*(?:utf-8|"utf-8"))?[ \t]*\z/i', trim($types[0])) === 1
            && ($encodings === [] || (count($encodings) === 1 && strtolower(trim($encodings[0])) === 'identity'));
    }

    private function readBody(ResponseInterface $response): ?string
    {
        $stream = $response->getBody();
        try {
            if (!$stream->isReadable() || ($stream->isSeekable() && $stream->tell() !== 0)) {
                return null;
            }
            $body = '';
            while (true) {
                $remaining = $this->maxResponseBodyBytes - strlen($body);
                $part = $stream->read($remaining >= 8192 ? 8192 : $remaining + 1);
                if ($part === '') {
                    if (!$stream->eof()) {
                        return null;
                    }
                    break;
                }
                $body .= $part;
                if (strlen($body) > $this->maxResponseBodyBytes) {
                    return null;
                }
            }
        } catch (RuntimeException) {
            return null;
        }
        $lengths = $response->getHeader('Content-Length');
        if ($lengths !== [] && (count($lengths) !== 1 || preg_match('/\A[0-9]+\z/', $lengths[0]) !== 1
            || (ltrim($lengths[0], '0') ?: '0') !== (string) strlen($body))) {
            return null;
        }

        return $body;
    }
}
