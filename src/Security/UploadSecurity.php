<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Strict upload validation for raster image files.
 */
final class UploadSecurity
{
    private const MIME_EXTENSIONS = [
        'image/png' => ['png'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
        'image/bmp' => ['bmp'],
        'image/x-ms-bmp' => ['bmp'],
    ];

    /**
     * @param array<string,mixed> $file
     * @return array{valid:bool,error?:string,extension?:string,mime_type?:string}
     */
    public static function validateImageUpload(array $file, int $maxBytes): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return self::invalid('Image upload failed');
        }

        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            return self::invalid('Image size exceeds the allowed limit');
        }

        $tmpName = (string)($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_file($tmpName)) {
            return self::invalid('Uploaded image is missing');
        }

        $extension = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        if ($extension === 'svg' || !in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp'], true)) {
            return self::invalid('Only PNG, JPEG, GIF, WebP, and BMP images are allowed');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tmpName);
        if (!is_string($mimeType) || !isset(self::MIME_EXTENSIONS[$mimeType])) {
            return self::invalid('Uploaded file is not a supported raster image');
        }

        if (!in_array($extension, self::MIME_EXTENSIONS[$mimeType], true)) {
            return self::invalid('Image extension does not match its contents');
        }

        if (@getimagesize($tmpName) === false) {
            return self::invalid('Uploaded file is not a valid raster image');
        }

        return [
            'valid' => true,
            'extension' => $extension === 'jpeg' ? 'jpg' : $extension,
            'mime_type' => $mimeType,
        ];
    }

    /**
     * Validate a journal/receipt document. Only PDFs and raster images are allowed.
     *
     * @param array<string,mixed> $file
     * @return array{valid:bool,error?:string,extension?:string,mime_type?:string}
     */
    public static function validateDocumentUpload(array $file, int $maxBytes): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return self::invalid('Document upload failed');
        }

        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            return self::invalid('Document size exceeds the allowed limit');
        }

        $tmpName = (string)($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_file($tmpName)) {
            return self::invalid('Uploaded document is missing');
        }

        $extension = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($extension, ['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp'], true)) {
            return self::invalid('Only PDF and raster image documents are allowed');
        }

        if ($extension !== 'pdf') {
            return self::validateImageUpload($file, $maxBytes);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tmpName);
        $prefix = (string)file_get_contents($tmpName, false, null, 0, 5);
        if ($mimeType !== 'application/pdf' || $prefix !== '%PDF-') {
            return self::invalid('Uploaded file is not a valid PDF document');
        }

        return [
            'valid' => true,
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
        ];
    }

    public static function sanitizeFilename(string $filename): string
    {
        $basename = basename(str_replace('\\', '/', $filename));
        $basename = preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/', '_', $basename) ?? '';
        $basename = trim($basename, " \t\n\r\0\x0B.");

        if ($basename === '') {
            return 'attachment';
        }

        return strlen($basename) > 120 ? substr($basename, 0, 120) : $basename;
    }

    /** @return array{valid:bool,error:string} */
    private static function invalid(string $message): array
    {
        return [
            'valid' => false,
            'error' => $message,
        ];
    }
}
