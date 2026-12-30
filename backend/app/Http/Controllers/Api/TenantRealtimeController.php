<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Platform\TenantRealtimeService;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

final class TenantRealtimeController extends Controller
{
    public function show(TenantContext $context, TenantRealtimeService $service): array
    {
        $config = $service->configuration($context->tenant(), $context->membership());

        // Pusher app key is public by protocol. App secret and app ID never leave server.
        return $config ? ['enabled' => true, 'key' => $config['app_key'], 'cluster' => $config['cluster']] : ['enabled' => false];
    }

    public function authorizePrivateChannel(Request $request, TenantContext $context, TenantRealtimeService $service): array
    {
        $data = $request->validate(['socket_id' => ['required', 'string', 'regex:/^[0-9]+\\.[0-9]+$/D', 'max:100'], 'channel_name' => ['required', 'string', 'max:160']]);
        $channel = $service->channel($context->tenant(), $context->membership());
        $config = $service->configuration($context->tenant(), $context->membership());
        abort_unless($config && hash_equals($channel, $data['channel_name']), 403);

        return ['auth' => $config['app_key'].':'.hash_hmac('sha256', $data['socket_id'].':'.$channel, $config['app_secret'])];
    }
}
