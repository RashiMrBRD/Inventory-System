<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\UploadSecurity;
use PHPUnit\Framework\TestCase;

final class UploadSecurityTest extends TestCase
{
    public function testAcceptsValidRasterPngUpload(): void
    {
        $path = $this->writeTempFile(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==') ?: '', 'png');

        $result = UploadSecurity::validateImageUpload([
            'name' => 'branding.png',
            'tmp_name' => $path,
            'size' => filesize($path),
            'error' => UPLOAD_ERR_OK,
        ], 5 * 1024 * 1024);

        self::assertTrue($result['valid'], $result['error'] ?? '');
        self::assertSame('png', $result['extension']);
        self::assertSame('image/png', $result['mime_type']);
    }

    public function testRejectsHtmlRenamedAsPng(): void
    {
        $path = $this->writeTempFile('<html><script>alert(1)</script></html>', 'png');

        $result = UploadSecurity::validateImageUpload([
            'name' => 'branding.png',
            'tmp_name' => $path,
            'size' => filesize($path),
            'error' => UPLOAD_ERR_OK,
        ], 5 * 1024 * 1024);

        self::assertFalse($result['valid']);
    }

    public function testRejectsSvgBecauseItCanContainActiveContent(): void
    {
        $path = $this->writeTempFile('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'svg');

        $result = UploadSecurity::validateImageUpload([
            'name' => 'branding.svg',
            'tmp_name' => $path,
            'size' => filesize($path),
            'error' => UPLOAD_ERR_OK,
        ], 5 * 1024 * 1024);

        self::assertFalse($result['valid']);
    }

    public function testAcceptsValidPdfDocumentUpload(): void
    {
        $path = $this->writeTempFile("%PDF-1.4\n%inventory-test\n%%EOF\n", 'pdf');

        $result = UploadSecurity::validateDocumentUpload([
            'name' => 'receipt.pdf',
            'tmp_name' => $path,
            'size' => filesize($path),
            'error' => UPLOAD_ERR_OK,
        ], 10 * 1024 * 1024);

        self::assertTrue($result['valid'], $result['error'] ?? '');
        self::assertSame('pdf', $result['extension']);
        self::assertSame('application/pdf', $result['mime_type']);
    }

    public function testRejectsHtmlRenamedAsPdfDocumentUpload(): void
    {
        $path = $this->writeTempFile('<html><script>alert(1)</script></html>', 'pdf');

        $result = UploadSecurity::validateDocumentUpload([
            'name' => 'receipt.pdf',
            'tmp_name' => $path,
            'size' => filesize($path),
            'error' => UPLOAD_ERR_OK,
        ], 10 * 1024 * 1024);

        self::assertFalse($result['valid']);
    }

    public function testRejectsExecutableDocumentUploadExtension(): void
    {
        $path = $this->writeTempFile('MZfake', 'exe');

        $result = UploadSecurity::validateDocumentUpload([
            'name' => 'receipt.exe',
            'tmp_name' => $path,
            'size' => filesize($path),
            'error' => UPLOAD_ERR_OK,
        ], 10 * 1024 * 1024);

        self::assertFalse($result['valid']);
    }

    public function testSanitizesAttachmentFilenameForStorageAndDownload(): void
    {
        self::assertSame('receipt.pdf', UploadSecurity::sanitizeFilename('../../receipt.pdf'));
        self::assertSame('receipt.pdf', UploadSecurity::sanitizeFilename('..\\receipt.pdf'));
        self::assertSame('bad_name.pdf', UploadSecurity::sanitizeFilename("bad\"\r\nname.pdf"));
        self::assertSame('attachment', UploadSecurity::sanitizeFilename('..'));
    }

    private function writeTempFile(string $contents, string $extension): string
    {
        $path = tempnam(sys_get_temp_dir(), 'upload-security-');
        $finalPath = $path . '.' . $extension;
        rename($path, $finalPath);
        file_put_contents($finalPath, $contents);
        return $finalPath;
    }
}
