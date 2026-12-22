<?php

declare(strict_types=1);

namespace App\Service;

use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Validation and safe extraction primitives for release-update archives.
 */
final class UpdateSecurity
{
    private const MAX_ARCHIVE_ENTRIES = 5000;
    private const MAX_ARCHIVE_TOTAL_BYTES = 209715200; // 200 MiB
    private const MAX_ARCHIVE_FILE_BYTES = 52428800; // 50 MiB

    public static function isValidVersion(string $version): bool
    {
        return preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/', $version) === 1;
    }

    public static function isAllowedZipballUrl(string $url, string $repository, string $version): bool
    {
        if (!self::isValidVersion($version) || !self::isValidRepositoryName($repository)) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        if (($parts['scheme'] ?? '') !== 'https' || strtolower((string)($parts['host'] ?? '')) !== 'api.github.com') {
            return false;
        }

        foreach (['user', 'pass', 'query', 'fragment'] as $component) {
            if (array_key_exists($component, $parts)) {
                return false;
            }
        }

        if (array_key_exists('port', $parts) && (int)$parts['port'] !== 443) {
            return false;
        }

        $path = (string)($parts['path'] ?? '');
        $expectedBase = '/repos/' . $repository . '/zipball/';

        return $path === $expectedBase . 'v' . $version || $path === $expectedBase . $version;
    }

    public static function isSafeArchiveEntryName(string $name): bool
    {
        if ($name === '' || str_contains($name, "\0")) {
            return false;
        }

        $normalized = str_replace('\\', '/', $name);
        if (str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:\//', $normalized) === 1) {
            return false;
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Extract a zip archive without following archive-controlled absolute or parent paths.
     *
     * @throws InvalidArgumentException when archive structure or limits are unsafe
     * @throws RuntimeException when the archive or filesystem cannot be read/written
     */
    public static function extractZipSafely(
        string $zipPath,
        string $destination,
        int $maxEntries = self::MAX_ARCHIVE_ENTRIES,
        int $maxTotalBytes = self::MAX_ARCHIVE_TOTAL_BYTES,
        int $maxFileBytes = self::MAX_ARCHIVE_FILE_BYTES
    ): void {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is required to install updates');
        }

        $zip = new ZipArchive();
        $openResult = $zip->open($zipPath, ZipArchive::RDONLY);
        if ($openResult !== true) {
            throw new RuntimeException('Unable to open update archive');
        }

        try {
            $entries = [];
            $totalBytes = 0;
            $entryCount = $zip->numFiles;

            if ($entryCount > $maxEntries) {
                throw new InvalidArgumentException('Unsafe update archive: too many entries');
            }

            for ($index = 0; $index < $entryCount; $index++) {
                $stat = $zip->statIndex($index);
                if (!is_array($stat) || !isset($stat['name'])) {
                    throw new RuntimeException('Unable to inspect update archive entry');
                }

                $name = (string)$stat['name'];
                if (!self::isSafeArchiveEntryName($name)) {
                    throw new InvalidArgumentException('Unsafe update archive entry path: ' . self::redactEntryName($name));
                }

                $size = max(0, (int)($stat['size'] ?? 0));
                if ($size > $maxFileBytes) {
                    throw new InvalidArgumentException('Unsafe update archive: file entry exceeds the size limit');
                }

                $totalBytes += $size;
                if ($totalBytes > $maxTotalBytes) {
                    throw new InvalidArgumentException('Unsafe update archive: uncompressed size exceeds the limit');
                }

                $entries[] = [
                    'name' => $name,
                    'path' => self::normalizeEntryName($name),
                    'is_directory' => str_ends_with($name, '/'),
                ];
            }

            if (!is_dir($destination) && !mkdir($destination, 0755, true) && !is_dir($destination)) {
                throw new RuntimeException('Unable to create update extraction directory');
            }

            $writtenTotal = 0;
            foreach ($entries as $entry) {
                $target = rtrim($destination, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entry['path']);

                if ($entry['is_directory']) {
                    if (!is_dir($target) && !mkdir($target, 0755, true) && !is_dir($target)) {
                        throw new RuntimeException('Unable to create update directory entry');
                    }
                    continue;
                }

                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
                    throw new RuntimeException('Unable to create update file directory');
                }

                $input = $zip->getStream($entry['name']);
                if (!is_resource($input)) {
                    throw new RuntimeException('Unable to read update archive entry');
                }

                $output = @fopen($target, 'wb');
                if (!is_resource($output)) {
                    fclose($input);
                    throw new RuntimeException('Unable to write update file');
                }

                $entryBytes = 0;
                while (!feof($input)) {
                    $chunk = fread($input, 8192);
                    if ($chunk === false) {
                        fclose($input);
                        fclose($output);
                        throw new RuntimeException('Unable to read update archive entry data');
                    }

                    $length = strlen($chunk);
                    $entryBytes += $length;
                    $writtenTotal += $length;

                    if ($entryBytes > $maxFileBytes || $writtenTotal > $maxTotalBytes) {
                        fclose($input);
                        fclose($output);
                        throw new InvalidArgumentException('Unsafe update archive: extracted data exceeds the size limit');
                    }

                    if ($length > 0 && fwrite($output, $chunk) === false) {
                        fclose($input);
                        fclose($output);
                        throw new RuntimeException('Unable to write update file data');
                    }
                }

                fclose($input);
                fclose($output);
            }
        } finally {
            $zip->close();
        }
    }

    private static function isValidRepositoryName(string $repository): bool
    {
        return preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repository) === 1;
    }

    private static function normalizeEntryName(string $name): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $name)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            $parts[] = $segment;
        }

        return implode('/', $parts);
    }

    private static function redactEntryName(string $name): string
    {
        $name = str_replace(["\r", "\n", "\0"], '', $name);
        return strlen($name) > 120 ? substr($name, 0, 117) . '...' : $name;
    }
}
