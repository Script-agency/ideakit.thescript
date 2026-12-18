<?php

declare(strict_types=1);

namespace modules\telegram\application\enum;

enum TelegramApiOutcome: string
{
    case DELIVERED = 'DELIVERED';
    case RETRYABLE = 'RETRYABLE';
    case PERMANENT = 'PERMANENT';
    case BLOCKED = 'BLOCKED';
    case UNKNOWN = 'UNKNOWN';
}
