<?php
/**
 * PEPP ERP — HRMS Staff Self-Service Attendance History API (v1)
 * Scoped strictly to authenticated active attendance-eligible staff (`employees.id`).
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
define('PEPP_SELF_SERVICE_HRMS', true);

require_once dirname(__DIR__, 3) . '/includes/api_guard.php';
require_once dirname(__DIR__, 3) . '/includes/hrms/hrms_attendance_service.php';

api_require_get();
$profile = api_require_hrms_self_service(false);
$empId = (int)$profile['employee_id'];

try {
    $filters = [
        'month'     => hrms_require_scalar_input($_GET['month'] ?? '', 'month'),
        'from_date' => hrms_require_scalar_input($_GET['from_date'] ?? '', 'from_date'),
        'to_date'   => hrms_require_scalar_input($_GET['to_date'] ?? '', 'to_date'),
        'status'    => hrms_require_scalar_input($_GET['status'] ?? '', 'status'),
    ];
    $rawPage = hrms_require_scalar_input($_GET['page'] ?? '1', 'page', '1');
    $rawPerPage = hrms_require_scalar_input($_GET['per_page'] ?? '20', 'per_page', '20');
    $page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
    $perPage = preg_match('/^\d+\z/', $rawPerPage) ? max(5, min(100, (int)$rawPerPage)) : 20;
    $data = hrms_get_staff_attendance_history($pdo, $empId, $filters, $page, $perPage);
    echo json_encode([
        'success' => true,
        'data'    => $data,
    ], JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    error_log('HRMS attendance-history DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error while loading attendance history.']);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('HRMS attendance-history error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to load attendance history.']);
}
