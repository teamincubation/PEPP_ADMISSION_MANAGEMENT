<?php
/**
 * PEPP ERP — HRMS Wave 2A Employee Self-Service Leave API (v1)
 *
 * Strictly scoped to the authenticated, attendance-eligible employee's own session identity.
 * Never trusts client-supplied `employee_id`.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

define('PEPP_SELF_SERVICE_HRMS', true);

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
$rawAction = $_GET['action'] ?? ($input['action'] ?? ($method === 'GET' ? 'summary' : ''));
$action = is_scalar($rawAction) ? strtolower(trim((string)$rawAction)) : '';

try {
    if (!hrms_wave2a_schema_ready($pdo)) {
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'Leave Management schema (Migration #72) is not installed yet.']);
        exit();
    }

    if ($action === 'summary') {
        api_require_get();
        $profile = api_require_hrms_self_service(false);
        $empId = (int)$profile['employee_id'];
        $adminId = (int)$_SESSION['admin_id'];
        $summary = hrms_get_employee_leave_summary($pdo, $empId);
        $summary['independent_approvers_count'] = hrms_count_independent_leave_approvers($pdo, $adminId);
        $summary['employee'] = [
            'id'            => $empId,
            'employee_code' => $profile['emp_code'],
            'full_name'     => $profile['full_name'],
            'department'    => $profile['department'] ?? '',
            'designation'   => $profile['designation'] ?? '',
        ];
        echo json_encode(['success' => true, 'data' => $summary], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'preview') {
        api_require_get();
        $profile = api_require_hrms_self_service(false);
        $empId = (int)$profile['employee_id'];
        $resubmitIdRaw = hrms_require_scalar_input($_GET['resubmit_request_id'] ?? '', 'resubmit_request_id');
        $resubmitReq = null;
        if ($resubmitIdRaw !== '') {
            $resubId = hrms_strict_positive_int($resubmitIdRaw, 'leave request ID');
            $stR = $pdo->prepare("SELECT * FROM hrms_leave_requests WHERE id = ? AND employee_id = ? AND status = 'returned' LIMIT 1");
            $stR->execute([$resubId, $empId]);
            $resubmitReq = $stR->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$resubmitReq) {
                throw new RuntimeException('Returned leave request not found for your account.', 404);
            }
        }
        $preview = hrms_leave_calculate_preview(
            $pdo,
            $profile,
            hrms_require_scalar_input($_GET['leave_type'] ?? '', 'leave_type'),
            hrms_require_scalar_input($_GET['start_date'] ?? '', 'start_date'),
            hrms_require_scalar_input($_GET['end_date'] ?? '', 'end_date'),
            hrms_require_scalar_input($_GET['day_portion'] ?? 'full', 'day_portion', 'full'),
            $resubmitReq
        );
        echo json_encode(['success' => true, 'data' => $preview], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'list') {
        api_require_get();
        $profile = api_require_hrms_self_service(false);
        $rawPage = hrms_require_scalar_input($_GET['page'] ?? '1', 'page', '1');
        $page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
        $data = hrms_list_leave_requests($pdo, [
            'employee_id' => (int)$profile['employee_id'],
            'status'      => hrms_require_scalar_input($_GET['status'] ?? '', 'status'),
            'leave_type'  => hrms_require_scalar_input($_GET['leave_type'] ?? '', 'leave_type'),
            'from_date'   => hrms_require_scalar_input($_GET['from_date'] ?? '', 'from_date'),
            'to_date'     => hrms_require_scalar_input($_GET['to_date'] ?? '', 'to_date'),
        ], $page, 20);
        echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'detail') {
        api_require_get();
        $profile = api_require_hrms_self_service(false);
        $reqId = hrms_strict_positive_int($_GET['request_id'] ?? ($_GET['id'] ?? null), 'leave request ID');
        $detail = hrms_get_leave_request_details($pdo, $reqId);
        if (!$detail) {
            throw new RuntimeException('Leave request not found.', 404);
        }
        if ((int)$detail['employee_id'] !== (int)$profile['employee_id']) {
            throw new RuntimeException('Access denied. You can only view your own leave requests.', 403);
        }
        echo json_encode(['success' => true, 'data' => $detail], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'ledger') {
        api_require_get();
        $profile = api_require_hrms_self_service(false);
        $rawPage = hrms_require_scalar_input($_GET['page'] ?? '1', 'page', '1');
        $page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
        $data = hrms_list_employee_leave_ledger($pdo, (int)$profile['employee_id'], [
            'leave_type' => hrms_require_scalar_input($_GET['leave_type'] ?? '', 'leave_type'),
            'cycle_id'   => hrms_require_scalar_input($_GET['cycle_id'] ?? '', 'cycle_id'),
        ], $page, 30);
        echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'submit') {
        api_require_post();
        $profile = api_require_hrms_self_service(true);
        unset($input['employee_id']);
        $file = isset($_FILES['document']) && is_array($_FILES['document']) ? $_FILES['document'] : null;
        $res = hrms_submit_leave_request($pdo, (int)$_SESSION['admin_id'], $input, $file);
        echo json_encode([
            'success' => true,
            'message' => $res['message'] ?? 'Leave request submitted.',
            'data'    => $res,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'resubmit') {
        api_require_post();
        $profile = api_require_hrms_self_service(true);
        unset($input['employee_id']);
        $reqId = hrms_strict_positive_int($input['request_id'] ?? ($input['id'] ?? null), 'leave request ID');
        $file = isset($_FILES['document']) && is_array($_FILES['document']) ? $_FILES['document'] : null;
        $res = hrms_resubmit_leave_request($pdo, $reqId, (int)$_SESSION['admin_id'], $input, $file);
        echo json_encode([
            'success' => true,
            'message' => $res['message'] ?? 'Leave request resubmitted.',
            'data'    => $res,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'cancel') {
        api_require_post();
        $profile = api_require_hrms_self_service(true);
        $reqId = hrms_strict_positive_int($input['request_id'] ?? ($input['id'] ?? null), 'leave request ID');
        $note = hrms_require_scalar_input($input['cancel_note'] ?? ($input['reason'] ?? ''), 'cancel note');
        $cancelled = hrms_cancel_leave_request($pdo, $reqId, (int)$_SESSION['admin_id'], $note);
        echo json_encode([
            'success' => true,
            'message' => "Leave request #{$reqId} cancelled and reserved balance released.",
            'data'    => $cancelled,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unsupported leave action.']);
} catch (PDOException $e) {
    error_log('HRMS my-leaves API DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error while processing leave request.']);
} catch (InvalidArgumentException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 500) ? $code : 422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 409);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('HRMS my-leaves API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to process leave request.']);
}
