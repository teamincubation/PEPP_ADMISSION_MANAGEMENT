<?php
/**
 * PEPP ERP — HRMS Wave 2A Admin Leave Management & Approval API (v1)
 *
 * Strictly admin-gated via explicit granular HRMS permissions (never bypassed by ERP 'ALL'):
 *  - Read queue/details/balances: `can_approve_leave` OR `can_view_attendance`
 *  - Approve/Return/Reject/Revoke: `can_approve_leave` + CSRF + OD-W2A-4 no self-action
 *  - Manual balance adjustment: `can_manage_attendance_settings` + CSRF + OD-W2A-4 no self-adjustment
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

require_once dirname(__DIR__, 3) . '/includes/api_guard.php';
require_once dirname(__DIR__, 3) . '/includes/hrms/hrms_leave_service.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
$jsonBody = null;
if (strpos($contentType, 'application/json') !== false) {
    $rawBody = file_get_contents('php://input');
    $jsonBody = ($rawBody !== false && trim($rawBody) !== '') ? json_decode($rawBody, true) : null;
}
$input = is_array($jsonBody) ? array_merge($_POST, $jsonBody) : $_POST;
$rawAction = $_GET['action'] ?? ($input['action'] ?? ($method === 'GET' ? 'queue' : ''));
$action = is_scalar($rawAction) ? strtolower(trim((string)$rawAction)) : '';

try {
    if (!hrms_wave2a_schema_ready($pdo)) {
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'Leave Management schema (Migration #72) is not installed yet.']);
        exit();
    }

    if ($action === 'queue') {
        api_require_get();
        api_require_hrms_any_permission(['can_approve_leave', 'can_view_attendance'], false);
        $rawPage = hrms_require_scalar_input($_GET['page'] ?? '1', 'page', '1');
        $page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
        $filters = [
            'status'      => hrms_require_scalar_input($_GET['status'] ?? 'pending', 'status', 'pending'),
            'leave_type'  => hrms_require_scalar_input($_GET['leave_type'] ?? '', 'leave_type'),
            'department'  => hrms_require_scalar_input($_GET['department'] ?? '', 'department'),
            'employee_id' => hrms_require_scalar_input($_GET['employee_id'] ?? '', 'employee_id'),
            'from_date'   => hrms_require_scalar_input($_GET['from_date'] ?? '', 'from_date'),
            'to_date'     => hrms_require_scalar_input($_GET['to_date'] ?? '', 'to_date'),
            'q'           => hrms_require_scalar_input($_GET['q'] ?? '', 'search query'),
        ];
        $data = hrms_list_leave_requests($pdo, $filters, $page, 25);
        $data['kpis'] = hrms_get_admin_leave_kpis($pdo);
        echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'detail') {
        api_require_get();
        api_require_hrms_any_permission(['can_approve_leave', 'can_view_attendance'], false);
        $reqId = hrms_strict_positive_int($_GET['request_id'] ?? ($_GET['id'] ?? null), 'leave request ID');
        $detail = hrms_get_leave_request_details($pdo, $reqId);
        if (!$detail) {
            throw new RuntimeException('Leave request not found.', 404);
        }
        $empSummary = hrms_get_employee_leave_summary($pdo, (int)$detail['employee_id'], (string)$detail['start_date']);
        $detail['employee_summary'] = $empSummary;
        $detail['is_self_request'] = !empty($detail['owner_admin_id']) && ((int)$detail['owner_admin_id'] === (int)($_SESSION['admin_id'] ?? 0));
        $detail['independent_approvers_count'] = hrms_count_independent_leave_approvers($pdo, !empty($detail['owner_admin_id']) ? (int)$detail['owner_admin_id'] : null);
        echo json_encode(['success' => true, 'data' => $detail], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'employee_balances') {
        api_require_get();
        api_require_hrms_any_permission(['can_approve_leave', 'can_view_attendance'], false);
        $empId = hrms_strict_positive_int($_GET['employee_id'] ?? null, 'employee ID');
        $profile = hrms_load_employee_leave_profile($pdo, $empId, false);
        if (!$profile) {
            throw new RuntimeException('Employee HRMS profile not found.', 404);
        }
        $summary = hrms_get_employee_leave_summary($pdo, $empId);
        $ledger = hrms_list_employee_leave_ledger($pdo, $empId, [
            'leave_type' => hrms_require_scalar_input($_GET['leave_type'] ?? '', 'leave_type'),
        ], 1, 50);
        echo json_encode([
            'success' => true,
            'data'    => [
                'employee' => [
                    'id'            => $empId,
                    'employee_code' => $profile['emp_code'],
                    'full_name'     => $profile['full_name'],
                    'department'    => $profile['department'] ?? '',
                    'designation'   => $profile['designation'] ?? '',
                    'is_self'       => !empty($profile['admin_id']) && ((int)$profile['admin_id'] === (int)($_SESSION['admin_id'] ?? 0)),
                ],
                'summary'  => $summary,
                'ledger'   => $ledger,
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if (in_array($action, ['approve', 'return_for_correction', 'reject', 'revoke_approved'], true)) {
        api_require_post();
        api_require_hrms_permission('can_approve_leave', true);
        $reqId = hrms_strict_positive_int($input['request_id'] ?? ($input['id'] ?? null), 'leave request ID');
        $remarks = hrms_require_scalar_input(
            $input['remarks'] ?? ($input['reviewer_remarks'] ?? ($input['return_remarks'] ?? ($input['revoke_reason'] ?? ''))),
            'remarks'
        );
        $updated = hrms_review_leave_request($pdo, $reqId, $action, $remarks);
        $verbMap = [
            'approve'               => 'approved',
            'return_for_correction' => 'returned for correction',
            'reject'                => 'rejected',
            'revoke_approved'       => 'revoked and balance restored',
        ];
        echo json_encode([
            'success' => true,
            'message' => "Leave request #{$reqId} {$verbMap[$action]}.",
            'data'    => $updated,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'adjust_balance') {
        api_require_post();
        api_require_hrms_permission('can_manage_attendance_settings', true);
        $empId = hrms_strict_positive_int($input['employee_id'] ?? null, 'employee ID');
        $lt = hrms_require_scalar_input($input['leave_type'] ?? '', 'leave_type');
        $dir = hrms_require_scalar_input($input['direction'] ?? '', 'direction');
        $days = hrms_require_scalar_input($input['days'] ?? '', 'days');
        $reason = hrms_require_scalar_input($input['reason'] ?? '', 'reason');
        $refDate = hrms_require_scalar_input($input['reference_date'] ?? '', 'reference_date');
        $res = hrms_admin_adjust_leave_balance($pdo, $empId, $lt, $dir, $days, $reason, $refDate !== '' ? $refDate : null);
        echo json_encode([
            'success' => true,
            'message' => "Leave balance adjusted for {$lt} (new available: {$res['available_balance']} day(s)).",
            'data'    => $res,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unsupported admin leave action.']);
} catch (PDOException $e) {
    error_log('HRMS admin-leaves API DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error while processing admin leave action.']);
} catch (InvalidArgumentException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 500) ? $code : 422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 409);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('HRMS admin-leaves API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to process admin leave action.']);
}
