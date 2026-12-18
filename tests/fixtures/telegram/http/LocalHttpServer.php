<?php

declare(strict_types=1);

namespace tests\fixtures\telegram\http;

use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Throwable;

final class LocalHttpServer
{
    private ?Process $process = null;
    private InputStream $input;
    private string $directory;
    private int $port;
    private int $sequence = 0;

    public function __construct(private readonly bool $tls = false)
    {
        $this->directory = sys_get_temp_dir() . '/telegram-http-' . bin2hex(random_bytes(8));
        if (!mkdir($this->directory, 0700)) {
            throw new RuntimeException('local_http_fixture_unavailable');
        }
        try {
            if ($tls) {
                $this->createCertificate();
            }
            $this->input = new InputStream();
            $this->process = new Process([
                PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0',
                __DIR__ . '/server.php', $this->directory, $tls ? 'tls' : 'http',
            ], __DIR__, array_fill_keys(array_keys(getenv()), false), $this->input, 15);
            $this->process->start();
            $ready = $this->awaitLine('/^READY ([0-9]+)$/m');
            $this->port = (int) $ready[1];
            if ($this->port < 1 || $this->port > 65535) {
                throw new RuntimeException('local_http_fixture_unavailable');
            }
        } catch (Throwable $failure) {
            try {
                $this->stop();
            } catch (RuntimeException) {
                // Ошибка очистки не заменяет причину отказа запуска.
            }
            throw new RuntimeException('local_http_fixture_unavailable', 0, $failure);
        }
    }

    public function origin(): string
    {
        return ($this->tls ? 'https' : 'http') . '://127.0.0.1:' . $this->port;
    }

    public function certificatePath(): string
    {
        return $this->directory . '/certificate.pem';
    }

    /** @return array{requests: int, connections: int, body_hash: string, header_hash: string, identity: bool, expect: bool, redirected: int} */
    public function snapshot(): array
    {
        $sequence = ++$this->sequence;
        $this->input->write('OBSERVE ' . $sequence . "\n");
        $line = $this->awaitLine('/^STATS ' . $sequence . ' (.+)$/m');
        $stats = json_decode($line[1], true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($stats) || !is_int($stats['requests'] ?? null) || !is_int($stats['connections'] ?? null)
            || !is_string($stats['body_hash'] ?? null) || !is_string($stats['header_hash'] ?? null)
            || !is_bool($stats['identity'] ?? null) || !is_bool($stats['expect'] ?? null)
            || !is_int($stats['redirected'] ?? null)) {
            throw new RuntimeException('local_http_fixture_protocol_invalid');
        }

        return $stats;
    }

    public function stop(): void
    {
        $this->process?->stop(0.2);
        foreach (['certificate.pem', 'key.pem', 'openssl.cnf'] as $name) {
            $path = $this->directory . '/' . $name;
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('local_http_fixture_cleanup_failed');
            }
        }
        if (is_dir($this->directory) && !rmdir($this->directory)) {
            throw new RuntimeException('local_http_fixture_cleanup_failed');
        }
    }

    /** @return array<int, string> */
    private function awaitLine(string $pattern): array
    {
        $process = $this->process;
        if ($process === null) {
            throw new RuntimeException('local_http_fixture_unavailable');
        }
        $output = $process->getOutput();
        if (preg_match($pattern, $output, $matches) !== 1) {
            $process->waitUntil(static function (string $type, string $chunk) use (&$output, $pattern): bool {
                if ($type === Process::OUT) {
                    $output .= $chunk;
                }

                return preg_match($pattern, $output) === 1;
            });
        }
        if (preg_match($pattern, $output, $matches) !== 1 || $process->getErrorOutput() !== '') {
            throw new RuntimeException('local_http_fixture_protocol_invalid');
        }

        return $matches;
    }

    private function createCertificate(): void
    {
        if (!extension_loaded('openssl') || !function_exists('openssl_pkey_new')) {
            throw new RuntimeException('local_tls_fixture_unavailable');
        }
        $configPath = $this->directory . '/openssl.cnf';
        $config = "[req]\ndistinguished_name=dn\n[dn]\n[v3]\nsubjectAltName=IP:127.0.0.1\nbasicConstraints=critical,CA:TRUE\n";
        if (file_put_contents($configPath, $config) === false) {
            throw new RuntimeException('local_tls_fixture_unavailable');
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            throw new RuntimeException('local_tls_fixture_unavailable');
        }
        $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, ['config' => $configPath, 'digest_alg' => 'sha256']);
        $certificate = $csr === false ? false : openssl_csr_sign($csr, null, $key, 1, [
            'config' => $configPath, 'x509_extensions' => 'v3', 'digest_alg' => 'sha256',
        ]);
        if ($certificate === false || !openssl_x509_export($certificate, $certificateText)
            || !openssl_pkey_export($key, $keyText) || file_put_contents($this->certificatePath(), $certificateText) === false
            || file_put_contents($this->directory . '/key.pem', $keyText) === false
            || !chmod($this->directory . '/key.pem', 0600)) {
            throw new RuntimeException('local_tls_fixture_unavailable');
        }
    }
}
