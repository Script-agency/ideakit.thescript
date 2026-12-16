<?php

declare(strict_types=1);

use modules\telegram\application\port\ITelegramBotApi;
use modules\telegram\infrastructure\api\TelegramBotApiAdapter;
use modules\telegram\infrastructure\api\TelegramBotApiRequestFactory;
use modules\telegram\infrastructure\api\TelegramBotApiResponseDecoder;
use modules\telegram\infrastructure\config\TelegramBotApiConfig;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use yii\di\Container;
use yii\di\Instance;

/** @return Closure(Container): void */
return static function (Container $container): void {
    $container->setSingleton(TelegramBotApiConfig::class, static fn (): TelegramBotApiConfig => TelegramBotApiConfig::fromEnvironment());
    $container->setSingleton(TelegramBotApiRequestFactory::class, [
        'class' => TelegramBotApiRequestFactory::class,
        '__construct()' => [
            Instance::of(TelegramBotApiConfig::class),
            Instance::of(TelegramHttpConfig::class),
            Instance::of('telegram.httpOrigin'),
            Instance::of('telegram.httpFactory'),
            Instance::of('telegram.httpFactory'),
        ],
    ]);
    $container->setSingleton(TelegramBotApiResponseDecoder::class, static fn (Container $di): TelegramBotApiResponseDecoder =>
        new TelegramBotApiResponseDecoder($di->get(TelegramHttpConfig::class)->maxResponseBodyBytes));
    $container->setSingleton(TelegramBotApiAdapter::class, [
        'class' => TelegramBotApiAdapter::class,
        '__construct()' => [
            Instance::of('telegram.httpClient'),
            Instance::of(TelegramBotApiRequestFactory::class),
            Instance::of(TelegramBotApiResponseDecoder::class),
        ],
    ]);
    $container->setSingleton(ITelegramBotApi::class, static fn (Container $di): ITelegramBotApi =>
        $di->get(TelegramBotApiAdapter::class));
};
