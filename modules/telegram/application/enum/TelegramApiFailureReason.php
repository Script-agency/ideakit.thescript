<?php

declare(strict_types=1);

namespace modules\telegram\application\enum;

enum TelegramApiFailureReason: string
{
    case LOCAL_REQUEST_REJECTED = 'local_request_rejected';
    case INVALID_RESPONSE = 'invalid_response';
    case RESPONSE_NOT_CONFIRMED = 'response_not_confirmed';
    case TRANSPORT_FAILURE = 'transport_failure';
    case RATE_LIMITED = 'rate_limited';
    case REQUEST_REJECTED = 'request_rejected';
    case AUTHENTICATION_REJECTED = 'authentication_rejected';
    case ACCESS_DENIED = 'access_denied';
    case ENDPOINT_NOT_FOUND = 'endpoint_not_found';
    case SERVER_FAILURE = 'server_failure';
    case BOT_BLOCKED = 'bot_blocked';
    case USER_DEACTIVATED = 'user_deactivated';
    case CALLBACK_EXPIRED_OR_INVALID = 'callback_expired_or_invalid';
}
