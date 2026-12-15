<?php

declare(strict_types=1);

namespace modules\telegram\application\dto;

use InvalidArgumentException;

final class SendTelegramMessage
{
    /** @throws InvalidArgumentException */
    public function __construct(
        public readonly string $botKey,
        public readonly string $chatId,
        public readonly string $htmlText,
        public readonly ?TelegramReplyMarkup $replyMarkup = null,
    ) {
        if (trim($botKey) !== $botKey || preg_match('/\A\S(?:.{0,62}\S)?\z/us', $botKey) !== 1
            || !self::isChatId($chatId) || $htmlText === '' || preg_match('//u', $htmlText) !== 1) {
            throw new InvalidArgumentException('invalid_send_telegram_message');
        }
    }

    private static function isChatId(string $value): bool
    {
        if (preg_match('/\A-?[1-9][0-9]{0,18}\z/', $value) !== 1) {
            return false;
        }
        $negative = $value[0] === '-';
        $digits = $negative ? substr($value, 1) : $value;
        $maximum = $negative ? '9223372036854775808' : '9223372036854775807';

        return strlen($digits) < 19 || strcmp($digits, $maximum) <= 0;
    }
}
