<?php

namespace App\Services\Etims;

use Uzapoint\Digitax\DigitaxManager;
use Uzapoint\Digitax\Support\DigitaxCredentials;

class PacedDigitaxManager extends DigitaxManager
{
    public function __construct(
        \Uzapoint\Digitax\Contracts\CredentialResolver $resolver,
        \Illuminate\Http\Client\Factory $http,
        array $config,
        private readonly DigitaxRetryAfterState $retryAfterState,
    ) {
        parent::__construct($resolver, $http, $config);
    }

    public function withCredentials(DigitaxCredentials $credentials): \Uzapoint\Digitax\DigitaxClient
    {
        return new PacedDigitaxClient($this->http, $credentials, $this->config, $this->retryAfterState);
    }
}
