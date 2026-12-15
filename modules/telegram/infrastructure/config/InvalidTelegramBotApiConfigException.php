<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\config;

use RuntimeException;

final class InvalidTelegramBotApiConfigException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('invalid_telegram_bot_api_config');
    }
}
