<?php
/**
 * PEPP ERP — HRMS Staff Self-Service Attendance Punch API (v1)
 * Supports: check_in, check_out, break_start, break_end.
 * Employee identity is resolved strictly server-side via session + hrms_staff_profiles.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
define('PEPP_SELF_SERVICE_HRMS', true);

require_once dirname(__DIR__, 3) . '/includes/api_guard.php';
require_once dirname(__DIR__, 3) . '/includes/hrms/hrms_attendance_service.php';

api_require_post();

$rawBody = file_get_contents('php://input');
$jsonBody = ($rawBody !== false && trim($rawBody) !== '') ? json_decode($rawBody, true) : null;
$input = is_array($jsonBody) ? array_merge($_POST, $jsonBody) : $_POST;

// Never trust browser-supplied employee_id, client timestamp, or rate-limit bypass
unset($input['employee_id'], $input['timestamp'], $input['punched_at'], $input['check_in_at'], $input['check_out_at'], $input['skip_rate_limit']);

$rawAction = $input['action'] ?? '';
$action = is_scalar($rawAction) ? strtolower(trim((string)$rawAction)) : '';
$allowOvernightClosure = in_array($action, ['check_out', 'break_start', 'break_end'], true);

$profile = api_require_hrms_self_service(true, $allowOvernightClosure);
$adminId = (int)$_SESSION['admin_id'];

try {
    if ($action === 'check_in') {
        $res = hrms_process_check_in($pdo, $adminId, $input);
    } elseif ($action === 'check_out') {
        $res = hrms_process_check_out($pdo, $adminId, $input);
    } elseif ($action === 'break_start') {
        $res = hrms_process_break_start($pdo, $adminId, $input);
    } elseif ($action === 'break_end') {
        $res = hrms_process_break_end($pdo, $adminId, $input);
    } else {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid punch action specified.']);
        exit();
    }

    http_response_code(200);
    echo json_encode([
        'success' => true,
        'message' => $res['message'] ?? 'Attendance action recorded.',
        'data'    => $res,
    ], JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    error_log('HRMS my-punch DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error while recording attendance punch.']);
} catch (InvalidArgumentException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 500) ? $code : 422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 409);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('HRMS my-punch error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to process attendance request right now. Please try again.']);
}
