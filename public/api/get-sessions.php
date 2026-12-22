<?php
require_once __DIR__ . '/../../vendor/autoload.php';
/**
 * API endpoint to get user sessions
 */

header('Content-Type: application/json; charset=UTF-8');


use App\Controller\AuthController;
use App\Helper\CorsHelper;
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

$user = $authController->getCurrentUser();
$sessionService = new SessionService();

try {
    $userId = (string)$user['_id'];
    
    // Get query parameter for type (active or all)
    $type = $_GET['type'] ?? 'active';
    
    if ($type === 'active') {
        $sessions = $sessionService->getActiveSessions($userId);
    } else {
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
        $sessions = $sessionService->getAllSessions($userId, $limit);
    }
    
    echo json_encode([
        'success' => true,
        'sessions' => $sessions,
        'count' => count($sessions)
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to fetch sessions: ' . $e->getMessage()
    ]);
}
