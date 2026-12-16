<?php
/**
 * PEPP ERP — HRMS In-App Notifications API (v1)
 * Strictly scoped to authenticated admin/staff recipient. Keeps unread count distinct from pending workflow counts.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
define('PEPP_SELF_SERVICE_HRMS', true);

require_once dirname(__DIR__, 3) . '/includes/api_guard.php';
require_once dirname(__DIR__, 3) . '/includes/hrms/hrms_notification_service.php';

header('Content-Type: application/json; charset=UTF-8');

if (empty($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true || empty($_SESSION['admin_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Authentication required.']);
    exit();
}

$adminId = (int)$_SESSION['admin_id'];
if (!hrms_is_current_admin_active($pdo)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Account inactive.']);
    exit();
}

$isEligibleStaff = function_exists('is_attendance_eligible_staff') && is_attendance_eligible_staff($pdo, $adminId);
$hasAnyHrmsAdmin = function_exists('can_hrms_any') && can_hrms_any(array_keys(hrms_permission_catalog()), $pdo, $adminId);
if (!$isEligibleStaff && !$hasAnyHrmsAdmin) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Access denied to HRMS notifications.']);
    exit();
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$rawBody = file_get_contents('php://input');
$jsonBody = ($rawBody !== false && trim($rawBody) !== '') ? json_decode($rawBody, true) : null;
$input = is_array($jsonBody) ? array_merge($_POST, $jsonBody) : $_POST;
$rawAction = $_GET['action'] ?? ($input['action'] ?? ($method === 'GET' ? 'list' : ''));
$action = is_scalar($rawAction) ? strtolower(trim((string)$rawAction)) : '';

try {
    if ($action === 'list') {
        api_require_get();
        $rawPage = hrms_require_scalar_input($_GET['page'] ?? '1', 'page', '1');
        $page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
        $data = hrms_list_notifications_for_admin($pdo, $adminId, [
            'unread_only' => hrms_require_scalar_input($_GET['unread_only'] ?? '', 'unread_only'),
            'category'    => hrms_require_scalar_input($_GET['category'] ?? '', 'category'),
        ], $page, 20);
        echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'mark_read') {
        api_require_post();
        if (!csrf_verify()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.']);
            exit();
        }
        $nid = hrms_strict_positive_int($input['id'] ?? ($input['notification_id'] ?? null), 'notification ID');
        $ok = hrms_mark_notification_read($pdo, $nid, $adminId);
        echo json_encode([
            'success' => $ok,
            'message' => $ok ? 'Notification marked as read.' : 'Notification not found.',
            'data'    => ['unread_count' => hrms_count_unread_notifications($pdo, $adminId)],
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'mark_all_read') {
        api_require_post();
        if (!csrf_verify()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.']);
            exit();
        }
        $cnt = hrms_mark_all_notifications_read($pdo, $adminId);
        echo json_encode([
            'success' => true,
            'message' => "Marked {$cnt} notifications as read.",
            'data'    => ['updated' => $cnt, 'unread_count' => hrms_count_unread_notifications($pdo, $adminId)],
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid notification action.']);
} catch (PDOException $e) {
    error_log('HRMS notifications API DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error while processing notifications request.']);
} catch (InvalidArgumentException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 500) ? $code : 422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('HRMS notifications API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to process notifications request.']);
}
