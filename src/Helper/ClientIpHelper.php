<?php

declare(strict_types=1);

namespace App\Helper;

/**
 * Resolves client IP addresses without trusting spoofable proxy headers by default.
 */
final class ClientIpHelper
{
    /**
     * @param array<string,mixed> $server
     * @param list<string> $trustedProxies Exact IP addresses or CIDR ranges whose forwarding headers may be trusted
     */
    public static function resolve(array $server, array $trustedProxies = []): string
    {
        $remoteAddr = self::validIpOrNull((string)($server['REMOTE_ADDR'] ?? '')) ?? '127.0.0.1';

        if (!self::isTrustedProxy($remoteAddr, $trustedProxies)) {
            return $remoteAddr;
        }

        $forwardedFor = array_reverse(explode(',', (string)($server['HTTP_X_FORWARDED_FOR'] ?? '')));
        foreach ($forwardedFor as $candidate) {
            $candidateIp = self::validIpOrNull(trim($candidate));
            if ($candidateIp === null || self::isTrustedProxy($candidateIp, $trustedProxies)) {
                continue;
            }

            return $candidateIp;
        }

        return $remoteAddr;
    }

    /** @param list<string> $trustedProxies */
    public static function isTrustedProxy(string $ip, array $trustedProxies): bool
    {
        foreach ($trustedProxies as $trustedProxy) {
            $trustedProxy = trim((string)$trustedProxy);
            if ($trustedProxy === '') {
                continue;
            }

            if (!str_contains($trustedProxy, '/') && hash_equals($trustedProxy, $ip)) {
                return true;
            }

            if (str_contains($trustedProxy, '/') && self::ipInCidr($ip, $trustedProxy)) {
                return true;
            }
        }

        return false;
    }

    private static function validIpOrNull(string $ip): ?string
    {
        $ip = trim($ip);
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$network, $prefixLength] = array_pad(explode('/', $cidr, 2), 2, null);
        if ($prefixLength === null || !ctype_digit($prefixLength)) {
            return false;
        }

        $ipPacked = @inet_pton($ip);
        $networkPacked = @inet_pton((string)$network);
        if ($ipPacked === false || $networkPacked === false || strlen($ipPacked) !== strlen($networkPacked)) {
            return false;
        }

        $bits = strlen($ipPacked) * 8;
        $prefix = (int)$prefixLength;
        if ($prefix < 0 || $prefix > $bits) {
            return false;
        }

        $wholeBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;

        if ($wholeBytes > 0 && substr($ipPacked, 0, $wholeBytes) !== substr($networkPacked, 0, $wholeBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        return (ord($ipPacked[$wholeBytes]) & $mask) === (ord($networkPacked[$wholeBytes]) & $mask);
    }
}
