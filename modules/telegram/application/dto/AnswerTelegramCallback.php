<?php

declare(strict_types=1);

namespace modules\telegram\application\dto;

use InvalidArgumentException;

final class AnswerTelegramCallback
{
    /** @throws InvalidArgumentException */
    public function __construct(
        public readonly string $botKey,
        public readonly string $callbackQueryId,
        public readonly ?string $text = null,
        public readonly bool $showAlert = false,
    ) {
        if (trim($botKey) !== $botKey || preg_match('/\A\S(?:.{0,62}\S)?\z/us', $botKey) !== 1
            || $callbackQueryId === '' || strlen($callbackQueryId) > 256
            || preg_match('//u', $callbackQueryId) !== 1
            || ($text !== null && (preg_match('//u', $text) !== 1
                || intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2) > 200))) {
            throw new InvalidArgumentException('invalid_answer_telegram_callback');
        }
    }
}
