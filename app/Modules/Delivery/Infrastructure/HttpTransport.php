<?php

namespace App\Modules\Delivery\Infrastructure;

use App\Modules\Delivery\Domain\GatewayTransport;
use App\Modules\Delivery\Domain\JsonTransport;
use App\Modules\Delivery\Domain\Outcome;

final class HttpTransport implements GatewayTransport, JsonTransport
{
    public static function host(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            return null;
        }
        if (preg_match('/[\\\\\x00-\x20\x7f]/', $url)) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');

        return strlen($host) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host) ? $host : null;
    }

    public static function publicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false && (int) explode('.', $ip)[0] < 224;
    }

    public function post(string $url, array $body, string $deliveryId, bool $telegram = false): Outcome
    {
        return $this->request($url, $body, $deliveryId, $telegram);
    }

    public function postGateway(string $url, string $token, array $body, string $deliveryId): Outcome
    {
        if (! preg_match('/^[A-Za-z0-9._~+\/=:-]{16,256}$/D', $token)) {
            return new Outcome('permanent_failure', 'invalid_gateway_token');
        }

        return $this->request($url, $body, $deliveryId, false, $token);
    }

    private function request(string $url, array $body, string $deliveryId, bool $telegram, ?string $token = null): Outcome
    {
        $host = self::host($url);
        if ($host === null || ! function_exists('curl_init')) {
            return new Outcome('permanent_failure', 'invalid_https_destination');
        }
        // Resolve once and pin the validated public IPv4 to the actual TLS connection.
        $ips = @gethostbynamel($host);
        if (! is_array($ips) || $ips === []) {
            return new Outcome('retryable_failure', 'dns_unavailable');
        }
        foreach ($ips as $ip) {
            if (! self::publicIp($ip)) {
                return new Outcome('permanent_failure', 'blocked_address');
            }
        }
        $response = '';
        $retryAfter = 0;
        $curl = curl_init($url);
        $headers = ['Content-Type: application/json', 'Accept: application/json', 'Idempotency-Key: '.$deliveryId];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer '.$token;
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RESOLVE => [$host.':443:'.$ips[0]],
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > 65536) {
                    return 0;
                }
                $response .= $chunk;

                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => function ($handle, string $header) use (&$retryAfter): int {
                if (preg_match('/^Retry-After:\s*(\d{1,8})\s*$/i', trim($header), $match)) {
                    $retryAfter = (int) $match[1];
                }

                return strlen($header);
            },
        ]);
        $ok = curl_exec($curl);
        $errno = curl_errno($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($ok === false) {
            if (in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true)) {
                return new Outcome('retryable_failure', 'connection_unavailable');
            }
            if ($errno === CURLE_SSL_CACERT) {
                return new Outcome('permanent_failure', 'tls_verification_failed');
            }

            return new Outcome('unknown', 'transport_uncertain');
        }
        $decoded = ($telegram || $token !== null) ? json_decode($response, true) : null;
        if ($status === 429) {
            $delay = $telegram ? (int) ($decoded['parameters']['retry_after'] ?? 0) : 0;

            return new Outcome('retryable_failure', 'rate_limited', retryAfter: max($retryAfter, $delay));
        }
        if ($status >= 200 && $status < 300) {
            if ($telegram && (! is_array($decoded) || ($decoded['ok'] ?? false) !== true)) {
                return new Outcome('unknown', 'telegram_unconfirmed');
            }

            if ($token !== null) {
                if (! is_array($decoded) || ($decoded['accepted'] ?? null) !== true || ! is_string($decoded['id'] ?? null) || ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $decoded['id'])) {
                    return new Outcome('unknown', 'gateway_unconfirmed');
                }

                return new Outcome('accepted', providerId: $decoded['id']);
            }

            return new Outcome('accepted', providerId: $telegram && isset($decoded['result']['message_id']) ? (string) $decoded['result']['message_id'] : null);
        }
        if ($status >= 400 && $status < 500 && ! in_array($status, [408, 409], true)) {
            return new Outcome('permanent_failure', 'http_'.$status);
        }

        return new Outcome('unknown', 'http_'.$status);
    }
}
