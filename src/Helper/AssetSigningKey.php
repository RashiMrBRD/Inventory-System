<?php

declare(strict_types=1);

namespace App\Helper;

use RuntimeException;

final class AssetSigningKey
{
    private const MINIMUM_LENGTH = 32;
    private const FORBIDDEN_LEGACY_VALUE = 'change-me-dev-key';

    public static function resolve(?string $configured = null, ?string $environment = null): string
    {
        $key = self::firstNonEmpty($configured) ?? self::firstNonEmpty($environment);

        if ($key === null || $key === self::FORBIDDEN_LEGACY_VALUE || strlen($key) < self::MINIMUM_LENGTH) {
            throw new RuntimeException('ASSET_SIGNING_KEY must be configured with at least 32 characters; no fallback key is supported');
        }

        return $key;
    }

    private static function firstNonEmpty(?string $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        return $value === '' ? null : $value;
    }
}
