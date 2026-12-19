<?php

namespace App\Support;

if (!defined('ABSPATH')) exit;

/**
 * Connection IP used by rate limits.
 *
 * Forwarded headers are ignored unless the connecting server is listed in
 * WP_CLINIKO_TRUSTED_PROXIES (wp-config.php; comma-separated IPs or CIDRs).
 * Without it, a site behind a CDN that does not restore REMOTE_ADDR sees every
 * visitor as the same client.
 */
final class ClientIp
{
    public static function get(): string
    {
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if (!filter_var($remote, FILTER_VALIDATE_IP)) return 'unknown';

        $trusted = self::trustedProxies();
        if ($trusted === [] || !self::matches($remote, $trusted)) return $remote;

        // Each proxy appends the address it saw, so only entries to the right
        // of the first untrusted address can be relied on.
        $forwarded = array_reverse(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
        foreach ($forwarded as $candidate) {
            $candidate = trim($candidate);
            if (!filter_var($candidate, FILTER_VALIDATE_IP)) break;
            if (!self::matches($candidate, $trusted)) return $candidate;
        }
        return $remote;
    }

    /**
     * Rate-limit identity. One IPv6 connection usually controls a whole /64,
     * so IPv6 addresses are limited per /64 network instead of per address.
     */
    public static function rateLimitKey(): string
    {
        $ip = self::get();
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? inet_pton($ip) : false;
        return $packed === false ? $ip : inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /** @return list<string> */
    private static function trustedProxies(): array
    {
        $configured = defined('WP_CLINIKO_TRUSTED_PROXIES') ? constant('WP_CLINIKO_TRUSTED_PROXIES') : [];
        if (is_string($configured)) $configured = explode(',', $configured);
        return array_values(array_filter(array_map(
            static fn($range): string => trim((string) $range),
            is_array($configured) ? $configured : []
        )));
    }

    /** @param list<string> $ranges */
    private static function matches(string $ip, array $ranges): bool
    {
        $address = inet_pton($ip);
        foreach ($ranges as $range) {
            [$network, $prefix] = array_pad(explode('/', $range, 2), 2, null);
            if (!filter_var($network, FILTER_VALIDATE_IP) || ($prefix !== null && !ctype_digit($prefix))) continue;
            $base = inet_pton($network);
            if (strlen($base) !== strlen($address)) continue;
            $bits = $prefix === null ? strlen($base) * 8 : (int) $prefix;
            if ($bits > strlen($base) * 8) continue;
            $bytes = intdiv($bits, 8);
            if (substr($address, 0, $bytes) !== substr($base, 0, $bytes)) continue;
            $rest = $bits % 8;
            if ($rest === 0) return true;
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($address[$bytes]) & $mask) === (ord($base[$bytes]) & $mask)) return true;
        }
        return false;
    }
}
