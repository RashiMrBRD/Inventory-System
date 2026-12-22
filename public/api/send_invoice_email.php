<?php
require_once __DIR__ . '/../../vendor/autoload.php';
/**
 * Send Invoice Email API Endpoint
 * Sends invoice via email using the centrally configured SMTP transport.
 */

header('Content-Type: application/json');

use App\Controller\AuthController;
use App\Model\Invoice;

// Authenticate
$authController = new AuthController();
if (!$authController->isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if (\App\Helper\CsrfHelper::isUnsafeMethod((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) && !\App\Helper\CsrfHelper::validateRequest()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

$user = $authController->getCurrentUser();

try {
    // Get POST data
    $input = json_decode(file_get_contents('php://input'), true);

    if (!$input) {
        $input = $_POST;
    }

    // Validate required fields
    if (empty($input['invoice_id']) || empty($input['recipient_email']) || empty($input['subject']) || empty($input['message'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Missing required fields']);
        exit;
    }

    $invoiceId = (string)$input['invoice_id'];
    $recipientEmail = trim((string)$input['recipient_email']);
    $ccEmail = isset($input['cc_email']) ? trim((string)$input['cc_email']) : null;
    $subject = trim((string)$input['subject']);
    $message = trim((string)$input['message']);
    $attachPdf = isset($input['attach_pdf']) ? (bool)$input['attach_pdf'] : false;

    // Validate email format
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid recipient email format']);
        exit;
    }

    if ($ccEmail && !filter_var($ccEmail, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid CC email format']);
        exit;
    }

    if (strlen($subject) > 200 || strlen($message) > 20000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Subject or message exceeds the allowed length']);
        exit;
    }

    // SMTP subjects are single-line headers.
    $subject = trim((string)preg_replace('/[\r\n]+/', ' ', $subject));
    if ($subject === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid subject']);
        exit;
    }

    // Get invoice details (scoped to the authenticated user by the model)
    $invoiceModel = new Invoice();
    $invoice = $invoiceModel->getById($invoiceId);

    if (!$invoice) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Invoice not found']);
        exit;
    }

    // Resolve central mail configuration. Secrets come from environment variables.
    $appConfig = require __DIR__ . '/../../config/app.php';
    $mailConfig = $appConfig['mail'] ?? [];
    $smtpHost = trim((string)($mailConfig['host'] ?? ''));
    $smtpPort = (int)($mailConfig['port'] ?? 0);
    $smtpUsername = (string)($mailConfig['username'] ?? '');
    $smtpPassword = (string)($mailConfig['password'] ?? '');
    $smtpEncryption = strtolower(trim((string)($mailConfig['encryption'] ?? 'tls')));
    $smtpFromEmail = trim((string)($mailConfig['from']['address'] ?? ''));
    $smtpFromName = trim((string)($mailConfig['from']['name'] ?? 'Inventory Management System'));

    if ($smtpHost === '' || $smtpPort < 1 || $smtpPort > 65535 || !filter_var($smtpFromEmail, FILTER_VALIDATE_EMAIL)) {
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'SMTP server is not configured']);
        exit;
    }

    if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'Mail transport is unavailable']);
        exit;
    }

    $mail = new PHPMailer\PHPMailer\PHPMailer(true);

    try {
        // Server settings
        $mail->isSMTP();
        $mail->Host = $smtpHost;
        $mail->Port = $smtpPort;
        $mail->SMTPAuth = $smtpUsername !== '';
        if ($mail->SMTPAuth) {
            $mail->Username = $smtpUsername;
            $mail->Password = $smtpPassword;
        }

        if (in_array($smtpEncryption, ['tls', 'starttls'], true)) {
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } elseif (in_array($smtpEncryption, ['ssl', 'smtps'], true)) {
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif (in_array($smtpEncryption, ['', 'none'], true)) {
            $mail->SMTPSecure = false;
            $mail->SMTPAutoTLS = false;
        } else {
            http_response_code(503);
            echo json_encode(['success' => false, 'message' => 'Unsupported SMTP encryption setting']);
            exit;
        }

        // Recipients
        $mail->setFrom($smtpFromEmail, $smtpFromName);
        $mail->addAddress($recipientEmail);

        if ($ccEmail) {
            $mail->addCC($ccEmail);
        }

        // Content
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
        $mail->AltBody = $message;

        // PDF generation is not currently implemented; the flag is accepted for API compatibility.
        if ($attachPdf) {
            error_log('Invoice email PDF attachment requested, but invoice PDF generation is not implemented');
        }

        $mail->send();

        // Update invoice status to 'sent'
        $invoiceModel->update($invoiceId, [
            'email_sent' => true,
            'email_sent_at' => date('Y-m-d H:i:s'),
            'email_sent_to' => $recipientEmail,
            'email_sent_by' => $user['email'] ?? 'system'
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'Invoice email sent successfully',
            'recipient' => $recipientEmail
        ]);
    } catch (\Exception $e) {
        error_log('PHPMailer Error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to send email']);
    }
} catch (\Exception $e) {
    error_log('Send Invoice Email Error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Server error'
    ]);
}
