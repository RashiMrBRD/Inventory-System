<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Helper\CorsHelper;
use PHPUnit\Framework\TestCase;

final class CorsHelperTest extends TestCase
{
    public function testAllowedOriginIsEchoedExactlyWithCredentials(): void
    {
        $headers = CorsHelper::headersForOrigin(
            'https://demo.rashlink.eu.org',
            ['https://demo.rashlink.eu.org', 'https://live.rashlink.eu.org'],
            true
        );

        self::assertSame('https://demo.rashlink.eu.org', $headers['Access-Control-Allow-Origin']);
        self::assertSame('true', $headers['Access-Control-Allow-Credentials']);
        self::assertSame('Origin', $headers['Vary']);
        self::assertNotContains('*', $headers);
    }

    public function testPreflightHeadersAreOnlyEmittedForAllowedOrigins(): void
    {
        $headers = CorsHelper::preflightHeaders(
            'https://demo.rashlink.eu.org',
            ['https://demo.rashlink.eu.org'],
            ['GET', 'POST', 'OPTIONS'],
            ['Content-Type', 'X-CSRF-Token'],
            true
        );

        self::assertSame('https://demo.rashlink.eu.org', $headers['Access-Control-Allow-Origin']);
        self::assertSame('GET, POST, OPTIONS', $headers['Access-Control-Allow-Methods']);
        self::assertSame('Content-Type, X-CSRF-Token', $headers['Access-Control-Allow-Headers']);
        self::assertSame('86400', $headers['Access-Control-Max-Age']);

        self::assertSame([], CorsHelper::preflightHeaders(
            'https://evil.example',
            ['https://demo.rashlink.eu.org'],
            ['GET'],
            ['Content-Type'],
            true
        ));
    }

    public function testDisallowedOriginReceivesNoCorsHeaders(): void
    {
        self::assertSame([], CorsHelper::headersForOrigin(
            'https://evil.example',
            ['https://demo.rashlink.eu.org'],
            true
        ));
    }

    public function testMissingOriginReceivesNoCorsHeaders(): void
    {
        self::assertSame([], CorsHelper::headersForOrigin(
            null,
            ['https://demo.rashlink.eu.org'],
            true
        ));
    }

    public function testWildcardConfigurationIsNotTrusted(): void
    {
        self::assertSame([], CorsHelper::headersForOrigin(
            'https://evil.example',
            ['*'],
            true
        ));
    }

    public function testOriginMatchingDoesNotAllowPrefixOrSuffixBypasses(): void
    {
        $allowed = ['https://demo.rashlink.eu.org'];

        foreach ([
            'https://demo.rashlink.eu.org.evil.example',
            'https://evil-demo.rashlink.eu.org',
            'http://demo.rashlink.eu.org',
            'https://demo.rashlink.eu.org:444',
        ] as $origin) {
            self::assertSame([], CorsHelper::headersForOrigin($origin, $allowed, true), $origin);
        }
    }
}
