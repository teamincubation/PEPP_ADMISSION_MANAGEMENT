<?php
/**
 * PEPP Updates ERP — Admin Document Download & Verification Controller
 * 
 * Provides authenticated and secure download streaming for administrators testing attachments.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_permission('pepp-updates');
require_once __DIR__ . '/includes/pepp_updates_helper.php';

$attachmentId = !empty($_GET['id']) ? (int)$_GET['id'] : 0;
if ($attachmentId <= 0) {
    http_response_code(400);
    die('Invalid attachment ID.');
}

try {
    $stmt = $pdo->prepare("SELECT * FROM updates_post_attachments WHERE id = ? LIMIT 1");
    $stmt->execute([$attachmentId]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) {
        http_response_code(404);
        die('Document attachment not found.');
    }

    $docDir = realpath(PEPP_UPDATES_DOCUMENTS_DIR);
    if (!$docDir) {
        $docDir = PEPP_UPDATES_DOCUMENTS_DIR;
    }

    $cleanRel = basename(str_replace('\\', '/', $doc['file_path']));
    $fullPath = rtrim($docDir, '/\\') . DIRECTORY_SEPARATOR . $cleanRel;

    if (!file_exists($fullPath) || !is_readable($fullPath)) {
        http_response_code(404);
        die('Document attachment file not found on server disk.');
    }

    $realPath = realpath($fullPath);
    if (!$realPath || strpos(str_replace('\\', '/', $realPath), 'uploads/updates/documents') === false) {
        http_response_code(403);
        die('Security violation: Invalid document file boundary.');
    }

    $clientFilename = !empty($doc['original_filename']) ? $doc['original_filename'] : ($doc['title'] . '.' . $doc['file_ext']);
    $safeAsciiFilename = preg_replace('/[^a-zA-Z0-9_\-\. ]/', '_', $clientFilename);
    $utf8EncodedFilename = rawurlencode($clientFilename);
    $mimeType = !empty($doc['mime_type']) ? $doc['mime_type'] : 'application/octet-stream';
    $fileSize = filesize($realPath);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Description: File Transfer');
    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: attachment; filename="' . addslashes($safeAsciiFilename) . '"; filename*=UTF-8\'\'' . $utf8EncodedFilename);
    header('Content-Transfer-Encoding: binary');
    header('Expires: 0');
    header('Cache-Control: private, no-transform, no-store, must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . $fileSize);
    header('X-Content-Type-Options: nosniff');

    $handle = fopen($realPath, 'rb');
    if ($handle === false) {
        http_response_code(500);
        die('Unable to open document file stream.');
    }

    while (!feof($handle)) {
        echo fread($handle, 8192);
        flush();
    }
    fclose($handle);
    exit;

} catch (Throwable $e) {
    error_log('Admin Document Download Error: ' . $e->getMessage());
    http_response_code(500);
    die('Server error processing document download.');
}
