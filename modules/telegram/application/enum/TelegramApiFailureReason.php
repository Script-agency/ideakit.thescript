<?php

declare(strict_types=1);

namespace modules\telegram\application\enum;

enum TelegramApiFailureReason: string
{
    case LOCAL_REQUEST_REJECTED = 'local_request_rejected';
    case INVALID_RESPONSE = 'invalid_response';
    case RESPONSE_NOT_CONFIRMED = 'response_not_confirmed';
    case TRANSPORT_FAILURE = 'transport_failure';
}
