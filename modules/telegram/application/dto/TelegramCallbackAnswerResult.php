<?php

declare(strict_types=1);

namespace modules\telegram\application\dto;

use InvalidArgumentException;
use modules\telegram\application\enum\TelegramApiFailureReason;
use modules\telegram\application\enum\TelegramApiOutcome;

final class TelegramCallbackAnswerResult
{
    private function __construct(
        public readonly TelegramApiOutcome $outcome,
        public readonly ?TelegramApiFailureReason $reason,
        public readonly ?int $retryAfterSeconds,
    ) {
        if ($outcome === TelegramApiOutcome::BLOCKED
            || (($outcome === TelegramApiOutcome::DELIVERED) !== ($reason === null))
            || ($retryAfterSeconds !== null && ($outcome !== TelegramApiOutcome::RETRYABLE || $retryAfterSeconds < 1))) {
            throw new InvalidArgumentException('invalid_telegram_callback_answer_result');
        }
    }

    public static function delivered(): self
    {
        return new self(TelegramApiOutcome::DELIVERED, null, null);
    }

    /** @throws InvalidArgumentException */
    public static function retryable(TelegramApiFailureReason $reason, ?int $retryAfterSeconds = null): self
    {
        return new self(TelegramApiOutcome::RETRYABLE, $reason, $retryAfterSeconds);
    }

    public static function permanent(TelegramApiFailureReason $reason): self
    {
        return new self(TelegramApiOutcome::PERMANENT, $reason, null);
    }

    public static function unknown(TelegramApiFailureReason $reason): self
    {
        return new self(TelegramApiOutcome::UNKNOWN, $reason, null);
    }
}
