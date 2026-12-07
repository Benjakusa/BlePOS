<?php

namespace App\Services\Etims;

use Illuminate\Http\Client\Factory;
use Uzapoint\Digitax\Contracts\CredentialResolver;
use Uzapoint\Digitax\DigitaxClient;
use Uzapoint\Digitax\DigitaxManager;
use Uzapoint\Digitax\Support\DigitaxCredentials;

class PacedDigitaxManager extends DigitaxManager
{
    public function __construct(
        CredentialResolver $resolver,
        Factory $http,
        array $config,
        private readonly DigitaxRetryAfterState $retryAfterState,
    ) {
        parent::__construct($resolver, $http, $config);
    }

    public function withCredentials(DigitaxCredentials $credentials): DigitaxClient
    {
        return new PacedDigitaxClient($this->http, $credentials, $this->config, $this->retryAfterState);
    }
}
