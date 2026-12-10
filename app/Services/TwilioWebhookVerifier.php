<?php

namespace App\Services;

class TwilioWebhookVerifier
{
    /** @param array<string, mixed> $parameters */
    public function verify(string $url, array $parameters, string $signature, string $authToken): bool
    {
        if ($url === '' || $signature === '' || $authToken === '') {
            return false;
        }

        ksort($parameters, SORT_STRING);
        $data = $url;
        foreach ($parameters as $key => $value) {
            $data .= $key.(is_array($value) ? implode('', $value) : (string) $value);
        }

        return hash_equals(base64_encode(hash_hmac('sha1', $data, $authToken, true)), $signature);
    }
}
