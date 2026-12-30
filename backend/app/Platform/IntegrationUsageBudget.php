<?php

namespace App\Platform;

use App\Exceptions\ApiException;
use App\Security\TenantEntitlementService;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/** Paid provider operations use existing shared cache counters, not new tables.
 * Count attempts including provider errors, and serialize quota reservation.
 */
final class IntegrationUsageBudget
{
    public function __construct(private readonly TenantContext $context, private readonly TenantEntitlementService $entitlements) {}

    public const DEFAULTS = ['ai' => 100, 'email' => 100, 'sms' => 30, 'whatsapp' => 30, 'captcha' => 1000];

    public static function limitKey(string $service): string
    {
        return 'service_'.$service.'_daily';
    }

    public static function tenantKey(int $tenantId, string $service): string
    {
        return 'bluepos:integration:'.$tenantId.':'.$service.':'.now('UTC')->toDateString();
    }

    public static function usage(int $tenantId, string $service): int
    {
        return RateLimiter::attempts(self::tenantKey($tenantId, $service));
    }

    public function reserve(string $service): void
    {
        if (! isset(self::DEFAULTS[$service])) {
            throw new ApiException('SERVICE_LIMIT_INVALID', 'No usage policy exists for this service.', 403);
        }
        $tenant = $this->context->tenant();
        $tenantKey = self::tenantKey($tenant->id, $service);
        $userKey = $tenantKey.':member:'.$this->context->membershipId();
        $limit = $this->entitlements->limit($tenant, self::limitKey($service));
        // A null/missing limit still receives a safe default rather than uncontrolled paid usage.
        $limit = $limit ?? self::DEFAULTS[$service];
        $userLimit = $service === 'captcha' ? 500 : 50;
        $ttl = (int) max(1, now('UTC')->diffInSeconds(now('UTC')->addDay()->startOfDay()));
        Cache::lock($tenantKey.':lock', 10)->block(2, function () use ($tenantKey, $userKey, $limit, $userLimit, $ttl) {
            if ($limit <= 0 || RateLimiter::tooManyAttempts($tenantKey, $limit) || RateLimiter::tooManyAttempts($userKey, $userLimit)) {
                throw new ApiException('SERVICE_LIMIT_REACHED', 'Daily service usage allowance reached.', 429);
            }
            RateLimiter::hit($tenantKey, $ttl);
            RateLimiter::hit($userKey,$ttl);
        });
    }
}
