<?php
require_once __DIR__ . '/../../vendor/autoload.php';
/**
 * Download Attachment API
 * Downloads an attachment from GridFS
 */

\App\Helper\SessionHelper::start();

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


use App\Model\JournalEntry;
use App\Security\UploadSecurity;

try {
    if (!isset($_GET['file_id'])) {
        throw new Exception('Missing file ID');
    }
    
    $fileId = $_GET['file_id'];
    
    // Get file from GridFS
    $journalEntry = new JournalEntry();
    $fileData = $journalEntry->downloadAttachment($fileId);
    
    if (!$fileData) {
        throw new Exception('File not found');
    }
    
    // Set headers for download. Legacy metadata is not trusted as an active content type.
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
    
    // Stream the file
    $stream = $fileData['stream'];
    while (!feof($stream)) {
        echo fread($stream, 8192);
        flush();
    }
    fclose($stream);
    
} catch (Exception $e) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
