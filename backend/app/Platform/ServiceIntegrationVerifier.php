<?php

namespace App\Platform;

use App\Models\Platform\PlatformServiceIntegration;
use Illuminate\Support\Facades\Http;

/** Non-generating identity/connection probes with fixed public destinations.
 * Never follows redirects or persists response bodies.
 */
final class ServiceIntegrationVerifier
{
    public function verify(PlatformServiceIntegration $integration): bool
    {
        if (! ServiceIntegrationCatalogue::verifySupported($integration->service, $integration->provider)) {
            return false;
        }
        $key = $integration->credentials['api_key'] ?? null;
        if (! is_string($key) || $key === '') {
            return false;
        }
        try {
            $http = Http::acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting();
            $response = match ($integration->provider) {
                'openai' => $http->withToken($key)->get('https://api.openai.com/v1/models'),
                'groq' => $http->withToken($key)->get('https://api.groq.com/openai/v1/models'),
                'gemini' => $http->withHeaders(['x-goog-api-key' => $key])->get('https://generativelanguage.googleapis.com/v1beta/models'),
            };
            if (! $response->successful()) {
                return false;
            }

            return is_array($response->json($integration->provider === 'gemini' ? 'models' : 'data'));
        } catch (\Throwable) {
            // Provider errors can include credentials and private account info.
            // Do not report/log exception text or raw HTTP responses.
            return false;
        }
    }
}
