<?php

namespace App\Platform;

use Illuminate\Support\Facades\Http;

class ProviderConnectionProbe
{
    public function __construct(private readonly SmtpConnectionProbe $smtp) {}

    public function verify(string $provider, array $config, ?string $captchaResponse = null, ?string $captchaHost = null): bool
    {
        try {
            if ($provider === 'smtp') {
                return $this->smtp->verify($config);
            }
            $http = Http::acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting();
            if (in_array($provider, ['openai', 'groq', 'gemini'], true)) {
                $key = $config['api_key'] ?? '';
                if ($key === '') {
                    return false;
                }
                $response = match ($provider) {
                    'openai' => $http->withToken($key)->get('https://api.openai.com/v1/models'),
                    'groq' => $http->withToken($key)->get('https://api.groq.com/openai/v1/models'),
                    'gemini' => $http->withHeaders(['x-goog-api-key' => $key])->get('https://generativelanguage.googleapis.com/v1beta/models'),
                };

                $models = $response->json($provider === 'gemini' ? 'models' : 'data');
                if (! $response->successful() || ! is_array($models)) {
                    return false;
                }
                if (empty($config['model'])) {
                    return true;
                }
                foreach ($models as $model) {
                    $id = $provider === 'gemini' ? ($model['name'] ?? '') : ($model['id'] ?? '');
                    if ($id === $config['model'] || ($provider === 'gemini' && $id === 'models/'.$config['model'])) {
                        return true;
                    }
                }

                return false;
            }
            if ($provider === 'twilio') {
                $sid = $config['account_sid'] ?? '';
                if (! preg_match('/^AC[a-f0-9]{32}$/iD', $sid)) {
                    return false;
                }
                $response = $http->withBasicAuth($sid, $config['auth_token'])->get('https://api.twilio.com/2010-04-01/Accounts/'.$sid.'.json');

                return $response->successful() && $response->json('sid') === $sid && $response->json('status') === 'active';
            }
            if ($provider === 'pusher') {
                $app = $config['app_id'] ?? '';
                $cluster = $config['cluster'] ?? '';
                if (! preg_match('/^[0-9]{1,20}$/D', $app) || ! preg_match('/^[a-z0-9]{2,12}$/D', $cluster) || ! preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $config['app_key'])) {
                    return false;
                }
                $path = '/apps/'.$app.'/channels';
                $params = ['auth_key' => $config['app_key'], 'auth_timestamp' => time(), 'auth_version' => '1.0'];
                ksort($params);
                $sign = implode('&', array_map(fn ($key) => $key.'='.$params[$key], array_keys($params)));
                $params['auth_signature'] = hash_hmac('sha256', "GET\n".$path."\n".$sign, $config['app_secret']);
                $response = $http->get('https://api-'.$cluster.'.pusher.com'.$path, $params);

                return $response->successful() && is_array($response->json('channels'));
            }
            if ($provider === 'meta_cloud') {
                return $this->verifyWhatsAppSender($config, $config['business_account_id'], $config['phone_number_id']);
            }
            if ($provider === 'recaptcha' && is_string($captchaResponse) && $captchaResponse !== '' && is_string($captchaHost) && $captchaHost !== '') {
                $response = $http->asForm()->post('https://www.google.com/recaptcha/api/siteverify', ['secret' => $config['secret_key'], 'response' => $captchaResponse]);

                return $response->successful() && $response->json('success') === true
                    && is_string($response->json('hostname')) && strcasecmp($response->json('hostname'), $captchaHost) === 0;
            }

            return false;
        } catch (\Throwable) {
            // Provider error payloads can contain secret material.
            return false;
        }
    }

    /** Verify the explicitly selected number belongs to this WABA; never use
     * provider-supplied next URLs or leak response/account metadata.
     */
    public function verifyWhatsAppSender(array $config, string $businessId, string $phoneId): bool
    {
        try {
            $version = $config['api_version'] ?? '';
            if (! preg_match('/^v[1-9][0-9]?\.[0-9]$/D', $version) || ! preg_match('/^[0-9]{1,30}$/D', $businessId) || ! preg_match('/^[0-9]{1,30}$/D', $phoneId)) {
                return false;
            }
            $http = Http::acceptJson()->withToken($config['access_token'])->connectTimeout(3)->timeout(8)->withoutRedirecting();
            $cursor = null;
            for ($i = 0; $i < 5; $i++) {
                $query = ['fields' => 'id', 'limit' => 100];
                if ($cursor !== null) {
                    $query['after'] = $cursor;
                }
                $result = $http->get('https://graph.facebook.com/'.$version.'/'.$businessId.'/phone_numbers', $query);
                if (! $result->successful() || ! is_array($result->json('data'))) {
                    return false;
                }
                foreach ($result->json('data') as $number) {
                    if (is_array($number) && (string) ($number['id'] ?? '') === $phoneId) {
                        return true;
                    }
                }
                $after = $result->json('paging.cursors.after');
                if (! is_string($after) || $after === $cursor || strlen($after) > 1000 || ! $result->json('paging.next')) {
                    return false;
                }
                $cursor = $after;
            }

            return false;
        } catch (\Throwable) {
            return false;
        }
    }
}
