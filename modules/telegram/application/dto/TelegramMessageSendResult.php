<?php

declare(strict_types=1);

namespace modules\telegram\application\dto;

use InvalidArgumentException;
use modules\telegram\application\enum\TelegramApiFailureReason;
use modules\telegram\application\enum\TelegramApiOutcome;

final class TelegramMessageSendResult
{
    private function __construct(
        public readonly TelegramApiOutcome $outcome,
        public readonly ?int $messageId,
        public readonly ?TelegramApiFailureReason $reason,
        public readonly ?int $retryAfterSeconds,
    ) {
        if (($outcome === TelegramApiOutcome::DELIVERED
                && ($messageId === null || $messageId < 1 || $reason !== null || $retryAfterSeconds !== null))
            || ($outcome !== TelegramApiOutcome::DELIVERED && ($messageId !== null || $reason === null))
            || ($retryAfterSeconds !== null && ($outcome !== TelegramApiOutcome::RETRYABLE || $retryAfterSeconds < 1))) {
            throw new InvalidArgumentException('invalid_telegram_message_send_result');
        }
    }

    /** @throws InvalidArgumentException */
    public static function delivered(int $messageId): self
    {
        return new self(TelegramApiOutcome::DELIVERED, $messageId, null, null);
    }

    /** @throws InvalidArgumentException */
    public static function retryable(TelegramApiFailureReason $reason, ?int $retryAfterSeconds = null): self
    {
        return new self(TelegramApiOutcome::RETRYABLE, null, $reason, $retryAfterSeconds);
    }

    public static function permanent(TelegramApiFailureReason $reason): self
    {
        return new self(TelegramApiOutcome::PERMANENT, null, $reason, null);
    }

    public static function blocked(TelegramApiFailureReason $reason): self
    {
        return new self(TelegramApiOutcome::BLOCKED, null, $reason, null);
    }

    public static function unknown(TelegramApiFailureReason $reason): self
    {
        return new self(TelegramApiOutcome::UNKNOWN, null, $reason, null);
    }
}
