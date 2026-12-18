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
    private const FORBIDDEN_PREFIX = 'Forbidden: ';
    private const BLOCKED_DESCRIPTION = self::FORBIDDEN_PREFIX . 'bot was blocked by the user';
    private const DEACTIVATED_DESCRIPTION = self::FORBIDDEN_PREFIX . 'user is deactivated';
    private const INVALID_CALLBACK_DESCRIPTION =
        'Bad Request: query is too old and response timeout expired or query ID is invalid';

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
        if (!$envelope->ok) {
            return $this->messageFailure($envelope);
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
        if (!$envelope->ok) {
            return $this->callbackFailure($envelope);
        }

        return ($envelope->result ?? null) === true
            ? TelegramCallbackAnswerResult::delivered()
            : TelegramCallbackAnswerResult::unknown(TelegramApiFailureReason::INVALID_RESPONSE);
    }

    private function decode(ResponseInterface $response): stdClass|TelegramApiFailureReason
    {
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
        $status = $response->getStatusCode();
        if ($envelope->ok) {
            if (property_exists($envelope, 'error_code') || property_exists($envelope, 'parameters')) {
                return TelegramApiFailureReason::INVALID_RESPONSE;
            }

            return $status >= 200 && $status < 300 ? $envelope : TelegramApiFailureReason::RESPONSE_NOT_CONFIRMED;
        }
        if (!is_int($envelope->error_code ?? null) || $envelope->error_code < 1
            || property_exists($envelope, 'result')) {
            return TelegramApiFailureReason::INVALID_RESPONSE;
        }
        if (property_exists($envelope, 'parameters') && property_exists($envelope->parameters, 'retry_after')) {
            $delay = $envelope->parameters->retry_after;
            if ($envelope->error_code !== 429 || !is_int($delay) || $delay < 1) {
                return TelegramApiFailureReason::INVALID_RESPONSE;
            }
        }

        return $status >= 400 && $status <= 599 && $status === $envelope->error_code
            ? $envelope : TelegramApiFailureReason::RESPONSE_NOT_CONFIRMED;
    }

    private function failureReason(stdClass $envelope, bool $callback): TelegramApiFailureReason
    {
        $description = $envelope->description ?? null;

        return match ($envelope->error_code) {
            400 => $callback && $description === self::INVALID_CALLBACK_DESCRIPTION
                ? TelegramApiFailureReason::CALLBACK_EXPIRED_OR_INVALID : TelegramApiFailureReason::REQUEST_REJECTED,
            401 => TelegramApiFailureReason::AUTHENTICATION_REJECTED,
            403 => match ($description) {
                self::BLOCKED_DESCRIPTION => $callback ? TelegramApiFailureReason::ACCESS_DENIED : TelegramApiFailureReason::BOT_BLOCKED,
                self::DEACTIVATED_DESCRIPTION => TelegramApiFailureReason::USER_DEACTIVATED,
                default => TelegramApiFailureReason::ACCESS_DENIED,
            },
            404 => TelegramApiFailureReason::ENDPOINT_NOT_FOUND,
            429 => TelegramApiFailureReason::RATE_LIMITED,
            default => $envelope->error_code >= 500 && $envelope->error_code <= 599
                ? TelegramApiFailureReason::SERVER_FAILURE : TelegramApiFailureReason::RESPONSE_NOT_CONFIRMED,
        };
    }

    private function retryAfter(stdClass $envelope): ?int
    {
        $delay = $envelope->parameters->retry_after ?? null;

        return is_int($delay) ? $delay : null;
    }

    private function messageFailure(stdClass $envelope): TelegramMessageSendResult
    {
        $reason = $this->failureReason($envelope, false);

        return match ($reason) {
            TelegramApiFailureReason::RATE_LIMITED => TelegramMessageSendResult::retryable($reason, $this->retryAfter($envelope)),
            TelegramApiFailureReason::BOT_BLOCKED => TelegramMessageSendResult::blocked($reason),
            TelegramApiFailureReason::REQUEST_REJECTED,
            TelegramApiFailureReason::AUTHENTICATION_REJECTED,
            TelegramApiFailureReason::ACCESS_DENIED,
            TelegramApiFailureReason::USER_DEACTIVATED,
            TelegramApiFailureReason::ENDPOINT_NOT_FOUND => TelegramMessageSendResult::permanent($reason),
            default => TelegramMessageSendResult::unknown($reason),
        };
    }

    private function callbackFailure(stdClass $envelope): TelegramCallbackAnswerResult
    {
        $reason = $this->failureReason($envelope, true);

        return match ($reason) {
            TelegramApiFailureReason::RATE_LIMITED => TelegramCallbackAnswerResult::retryable($reason, $this->retryAfter($envelope)),
            TelegramApiFailureReason::REQUEST_REJECTED,
            TelegramApiFailureReason::AUTHENTICATION_REJECTED,
            TelegramApiFailureReason::ACCESS_DENIED,
            TelegramApiFailureReason::USER_DEACTIVATED,
            TelegramApiFailureReason::CALLBACK_EXPIRED_OR_INVALID,
            TelegramApiFailureReason::ENDPOINT_NOT_FOUND => TelegramCallbackAnswerResult::permanent($reason),
            default => TelegramCallbackAnswerResult::unknown($reason),
        };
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
