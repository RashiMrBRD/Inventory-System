<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Validation helpers for administrator-supplied custom font metadata and files.
 */
final class FontSecurity
{
    private const MAX_NAME_LENGTH = 100;
    private const ALLOWED_CATEGORIES = ['sans-serif', 'serif', 'monospace', 'display', 'handwriting'];
    private const ALLOWED_WEIGHTS = ['100', '200', '300', '400', '500', '600', '700', '800', '900', 'normal', 'bold'];
    private const ALLOWED_STYLES = ['normal', 'italic', 'oblique'];

    /**
     * @return array{valid:bool,error?:string,font_name?:string,font_family?:string,font_category?:string,font_weight?:string,font_style?:string}
     */
    public static function validateMetadata(
        string $fontName,
        string $fontFamily,
        string $fontCategory = 'sans-serif',
        string $fontWeight = '400',
        string $fontStyle = 'normal'
    ): array {
        $fontName = trim($fontName);
        $fontFamily = trim($fontFamily);
        $fontCategory = strtolower(trim($fontCategory));
        $fontWeight = strtolower(trim($fontWeight));
        $fontStyle = strtolower(trim($fontStyle));

        if ($fontName === '' || strlen($fontName) > self::MAX_NAME_LENGTH || preg_match('/[\x00-\x1F\x7F<>]/', $fontName)) {
            return self::invalid('Invalid font display name');
        }

        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 _-]{0,63}$/', $fontFamily)) {
            return self::invalid('Font family may contain only letters, numbers, spaces, hyphens, and underscores');
        }

        if (!in_array($fontCategory, self::ALLOWED_CATEGORIES, true)) {
            return self::invalid('Invalid font category');
        }

        if (!in_array($fontWeight, self::ALLOWED_WEIGHTS, true)) {
            return self::invalid('Invalid font weight');
        }

        if (!in_array($fontStyle, self::ALLOWED_STYLES, true)) {
            return self::invalid('Invalid font style');
        }

        return [
            'valid' => true,
            'font_name' => $fontName,
            'font_family' => $fontFamily,
            'font_category' => $fontCategory,
            'font_weight' => $fontWeight,
            'font_style' => $fontStyle,
        ];
    }

    /**
     * Validate leading font magic bytes. This is not a full font parser, but it
     * prevents obvious active-content uploads renamed with a font extension.
     */
    public static function validateFontFileContents(string $path, string $extension): bool
    {
        if (!is_file($path) || filesize($path) < 8) {
            return false;
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        $header = fread($handle, 8);
        fclose($handle);

        if ($header === false || strlen($header) < 4) {
            return false;
        }

        $extension = strtolower($extension);
        $magicValid = match ($extension) {
            'woff' => substr($header, 0, 4) === 'wOFF',
            'woff2' => substr($header, 0, 4) === 'wOF2',
            'ttf' => substr($header, 0, 4) === "\x00\x01\x00\x00",
            'otf' => substr($header, 0, 4) === 'OTTO',
            default => false,
        };

        if (!$magicValid) {
            return false;
        }

        return stripos($header, '<') === false;
    }

    /** @return array{valid:false,error:string} */
    private static function invalid(string $message): array
    {
        return ['valid' => false, 'error' => $message];
    }
}
