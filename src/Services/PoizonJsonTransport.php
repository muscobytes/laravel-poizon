<?php

namespace Muscobytes\Poizon\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Sleep;
use Muscobytes\Poizon\Contracts\CatalogRequestAdmission;
use Muscobytes\Poizon\Data\ErrorContext;
use Muscobytes\Poizon\Data\TransportResult;
use Muscobytes\Poizon\Enums\Operation;
use Muscobytes\Poizon\Enums\RequestState;
use Muscobytes\Poizon\Exceptions\PoizonException;
use Muscobytes\Poizon\Exceptions\TransportException;
use Muscobytes\Poizon\Exceptions\UnexpectedIntegrationException;
use Muscobytes\Poizon\Internal\Backoff;
use Muscobytes\Poizon\Internal\CatalogAdmission;
use Muscobytes\Poizon\Internal\Diagnostics;
use Muscobytes\Poizon\Internal\RetryPolicy;

class PoizonJsonTransport
{
    public function __construct(private Factory $http, private Diagnostics $diagnostics) {}

    public function post(string $url, #[\SensitiveParameter] callable $payloadFactory, bool $retryRead = false, int $timeout = 15,
        #[\SensitiveParameter] array $headers = [], ErrorContext $context = new ErrorContext): TransportResult
    {
        $policy = RetryPolicy::configured();
        $attempts = $policy->attempts($retryRead);
        $timeout = min(15, max(1, $timeout));
        $operation = match ($context->operation) {
            Operation::SkuList->name => Operation::SkuList,
            Operation::SpuList->name => Operation::SpuList,
            Operation::SkuPrices->name => Operation::SkuPrices,
            default => null,
        };
        $catalogAdmission = null;
        $completedAttempts = 0;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $payload = $payloadFactory();
            } catch (\Throwable $exception) {
                $failureContext = new ErrorContext($context->operation, 'signing', $completedAttempts === 0 ? RequestState::NotSent : RequestState::PossiblySent,
                    $context->connection, $context->authorizationId, operationId: $context->operationId, attempts: $completedAttempts);
                throw $exception instanceof PoizonException ? $exception->withContext($failureContext) : new UnexpectedIntegrationException($failureContext);
            }
            try {
                $request = $this->http->asJson()->acceptJson()->withHeaders($headers)->connectTimeout(min(10, $timeout))->timeout($timeout)->withoutRedirecting();
            } catch (\Throwable) {
                throw new UnexpectedIntegrationException(new ErrorContext($context->operation, 'http',
                    $completedAttempts === 0 ? RequestState::NotSent : RequestState::PossiblySent, $context->connection,
                    $context->authorizationId, operationId: $context->operationId, attempts: $completedAttempts));
            }
            try {
                (new Backoff)->check($context->operation);
            } catch (PoizonException $exception) {
                throw $exception->withContext(new ErrorContext($context->operation, 'http',
                    $completedAttempts === 0 ? RequestState::NotSent : RequestState::PossiblySent, $context->connection,
                    $context->authorizationId, retryAfter: $exception->context->retryAfter,
                    operationId: $context->operationId, attempts: $completedAttempts));
            }
            if ($attempt === 1 && $operation !== null) {
                $catalogAdmission = $this->catalogAdmission($context);
            }
            $admission = $operation !== null && $catalogAdmission !== null
                ? new CatalogAdmission($catalogAdmission, $operation, $context, $completedAttempts)
                : null;
            try {
                $admission?->install($request);
                $response = $request->post($url, $payload);
            } catch (\Throwable $exception) {
                $admission?->throwIfFailed();
                $completedAttempts = $admission?->completedAttempts() ?? $completedAttempts + 1;
                $httpContext = new ErrorContext($context->operation, 'http', RequestState::PossiblySent, $context->connection,
                    $context->authorizationId, operationId: $context->operationId, attempts: $completedAttempts);
                if (! $exception instanceof ConnectionException) {
                    throw new UnexpectedIntegrationException($httpContext);
                }
                if ($attempt === $attempts) {
                    throw new TransportException($httpContext);
                }
                $delay = $policy->delay($attempt);
                $this->diagnostics->retry($httpContext, $completedAttempts, $delay);
                Sleep::for($delay)->milliseconds();

                continue;
            }
            $admission?->throwIfFailed();

            return new TransportResult($response, $admission?->completedAttempts() ?? $completedAttempts + 1);
        }
    }

    private function catalogAdmission(ErrorContext $context): ?CatalogRequestAdmission
    {
        try {
            return app()->bound(CatalogRequestAdmission::class) ? app(CatalogRequestAdmission::class) : null;
        } catch (\Throwable) {
            throw new UnexpectedIntegrationException(new ErrorContext($context->operation, 'admission',
                connection: $context->connection, authorizationId: $context->authorizationId, operationId: $context->operationId));
        }
    }
}
