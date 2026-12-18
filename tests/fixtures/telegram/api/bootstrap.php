<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\HttpFactory;
use modules\telegram\application\port\IIdeaContentProvider;
use modules\telegram\application\port\ITelegramBotApi;
use modules\telegram\infrastructure\api\TelegramBotApiAdapter;
use modules\telegram\infrastructure\api\TelegramBotApiRequestFactory;
use modules\telegram\infrastructure\api\TelegramBotApiResponseDecoder;
use modules\telegram\infrastructure\config\InvalidTelegramBotApiConfigException;
use modules\telegram\infrastructure\config\TelegramBotApiConfig;
use modules\telegram\presentation\message\TelegramMessageRenderer;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriInterface;
use tests\fixtures\platform\PlatformTestEnvironment;
use tests\fixtures\telegram\http\LocalHttpServer;
use yii\db\Connection;
use yii\di\Container;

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
    $scenario = $argv[2] ?? '';
    if (!in_array($application, ['web', 'console'], true)
        || !in_array($scenario, ['bootstrap-missing', 'bootstrap-invalid', 'missing', 'invalid', 'valid', 'precedence', 'shadow-null'], true)) {
        throw new RuntimeException('api_probe_arguments_invalid');
    }
    if ($scenario === 'precedence') {
        $_ENV['TELEGRAM_BOT_KEY'] = 'environment-bot';
        $_ENV['TELEGRAM_BOT_TOKEN'] = '456:synthetic_environment';
    } elseif ($scenario === 'shadow-null') {
        $_ENV['TELEGRAM_BOT_TOKEN'] = null;
    }
    $di = Yii::$container;
    $foreignFactory = new HttpFactory();
    $foreignClient = static function (): never {
        throw new RuntimeException('foreign_http_client_resolved');
    };
    $foreignBindings = [
        ClientInterface::class => $foreignClient,
        RequestFactoryInterface::class => $foreignFactory,
        StreamFactoryInterface::class => $foreignFactory,
    ];
    $di->setSingletons($foreignBindings);
    $server = new LocalHttpServer();
    try {
        $before = $server->snapshot();
        $configuration = require $root . '/config/' . $application . '.php';
        $app = $application === 'web'
            ? new yii\web\Application($configuration)
            : new yii\console\Application($configuration);
        $ids = [TelegramBotApiConfig::class, TelegramBotApiRequestFactory::class,
            TelegramBotApiResponseDecoder::class, TelegramBotApiAdapter::class, ITelegramBotApi::class];
        foreach ($ids as $id) {
            if (!$di->hasSingleton($id) || $di->hasSingleton($id, true)) {
                throw new RuntimeException('api_probe_registration_failed');
            }
        }
        $di->get(IIdeaContentProvider::class);
        $di->get(TelegramMessageRenderer::class);
        $origin = $di->get('telegram.httpOrigin');
        if (!$origin instanceof UriInterface || (string) $origin !== 'https://api.telegram.org') {
            throw new RuntimeException('api_probe_origin_failed');
        }
        // Локальное назначение подставляется только доверенной тестовой композицией до создания клиента.
        $di->setSingleton('telegram.httpOrigin', $foreignFactory->createUri($server->origin()));
        $di->get('telegram.httpClient');
        foreach ($ids as $id) {
            if ($di->hasSingleton($id, true)) {
                throw new RuntimeException('api_probe_eager_resolution');
            }
        }
        if (in_array($scenario, ['missing', 'invalid', 'shadow-null'], true)) {
            $resolveApi = /** @throws InvalidTelegramBotApiConfigException */
                static fn (): ITelegramBotApi => $di->get(ITelegramBotApi::class);
            $rejected = false;
            try {
                $resolveApi();
            } catch (InvalidTelegramBotApiConfigException $failure) {
                $rejected = $failure->getMessage() === 'invalid_telegram_bot_api_config' && $failure->getPrevious() === null;
            }
            if (!$rejected) {
                throw new RuntimeException('api_probe_configuration_not_rejected');
            }
        } elseif (!str_starts_with($scenario, 'bootstrap-')) {
            $api = $di->get(ITelegramBotApi::class);
            if (!$api instanceof TelegramBotApiAdapter || $api !== $di->get(TelegramBotApiAdapter::class)) {
                throw new RuntimeException('api_probe_adapter_invalid');
            }
            $objects = [];
            foreach ($ids as $id) {
                $objects[$id] = $di->get($id);
            }
            $config = $objects[TelegramBotApiConfig::class];
            $expectedKey = $scenario === 'precedence' ? 'environment-bot' : 'test-bot';
            $expectedToken = $scenario === 'precedence' ? '456:synthetic_environment' : '123:synthetic_api';
            if ($config->botKey !== $expectedKey || $config->token() !== $expectedToken) {
                throw new RuntimeException('api_probe_configuration_invalid');
            }
            $_ENV['TELEGRAM_BOT_TOKEN'] = '789:synthetic_new';
            $_ENV['TELEGRAM_BOT_KEY'] = 'new-bot';
            foreach ($ids as $id) {
                if ($di->get($id) !== $objects[$id]) {
                    throw new RuntimeException('api_probe_lifecycle_failed');
                }
            }
            if ($config->token() !== $expectedToken) {
                throw new RuntimeException('api_probe_configuration_changed');
            }
            $nextDi = new Container();
            Yii::$container = $nextDi;
            require $root . '/config/container.php';
            $nextDi->setSingleton('telegram.httpOrigin', $foreignFactory->createUri($server->origin()));
            if (!$nextDi->get(ITelegramBotApi::class) instanceof TelegramBotApiAdapter
                || $nextDi->get(TelegramBotApiConfig::class)->botKey !== 'new-bot'
                || $nextDi->get(TelegramBotApiConfig::class)->token() !== '789:synthetic_new') {
                throw new RuntimeException('api_probe_new_container_invalid');
            }
        }
        foreach ($foreignBindings as $id => $definition) {
            if (($di->getDefinitions()[$id] ?? null) !== $definition) {
                throw new RuntimeException('api_probe_foreign_binding_failed');
            }
        }
        $db = $app->get('db');
        if (!$db instanceof Connection || $db->isActive || $db->pdo !== null
            || $server->snapshot() !== $before || $before['requests'] !== 0 || $before['connections'] !== 0) {
            throw new RuntimeException('api_probe_io_detected');
        }
    } finally {
        $server->stop();
    }
    echo "api_probe_ok\n";
} catch (Throwable) {
    fwrite(STDERR, "api_probe_failed\n");
    exit(1);
}
