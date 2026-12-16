<?php
/**
 * PEPP ERP — HRMS Staff Self-Service Live Attendance Status API (v1)
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
define('PEPP_SELF_SERVICE_HRMS', true);

require_once dirname(__DIR__, 3) . '/includes/api_guard.php';
require_once dirname(__DIR__, 3) . '/includes/hrms/hrms_attendance_service.php';

api_require_get();
$profile = api_require_hrms_self_service(false, true);
$adminId = (int)$_SESSION['admin_id'];

try {
    $status = hrms_get_staff_attendance_status($pdo, $adminId);
    echo json_encode([
        'success' => true,
        'data'    => $status,
    ], JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    error_log('HRMS attendance-status DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error while loading attendance status.']);
} catch (RuntimeException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 403);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('HRMS attendance-status error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to load attendance status.']);
}
