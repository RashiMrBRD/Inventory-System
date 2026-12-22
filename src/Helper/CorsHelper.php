<?php

declare(strict_types=1);

namespace App\Helper;

/**
 * Exact-match CORS origin policy helpers.
 */
final class CorsHelper
{
    /**
     * @param list<string> $allowedOrigins
     * @return array<string,string>
     */
    public static function headersForOrigin(?string $origin, array $allowedOrigins, bool $allowCredentials = false): array
    {
        if (!self::isAllowedOrigin($origin, $allowedOrigins)) {
            return [];
        }

        $headers = [
            'Access-Control-Allow-Origin' => (string)$origin,
            'Vary' => 'Origin',
        ];

        if ($allowCredentials) {
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }

        return $headers;
    }

    /**
     * @param list<string> $allowedOrigins
     * @param list<string> $allowedMethods
     * @param list<string> $allowedHeaders
     * @return array<string,string>
     */
    public static function preflightHeaders(
        ?string $origin,
        array $allowedOrigins,
        array $allowedMethods,
        array $allowedHeaders,
        bool $allowCredentials = false
    ): array {
        $headers = self::headersForOrigin($origin, $allowedOrigins, $allowCredentials);
        if ($headers === []) {
            return [];
        }

        $headers['Access-Control-Allow-Methods'] = implode(', ', $allowedMethods);
        $headers['Access-Control-Allow-Headers'] = implode(', ', $allowedHeaders);
        $headers['Access-Control-Max-Age'] = '86400';

        return $headers;
    }

    /**
     * Emit exact-origin CORS headers and terminate unauthorized preflight requests.
     *
     * @param array{allowed_origins?:list<string>,allowed_methods?:list<string>,allowed_headers?:list<string>} $config
     */
    public static function handleRequest(array $config, bool $allowCredentials = true): void
    {
        $allowedOrigins = $config['allowed_origins'] ?? [];
        $allowedMethods = $config['allowed_methods'] ?? ['GET', 'POST', 'OPTIONS'];
        $allowedHeaders = $config['allowed_headers'] ?? ['Content-Type', 'Authorization', 'X-Requested-With', 'X-CSRF-Token'];
        $origin = isset($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : null;

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            $headers = self::preflightHeaders($origin, $allowedOrigins, $allowedMethods, $allowedHeaders, $allowCredentials);
            if ($headers === []) {
                http_response_code(403);
            } else {
                foreach ($headers as $name => $value) {
                    header($name . ': ' . $value);
                }
                http_response_code(204);
            }
            exit;
        }

        foreach (self::headersForOrigin($origin, $allowedOrigins, $allowCredentials) as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    /** @param list<string> $allowedOrigins */
    public static function isAllowedOrigin(?string $origin, array $allowedOrigins): bool
    {
        if (!is_string($origin) || trim($origin) === '') {
            return false;
        }

        $origin = trim($origin);
        foreach ($allowedOrigins as $allowedOrigin) {
            if (!is_string($allowedOrigin)) {
                continue;
            }

            $allowedOrigin = trim($allowedOrigin);
            if ($allowedOrigin === '' || $allowedOrigin === '*') {
                continue;
            }

            if (hash_equals($allowedOrigin, $origin)) {
                return true;
            }
        }

        return false;
    }
}
