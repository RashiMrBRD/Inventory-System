<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Service\UpdateSecurity;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class UpdateSecurityTest extends TestCase
{
    public function testAcceptsStrictSemanticVersions(): void
    {
        self::assertTrue(UpdateSecurity::isValidVersion('0.4.5'));
        self::assertTrue(UpdateSecurity::isValidVersion('1.2.3-alpha.1'));
    }

    public function testRejectsVersionInjectionAndTraversal(): void
    {
        foreach (['', 'alpha', '../../etc/passwd', '0.4.5;id', "0.4.5\0", '0.4'] as $version) {
            self::assertFalse(UpdateSecurity::isValidVersion($version), var_export($version, true));
        }
    }

    public function testAcceptsOnlyExpectedGitHubZipballForConfiguredRepositoryAndVersion(): void
    {
        $url = 'https://api.github.com/repos/RashiMrBRD/Inventory-System/zipball/v0.4.5';

        self::assertTrue(UpdateSecurity::isAllowedZipballUrl($url, 'RashiMrBRD/Inventory-System', '0.4.5'));
    }

    public function testRejectsWrongHostRepoVersionSchemeAndDecoratedUrls(): void
    {
        $cases = [
            'http://api.github.com/repos/RashiMrBRD/Inventory-System/zipball/v0.4.5',
            'https://evil.example/repos/RashiMrBRD/Inventory-System/zipball/v0.4.5',
            'https://api.github.com/repos/other/repo/zipball/v0.4.5',
            'https://api.github.com/repos/RashiMrBRD/Inventory-System/zipball/v9.9.9',
            'https://api.github.com/repos/RashiMrBRD/Inventory-System/zipball/v0.4.5?x=1',
            'https://user:pass@api.github.com/repos/RashiMrBRD/Inventory-System/zipball/v0.4.5',
        ];

        foreach ($cases as $url) {
            self::assertFalse(UpdateSecurity::isAllowedZipballUrl($url, 'RashiMrBRD/Inventory-System', '0.4.5'), $url);
        }
    }

    public function testArchiveEntryValidationRejectsTraversalAbsoluteAndNulPaths(): void
    {
        foreach (['../outside.txt', 'safe/../../outside.txt', '/tmp/evil', 'C:\\evil.txt', "..\\evil.txt", "evil\0.php"] as $name) {
            self::assertFalse(UpdateSecurity::isSafeArchiveEntryName($name), var_export($name, true));
        }

        self::assertTrue(UpdateSecurity::isSafeArchiveEntryName('RashiMrBRD-Inventory-System-sha/public/index.php'));
    }

    public function testExtractsRegularNestedFiles(): void
    {
        $root = $this->temporaryTree();
        $zipPath = $this->makeZip($root . '/update.zip', [
            'RashiMrBRD-Inventory-System-sha/public/index.php' => '<?php echo "ok";',
            'RashiMrBRD-Inventory-System-sha/config/app.php' => '<?php return [];',
        ]);
        $destination = $root . '/extracted';

        UpdateSecurity::extractZipSafely($zipPath, $destination);

        self::assertFileExists($destination . '/RashiMrBRD-Inventory-System-sha/public/index.php');
        self::assertSame('<?php return [];', file_get_contents($destination . '/RashiMrBRD-Inventory-System-sha/config/app.php'));
    }

    public function testZipExtractionRejectsTraversalBeforeWritingOutsideDestination(): void
    {
        $root = $this->temporaryTree();
        $zipPath = $this->makeZip($root . '/update.zip', [
            'RashiMrBRD-Inventory-System-sha/public/index.php' => '<?php echo "ok";',
            '../outside.txt' => 'must not be written',
        ]);
        $destination = $root . '/extracted';

        try {
            UpdateSecurity::extractZipSafely($zipPath, $destination);
            self::fail('Traversal archive entry was not rejected');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('unsafe', strtolower($exception->getMessage()));
        }

        self::assertFileDoesNotExist($root . '/outside.txt');
    }

    private function temporaryTree(): string
    {
        $root = sys_get_temp_dir() . '/inventory-update-test-' . bin2hex(random_bytes(6));
        mkdir($root, 0700, true);
        return $root;
    }

    /** @param array<string,string> $entries */
    private function makeZip(string $path, array $entries): string
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();
        return $path;
    }
}
