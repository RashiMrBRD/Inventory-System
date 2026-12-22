<?php
/**
 * API Endpoint: Download and Install Update
 *
 * Validates a GitHub release archive and starts the hardened update worker.
 */

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Controller\AuthController;
use App\Helper\CsrfHelper;
use App\Helper\SessionHelper;
use App\Service\UpdateSecurity;

SessionHelper::start();

header('Content-Type: application/json; charset=UTF-8');

function download_update_response(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    download_update_response(405, ['success' => false, 'message' => 'Method not allowed']);
}

$auth = new AuthController();
if (!$auth->isLoggedIn()) {
    download_update_response(401, ['success' => false, 'message' => 'Unauthorized']);
}

if (!\App\Security\TenantScope::isAdmin()) {
    download_update_response(403, ['success' => false, 'message' => 'Administrator access required']);
}

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = [];
}

$csrfToken = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!CsrfHelper::validate(is_string($csrfToken) ? $csrfToken : null)) {
    download_update_response(403, ['success' => false, 'message' => 'Invalid CSRF token']);
}

$downloadUrl = isset($input['download_url']) && is_string($input['download_url']) ? $input['download_url'] : '';
$version = isset($input['version']) && is_string($input['version']) ? $input['version'] : '';
$githubRepo = trim((string)(getenv('GITHUB_REPO') ?: 'RashiMrBRD/Inventory-System'));

if (!preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $githubRepo)) {
    download_update_response(500, ['success' => false, 'message' => 'GITHUB_REPO is invalid']);
}

if (!UpdateSecurity::isValidVersion($version) || !UpdateSecurity::isAllowedZipballUrl($downloadUrl, $githubRepo, $version)) {
    download_update_response(400, ['success' => false, 'message' => 'Update archive URL or version failed validation']);
}

try {
    $updatesRoot = __DIR__ . '/../../../var/updates';
    if (!is_dir($updatesRoot) && !mkdir($updatesRoot, 0750, true) && !is_dir($updatesRoot)) {
        throw new RuntimeException('Unable to create update workspace');
    }

    $updateId = bin2hex(random_bytes(16));
    $workspace = $updatesRoot . '/' . $updateId;
    if (!mkdir($workspace, 0750, true) && !is_dir($workspace)) {
        throw new RuntimeException('Unable to create update instance workspace');
    }

    $progressFile = $workspace . '/progress.json';
    file_put_contents($progressFile, json_encode([
        'status' => 'in_progress',
        'progress' => 0,
        'message' => 'Update queued',
    ]), LOCK_EX);

    file_put_contents($workspace . '/meta.json', json_encode([
        'id' => $updateId,
        'version' => $version,
        'download_url' => $downloadUrl,
        'repository' => $githubRepo,
        'created_at' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES), LOCK_EX);

    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/process-update.php', $downloadUrl, $version, $updateId],
        [],
        $pipes,
        __DIR__ . '/../../..'
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start update worker');
    }

    echo json_encode([
        'success' => true,
        'message' => 'Update download started',
        'progress_url' => '/api/update-progress?id=' . rawurlencode($updateId),
    ]);
} catch (Throwable $e) {
    download_update_response(500, [
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}
