<?php

namespace Muscobytes\Poizon\Internal;

use Closure;
use CurlHandle;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\PendingRequest;
use Muscobytes\Poizon\Contracts\CatalogRequestAdmission;
use Muscobytes\Poizon\Data\CatalogRequestAttempt;
use Muscobytes\Poizon\Data\ErrorContext;
use Muscobytes\Poizon\Enums\Operation;
use Muscobytes\Poizon\Enums\RequestState;
use Muscobytes\Poizon\Exceptions\ConfigurationException;
use Muscobytes\Poizon\Exceptions\RateLimitException;
use Muscobytes\Poizon\Exceptions\RequestAdmissionException;
use Muscobytes\Poizon\Exceptions\UnexpectedIntegrationException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/** @internal */
final class CatalogAdmission
{
    private ?string $failure = null;

    private ?int $retryAfter = null;

    private int $approved = 0;

    public function __construct(
        private readonly CatalogRequestAdmission $admission,
        private readonly Operation $operation,
        private readonly ErrorContext $context,
        private readonly int $previousAttempts,
    ) {}

    public function install(PendingRequest $request): void
    {
        if (array_key_exists('handler', $request->getOptions())) {
            $this->unavailable();
        }

        try {
            $stack = HandlerStack::create(function (RequestInterface $message, array $options): PromiseInterface {
                if (! self::nativeSupported()) {
                    $this->unavailable();
                }

                return $this->sendNative($message, $options);
            });
            // Laravel appends the stub after its middleware, events and recorder.
            $laravel = new CatalogAdmissionHandlerStack($stack);
            $request->pushHandlers($laravel);
            $laravel->wrapStub(fn (callable $stub) => fn (callable $native) => $this->withFakeAdmission($stub, $native));
            $request->setClient($request->createClient($stack));
        } catch (Throwable) {
            $this->unavailable();
        }
    }

    private function withFakeAdmission(callable $stub, callable $native): Closure
    {
        return function (RequestInterface $message, array $options) use ($stub, $native): PromiseInterface {
            if ($this->failure !== null) {
                throw new RuntimeException;
            }

            $reachedNative = false;
            $sink = $options['sink'] ?? null;
            $onStats = $options['on_stats'] ?? null;
            $fakeStats = [];
            // Defer Laravel's fake sink and stats until the application admits the request.
            unset($options['sink']);
            if ($onStats !== null) {
                $options['on_stats'] = static function (TransferStats $stats) use (&$fakeStats): void {
                    $fakeStats[] = $stats;
                };
            }
            $dispatch = $stub(function (RequestInterface $message, array $options) use ($native, &$reachedNative, $sink, $onStats): PromiseInterface {
                $reachedNative = true;
                if ($sink !== null) {
                    $options['sink'] = $sink;
                }
                if ($onStats !== null) {
                    $options['on_stats'] = $onStats;
                }

                return $native($message, $options);
            });
            $response = $dispatch($message, $options);
            if ($reachedNative) {
                return $response;
            }
            if (! $this->allowed()) {
                throw new RuntimeException;
            }
            foreach ($fakeStats as $stats) {
                $onStats($stats);
            }
            if ($sink) {
                $response->then(static function (ResponseInterface $response) use ($sink): void {
                    $body = $response->getBody()->getContents();
                    if (is_string($sink)) {
                        file_put_contents($sink, $body);

                        return;
                    }

                    fwrite($sink, $body);
                    rewind($sink);
                });
            }

            return $response;
        };
    }

    private static function nativeSupported(): bool
    {
        return defined('CURLOPT_PREREQFUNCTION') && defined('CURL_PREREQFUNC_OK') && defined('CURL_PREREQFUNC_ABORT')
            && function_exists('curl_init') && function_exists('curl_exec') && function_exists('curl_setopt')
            && function_exists('curl_setopt_array')
            && function_exists('curl_version') && version_compare(curl_version()['version'], '7.80.0', '>=');
    }

    private function sendNative(RequestInterface $message, array $options): PromiseInterface
    {
        if (isset($options['on_stats'])) {
            $onStats = $options['on_stats'];
            $options['on_stats'] = function (TransferStats $stats) use ($onStats): void {
                if ($this->failure === null) {
                    $onStats($stats);
                }
            };
        }

        $factory = new class($this->installPrerequisite(...), $this->unavailable(...)) implements CurlFactoryInterface
        {
            private readonly CurlFactory $factory;

            public function __construct(private readonly Closure $installPrerequisite, private readonly Closure $unavailable)
            {
                $this->factory = new CurlFactory(0);
            }

            public function create(RequestInterface $request, array $options): EasyHandle
            {
                unset($options['curl'][CURLOPT_PREREQFUNCTION], $options['curl'][CURLOPT_FOLLOWLOCATION]);
                if (defined('CURLOPT_SSL_FALSESTART') && isset($options['curl'][CURLOPT_SSL_FALSESTART])) {
                    $options['curl'][CURLOPT_SSL_FALSESTART] = false;
                }
                if (isset($options['curl'][CURLOPT_SSL_OPTIONS])) {
                    // CURLSSLOPT_EARLYDATA may be present in libcurl before PHP exports it.
                    $earlyData = defined('CURLSSLOPT_EARLYDATA') ? CURLSSLOPT_EARLYDATA : 1 << 6;
                    $options['curl'][CURLOPT_SSL_OPTIONS] &= ~$earlyData;
                }

                try {
                    $easy = $this->factory->create($request, $options);
                } catch (Throwable) {
                    ($this->unavailable)();
                }
                ($this->installPrerequisite)($easy->handle);

                return $easy;
            }

            public function release(EasyHandle $easy): void
            {
                $this->factory->release($easy);
            }
        };

        $response = (new CurlHandler(['handle_factory' => $factory]))($message, $options);
        if ($this->failure !== null) {
            // Unwind before Laravel emits network failure events or records the attempt.
            throw new RuntimeException;
        }

        return $response;
    }

    private function installPrerequisite(CurlHandle $handle): void
    {
        try {
            if (curl_setopt($handle, CURLOPT_PREREQFUNCTION, fn (): int => $this->allowed() ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT)) {
                return;
            }
        } catch (Throwable) {
            // Report the unavailable hook only after unwinding the HTTP stack.
        }

        $this->unavailable();
    }

    private function unavailable(): never
    {
        $this->failure = ConfigurationException::class;

        throw new RuntimeException;
    }

    private function checkBackoff(): bool
    {
        if ($this->failure !== null) {
            return false;
        }

        try {
            (new Backoff)->check($this->operation->name);

            return true;
        } catch (RateLimitException $exception) {
            $this->failure = RateLimitException::class;
            $this->retryAfter = $exception->context->retryAfter;
        } catch (Throwable) {
            $this->failure = UnexpectedIntegrationException::class;
        }

        return false;
    }

    private function allowed(): bool
    {
        if (! $this->checkBackoff()) {
            return false;
        }

        $attempt = new CatalogRequestAttempt(
            $this->operation,
            $this->context->connection,
            $this->context->authorizationId,
            $this->previousAttempts + $this->approved + 1,
            $this->context->operationId,
            $this->checkBackoff(...),
        );
        try {
            if (! $this->admission->admit($attempt)) {
                $this->failure ??= RequestAdmissionException::class;
            }
        } catch (Throwable) {
            $this->failure ??= UnexpectedIntegrationException::class;
        }

        if ($this->failure !== null) {
            return false;
        }

        $this->approved++;

        return true;
    }

    public function completedAttempts(): int
    {
        return $this->previousAttempts + max(1, $this->approved);
    }

    public function throwIfFailed(): void
    {
        if ($this->failure !== null) {
            $failure = $this->failure;
            $attempts = $this->previousAttempts + $this->approved;
            throw new $failure(new ErrorContext($this->operation->name, 'admission',
                $attempts === 0 ? RequestState::NotSent : RequestState::PossiblySent, $this->context->connection,
                $this->context->authorizationId, retryAfter: $this->retryAfter,
                operationId: $this->context->operationId, attempts: $attempts));
        }
    }
}
