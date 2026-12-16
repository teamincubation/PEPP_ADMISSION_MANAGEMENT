<?php
/**
 * PEPP ERP — HRMS Admin Attendance Management API (v1)
 * Admin-only (NEVER self-service). Enforces granular HRMS permissions + CSRF + GPS redaction.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

require_once dirname(__DIR__, 3) . '/includes/api_guard.php';
require_once dirname(__DIR__, 3) . '/includes/hrms/hrms_attendance_service.php';

header('Content-Type: application/json; charset=UTF-8');

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$rawBody = file_get_contents('php://input');
$jsonBody = ($rawBody !== false && trim($rawBody) !== '') ? json_decode($rawBody, true) : null;
$input = is_array($jsonBody) ? array_merge($_POST, $jsonBody) : $_POST;
$rawAction = $_GET['action'] ?? ($input['action'] ?? ($method === 'GET' ? 'list' : ''));
$action = is_scalar($rawAction) ? strtolower(trim((string)$rawAction)) : '';

try {
    if ($action === 'summary') {
        api_require_get();
        api_require_hrms_any_permission(['can_view_attendance', 'can_manage_attendance'], false);
        $date = hrms_require_scalar_input($_GET['date'] ?? date('Y-m-d'), 'date', date('Y-m-d'));
        $dept = hrms_require_scalar_input($_GET['department'] ?? '', 'department');
        $sum = hrms_get_admin_dashboard_summary($pdo, $date, $dept);
        echo json_encode(['success' => true, 'data' => $sum], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'list') {
        api_require_get();
        api_require_hrms_any_permission(['can_view_attendance', 'can_manage_attendance'], false);
        $rawPage = hrms_require_scalar_input($_GET['page'] ?? '1', 'page', '1');
        $page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
        $listFilters = [];
        foreach (['attendance_date', 'from_date', 'to_date', 'employee_id', 'department', 'designation', 'shift_id', 'status', 'source', 'q'] as $lk) {
            if (array_key_exists($lk, $_GET)) {
                $listFilters[$lk] = hrms_require_scalar_input($_GET[$lk], $lk);
            }
        }
        $data = hrms_list_admin_attendance_register($pdo, $listFilters, $page, 25);
        echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'details') {
        api_require_get();
        api_require_hrms_any_permission(['can_view_attendance', 'can_manage_attendance'], false);
        $recId = hrms_strict_positive_int($_GET['id'] ?? ($_GET['record_id'] ?? null), 'attendance record ID');
        $includeLoc = hrms_can_view_detailed_location($pdo);
        $details = hrms_get_attendance_record_details($pdo, $recId, $includeLoc);
        if (!$details) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Attendance record not found.']);
            exit();
        }
        echo json_encode(['success' => true, 'data' => $details], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'correct') {
        api_require_post();
        api_require_hrms_permission('can_manage_attendance', true);
        $rawRecId = $input['attendance_record_id'] ?? ($input['id'] ?? null);
        $recId = 0;
        if ($rawRecId !== null && $rawRecId !== '') {
            if (!is_scalar($rawRecId) || is_bool($rawRecId) || !preg_match('/^\d+\z/', (string)$rawRecId)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Invalid attendance_record_id supplied.']);
                exit();
            }
            $recId = (int)$rawRecId;
        }
        $saved = hrms_admin_correct_attendance($pdo, $recId, $input);
        $saved = hrms_redact_sensitive_location_data($saved, hrms_can_view_detailed_location($pdo));
        echo json_encode([
            'success' => true,
            'message' => 'Attendance record updated and audited successfully.',
            'data'    => $saved,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid admin attendance action.']);
} catch (PDOException $e) {
    error_log('HRMS admin-attendance API DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error while processing attendance management request.']);
} catch (InvalidArgumentException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 500) ? $code : 422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 409);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('HRMS admin-attendance API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to process attendance management request.']);
}
