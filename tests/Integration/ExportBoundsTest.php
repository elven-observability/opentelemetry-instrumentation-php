<?php

namespace Elven\Observability\Php\Tests\Integration;

use Elven\Observability\Php\Export\BoundedHttpExchange;
use Elven\Observability\Php\Export\ExportBudget;
use Elven\Observability\Php\Export\LimitedJson;
use Elven\Observability\Php\Export\BoundedTransport;
use Elven\Observability\Php\Config\EnvConfigResolver;
use Elven\Observability\Php\Sdk\SdkBuilder;
use Elven\Observability\Php\ObservabilityHandle;
use PHPUnit\Framework\TestCase;

final class ExportBoundsTest extends TestCase
{
    /** @var resource|null */
    private $process = null;
    private ?string $store = null;
    private int $port = 0;
    private ?string $certificate = null;

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        foreach (array($this->store, $this->store . '.ready', $this->store . '.headers', $this->certificate) as $file) {
            if ($file && is_file($file)) {
                unlink($file);
            }
        }
    }

    private function start(string $mode): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->port = (int) substr(strrchr($name, ':'), 1);
        $this->store = tempnam(sys_get_temp_dir(), 'elven-bounds-');
        if ($mode === 'tls') {
            $key = openssl_pkey_new(array('private_key_bits' => 2048));
            $csr = openssl_csr_new(array('commonName' => 'localhost'), $key);
            $cert = openssl_csr_sign($csr, null, $key, 1);
            openssl_x509_export($cert, $pem);
            openssl_pkey_export($key, $private);
            $this->certificate = tempnam(sys_get_temp_dir(), 'elven-test-tls-');
            file_put_contents($this->certificate, $pem . $private);
        }
        $command = 'exec ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(dirname(__DIR__) . '/Support/adversarial-collector.php') . ' '
            . $this->port . ' ' . escapeshellarg($mode) . ' ' . escapeshellarg($this->store)
            . ' ' . escapeshellarg($this->certificate ?: '');
        $this->process = proc_open($command, array(1 => array('file', '/dev/null', 'w'),
            2 => array('file', '/dev/null', 'w')), $pipes);
        for ($i = 0; $i < 200 && !is_file($this->store . '.ready'); $i++) {
            usleep(10000);
        }
        self::assertFileExists($this->store . '.ready');
        return ($mode === 'tls' ? 'https' : 'http') . '://127.0.0.1:' . $this->port . '/v1/traces';
    }

    public function testHealthyCurlAndStream(): void
    {
        $url = $this->start('healthy');
        foreach (array(false, true) as $stream) {
            $response = (new BoundedHttpExchange())->post($url, '{}', array('Content-Type' => 'application/json'), 500, $stream);
            self::assertTrue($response['ok']);
            self::assertSame('{}', $response['body']);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileResponses')]
    public function testHostileResponseIsBounded(string $mode, bool $stream): void
    {
        $url = $this->start($mode);
        $start = microtime(true);
        $ok = false;
        try {
            $ok = (new BoundedHttpExchange())->post($url, '{}', array(), 60, $stream)['ok'];
        } catch (\Throwable $ignored) {
        }
        self::assertFalse($ok);
        // A regression guard against the 2-second fixture, not an overhead SLA.
        self::assertLessThan(1.0, microtime(true) - $start);
    }

    /** @return array<string, array{string, bool}> */
    public static function hostileResponses(): array
    {
        $cases = array();
        foreach (array('stall', 'drip-header', 'drip-body', 'large-header', 'large-body', 'large-close-body', 'chunked', 'tls') as $mode) {
            foreach (array(false, true) as $stream) {
                $cases[$mode . ($stream ? '-stream' : '-curl')] = array($mode, $stream);
            }
        }
        return $cases;
    }

    public function testBudgetAndJsonCeilings(): void
    {
        $budget = new ExportBudget(20, 1024);
        self::assertTrue($budget->reserve(1024));
        self::assertFalse($budget->reserve(1));
        $budget->release(1024);
        self::assertSame(0, $budget->queuedBytes());
        $owner = $budget->enter();
        self::assertTrue($budget->spendWire(ExportBudget::WIRE_BYTES));
        self::assertFalse($budget->spendWire(1));
        $budget->leave($owner);
        self::assertTrue($budget->enter());
        self::assertTrue($budget->spendWire(1));
        $budget->leave(true);
        self::assertNull(LimitedJson::encode(array('large' => str_repeat('x', ExportBudget::WIRE_BYTES + 1))));
        $recursive = array();
        $recursive['self'] = &$recursive;
        self::assertNull(LimitedJson::encode($recursive));
        self::assertSame('{"safe":[1,true,"value"]}', LimitedJson::encode(array('safe' => array(1, true, 'value'))));
    }

    public function testPositiveRetriesHonorTheSharedDeadline(): void
    {
        $url = $this->start('retry-long');
        $budget = new ExportBudget(180);
        $owner = $budget->enter();
        $start = microtime(true);
        $transport = new BoundedTransport($budget, $url, 'application/json', [], 1, 100);
        for ($i = 0; $i < 3; $i++) {
            self::assertFalse($transport->send('{}')->catch(static fn (): bool => false)->await());
        }
        self::assertLessThan(1.0, microtime(true) - $start);
        self::assertSame(1, substr_count(file_get_contents($this->store) ?: '', 'request'));
        $budget->leave($owner);
    }


    public function testRepeatedNonFramingHeadersAndCredentialedHostname(): void
    {
        $url = $this->start('duplicates');
        foreach (array(false, true) as $stream) {
            // Only the stream path promises an absolute localhost without OS DNS.
            $host = $stream ? 'localhost.' : '127.0.0.1';
            $credentialed = str_replace('127.0.0.1', 'synthetic:password@' . $host, $url);
            $response = (new BoundedHttpExchange(false))->post($credentialed, '{}', array(), 500, $stream);
            self::assertTrue($response['ok']);
        }
        self::assertStringContainsString('Authorization: Basic ' . base64_encode('synthetic:password'), file_get_contents($this->store . '.headers'));
    }

    public function testStrictResolverRestrictionIsOptIn(): void
    {
        $url = str_replace('127.0.0.1', 'LocalHost.', $this->start('healthy'));
        self::assertTrue((new BoundedHttpExchange(false))->post($url, '{}', array(), 500, true)['ok']);
        self::assertStringContainsString('Host: LocalHost.:' . $this->port, file_get_contents($this->store . '.headers'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stream OTLP requires a literal IP or localhost; install cURL for DNS');
        (new BoundedHttpExchange(true))->post($url, '{}', array(), 500, true);
    }

    public function testConflictingResponseFramingStillFails(): void
    {
        $url = $this->start('duplicate-framing');
        foreach (array(false, true) as $stream) {
            $ok = false;
            try {
                $ok = (new BoundedHttpExchange())->post($url, '{}', array(), 500, $stream)['ok'];
            } catch (\Throwable $ignored) {
            }
            self::assertFalse($ok);
        }
    }

    public function testExplicitCliProxyIsNotBypassedAndHttpoxyIsIgnored(): void
    {
        $url = $this->start('healthy');
        $proxy = 'http://127.0.0.1:' . $this->port;
        $keys = array('http_proxy', 'HTTP_PROXY', 'no_proxy', 'NO_PROXY', 'all_proxy', 'ALL_PROXY', 'REQUEST_METHOD');
        $old = array();
        foreach ($keys as $key) {
            $old[$key] = getenv($key);
            putenv($key);
        }
        try {
            putenv('HTTP_PROXY=' . $proxy);
            foreach (array(false, true) as $stream) {
                self::assertTrue((new BoundedHttpExchange())->post('http://127.0.0.1:1/v1/traces', '{}', array(), 500, $stream)['ok']);
            }
            self::assertSame(2, substr_count(file_get_contents($this->store), 'request'));
            self::assertStringContainsString('POST http://127.0.0.1:1/v1/traces HTTP/1.1', file_get_contents($this->store . '.headers'));
            putenv('HTTP_PROXY=http://127.0.0.1:1');
            foreach (array(false, true) as $stream) {
                $ok = false;
                try {
                    $ok = (new BoundedHttpExchange())->post($url, '{}', array(), 50, $stream)['ok'];
                } catch (\Throwable $ignored) {
                }
                self::assertFalse($ok);
            }
            putenv('HTTP_PROXY=' . $proxy);
            foreach (array('REQUEST_METHOD=GET', 'NO_PROXY=127.0.0.1') as $setting) {
                putenv($setting);
                foreach (array(false, true) as $stream) {
                    $ok = false;
                    try {
                        $ok = (new BoundedHttpExchange())->post('http://127.0.0.1:1/v1/traces', '{}', array(), 50, $stream)['ok'];
                    } catch (\Throwable $ignored) {
                    }
                    self::assertFalse($ok);
                }
                putenv($setting === 'REQUEST_METHOD=GET' ? 'REQUEST_METHOD' : 'NO_PROXY');
            }
            self::assertSame(2, substr_count(file_get_contents($this->store), 'request'));
        } finally {
            foreach ($old as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    public function testHealthyChunkedResponseWorksWithoutCurl(): void
    {
        $url = $this->start('healthy-chunked');
        $response = (new BoundedHttpExchange())->post($url, '{}', [], 500, true);
        self::assertTrue($response['ok']);
        self::assertSame('{}', $response['body']);
    }

    public function testRetryCountIsCappedEvenWithAnExtremeSetting(): void
    {
        $url = $this->start('retry-zero');
        $transport = new BoundedTransport(new ExportBudget(1000), $url, 'application/json', [], 0, PHP_INT_MAX);
        self::assertFalse($transport->send('{}')->catch(static fn (): bool => false)->await());
        self::assertSame(4, substr_count(file_get_contents($this->store) ?: '', 'request'));
    }

    public function testTraceAndLogQueuesShareTheByteBudgetAndDrain(): void
    {
        $state = (new SdkBuilder())->build((new EnvConfigResolver())->resolve([
            'enabled' => true, 'otlp_endpoint' => 'http://127.0.0.1:1', 'otlp_protocol' => 'http/json',
            'logs_exporter' => 'otlp', 'timeout_millis' => 20,
        ]));
        $handle = new ObservabilityHandle($state);
        for ($i = 0; $i < 300; $i++) {
            $state->tracer->withSpan('bounded', static function ($span): void {
                for ($j = 0; $j < 64; $j++) {
                    $span->setAttribute('field.' . $j, str_repeat('x', 2048));
                }
            });
            $state->logs->emit(str_repeat('x', 2048));
        }
        self::assertGreaterThan(1000000, $state->redactor->budget()->queuedBytes());
        self::assertLessThanOrEqual(ExportBudget::QUEUE_BYTES, $state->redactor->budget()->queuedBytes());
        $handle->forceFlush();
        self::assertSame(0, $state->redactor->budget()->queuedBytes());
        $handle->shutdown();
    }
}
