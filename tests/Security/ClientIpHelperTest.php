<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Helper\ClientIpHelper;
use PHPUnit\Framework\TestCase;

final class ClientIpHelperTest extends TestCase
{
    public function testIgnoresSpoofableHeadersWhenRemoteAddressIsNotTrusted(): void
    {
        $ip = ClientIpHelper::resolve([
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_CLIENT_IP' => '198.51.100.99',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.1, 203.0.113.10',
        ], []);

        self::assertSame('203.0.113.10', $ip);
    }

    public function testUsesFirstValidForwardedAddressOnlyBehindTrustedExactProxy(): void
    {
        $ip = ClientIpHelper::resolve([
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.25, 10.0.0.2',
        ], ['10.0.0.2']);

        self::assertSame('198.51.100.25', $ip);
    }

    public function testIgnoresClientSuppliedPrefixInForwardedForChain(): void
    {
        $ip = ClientIpHelper::resolve([
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.99, 203.0.113.20, 10.0.0.2',
        ], ['10.0.0.2']);

        self::assertSame('203.0.113.20', $ip);
    }

    public function testSupportsTrustedIpv4CidrProxy(): void
    {
        $ip = ClientIpHelper::resolve([
            'REMOTE_ADDR' => '172.18.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.55, 172.18.0.1',
        ], ['172.18.0.0/16']);

        self::assertSame('203.0.113.55', $ip);
    }

    public function testFallsBackToRemoteAddressWhenForwardedAddressIsInvalid(): void
    {
        $ip = ClientIpHelper::resolve([
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_X_FORWARDED_FOR' => 'not-an-ip',
        ], ['10.0.0.2']);

        self::assertSame('10.0.0.2', $ip);
    }
}
