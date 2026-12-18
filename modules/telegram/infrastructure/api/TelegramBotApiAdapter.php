<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\api;

use InvalidArgumentException;
use JsonException;
use modules\telegram\application\dto\AnswerTelegramCallback;
use modules\telegram\application\dto\SendTelegramMessage;
use modules\telegram\application\dto\TelegramCallbackAnswerResult;
use modules\telegram\application\dto\TelegramMessageSendResult;
use modules\telegram\application\enum\TelegramApiFailureReason;
use modules\telegram\application\port\ITelegramBotApi;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class TelegramBotApiAdapter implements ITelegramBotApi
{
    public function __construct(
        private readonly ClientInterface $client,
        private readonly TelegramBotApiRequestFactory $requests,
        private readonly TelegramBotApiResponseDecoder $decoder,
    ) {
    }

    public function sendMessage(SendTelegramMessage $message): TelegramMessageSendResult
    {
        try {
            $request = $this->requests->sendMessage($message);
        } catch (InvalidArgumentException|JsonException) {
            return TelegramMessageSendResult::permanent(TelegramApiFailureReason::LOCAL_REQUEST_REJECTED);
        }
        $response = null;
        try {
            try {
                $response = $this->client->sendRequest($request);
            } catch (ClientExceptionInterface) {
                return TelegramMessageSendResult::unknown(TelegramApiFailureReason::TRANSPORT_FAILURE);
            }

            return $this->decoder->sendMessage($response, $message);
        } finally {
            if ($response !== null) {
                $this->closeBody($response);
            }
            $this->closeBody($request);
        }
    }

    public function answerCallbackQuery(AnswerTelegramCallback $answer): TelegramCallbackAnswerResult
    {
        try {
            $request = $this->requests->answerCallbackQuery($answer);
        } catch (InvalidArgumentException|JsonException) {
            return TelegramCallbackAnswerResult::permanent(TelegramApiFailureReason::LOCAL_REQUEST_REJECTED);
        }
        $response = null;
        try {
            try {
                $response = $this->client->sendRequest($request);
            } catch (ClientExceptionInterface) {
                return TelegramCallbackAnswerResult::unknown(TelegramApiFailureReason::TRANSPORT_FAILURE);
            }

            return $this->decoder->answerCallbackQuery($response);
        } finally {
            if ($response !== null) {
                $this->closeBody($response);
            }
            $this->closeBody($request);
        }
    }

    private function closeBody(RequestInterface|ResponseInterface $message): void
    {
        try {
            $message->getBody()->close();
        } catch (Throwable) {
            // Очистка не меняет подтверждённый результат и не скрывает первичную ошибку операции.
        }
    }
}
