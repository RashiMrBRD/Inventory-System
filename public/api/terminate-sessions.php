<?php
require_once __DIR__ . '/../../vendor/autoload.php';
/**
 * API endpoint to terminate other sessions
 */

header('Content-Type: application/json; charset=UTF-8');


use App\Controller\AuthController;
use App\Helper\CorsHelper;
use App\Helper\CsrfHelper;
use App\Helper\SessionHelper;
use App\Service\SessionService;

$appConfig = require __DIR__ . '/../../config/app.php';
CorsHelper::handleRequest($appConfig['cors'] ?? [], true);
SessionHelper::start();

$authController = new AuthController();

// Check if user is logged in
$apiAuthController = new \App\Controller\AuthController();
if (!$apiAuthController->isLoggedIn()) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized'
    ]);
    exit;
}

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Method not allowed'
    ]);
    exit;
}

if (!CsrfHelper::validateRequest()) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => 'Invalid CSRF token'
    ]);
    exit;
}

$user = $authController->getCurrentUser();
$sessionService = new SessionService();

try {
    $userId = (string)$user['_id'];
    
    // Terminate all other sessions except current one
    $count = $sessionService->terminateOtherSessions($userId);
    
    echo json_encode([
        'success' => true,
        'message' => "Successfully terminated {$count} session(s)",
        'terminated_count' => $count
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to terminate sessions: ' . $e->getMessage()
    ]);
}
