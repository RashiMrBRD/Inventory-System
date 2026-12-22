<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Helper\AssetSigningKey;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AssetSigningKeyTest extends TestCase
{
    public function testRejectsMissingKeyInsteadOfUsingPredictableFallback(): void
    {
        $this->expectException(RuntimeException::class);
        AssetSigningKey::resolve(null, null);
    }

    public function testRejectsLegacyDevelopmentFallbackValue(): void
    {
        $this->expectException(RuntimeException::class);
        AssetSigningKey::resolve(null, 'change-me-dev-key');
    }

    public function testRejectsShortKeys(): void
    {
        $this->expectException(RuntimeException::class);
        AssetSigningKey::resolve(null, 'too-short');
    }

    public function testAcceptsConfiguredHighEntropyKey(): void
    {
        $key = str_repeat('a', 64);
        self::assertSame($key, AssetSigningKey::resolve(null, $key));
    }

    public function testConfiguredValueTakesPrecedenceOverEnvironmentValue(): void
    {
        self::assertSame(str_repeat('c', 64), AssetSigningKey::resolve(str_repeat('c', 64), str_repeat('d', 64)));
    }
}
