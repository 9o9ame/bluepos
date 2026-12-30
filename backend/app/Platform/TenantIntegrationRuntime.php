<?php

namespace App\Platform;

use App\Exceptions\ApiException;
use App\Security\AuditLogger;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Email;

/** Server-only operation adapters, not a generic unrestricted sending API.
 * Feature controllers must separately authorize the business record/content
 * and recipient, then call these with explicit user intent. No operation here
 * derives ERP data or bypasses permissions.
 */
final class TenantIntegrationRuntime
{
    public function __construct(private readonly ServiceIntegrationAccess $access, private readonly IntegrationUsageBudget $budget,
        private readonly SmtpConnectionProbe $smtp, private readonly ProviderConnectionProbe $probe, private readonly AuditLogger $audit) {}

    public function mail(string $recipient, string $subject, string $body): void
    {
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $subject) || strlen($subject) > 200 || strlen($body) > 50000) {
            $this->invalid();
        }
        $config = $this->access->resolve('email')->credentials;
        $this->execute('email', function () use ($config, $recipient, $subject, $body) {
            $transport = $this->smtp->transport($config);
            try {
                $transport->send((new Email)->from($config['from_address'])->to($recipient)->subject($subject)->text($body));
            } finally {
                $transport->stop();
            }
        });
    }

    public function sms(string $recipient, string $body): void
    {
        if (! preg_match('/^\+[1-9][0-9]{7,14}$/D', $recipient) || strlen($body) > 1000 || trim($body) === '') {
            $this->invalid();
        }
        $config = $this->access->resolve('sms')->credentials;
        $this->execute('sms', function () use ($config, $recipient, $body) {
            $sid = $config['account_sid'];
            $response = Http::asForm()->acceptJson()->withBasicAuth($sid, $config['auth_token'])->withoutRedirecting()->connectTimeout(3)->timeout(15)
                ->post('https://api.twilio.com/2010-04-01/Accounts/'.$sid.'/Messages.json', ['From' => $config['from_number'], 'To' => $recipient, 'Body' => $body]);
            if (! $response->successful() || ! is_string($response->json('sid'))) {
                throw new \RuntimeException;
            }
        });
    }

    public function whatsappTemplate(string $recipient, string $template, string $language, array $textParameters = []): void
    {
        if (! preg_match('/^\+[1-9][0-9]{7,14}$/D', $recipient) || ! preg_match('/^[a-z0-9_]{1,128}$/D', $template)
            || ! preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $language) || count($textParameters) > 20) {
            $this->invalid();
        }
        foreach ($textParameters as $value) {
            if (! is_string($value) || strlen($value) > 500) {
                $this->invalid();
            }
        }
        $config = $this->access->resolveWhatsapp();
        $this->execute('whatsapp', function () use ($config, $recipient, $template, $language, $textParameters) {
            $definition = ['name' => $template, 'language' => ['code' => $language]];
            if ($textParameters !== []) {
                $definition['components'] = [['type' => 'body', 'parameters' => array_map(fn ($text) => ['type' => 'text', 'text' => $text], array_values($textParameters))]];
            }
            $response = Http::withToken($config['access_token'])->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(15)
                ->post('https://graph.facebook.com/'.$config['api_version'].'/'.$config['phone_number_id'].'/messages',
                    ['messaging_product' => 'whatsapp', 'to' => ltrim($recipient, '+'), 'type' => 'template', 'template' => $definition]);
            if (! $response->successful() || ! is_string($response->json('messages.0.id'))) {
                throw new \RuntimeException;
            }
        });
    }

    public function aiText(string $prompt): string
    {
        if (trim($prompt) === '' || strlen($prompt) > 12000) {
            $this->invalid();
        }
        $integration = $this->access->resolve('ai');
        $config = $integration->credentials;
        $model = $config['model'] ?? null;
        if (! is_string($model) || ! preg_match('/^[A-Za-z0-9_.:\/-]{1,200}$/D', $model)) {
            throw new ApiException('SERVICE_MODEL_REQUIRED', 'Configure and verify an explicit AI model first.', 422);
        }

        return $this->execute('ai', function () use ($integration, $config, $model, $prompt) {
            $http = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(25);
            if ($integration->provider === 'gemini') {
                $model = str_starts_with($model, 'models/') ? substr($model, 7) : $model;
                if (! preg_match('/^[A-Za-z0-9_.:-]+$/D', $model)) {
                    throw new \RuntimeException;
                }
                $response = $http->withHeaders(['x-goog-api-key' => $config['api_key']])
                    ->post('https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent',
                        ['contents' => [['parts' => [['text' => $prompt]]]], 'generationConfig' => ['maxOutputTokens' => 1000]]);
                $output = $response->json('candidates.0.content.parts.0.text');
            } else {
                $url = match ($integration->provider) {
                    'openai' => 'https://api.openai.com/v1/chat/completions','groq' => 'https://api.groq.com/openai/v1/chat/completions'
                };
                $response = $http->withToken($config['api_key'])->post($url, ['model' => $model, 'messages' => [['role' => 'user', 'content' => $prompt]], 'max_completion_tokens' => 1000]);
                $output = $response->json('choices.0.message.content');
            }
            if (! $response->successful() || ! is_string($output) || trim($output) === '') {
                throw new \RuntimeException;
            }

            return $output;
        });
    }

    public function captcha(string $response, string $host): bool
    {
        if (trim($response) === '' || strlen($response) > 5000 || ! preg_match('/^[A-Za-z0-9.-]{1,253}$/D', $host)) {
            $this->invalid();
        }
        $config = $this->access->resolve('captcha')->credentials;

        return $this->execute('captcha', fn () => $this->probe->verify('recaptcha', $config, $response, $host));
    }

    private function execute(string $service, callable $operation): mixed
    {
        $this->budget->reserve($service);
        try {
            $value = $operation();
        } catch (\Throwable) {
            $this->audit->record('TENANT_SERVICE_OPERATION', ['service' => $service, 'success' => false]);
            throw new ApiException('SERVICE_PROVIDER_FAILED', 'Provider could not complete the requested operation.', 502);
        }
        $this->audit->record('TENANT_SERVICE_OPERATION', ['service' => $service, 'success' => $value !== false]);

        return $value;
    }

    private function invalid(): never
    {
        throw new ApiException('SERVICE_INPUT_INVALID','The service request was invalid.',422);
    }
}
