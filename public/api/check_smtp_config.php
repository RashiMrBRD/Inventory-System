<?php
require_once __DIR__ . '/../../vendor/autoload.php';
/**
 * Check SMTP Configuration API Endpoint
 * Verifies if the centrally configured email server is present.
 */

header('Content-Type: application/json');

use App\Controller\AuthController;

// Authenticate
$authController = new AuthController();
if (!$authController->isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

try {
    $appConfig = require __DIR__ . '/../../config/app.php';
    $mailConfig = $appConfig['mail'] ?? [];
    $smtpHost = trim((string)($mailConfig['host'] ?? ''));
    $smtpPort = (int)($mailConfig['port'] ?? 0);
    $smtpConfigured = $smtpHost !== '' && $smtpPort > 0 && $smtpPort <= 65535;
    
    echo json_encode([
        'success' => true,
        'configured' => $smtpConfigured,
        'host' => $smtpConfigured ? substr($smtpHost, 0, 10) . '...' : null,
        'port' => $smtpConfigured ? $smtpPort : null
    ]);
} catch (\Exception $e) {
    error_log('Check SMTP Config Error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'configured' => false,
        'message' => 'Error checking SMTP configuration'
    ]);
}
