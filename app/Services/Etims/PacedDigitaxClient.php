<?php

namespace App\Services\Etims;

use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\RateLimiter;
use Psr\Http\Message\RequestInterface;
use Uzapoint\Digitax\DigitaxClient;
use Uzapoint\Digitax\Support\DigitaxCredentials;

class PacedDigitaxClient extends DigitaxClient
{
    public function __construct(
        Factory $http,
        DigitaxCredentials $credentials,
        array $config,
        private readonly DigitaxRetryAfterState $retryAfterState,
    ) {
        parent::__construct($http, $credentials, $config);
    }

    protected function request(): PendingRequest
    {
        return parent::request()
            ->withRequestMiddleware(function (RequestInterface $request): RequestInterface {
                $this->waitForQuota();

                return $request;
            })
            ->withOptions(['on_stats' => function (TransferStats $stats): void {
                $response = $stats->getResponse();
                if ($response?->getStatusCode() === 429) {
                    $value = $response->getHeaderLine('Retry-After');
                    if ($value !== '') {
                        $this->retryAfterState->record($value);
                    }
                }
            }]);
    }

    private function waitForQuota(): void
    {
        $limit = max(1, (int) config('digitax.max_per_min', 60));
        $key = 'digitax:outbound:'.now()->format('YmdHi');

        while (! RateLimiter::attempt($key, $limit, static fn (): bool => true, 60)) {
            // Shared Laravel cache makes this ceiling apply across queue workers.
            usleep(max(1, RateLimiter::availableIn($key)) * 1_000_000);
        }
    }
}
