<?php

declare(strict_types=1);

namespace tests\fixtures\telegram\http;

use RuntimeException;
use Throwable;

const CONNECTION_IO_FAILURE = 'local_http_fixture_io_failed';

/** @param resource $connection */
function sendBytes($connection, string $bytes): bool
{
    try {
        while ($bytes !== '') {
            $written = fwrite($connection, $bytes);
            if ($written === false || $written === 0) {
                return false;
            }
            $bytes = substr($bytes, $written);
        }

        return true;
    } catch (RuntimeException) {
        return false;
    }
}

/**
 * @param resource $connection
 * @param array{requests: int, connections: int, body_hash: string, header_hash: string, identity: bool, expect: bool, redirected: int} $stats
 */
function serveConnection($connection, array &$stats, int $port): void
{
    stream_set_timeout($connection, 2);
    for ($requestNumber = 0; $requestNumber < 4; ++$requestNumber) {
        $head = '';
        while (!str_contains($head, "\r\n\r\n") && strlen($head) <= 8192) {
            $line = fgets($connection, 8193);
            if ($line === false) {
                return;
            }
            $head .= $line;
        }
        $lines = explode("\r\n", $head);
        if (preg_match('~\A[A-Z]+ /([^ /?]+)(?:/([^ ?]+))?(?:[^ ]*) HTTP/1\.[01]\z~', array_shift($lines), $request) !== 1) {
            throw new RuntimeException('local_http_fixture_request_invalid');
        }
        $headers = [];
        foreach ($lines as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = trim($value);
            }
        }
        $length = $headers['content-length'] ?? '0';
        if (preg_match('/\A[0-9]{1,6}\z/', $length) !== 1 || (int) $length > 65537) {
            throw new RuntimeException('local_http_fixture_request_invalid');
        }
        $body = '';
        while (strlen($body) < (int) $length) {
            $part = fread($connection, (int) $length - strlen($body));
            if ($part === false || $part === '') {
                return;
            }
            $body .= $part;
        }
        ++$stats['requests'];
        $stats['body_hash'] = hash('sha256', $body);
        $stats['header_hash'] = hash('sha256', $headers['x-synthetic'] ?? '');
        $stats['identity'] = ($headers['accept-encoding'] ?? '') === 'identity';
        $stats['expect'] = isset($headers['expect']);
        $scenario = $request[1];
        $payload = 'synthetic-response';
        $status = 200;
        $extra = '';
        $framing = 'length';
        $keepAlive = $scenario === 'prime';
        if (in_array($scenario, [
            'bot123:synthetic_api', 'bot123:synthetic_malformed', 'bot123:synthetic_drop',
            'bot123:synthetic_rate', 'bot123:synthetic_blocked', 'bot123:synthetic_deactivated',
            'bot123:synthetic_expired', 'bot123:synthetic_server', 'bot123:synthetic_timeout',
        ], true)) {
            if (!str_starts_with($request[0], 'POST ') || ($headers['content-type'] ?? '') !== 'application/json') {
                throw new RuntimeException('local_api_fixture_request_invalid');
            }
            $parameters = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($parameters)) {
                throw new RuntimeException('local_api_fixture_request_invalid');
            }
            $extra = "Content-Type: application/json\r\n";
            $payload = match ($request[2] ?? '') {
                'sendMessage' => ($parameters['chat_id'] ?? null) === '123' && ($parameters['parse_mode'] ?? null) === 'HTML'
                    ? '{"ok":true,"result":{"message_id":17,"chat":{"id":123}}}'
                    : throw new RuntimeException('local_api_fixture_request_invalid'),
                'answerCallbackQuery' => ($parameters['callback_query_id'] ?? null) === 'synthetic-callback'
                    && ($parameters['show_alert'] ?? null) === false && ($parameters['cache_time'] ?? null) === 0
                    ? '{"ok":true,"result":true}' : throw new RuntimeException('local_api_fixture_request_invalid'),
                default => throw new RuntimeException('local_api_fixture_method_invalid'),
            };
            if ($scenario === 'bot123:synthetic_drop') {
                return;
            }
            if ($scenario === 'bot123:synthetic_malformed') {
                $payload = '{"ok":';
            }
            [$status, $payload] = match ($scenario) {
                'bot123:synthetic_rate' => [429, '{"ok":false,"error_code":429,"parameters":{"retry_after":120}}'],
                'bot123:synthetic_blocked' => [403, '{"ok":false,"error_code":403,"description":"Forbidden: bot was blocked by the user"}'],
                'bot123:synthetic_deactivated' => [403, '{"ok":false,"error_code":403,"description":"Forbidden: user is deactivated"}'],
                'bot123:synthetic_expired' => [400, '{"ok":false,"error_code":400,"description":"Bad Request: query is too old and response timeout expired or query ID is invalid"}'],
                'bot123:synthetic_server' => [500, '{"ok":false,"error_code":500,"description":"synthetic server failure"}'],
                default => [$status, $payload],
            };
            if ($scenario === 'bot123:synthetic_timeout') {
                $scenario = 'trickle';
            }
        } elseif (in_array($scenario, ['status400', 'status417', 'status429', 'status500'], true)) {
            $status = (int) substr($scenario, 6);
            $payload = 'status-' . $status;
            $extra = "Retry-After: 120\r\n";
        } elseif ($scenario === 'redirect') {
            $status = 302;
            $extra = 'Location: http://127.0.0.1:' . $port . "/redirected\r\n";
        } elseif ($scenario === 'redirected') {
            ++$stats['redirected'];
        } elseif (in_array($scenario, ['length', 'no-length', 'chunked'], true)) {
            $size = isset($request[2]) && ctype_digit($request[2]) ? (int) $request[2] : 0;
            if ($size < 1 || $size > 65537) {
                throw new RuntimeException('local_http_fixture_request_invalid');
            }
            $payload = str_repeat('r', $size);
            $framing = $scenario;
        } elseif ($scenario === 'gzip') {
            $payload = gzencode('synthetic-compressed-response');
            if ($payload === false) {
                throw new RuntimeException('local_http_fixture_compression_failed');
            }
            $extra = "Content-Encoding: gzip\r\n";
        } elseif ($scenario === 'drop-empty') {
            return;
        }

        $head = 'HTTP/1.1 ' . $status . " Synthetic\r\n" . $extra
            . ($keepAlive ? "Connection: keep-alive\r\n" : "Connection: close\r\n");
        if ($scenario === 'drop-partial' || $scenario === 'stall' || $scenario === 'trickle' || $scenario === 'overflow-open') {
            sendBytes($connection, $head . "Content-Length: 1000000\r\n\r\n");
            if ($scenario === 'drop-partial') {
                sendBytes($connection, 'partial');

                return;
            }
            if ($scenario === 'overflow-open') {
                sendBytes($connection, str_repeat('r', 33));
            }
            $deadline = hrtime(true) + 3000000000;
            while (hrtime(true) < $deadline && !feof($connection)) {
                if ($scenario === 'trickle' && !sendBytes($connection, 'r')) {
                    break;
                }
                $read = [$connection];
                $write = $except = [];
                if (stream_select($read, $write, $except, 0, 50000) > 0) {
                    fread($connection, 1);
                }
            }

            return;
        }
        $head .= match ($framing) {
            'no-length' => '',
            'chunked' => "Transfer-Encoding: chunked\r\n",
            default => 'Content-Length: ' . strlen($payload) . "\r\n",
        };
        $wireBody = $framing === 'chunked' ? dechex(strlen($payload)) . "\r\n" . $payload . "\r\n0\r\n\r\n" : $payload;
        if (!sendBytes($connection, $head . "\r\n" . $wireBody) || !$keepAlive) {
            return;
        }
    }
}

set_error_handler(static function (): never {
    throw new RuntimeException(CONNECTION_IO_FAILURE);
});

$listener = null;
try {
    $directory = $argv[1] ?? '';
    $tls = ($argv[2] ?? '') === 'tls';
    $context = stream_context_create($tls ? ['ssl' => [
        'local_cert' => $directory . '/certificate.pem', 'local_pk' => $directory . '/key.pem',
        // Сервер не требует клиентский сертификат; проверка серверного сертификата остаётся включённой у клиента.
        'verify_peer' => false,
    ]] : []);
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
    if ($listener === false) {
        throw new RuntimeException('local_http_fixture_bind_failed');
    }
    $address = stream_socket_get_name($listener, false);
    if ($address === false || preg_match('/\A127\.0\.0\.1:([0-9]+)\z/', $address, $addressMatch) !== 1) {
        throw new RuntimeException('local_http_fixture_bind_failed');
    }
    $port = (int) $addressMatch[1];
    fwrite(STDOUT, 'READY ' . $port . "\n");
    $stats = ['requests' => 0, 'connections' => 0, 'body_hash' => '', 'header_hash' => '', 'identity' => false, 'expect' => false, 'redirected' => 0];
    $deadline = hrtime(true) + 12000000000;
    $observation = null;
    $sequence = '';
    while (hrtime(true) < $deadline && $stats['requests'] < 32) {
        if ($observation !== null && hrtime(true) >= $observation) {
            fwrite(STDOUT, 'STATS ' . $sequence . ' ' . json_encode($stats, JSON_THROW_ON_ERROR) . "\n");
            $observation = null;
        }
        $read = [$listener, STDIN];
        $write = $except = [];
        if (stream_select($read, $write, $except, 0, 50000) === false) {
            throw new RuntimeException('local_http_fixture_select_failed');
        }
        foreach ($read as $ready) {
            if ($ready === STDIN) {
                $command = fgets(STDIN);
                if (is_string($command) && preg_match('/\AOBSERVE ([0-9]+)\n\z/', $command, $match) === 1) {
                    $sequence = $match[1];
                    $observation = hrtime(true) + 300000000;
                }
                continue;
            }
            $connection = stream_socket_accept($listener, 1);
            if ($connection === false) {
                throw new RuntimeException('local_http_fixture_accept_failed');
            }
            ++$stats['connections'];
            try {
                if ($tls && !stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                    continue;
                }
                serveConnection($connection, $stats, $port);
            } catch (RuntimeException $failure) {
                // Разрыв после TLS-отказа завершает только текущее соединение.
                if (!$tls || $failure->getMessage() !== CONNECTION_IO_FAILURE) {
                    throw $failure;
                }
            } finally {
                try {
                    fclose($connection);
                } catch (RuntimeException $failure) {
                    if (!$tls || $failure->getMessage() !== CONNECTION_IO_FAILURE) {
                        throw $failure;
                    }
                }
            }
        }
    }
} catch (Throwable) {
    fwrite(STDERR, "local_http_fixture_failed\n");
    exit(1);
} finally {
    if (is_resource($listener)) {
        fclose($listener);
    }
}
