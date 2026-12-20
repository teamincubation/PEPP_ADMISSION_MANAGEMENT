<?php
/**
 * Legacy endpoint retired under PEPP Course Fee Protection (OD-CF-10).
 * Verified zero internal callers, zero admin_activity_log hits across 103,597 rows,
 * and incompatible legacy schema references. Use student-approval.php / student-details.php instead.
 */
if (!headers_sent()) {
    http_response_code(410);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
}
error_log(sprintf(
    '[PEPP-RETIRED-API] Blocked request to retired endpoint api/delete-student.php from %s (%s)',
    $_SERVER['REMOTE_ADDR'] ?? 'unknown',
    $_SERVER['REQUEST_METHOD'] ?? 'CLI'
));
echo json_encode([
    'success' => false,
    'message' => 'This legacy endpoint has been retired.',
]);
exit;
