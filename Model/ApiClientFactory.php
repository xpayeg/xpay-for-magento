<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model;

use XPayEG\Payment\Service\Connect\ApiClientBuilder;
use XPayEG\Payment\XPay\ApiClient;

/**
 * Builds the one XPay API client this module ever uses, from {@see Config}'s stored key. Adds
 * nothing of its own: an unset key still reaches the client's constructor, which is where the
 * "not configured" refusal already lives.
 */
class ApiClientFactory
{
    private Config $config;

    private ApiClientBuilder $apiClientBuilder;

    public function __construct(Config $config, ApiClientBuilder $apiClientBuilder)
    {
        $this->config = $config;
        $this->apiClientBuilder = $apiClientBuilder;
    }

    public function create(): ApiClient
    {
        return $this->apiClientBuilder->forKey($this->config->restrictedKey() ?? '');
    }
}
