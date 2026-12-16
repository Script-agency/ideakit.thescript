<?php

declare(strict_types=1);

namespace tests\integration\modules\telegram\infrastructure\api;

use Codeception\Test\Unit;
use GuzzleHttp\Psr7\HttpFactory;
use modules\telegram\application\dto\AnswerTelegramCallback;
use modules\telegram\application\dto\SendTelegramMessage;
use modules\telegram\application\enum\TelegramApiFailureReason;
use modules\telegram\application\enum\TelegramApiOutcome;
use modules\telegram\infrastructure\api\TelegramBotApiAdapter;
use modules\telegram\infrastructure\api\TelegramBotApiRequestFactory;
use modules\telegram\infrastructure\api\TelegramBotApiResponseDecoder;
use modules\telegram\infrastructure\config\TelegramBotApiConfig;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use modules\telegram\infrastructure\http\TelegramHttpClientFactory;
use tests\fixtures\telegram\http\LocalHttpServer;

final class TelegramBotApiAdapterTest extends Unit
{
    private ?LocalHttpServer $server = null;

    protected function _after(): void
    {
        $this->server?->stop();
        $this->server = null;
    }

    public function testBothOperationsThroughTheRealCurlClient(): void
    {
        $api = $this->adapter('123:synthetic_api');
        $message = $api->sendMessage(new SendTelegramMessage('test-bot', '123', '<b>Тест 🧪</b>'));
        self::assertSame(TelegramApiOutcome::DELIVERED, $message->outcome);
        self::assertSame(17, $message->messageId);
        self::assertSame(TelegramApiOutcome::DELIVERED, $api->answerCallbackQuery(new AnswerTelegramCallback('test-bot', 'synthetic-callback'))->outcome);
        self::assertSame(2, $this->server?->snapshot()['requests']);
    }

    /** @dataProvider failures */
    public function testUnconfirmedResponseDoesNotSendASecondPost(string $token, TelegramApiFailureReason $reason): void
    {
        $receipt = $this->adapter($token)->sendMessage(new SendTelegramMessage('test-bot', '123', 'synthetic-text'));
        self::assertSame(TelegramApiOutcome::UNKNOWN, $receipt->outcome);
        self::assertSame($reason, $receipt->reason);
        self::assertNull($receipt->messageId);
        self::assertSame(1, $this->server?->snapshot()['requests']);
    }

    /** @return iterable<string, array{string, TelegramApiFailureReason}> */
    public static function failures(): iterable
    {
        yield 'malformed' => ['123:synthetic_malformed', TelegramApiFailureReason::INVALID_RESPONSE];
        yield 'response-lost' => ['123:synthetic_drop', TelegramApiFailureReason::TRANSPORT_FAILURE];
    }

    private function adapter(string $token): TelegramBotApiAdapter
    {
        $this->server = new LocalHttpServer();
        $http = TelegramHttpConfig::defaults();
        $psr17 = new HttpFactory();
        $origin = $psr17->createUri($this->server->origin());

        return new TelegramBotApiAdapter(
            (new TelegramHttpClientFactory($http, $origin, $psr17))->create(),
            new TelegramBotApiRequestFactory(new TelegramBotApiConfig('test-bot', $token), $http, $origin, $psr17, $psr17),
            new TelegramBotApiResponseDecoder($http->maxResponseBodyBytes),
        );
    }
}
