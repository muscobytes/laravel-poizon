<?php

namespace Muscobytes\Poizon\Tests;

use Closure;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Muscobytes\Poizon\Contracts\CatalogRequestAdmission;
use Muscobytes\Poizon\Data\CatalogRequestAttempt;
use Muscobytes\Poizon\Data\ErrorContext;
use Muscobytes\Poizon\Enums\Operation;
use Muscobytes\Poizon\Enums\RequestState;
use Muscobytes\Poizon\Exceptions\ConfigurationException;
use Muscobytes\Poizon\Exceptions\PoizonException;
use Muscobytes\Poizon\Exceptions\RateLimitException;
use Muscobytes\Poizon\Exceptions\RequestAdmissionException;
use Muscobytes\Poizon\Internal\ResponseDecoder;
use Muscobytes\Poizon\Services\PoizonJsonTransport;
use PHPUnit\Framework\Attributes\DataProvider;

class CatalogRequestAdmissionNativeTest extends TestCase
{
    public static function outcomes(): array
    {
        return [
            'admission granted' => [null],
            'consumer rejection' => [RequestAdmissionException::class],
            'shared backoff during admission' => [RateLimitException::class],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_native_admission_runs_after_tls_and_before_http(?string $failure): void
    {
        if (! $this->hasNativeAdmission()) {
            $this->markTestSkipped('This PHP cURL build cannot call CURLOPT_PREREQFUNCTION.');
        }

        $this->travelTo(new \DateTimeImmutable('2026-12-01 10:00:00 UTC'));
        config(['poizon.http.retry.enabled' => true]);
        Sleep::fake();
        $requestEvents = 0;
        $responseEvents = 0;
        $connectionEvents = 0;
        Http::getDispatcher()->listen(RequestSending::class, function () use (&$requestEvents): void {
            $requestEvents++;
        });
        Http::getDispatcher()->listen(ResponseReceived::class, function () use (&$responseEvents): void {
            $responseEvents++;
        });
        Http::getDispatcher()->listen(ConnectionFailed::class, function () use (&$connectionEvents): void {
            $connectionEvents++;
        });

        $this->withTlsServer(function (string $url, $server) use ($failure): void {
            $observed = [];
            $confirmed = 0;
            $this->bindAdmission(function (CatalogRequestAttempt $attempt) use ($failure, $server, &$observed, &$confirmed): bool {
                $observed[] = [$this->line($server), $attempt->operation, $attempt->connection, $attempt->authorizationId, $attempt->attempt, $attempt->operationId];
                if ($failure === RequestAdmissionException::class) {
                    return false;
                }
                if ($failure === RateLimitException::class) {
                    $response = new Response(Http::response([], 429, ['Retry-After' => '53'])->wait());
                    try {
                        app(ResponseDecoder::class)->envelope($response, new ErrorContext(Operation::SpuList->name, connection: 'fast'));
                    } catch (RateLimitException) {
                        // The other channel received this response while the current request waited for admission.
                    }
                }
                if (! $attempt->checkBackoff()) {
                    return false;
                }
                $confirmed++;

                return true;
            });

            $result = null;
            $error = null;
            try {
                $result = app(PoizonJsonTransport::class)->post($url, fn () => ['fixture' => 'synthetic-body'], retryRead: true,
                    context: new ErrorContext(Operation::SkuList->name, connection: 'global', authorizationId: 7, operationId: 'native-admission'));
            } catch (PoizonException $exception) {
                $error = $exception;
            }

            $this->assertSame([['tls ready', Operation::SkuList, 'global', 7, 1, 'native-admission']], $observed);
            $wire = json_decode($this->line($server), true, flags: JSON_THROW_ON_ERROR);
            if ($failure === null) {
                $this->assertNull($error);
                $this->assertSame(1, $confirmed);
                $this->assertSame(1, $result->attempts);
                $this->assertSame(200, $result->response->status());
                $this->assertStringStartsWith("POST /catalog HTTP/1.1\r\n", $wire);
                $this->assertStringEndsWith("\r\n\r\n{\"fixture\":\"synthetic-body\"}", $wire);
            } else {
                $this->assertNull($result);
                $this->assertSame(0, $confirmed);
                $this->assertSame('', $wire);
                $this->assertInstanceOf($failure, $error);
                $this->assertSame('admission', $error->context->stage);
                $this->assertSame(RequestState::NotSent, $error->context->requestState);
                $this->assertSame(0, $error->context->attempts);
                $this->assertSame('native-admission', $error->context->operationId);
                $this->assertNull($error->getPrevious());
                $this->assertSame($failure === RateLimitException::class ? 53 : null, $error->context->retryAfter);
            }
        });

        $this->assertSame(1, $requestEvents);
        $this->assertSame($failure === null ? 1 : 0, $responseEvents);
        $this->assertSame(0, $connectionEvents);
        Sleep::assertSleptTimes(0);
    }

    public function test_unavailable_native_admission_fails_before_network(): void
    {
        if ($this->hasNativeAdmission()) {
            $this->markTestSkipped('Run with curl_init disabled to check the missing native capability.');
        }

        $this->withTlsServer(function (string $url, $server): void {
            $calls = 0;
            $this->bindAdmission(function () use (&$calls): bool {
                $calls++;

                return true;
            });

            $error = null;
            try {
                app(PoizonJsonTransport::class)->post($url, fn () => ['fixture' => 'synthetic-body'],
                    context: new ErrorContext(Operation::SpuList->name, connection: 'global', authorizationId: 7, operationId: 'native-admission'));
            } catch (ConfigurationException $exception) {
                $error = $exception;
            }

            $this->assertInstanceOf(ConfigurationException::class, $error);
            $this->assertSame('admission', $error->context->stage);
            $this->assertSame(RequestState::NotSent, $error->context->requestState);
            $this->assertSame(0, $error->context->attempts);
            $this->assertSame(0, $calls);
            $this->assertSame('no connection', $this->line($server));
        });
    }

    private function hasNativeAdmission(): bool
    {
        return function_exists('curl_init') && function_exists('curl_setopt_array') && defined('CURLOPT_PREREQFUNCTION');
    }

    private function bindAdmission(Closure $admit): void
    {
        $this->app->instance(CatalogRequestAdmission::class, new class($admit) implements CatalogRequestAdmission
        {
            public function __construct(private Closure $admit) {}

            public function admit(CatalogRequestAttempt $attempt): bool
            {
                return ($this->admit)($attempt);
            }
        });
    }

    private function withTlsServer(Closure $run): void
    {
        if (! extension_loaded('openssl') || ! function_exists('proc_open')) {
            $this->markTestSkipped('The loopback TLS fixture requires OpenSSL and proc_open.');
        }

        $opensslConfig = tmpfile();
        $certificateFile = tmpfile();
        $keyFile = tmpfile();
        $process = null;
        try {
            $configPath = stream_get_meta_data($opensslConfig)['uri'];
            $certificatePath = stream_get_meta_data($certificateFile)['uri'];
            $keyPath = stream_get_meta_data($keyFile)['uri'];
            fwrite($opensslConfig, <<<'CONF'
                [req]
                distinguished_name = req_dn
                [req_dn]
                [server]
                basicConstraints = critical,CA:TRUE
                subjectAltName = IP:127.0.0.1
                CONF);
            fflush($opensslConfig);
            $options = ['config' => $configPath, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
            $key = openssl_pkey_new($options);
            $this->assertNotFalse($key);
            $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options);
            $this->assertNotFalse($csr);
            $certificate = openssl_csr_sign($csr, null, $key, 1, $options + ['x509_extensions' => 'server']);
            $this->assertNotFalse($certificate);
            $this->assertTrue(openssl_x509_export_to_file($certificate, $certificatePath));
            $this->assertTrue(openssl_pkey_export_to_file($key, $keyPath, null, $options));

            $process = proc_open([PHP_BINARY, __DIR__.'/fixtures/admission-tls-server.php', $certificatePath, $keyPath],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $address = $this->line($pipes[1]);
            $this->assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/', $address);
            $url = 'https://'.$address.'/catalog';
            Http::allowStrayRequests([$url]);
            Http::globalOptions(['verify' => $certificatePath, 'proxy' => '']);

            $run($url, $pipes[1]);
        } finally {
            if (is_resource($process)) {
                fclose($pipes[1]);
                if (proc_get_status($process)['running']) {
                    proc_terminate($process);
                }
                proc_close($process);
            }
            fclose($opensslConfig);
            fclose($certificateFile);
            fclose($keyFile);
        }
    }

    /** @param resource $pipe */
    private function line($pipe): string
    {
        $read = [$pipe];
        $write = $except = null;

        return stream_select($read, $write, $except, 6) === 1 ? trim((string) fgets($pipe)) : '';
    }
}
