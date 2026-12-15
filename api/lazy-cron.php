<?php
/**
 * PEPP Learning — Non-Blocking Lazy Background Worker Endpoint
 * Triggered asynchronously after admin page load when the 30-second lazy-cron
 * cooldown has elapsed, keeping QueueProcessor / SMTP / Meta WhatsApp dispatches
 * completely off the HTML rendering critical path and releasing the session lock first.
 */

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

if (!is_admin_logged_in()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$csrf_token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!verify_csrf_token((string)$csrf_token)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'CSRF verification failed']);
    exit;
}

// Release PHP session file lock immediately so concurrent admin navigation is never blocked
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (file_exists(__DIR__ . '/../includes/reminders_helper.php')) {
    require_once __DIR__ . '/../includes/reminders_helper.php';
}

define('PEPP_LAZY_CRON_FUNCTIONS_ONLY', true);
require_once __DIR__ . '/../includes/admin_nav.php';

$ran = false;
if (function_exists('pepp_run_lazy_background_tasks')) {
    $ran = pepp_run_lazy_background_tasks($pdo);
}

echo json_encode(['success' => true, 'executed' => $ran]);

