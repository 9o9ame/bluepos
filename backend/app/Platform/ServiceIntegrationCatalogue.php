<?php

namespace App\Platform;

/** Platform-managed, fixed provider definitions. No arbitrary endpoint URLs. */
final class ServiceIntegrationCatalogue
{
    public static function definitions(): array
    {
        return [
            'ai' => ['name' => 'AI Integration', 'feature' => 'service_ai', 'providers' => [
                'openai' => ['label' => 'OpenAI', 'fields' => ['api_key', 'model'], 'optional_fields' => ['model']],
                'groq' => ['label' => 'Groq', 'fields' => ['api_key', 'model'], 'optional_fields' => ['model']],
                'gemini' => ['label' => 'Google Gemini', 'fields' => ['api_key', 'model'], 'optional_fields' => ['model']],
            ]],
            'email' => ['name' => 'Email / SMTP', 'feature' => 'service_email', 'providers' => [
                'smtp' => ['label' => 'SMTP', 'fields' => ['host', 'port', 'encryption', 'username', 'password', 'from_address', 'from_name']],
            ]],
            'sms' => ['name' => 'SMS', 'feature' => 'service_sms', 'providers' => [
                'twilio' => ['label' => 'Twilio', 'fields' => ['account_sid', 'auth_token', 'from_number']],
            ]],
            'realtime' => ['name' => 'Realtime', 'feature' => 'service_realtime', 'providers' => [
                'pusher' => ['label' => 'Pusher', 'fields' => ['app_id', 'app_key', 'app_secret', 'cluster']],
            ]],
            'whatsapp' => ['name' => 'WhatsApp Business', 'feature' => 'service_whatsapp', 'providers' => [
                'meta_cloud' => ['label' => 'Meta Cloud API', 'fields' => ['access_token', 'api_version', 'phone_number_id', 'business_account_id']],
            ]],
            'captcha' => ['name' => 'Google reCAPTCHA', 'feature' => 'service_captcha', 'providers' => [
                'recaptcha' => ['label' => 'Google reCAPTCHA', 'fields' => ['site_key', 'secret_key']],
            ]],
        ];
    }

    public static function featureKeys(): array
    {
        return [...array_column(self::definitions(), 'feature'), 'attendance_machine'];
    }

    public static function verifySupported(string $service, string $provider): bool
    {
        return isset(self::definitions()[$service]['providers'][$provider]);
    }

    public static function secretField(string $field): bool
    {
        return in_array($field, ['api_key', 'password', 'auth_token', 'app_secret', 'access_token', 'secret_key'], true);
    }
}
