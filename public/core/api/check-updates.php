<?php
/**
 * API Endpoint: Check for Updates
 *
 * Checks the configured GitHub repository for a newer stable release.
 */

header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Helper\CsrfHelper;
use App\Helper\SessionHelper;
use App\Service\UpdateSecurity;

SessionHelper::start();

function update_api_response(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    update_api_response(405, ['success' => false, 'message' => 'Method not allowed']);
}

$apiAuthController = new \App\Controller\AuthController();
if (!$apiAuthController->isLoggedIn()) {
    update_api_response(401, ['success' => false, 'message' => 'Unauthorized']);
}

if (!\App\Security\TenantScope::isAdmin()) {
    update_api_response(403, ['success' => false, 'message' => 'Administrator access required']);
}

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = [];
}

$csrfToken = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!CsrfHelper::validate(is_string($csrfToken) ? $csrfToken : null)) {
    update_api_response(403, ['success' => false, 'message' => 'Invalid CSRF token']);
}

$appConfig = require __DIR__ . '/../../../config/app.php';
$currentVersion = (string)($appConfig['app_version'] ?? '0.0.0');
if (!UpdateSecurity::isValidVersion($currentVersion)) {
    update_api_response(500, ['success' => false, 'message' => 'The installed application version is invalid']);
}

$githubRepo = trim((string)(getenv('GITHUB_REPO') ?: 'RashiMrBRD/Inventory-System'));
if (!preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $githubRepo)) {
    update_api_response(500, ['success' => false, 'message' => 'GITHUB_REPO is invalid']);
}

$githubToken = trim((string)(getenv('GITHUB_TOKEN') ?: ''));

try {
    $headers = ['User-Agent: Inventory-Management-System'];
    if ($githubToken !== '') {
        $headers[] = 'Authorization: Bearer ' . $githubToken;
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://api.github.com/repos/' . $githubRepo . '/releases/latest',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false || $httpCode !== 200) {
        throw new RuntimeException('Failed to fetch release information from GitHub' . ($curlError !== '' ? ': ' . $curlError : ''));
    }

    $release = json_decode((string)$response, true);
    if (!is_array($release) || !isset($release['tag_name']) || !is_string($release['tag_name'])) {
        throw new RuntimeException('Invalid response from GitHub API');
    }

    $latestVersion = ltrim($release['tag_name'], 'v');
    if (!UpdateSecurity::isValidVersion($latestVersion)) {
        throw new RuntimeException('Latest GitHub release does not use a supported semantic version tag');
    }

    $downloadUrl = isset($release['zipball_url']) && is_string($release['zipball_url'])
        ? $release['zipball_url']
        : null;

    if ($downloadUrl === null || !UpdateSecurity::isAllowedZipballUrl($downloadUrl, $githubRepo, $latestVersion)) {
        throw new RuntimeException('GitHub release download URL failed validation');
    }

    $updateAvailable = version_compare($latestVersion, $currentVersion, '>');
    $releaseNotes = isset($release['body']) && is_string($release['body']) ? $release['body'] : '';

    echo json_encode([
        'success' => true,
        'update_available' => $updateAvailable,
        'current_version' => $currentVersion,
        'latest_version' => $latestVersion,
        'download_url' => $downloadUrl,
        'release_notes' => $releaseNotes,
    ]);
} catch (Throwable $e) {
    update_api_response(502, [
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}
