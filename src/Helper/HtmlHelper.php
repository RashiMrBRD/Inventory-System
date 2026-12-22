<?php

declare(strict_types=1);

namespace App\Helper;

final class HtmlHelper
{
    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Encode one JavaScript argument for use inside a double-quoted HTML event
     * attribute, for example onclick="fn(<?= ... ?>)". Prefer event delegation
     * for new code; this protects legacy markup during migration.
     */
    public static function jsArgument(mixed $value): string
    {
        $json = json_encode((string)($value ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
        return self::escape($json);
    }
}
