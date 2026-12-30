<?php

namespace App\Platform;

use App\Models\Platform\PlatformServiceIntegration;

final class ServiceIntegrationVerifier
{
    public function __construct(private readonly ProviderConnectionProbe $probe) {}

    public function verify(PlatformServiceIntegration $integration, ?string $captchaResponse = null, ?string $captchaHost = null): bool
    {
        return ServiceIntegrationCatalogue::verifySupported($integration->service, $integration->provider)
            && $this->probe->verify($integration->provider, $integration->credentials, $captchaResponse, $captchaHost);
    }
}
