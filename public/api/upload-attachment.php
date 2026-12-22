<?php
require_once __DIR__ . '/../../vendor/autoload.php';
\App\Helper\SessionHelper::start();

use App\Model\JournalEntry;
use App\Security\UploadSecurity;

header('Content-Type: application/json');

// Check if user is logged in
$apiAuthController = new \App\Controller\AuthController();
if (!$apiAuthController->isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if (\App\Helper\CsrfHelper::isUnsafeMethod((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) && !\App\Helper\CsrfHelper::validateRequest()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

try {
    $journalEntry = new JournalEntry();
    
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Handle file upload
        if (!isset($_FILES['file']) || !isset($_POST['entry_id'])) {
            throw new Exception('Missing required parameters');
        }

        $entryId = $_POST['entry_id'];
        $file = $_FILES['file'];

        $result = $journalEntry->addAttachment($entryId, $file);
        
        echo json_encode($result);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        // Handle file deletion
        parse_str(file_get_contents("php://input"), $_DELETE);
        
        if (!isset($_DELETE['entry_id']) || !isset($_DELETE['file_id'])) {
            throw new Exception('Missing required parameters');
        }

        $result = $journalEntry->deleteAttachment($_DELETE['entry_id'], $_DELETE['file_id']);
        
        echo json_encode(['success' => $result]);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
        // Handle file download
        if (!isset($_GET['file_id'])) {
            throw new Exception('Missing file ID');
        }

        $fileData = $journalEntry->downloadAttachment($_GET['file_id']);
        
        if (!$fileData) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'File not found']);
            exit;
        }

        // Legacy metadata is not trusted as an active content type.
        $allowedMimeTypes = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp'];
        $mimeType = in_array($fileData['mime_type'] ?? '', $allowedMimeTypes, true)
            ? $fileData['mime_type']
            : 'application/octet-stream';
        $filename = UploadSecurity::sanitizeFilename((string)$fileData['filename']);
        $asciiFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'attachment';

        header('Content-Type: ' . $mimeType);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . $asciiFilename . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Content-Length: ' . $fileData['size']);
        header('Cache-Control: private, no-store');
        header('Pragma: no-cache');

        // Output file stream
        fpassthru($fileData['stream']);
        fclose($fileData['stream']);
        exit;
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
