<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\HttpFactory;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use modules\telegram\infrastructure\http\TelegramHttpClientFactory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use yii\di\Container;
use yii\di\Instance;

/** @return Closure(Container): void */
return static function (Container $container): void {
    $container->setSingleton(TelegramHttpConfig::class, static fn (): TelegramHttpConfig => TelegramHttpConfig::defaults());
    $container->setSingleton('telegram.httpFactory', HttpFactory::class);
    $container->setSingleton('telegram.httpOrigin', static function (Container $di): UriInterface {
        $factory = $di->get('telegram.httpFactory');
        if (!$factory instanceof UriFactoryInterface) {
            throw new LogicException('telegram_http_factory_invalid');
        }

        return $factory->createUri('https://api.telegram.org');
    });
    $container->setSingleton(TelegramHttpClientFactory::class, [
        'class' => TelegramHttpClientFactory::class,
        '__construct()' => [
            Instance::of(TelegramHttpConfig::class),
            Instance::of('telegram.httpOrigin'),
            Instance::of('telegram.httpFactory'),
        ],
    ]);
    $container->setSingleton('telegram.httpClient', static fn (Container $di): ClientInterface =>
        $di->get(TelegramHttpClientFactory::class)->create());
};
