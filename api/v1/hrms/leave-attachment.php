<?php
/**
 * PEPP ERP — HRMS Wave 2A Authorized Leave Supporting Attachment Download Endpoint (v1)
 *
 * Strictly enforces:
 *  - GET only, authenticated active account
 *  - Ownership check (applicant employee) OR explicit HRMS permission (`can_approve_leave` / `can_view_attendance`)
 *  - ERP 'ALL' NEVER unlocks access without explicit HRMS permission or ownership
 *  - Strict integer request_id lookup (no user-controlled paths; zero traversal/IDOR)
 *  - Private / no-store / nosniff / sandbox CSP download headers
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

define('PEPP_SELF_SERVICE_HRMS', true);

require_once dirname(__DIR__, 3) . '/includes/api_guard.php';
require_once dirname(__DIR__, 3) . '/includes/hrms/hrms_leave_service.php';

api_require_get();

if (empty($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true || empty($_SESSION['admin_id'])) {
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Authentication required.']);
    exit();
}

if (!$pdo instanceof PDO || !hrms_is_current_admin_active($pdo)) {
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Account is inactive or unavailable.']);
    exit();
}

if (!hrms_wave2a_schema_ready($pdo)) {
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Leave Management schema (Migration #72) is not installed yet.']);
    exit();
}

try {
    $requestId = hrms_strict_positive_int($_GET['request_id'] ?? ($_GET['id'] ?? null), 'leave request ID');
    $resolved = hrms_leave_resolve_attachment_for_download($pdo, $requestId, (int)$_SESSION['admin_id']);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $safeFileName = str_replace(['"', "\r", "\n", '\\', '/'], '_', (string)$resolved['download_name']);
    header('Content-Type: ' . $resolved['mime_type']);
    header('Content-Disposition: attachment; filename="' . $safeFileName . '"');
    header('Content-Length: ' . (int)$resolved['size_bytes']);
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');

    readfile($resolved['file_path']);
    exit();
} catch (InvalidArgumentException $e) {
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit();
} catch (RuntimeException $e) {
    $code = (int)$e->getCode();
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(($code >= 400 && $code < 600) ? $code : 403);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit();
} catch (Throwable $e) {
    error_log('HRMS leave-attachment error: unexpected failure serving request');
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to download supporting document.']);
    exit();
}
