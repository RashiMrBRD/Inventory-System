<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Helper\SessionHelper;
use PHPUnit\Framework\TestCase;

final class SessionSecurityTest extends TestCase
{
    public function testIdleTimeoutIsExpiredAfterConfiguredSeconds(): void
    {
        self::assertTrue(SessionHelper::isIdleTimeoutExpired(1000, 7200, 8201));
        self::assertFalse(SessionHelper::isIdleTimeoutExpired(1000, 7200, 8200));
    }

    public function testMissingLastActivityDoesNotBypassTimeoutAccounting(): void
    {
        self::assertTrue(SessionHelper::isIdleTimeoutExpired(null, 7200, 8200));
    }

    public function testSecureRequestDetectionIncludesReverseProxyHttps(): void
    {
        $originalHttps = $_SERVER['HTTPS'] ?? null;
        $originalForwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;

        try {
            $_SERVER['HTTPS'] = 'on';
            unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
            self::assertTrue(SessionHelper::isSecureRequest());

            unset($_SERVER['HTTPS']);
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            self::assertTrue(SessionHelper::isSecureRequest(['10.0.0.2'], '10.0.0.2'));
            self::assertFalse(SessionHelper::isSecureRequest(['10.0.0.2'], '203.0.113.10'));

            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
            self::assertFalse(SessionHelper::isSecureRequest(['10.0.0.2'], '10.0.0.2'));
        } finally {
            if ($originalHttps === null) {
                unset($_SERVER['HTTPS']);
            } else {
                $_SERVER['HTTPS'] = $originalHttps;
            }

            if ($originalForwardedProto === null) {
                unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
            } else {
                $_SERVER['HTTP_X_FORWARDED_PROTO'] = $originalForwardedProto;
            }
        }
    }

    public function testSecureCookieParametersUseHttpOnlyAndSameSite(): void
    {
        $params = SessionHelper::secureCookieParameters(true);

        self::assertTrue($params['secure']);
        self::assertTrue($params['httponly']);
        self::assertSame('Lax', $params['samesite']);
        self::assertSame('/', $params['path']);
    }
}
