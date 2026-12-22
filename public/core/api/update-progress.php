<?php
/**
 * API Endpoint: Update Progress
 *
 * Returns the current progress of an update installation.
 */

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Controller\AuthController;
use App\Helper\SessionHelper;

SessionHelper::start();
header('Content-Type: application/json; charset=UTF-8');

function update_progress_response(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

$auth = new AuthController();
if (!$auth->isLoggedIn()) {
    update_progress_response(401, ['success' => false, 'message' => 'Unauthorized']);
}

if (!\App\Security\TenantScope::isAdmin()) {
    update_progress_response(403, ['success' => false, 'message' => 'Administrator access required']);
}

$updateId = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
if (preg_match('/^[a-f0-9]{32}$/', $updateId) !== 1) {
    update_progress_response(400, ['success' => false, 'message' => 'Invalid update identifier']);
}

$progressFilePath = __DIR__ . '/../../../var/updates/' . $updateId . '/progress.json';
if (!is_file($progressFilePath)) {
    update_progress_response(404, ['success' => false, 'message' => 'Progress file not found']);
}

$progressData = json_decode((string)file_get_contents($progressFilePath), true);
if (!is_array($progressData)) {
    update_progress_response(500, ['success' => false, 'message' => 'Progress file is invalid']);
}

echo json_encode($progressData);
