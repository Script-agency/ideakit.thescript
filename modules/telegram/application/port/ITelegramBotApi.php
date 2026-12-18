<?php

declare(strict_types=1);

namespace modules\telegram\application\port;

use modules\telegram\application\dto\AnswerTelegramCallback;
use modules\telegram\application\dto\SendTelegramMessage;
use modules\telegram\application\dto\TelegramCallbackAnswerResult;
use modules\telegram\application\dto\TelegramMessageSendResult;

/** Подтверждение относится к API-операции; UNKNOWN не разрешает автоматический повтор. */
interface ITelegramBotApi
{
    public function sendMessage(SendTelegramMessage $message): TelegramMessageSendResult;

    public function answerCallbackQuery(AnswerTelegramCallback $answer): TelegramCallbackAnswerResult;
}
