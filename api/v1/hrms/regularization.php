<?php
/**
 * PEPP ERP — HRMS Regularization Requests & Approval API (v1)
 * Enforces strict separation between Staff Self-Service (`list_mine`, `submit`, `cancel`)
 * and Admin Approval Queue (`list_queue`, `approve`, `reject`).
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$rawBody = file_get_contents('php://input');
$jsonBody = ($rawBody !== false && trim($rawBody) !== '') ? json_decode($rawBody, true) : null;
$input = is_array($jsonBody) ? array_merge($_POST, $jsonBody) : $_POST;
$rawAction = $_GET['action'] ?? ($input['action'] ?? ($method === 'GET' ? 'list_mine' : ''));
$action = is_scalar($rawAction) ? strtolower(trim((string)$rawAction)) : '';

if (in_array($action, ['list_mine', 'submit', 'cancel'], true)) {
    define('PEPP_SELF_SERVICE_HRMS', true);
}

require_once dirname(__DIR__, 3) . '/includes/api_guard.php';
require_once dirname(__DIR__, 3) . '/includes/hrms/hrms_regularization_service.php';

header('Content-Type: application/json; charset=UTF-8');

try {
    if ($action === 'list_mine') {
        api_require_get();
        $profile = api_require_hrms_self_service(false);
        $rawPage = hrms_require_scalar_input($_GET['page'] ?? '1', 'page', '1');
        $page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
        $data = hrms_list_regularization_requests($pdo, [
            'employee_id' => (int)$profile['employee_id'],
            'status'      => hrms_require_scalar_input($_GET['status'] ?? '', 'status'),
        ], $page, 20);
        echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'submit') {
        api_require_post();
        $profile = api_require_hrms_self_service(true);
        unset($input['employee_id']);
        $saved = hrms_submit_regularization_request($pdo, (int)$_SESSION['admin_id'], $input);
        echo json_encode([
            'success' => true,
            'message' => 'Regularization request #' . ($saved['id'] ?? '') . ' submitted.',
            'data'    => $saved,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'cancel') {
        api_require_post();
        $profile = api_require_hrms_self_service(true);
        $reqId = hrms_strict_positive_int($input['request_id'] ?? ($input['id'] ?? null), 'regularization request ID');
        $cancelled = hrms_cancel_regularization_request($pdo, $reqId, (int)$_SESSION['admin_id']);
        echo json_encode(['success' => true, 'message' => 'Regularization request cancelled.', 'data' => $cancelled], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'list_queue') {
        api_require_get();
        api_require_hrms_any_permission(['can_regularize_attendance', 'can_manage_attendance'], false);
        $rawPage = hrms_require_scalar_input($_GET['page'] ?? '1', 'page', '1');
        $page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
        $data = hrms_list_regularization_requests($pdo, [
            'status'       => hrms_require_scalar_input($_GET['status'] ?? 'pending', 'status', 'pending'),
            'request_type' => hrms_require_scalar_input($_GET['request_type'] ?? '', 'request_type'),
            'from_date'    => hrms_require_scalar_input($_GET['from_date'] ?? '', 'from_date'),
            'to_date'      => hrms_require_scalar_input($_GET['to_date'] ?? '', 'to_date'),
            'q'            => hrms_require_scalar_input($_GET['q'] ?? '', 'search query'),
        ], $page, 25);
        echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'approve' || $action === 'reject') {
        api_require_post();
        api_require_hrms_any_permission(['can_regularize_attendance', 'can_manage_attendance'], true);
        $reqId = hrms_strict_positive_int($input['request_id'] ?? ($input['id'] ?? null), 'regularization request ID');
        $remarks = hrms_require_scalar_input($input['reviewer_remarks'] ?? ($input['remarks'] ?? ''), 'reviewer remarks');
        $res = hrms_review_regularization_request($pdo, $reqId, $action, $remarks);
        echo json_encode([
            'success' => true,
            'message' => 'Regularization request #' . $reqId . ' ' . ($res['status'] ?? $action) . '.',
            'data'    => $res,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unsupported regularization action.']);
} catch (PDOException $e) {
    error_log('HRMS regularization API DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error while processing regularization request.']);
} catch (InvalidArgumentException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 500) ? $code : 422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 409);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('HRMS regularization API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to process regularization request.']);
}
