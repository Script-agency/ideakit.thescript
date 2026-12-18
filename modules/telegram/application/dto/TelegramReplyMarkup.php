<?php

declare(strict_types=1);

namespace modules\telegram\application\dto;

use InvalidArgumentException;

/**
 * @phpstan-type Markup array{inline_keyboard: list<list<array{text: string, callback_data: string}>>}|array{keyboard: list<list<array{text: string}>>, resize_keyboard: bool, one_time_keyboard: bool, is_persistent: bool}
 */
final class TelegramReplyMarkup
{
    private const ERROR = 'invalid_telegram_reply_markup';

    /** @param Markup $markup */
    private function __construct(private readonly array $markup)
    {
    }

    /**
     * @param Markup $markup
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $markup): self
    {
        self::validate($markup);

        // Пересборка массивов не переносит внешние PHP-ссылки в неизменяемый снимок.
        $rows = [];
        if (isset($markup['inline_keyboard'])) {
            foreach ($markup['inline_keyboard'] as $row) {
                $buttons = [];
                foreach ($row as $button) {
                    $buttons[] = ['text' => $button['text'], 'callback_data' => $button['callback_data']];
                }
                $rows[] = $buttons;
            }

            return new self(['inline_keyboard' => $rows]);
        }
        foreach ($markup['keyboard'] as $row) {
            $buttons = [];
            foreach ($row as $button) {
                $buttons[] = ['text' => $button['text']];
            }
            $rows[] = $buttons;
        }

        return new self([
            'keyboard' => $rows,
            'resize_keyboard' => $markup['resize_keyboard'],
            'one_time_keyboard' => $markup['one_time_keyboard'],
            'is_persistent' => $markup['is_persistent'],
        ]);
    }

    /** @return Markup */
    public function toArray(): array
    {
        return $this->markup;
    }

    /** @param array<array-key, mixed> $markup */
    private static function validate(array $markup): void
    {
        $inline = array_key_exists('inline_keyboard', $markup);
        $keys = $inline ? ['inline_keyboard'] : ['keyboard', 'resize_keyboard', 'one_time_keyboard', 'is_persistent'];
        if (count($markup) !== count($keys) || array_diff($keys, array_keys($markup)) !== []) {
            throw new InvalidArgumentException(self::ERROR);
        }
        if (!$inline && (!is_bool($markup['resize_keyboard']) || !is_bool($markup['one_time_keyboard'])
            || !is_bool($markup['is_persistent']))) {
            throw new InvalidArgumentException(self::ERROR);
        }
        $rows = $markup[$keys[0]];
        if (!is_array($rows) || !array_is_list($rows) || $rows === []) {
            throw new InvalidArgumentException(self::ERROR);
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || $row === []) {
                throw new InvalidArgumentException(self::ERROR);
            }
            foreach ($row as $button) {
                if (!is_array($button) || count($button) !== ($inline ? 2 : 1)
                    || !self::isText($button['text'] ?? null)
                    || ($inline && (!self::isText($button['callback_data'] ?? null)
                        || strlen($button['callback_data']) > 64))) {
                    throw new InvalidArgumentException(self::ERROR);
                }
            }
        }
    }

    private static function isText(mixed $value): bool
    {
        return is_string($value) && $value !== '' && preg_match('//u', $value) === 1;
    }
}
