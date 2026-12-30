<?php

namespace App\Platform;

use Pusher\Pusher;

class PusherPublisher
{
    public function publish(array $config, string $channel, string $event, array $data): void
    {
        $client = new Pusher($config['app_key'], $config['app_secret'], $config['app_id'], [
            'cluster' => $config['cluster'], 'useTLS' => true, 'timeout' => 5,
        ]);
        $client->trigger($channel, $event, $data);
    }
}
