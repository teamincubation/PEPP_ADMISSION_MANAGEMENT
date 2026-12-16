<?php
/**
 * PEPP ERP — HRMS Append-Only Immutable Audit Logger
 *
 * Writes primary audit trails to `hrms_audit_logs` (zero DELETE/UPDATE methods)
 * and dual-writes summary telemetry to `admin_activity_log` via `log_activity_event()`.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (!function_exists('hrms_log_audit')) {
    function hrms_log_audit(PDO $pdo, array $event): ?int {
        $actor = function_exists('hrms_current_actor') ? hrms_current_actor() : [
            'admin_id' => isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null,
            'username' => (PHP_SAPI === 'cli' && empty($_SESSION['admin_logged_in'])) ? 'SYSTEM_CLI' : (string)($_SESSION['admin_username'] ?? 'System'),
            'role'     => (PHP_SAPI === 'cli' && empty($_SESSION['admin_logged_in'])) ? 'system' : (string)($_SESSION['admin_role'] ?? 'admin'),
        ];
        if (array_key_exists('actor_admin_id', $event)) {
            $actor['admin_id'] = ($event['actor_admin_id'] !== null && (int)$event['actor_admin_id'] > 0) ? (int)$event['actor_admin_id'] : null;
        }
        if (!empty($event['actor_username'])) {
            $actor['username'] = substr(trim((string)$event['actor_username']), 0, 100);
        }
        if (!empty($event['actor_role'])) {
            $actor['role'] = substr(trim((string)$event['actor_role']), 0, 30);
        }

        $entityType = substr(trim((string)($event['entity_type'] ?? 'hrms_general')), 0, 60);
        $entityId = isset($event['entity_id']) && $event['entity_id'] !== null ? (int)$event['entity_id'] : null;
        $employeeId = isset($event['employee_id']) && $event['employee_id'] !== null ? (int)$event['employee_id'] : null;
        $actionType = substr(trim((string)($event['action_type'] ?? 'hrms_update')), 0, 80);

        $beforeJson = null;
        if (array_key_exists('before', $event) && $event['before'] !== null) {
            $beforeJson = is_string($event['before'])
                ? $event['before']
                : json_encode($event['before'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $afterJson = null;
        if (array_key_exists('after', $event) && $event['after'] !== null) {
            $afterJson = is_string($event['after'])
                ? $event['after']
                : json_encode($event['after'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $reason = isset($event['reason']) && $event['reason'] !== '' ? trim((string)$event['reason']) : null;
        $ip = $event['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? null);
        $ua = substr((string)($event['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255) ?: null;
        $lat = (isset($event['latitude']) && is_numeric($event['latitude']) && is_finite((float)$event['latitude']))
            ? round((float)$event['latitude'], 8)
            : null;
        $lng = (isset($event['longitude']) && is_numeric($event['longitude']) && is_finite((float)$event['longitude']))
            ? round((float)$event['longitude'], 8)
            : null;
        $sessionRef = $_SESSION['session_ref'] ?? null;
        $now = date('Y-m-d H:i:s');

        $insertedId = null;

        try {
            $hasAuditTable = function_exists('pepp_table_exists')
                ? pepp_table_exists($pdo, 'hrms_audit_logs')
                : true;

            if ($hasAuditTable) {
                $stmt = $pdo->prepare(
                    "INSERT INTO hrms_audit_logs (
                        entity_type, entity_id, employee_id, action_type,
                        actor_admin_id, actor_username, actor_role,
                        before_json, after_json, reason,
                        ip_address, user_agent, latitude, longitude, session_id, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $entityType,
                    $entityId,
                    $employeeId,
                    $actionType,
                    $actor['admin_id'],
                    $actor['username'],
                    $actor['role'],
                    $beforeJson,
                    $afterJson,
                    $reason,
                    $ip,
                    $ua,
                    $lat,
                    $lng,
                    $sessionRef,
                    $now,
                ]);
                $idVal = (int)$pdo->lastInsertId();
                $insertedId = $idVal > 0 ? $idVal : null;
            }
        } catch (Throwable $e) {
            error_log('hrms_log_audit DB write failed: ' . $e->getMessage());
        }

        // Secondary dual-write to ERP-wide activity timeline (for operational correlation only)
        if (function_exists('log_activity_event') && empty($event['skip_activity_log'])) {
            $summary = trim((string)($event['summary'] ?? ''));
            if ($summary === '') {
                $summary = "{$actionType} on {$entityType}" . ($entityId !== null ? " #{$entityId}" : '');
            }
            $actType = (strpos($actionType, 'hrms_') === 0) ? $actionType : ('hrms_' . $actionType);
            $meta = [
                'hrms_audit_id' => $insertedId,
                'entity_type'   => $entityType,
                'entity_id'     => $entityId,
                'employee_id'   => $employeeId,
            ];
            if ($reason !== null) {
                $meta['reason'] = $reason;
            }

            log_activity_event($pdo, [
                'admin_username' => $actor['username'],
                'admin_id'       => $actor['admin_id'],
                'action_type'    => substr($actType, 0, 60),
                'details'        => $summary,
                'module'         => 'HRMS',
                'page'           => basename($_SERVER['SCRIPT_NAME'] ?? ''),
                'section'        => 'Attendance & HRMS',
                'target_type'    => $employeeId !== null ? 'employee' : $entityType,
                'target_id'      => $employeeId !== null ? (string)$employeeId : ($entityId !== null ? (string)$entityId : null),
                'metadata'       => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        }

        return $insertedId;
    }
}
