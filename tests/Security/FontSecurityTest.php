<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\FontSecurity;
use PHPUnit\Framework\TestCase;

final class FontSecurityTest extends TestCase
{
    public function testAcceptsSafeFontMetadata(): void
    {
        $result = FontSecurity::validateMetadata('Brand Font', 'Brand Font', 'sans-serif', '400', 'normal');

        self::assertTrue($result['valid'], $result['error'] ?? '');
        self::assertSame('Brand Font', $result['font_family']);
    }

    public function testRejectsCssInjectionInFontMetadata(): void
    {
        foreach (["bad';body{display:none}", 'bad</style>', 'bad{color:red}'] as $family) {
            $result = FontSecurity::validateMetadata('Bad', $family, 'sans-serif', '400', 'normal');
            self::assertFalse($result['valid'], $family);
        }
    }

    public function testRejectsInvalidFontWeightAndStyle(): void
    {
        self::assertFalse(FontSecurity::validateMetadata('Font', 'Font', 'sans-serif', '400;behavior:url(x)', 'normal')['valid']);
        self::assertFalse(FontSecurity::validateMetadata('Font', 'Font', 'sans-serif', '400', 'normal;behavior:url(x)')['valid']);
    }

    public function testValidatesFontMagicBytesByExtension(): void
    {
        foreach ([
            'woff' => 'wOFF',
            'woff2' => 'wOF2',
            'ttf' => "\x00\x01\x00\x00",
            'otf' => 'OTTO',
        ] as $extension => $magic) {
            $path = tempnam(sys_get_temp_dir(), 'font-security-');
            file_put_contents($path, $magic . str_repeat("\x00", 32));
            self::assertTrue(FontSecurity::validateFontFileContents($path, $extension), $extension);
            unlink($path);
        }
    }

    public function testRejectsHtmlRenamedAsFont(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'font-security-');
        file_put_contents($path, '<html><script>alert(1)</script></html>');

        self::assertFalse(FontSecurity::validateFontFileContents($path, 'woff2'));
        unlink($path);
    }
}
