<?php
/**
 * CLI worker: download and install a validated GitHub release archive.
 */

use App\Service\UpdateSecurity;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

require_once __DIR__ . '/../../../vendor/autoload.php';

if ($argc < 4) {
    error_log('[Update] Missing arguments');
    exit(1);
}

[$downloadUrl, $version, $updateId] = [$argv[1], $argv[2], $argv[3]];

$projectRoot = realpath(__DIR__ . '/../../..');
$workspace = $projectRoot . '/var/updates/' . $updateId;
$progressFile = $workspace . '/progress.json';

function updateProgress(string $status, int $progress, string $message): void
{
    global $progressFile;
    file_put_contents($progressFile, json_encode([
        'status' => $status,
        'progress' => $progress,
        'message' => $message,
    ]), LOCK_EX);
}

function failUpdate(string $message): void
{
    updateProgress('failed', 0, 'Update failed: ' . $message);
    error_log('[Update] ' . $message);
    exit(1);
}

try {
    if ($projectRoot === false || preg_match('/^[a-f0-9]{32}$/', $updateId) !== 1 || !is_dir($workspace)) {
        throw new RuntimeException('Invalid update workspace');
    }

    $githubRepo = trim((string)(getenv('GITHUB_REPO') ?: 'RashiMrBRD/Inventory-System'));
    if (!UpdateSecurity::isValidVersion($version) || !UpdateSecurity::isAllowedZipballUrl($downloadUrl, $githubRepo, $version)) {
        throw new RuntimeException('Update archive URL or version failed validation');
    }

    updateProgress('in_progress', 5, 'Downloading update from GitHub...');

    $zipFile = $workspace . '/release.zip';
    $zipHandle = fopen($zipFile, 'wb');
    if (!is_resource($zipHandle)) {
        throw new RuntimeException('Unable to create update archive file');
    }

    $headers = ['User-Agent: Inventory-Management-System'];
    $githubToken = trim((string)(getenv('GITHUB_TOKEN') ?: ''));
    if ($githubToken !== '') {
        $headers[] = 'Authorization: Bearer ' . $githubToken;
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $downloadUrl,
        CURLOPT_FILE => $zipHandle,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_MAXFILESIZE => 104857600,
    ]);

    $curlSuccess = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    fclose($zipHandle);

    clearstatcache(true, $zipFile);
    $zipSize = is_file($zipFile) ? filesize($zipFile) : 0;
    if ($curlSuccess === false || $httpCode !== 200 || $zipSize === false || $zipSize <= 0 || $zipSize > 104857600) {
        throw new RuntimeException('Failed to download update from GitHub' . ($curlError !== '' ? ': ' . $curlError : ''));
    }

    updateProgress('in_progress', 25, 'Validating and extracting update archive...');

    $extractDir = $workspace . '/extracted';
    UpdateSecurity::extractZipSafely($zipFile, $extractDir);

    $topLevel = array_values(array_filter(scandir($extractDir) ?: [], static function (string $entry) use ($extractDir): bool {
        return $entry !== '.' && $entry !== '..' && is_dir($extractDir . '/' . $entry);
    }));

    if (count($topLevel) !== 1) {
        throw new RuntimeException('Update archive does not contain the expected single repository directory');
    }

    $sourceDir = $extractDir . '/' . $topLevel[0];
    updateProgress('in_progress', 45, 'Installing update files...');

    $excludedTopLevel = [
        '.git',
        'node_modules',
        'temp',
        'var',
        'vendor',
    ];
    $excludedFiles = [
        '.env',
        '.env.local',
        '.env.production',
        '.env.docker',
    ];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    $items = [];
    foreach ($iterator as $item) {
        $pathname = $item->getPathname();
        $relativePath = str_replace('\\', '/', substr($pathname, strlen($sourceDir) + 1));
        $firstSegment = explode('/', $relativePath, 2)[0];

        if (in_array($firstSegment, $excludedTopLevel, true) || in_array($relativePath, $excludedFiles, true)) {
            continue;
        }

        if (str_starts_with($relativePath, 'public/uploads/')) {
            continue;
        }

        if ($item->isLink()) {
            throw new RuntimeException('Update archive contains unsupported symbolic links');
        }

        $items[] = [$item, $relativePath];
    }

    $copiedFiles = 0;
    $totalFiles = count($items);
    $backupDir = $workspace . '/backup';

    foreach ($items as [$item, $relativePath]) {
        $targetPath = $projectRoot . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

        if ($item->isDir()) {
            if (!is_dir($targetPath) && !mkdir($targetPath, 0755, true) && !is_dir($targetPath)) {
                throw new RuntimeException('Unable to create application directory during update');
            }
        } elseif ($item->isFile()) {
            $parent = dirname($targetPath);
            if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
                throw new RuntimeException('Unable to create application file directory during update');
            }

            if (is_file($targetPath)) {
                $backupPath = $backupDir . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
                $backupParent = dirname($backupPath);
                if (!is_dir($backupParent) && !mkdir($backupParent, 0750, true) && !is_dir($backupParent)) {
                    throw new RuntimeException('Unable to create update backup directory');
                }
                if (!copy($targetPath, $backupPath)) {
                    throw new RuntimeException('Unable to back up an existing application file');
                }
            }

            if (!copy($item->getPathname(), $targetPath)) {
                throw new RuntimeException('Unable to copy an update file into the application');
            }
        }

        $copiedFiles++;
        if ($totalFiles > 0) {
            updateProgress('in_progress', 45 + (int)floor(($copiedFiles / $totalFiles) * 40), 'Installing files...');
        }
    }

    updateProgress('in_progress', 90, 'Updating application version...');

    $configFile = $projectRoot . '/config/app.php';
    if (is_file($configFile)) {
        $configContent = file_get_contents($configFile);
        if (is_string($configContent)) {
            $updatedConfig = preg_replace("/'app_version'\s*=>\s*'[^']+'/", "'app_version' => '" . $version . "'", $configContent, 1);
            if (is_string($updatedConfig) && $updatedConfig !== $configContent) {
                file_put_contents($configFile, $updatedConfig, LOCK_EX);
            }
        }
    }

    updateProgress('in_progress', 95, 'Cleaning up temporary files...');
    if (is_file($zipFile)) {
        unlink($zipFile);
    }
    deleteUpdateDirectory($extractDir);

    updateProgress('completed', 100, 'Update installed successfully');
    exit(0);
} catch (Throwable $e) {
    failUpdate($e->getMessage());
}

function deleteUpdateDirectory(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($files as $fileinfo) {
        if ($fileinfo->isDir()) {
            rmdir($fileinfo->getPathname());
        } else {
            unlink($fileinfo->getPathname());
        }
    }

    rmdir($dir);
}
