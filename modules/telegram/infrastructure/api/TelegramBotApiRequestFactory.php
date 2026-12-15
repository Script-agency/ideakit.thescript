<?php

declare(strict_types=1);

namespace modules\telegram\infrastructure\api;

use InvalidArgumentException;
use JsonException;
use modules\telegram\application\dto\AnswerTelegramCallback;
use modules\telegram\application\dto\SendTelegramMessage;
use modules\telegram\infrastructure\config\TelegramBotApiConfig;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriInterface;
use Throwable;

final class TelegramBotApiRequestFactory
{
    public function __construct(
        private readonly TelegramBotApiConfig $config,
        private readonly TelegramHttpConfig $httpConfig,
        private readonly UriInterface $origin,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
    ) {
    }

    /** @throws InvalidArgumentException|JsonException */
    public function sendMessage(SendTelegramMessage $message): RequestInterface
    {
        $this->requireBot($message->botKey);
        $parameters = ['chat_id' => $message->chatId, 'text' => $message->htmlText, 'parse_mode' => 'HTML'];
        if ($message->replyMarkup !== null) {
            $parameters['reply_markup'] = $message->replyMarkup->toArray();
        }

        return $this->request('sendMessage', $parameters);
    }

    /** @throws InvalidArgumentException|JsonException */
    public function answerCallbackQuery(AnswerTelegramCallback $answer): RequestInterface
    {
        $this->requireBot($answer->botKey);
        $parameters = [
            'callback_query_id' => $answer->callbackQueryId,
            'show_alert' => $answer->showAlert,
            'cache_time' => 0,
        ];
        if ($answer->text !== null) {
            $parameters['text'] = $answer->text;
        }

        return $this->request('answerCallbackQuery', $parameters);
    }

    private function requireBot(string $botKey): void
    {
        if ($botKey !== $this->config->botKey) {
            throw new InvalidArgumentException('telegram_bot_api_request_rejected');
        }
    }

    /** @param array<string, mixed> $parameters */
    private function request(string $method, array $parameters): RequestInterface
    {
        $json = json_encode($parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 16);
        if (strlen($json) > $this->httpConfig->maxRequestBodyBytes) {
            throw new InvalidArgumentException('telegram_bot_api_request_rejected');
        }

        $request = $this->requests->createRequest('POST', $this->origin->withPath('/bot' . $this->config->token() . '/' . $method))
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json');
        $body = $this->streams->createStream($json);
        try {
            $body->rewind();

            return $request->withBody($body);
        } catch (Throwable $exception) {
            try {
                $body->close();
            } catch (Throwable) {
                // Ошибка освобождения потока не должна скрывать исходный отказ сборки запроса.
            }
            throw $exception;
        }
    }
}
