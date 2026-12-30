<?php

namespace App\Platform;

use Psr\Log\NullLogger;

class SmtpConnectionProbe
{
    /** Reject non-public IPs and pin the public destination while retaining the
     * original SMTP hostname for certificate verification (DNS rebinding guard).
     */
    public static function publicAddress(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    public function transport(array $config): VerifiedSmtpTransport
    {
        $host = $config['host'] ?? '';
        $port = (int) ($config['port'] ?? 0);
        $encryption = $config['encryption'] ?? '';
        if (! is_string($host) || ! preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])$/D', $host)
          || ! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false
          || ! (($port === 465 && $encryption === 'ssl') || ($port === 587 && $encryption === 'tls'))) {
            throw new \RuntimeException('Only public authenticated SMTP over TLS is supported.');
        }
        $addresses = gethostbynamel($host);
        if (! $addresses || array_filter($addresses, fn ($ip) => ! self::publicAddress($ip))) {
            throw new \RuntimeException('SMTP destination is not publicly routable.');
        }
        $transport = new VerifiedSmtpTransport($addresses[0], $port, $port === 465, null, new NullLogger);
        $transport->setRequireTls(true)->setAutoTls(true)->setUsername($config['username'])->setPassword($config['password']);
        $transport->getStream()->setTimeout(8)->setStreamOptions(['ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true,
        ]]);

        return $transport;
    }

    public function verify(array $config): bool
    {
        $transport = null;
        try {
            $transport = $this->transport($config);
            $transport->start();

            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            if ($transport) {
                try {
                    $transport->stop();
                } catch (\Throwable) {
                }
            }
        }
    }
}
