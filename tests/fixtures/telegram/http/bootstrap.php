<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\HttpFactory;
use modules\telegram\infrastructure\config\TelegramHttpConfig;
use modules\telegram\infrastructure\http\TelegramHttpClientFactory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use tests\fixtures\platform\PlatformTestEnvironment;
use tests\fixtures\telegram\http\LocalHttpServer;
use yii\db\Connection;

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';
define('YII_ENV', 'test');
define('YII_DEBUG', false);
require $root . '/vendor/yiisoft/yii2/Yii.php';

$_ENV = PlatformTestEnvironment::applicationEnvironment();
$_ENV['COOKIE_VALIDATION_KEY'] = 'synthetic-cookie-key';
$_SERVER = [
    'REQUEST_URI' => '/docs', 'REQUEST_METHOD' => 'GET', 'QUERY_STRING' => '',
    'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $root . '/web/index.php',
    'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'HTTP_HOST' => 'localhost',
];

try {
    $application = $argv[1] ?? '';
    if (!in_array($application, ['web', 'console'], true)) {
        throw new RuntimeException('http_probe_failed');
    }
    $foreignFactory = new HttpFactory();
    $foreignBindings = [
        ClientInterface::class => static fn (): ClientInterface => new Client(['handler' => new CurlHandler()]),
        RequestFactoryInterface::class => $foreignFactory,
        ResponseFactoryInterface::class => $foreignFactory,
        ServerRequestFactoryInterface::class => $foreignFactory,
        StreamFactoryInterface::class => $foreignFactory,
        UploadedFileFactoryInterface::class => $foreignFactory,
        UriFactoryInterface::class => $foreignFactory,
    ];
    $di = Yii::$container;
    $di->setSingletons($foreignBindings);
    $server = new LocalHttpServer();
    try {
        $before = $server->snapshot();
        $configuration = require $root . '/config/' . $application . '.php';
        $app = $application === 'web'
            ? new yii\web\Application($configuration)
            : new yii\console\Application($configuration);
        $ids = [
            TelegramHttpConfig::class, 'telegram.httpFactory', 'telegram.httpOrigin',
            TelegramHttpClientFactory::class, 'telegram.httpClient',
        ];
        foreach ($ids as $id) {
            if (!$di->hasSingleton($id) || $di->hasSingleton($id, true)) {
                throw new RuntimeException('http_probe_registration_failed');
            }
        }
        $origin = $di->get('telegram.httpOrigin');
        if (!$origin instanceof UriInterface || (string) $origin !== 'https://api.telegram.org') {
            throw new RuntimeException('http_probe_origin_failed');
        }

        // Только доверенная тестовая композиция заменяет назначение до создания транспорта.
        $di->setSingleton('telegram.httpOrigin', $foreignFactory->createUri($server->origin()));
        $objects = [];
        foreach ($ids as $id) {
            $objects[$id] = $di->get($id);
        }
        $client = $objects['telegram.httpClient'];
        $messages = $objects['telegram.httpFactory'];
        $settings = $objects[TelegramHttpConfig::class];
        if (!$client instanceof ClientInterface
            || $settings != TelegramHttpConfig::defaults() || $messages === $foreignFactory) {
            throw new RuntimeException('http_probe_types_failed');
        }
        foreach (array_keys($foreignBindings) as $interface) {
            if ($interface !== ClientInterface::class && !$messages instanceof $interface) {
                throw new RuntimeException('http_probe_types_failed');
            }
        }
        foreach ($ids as $id) {
            if ($di->get($id) !== $objects[$id]) {
                throw new RuntimeException('http_probe_lifecycle_failed');
            }
        }
        foreach ($foreignBindings as $id => $definition) {
            if (($di->getDefinitions()[$id] ?? null) !== $definition) {
                throw new RuntimeException('http_probe_foreign_binding_failed');
            }
        }
        $db = $app->get('db');
        if (!$db instanceof Connection || $db->isActive || $db->pdo !== null
            || $server->snapshot() !== $before || $before['requests'] !== 0 || $before['connections'] !== 0) {
            throw new RuntimeException('http_probe_io_detected');
        }
    } finally {
        $server->stop();
    }
    echo "http_probe_ok\n";
} catch (Throwable) {
    fwrite(STDERR, "http_probe_failed\n");
    exit(1);
}
