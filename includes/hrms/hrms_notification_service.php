<?php
/**
 * PEPP ERP — HRMS In-App Notifications Service (Phase 3)
 *
 * Reuses `hrms_notifications` table cleanly. Never stores raw GPS coordinates in notifications
 * and keeps unread notification counts strictly distinct from pending workflow approval counts.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (!function_exists('hrms_create_notification')) {
    function hrms_create_notification(PDO $pdo, array $payload): ?int {
        if (function_exists('hrms_schema_ready') && !hrms_schema_ready($pdo)) {
            return null;
        }
        $recipientAdminId = (int)($payload['recipient_admin_id'] ?? 0);
        if ($recipientAdminId <= 0) {
            return null;
        }

        $allowedCats = ['leave', 'overtime', 'regularization', 'payroll', 'attendance', 'correction', 'settings'];
        $category = trim((string)($payload['category'] ?? 'attendance'));
        if (!in_array($category, $allowedCats, true)) {
            $category = 'attendance';
        }

        $eventType = substr(trim((string)($payload['event_type'] ?? 'attendance_event')), 0, 60);
        $eventKey = substr(trim((string)($payload['event_key'] ?? '')), 0, 120);
        if ($eventKey === '') {
            try {
                $rand = bin2hex(random_bytes(8));
            } catch (Throwable $e) {
                $rand = uniqid('', true);
            }
            $eventKey = substr($eventType . ':' . $recipientAdminId . ':' . $rand, 0, 120);
        }

        $title = substr(trim((string)($payload['title'] ?? 'HRMS Notification')), 0, 200);
        $message = trim((string)($payload['message'] ?? ''));
        if ($message === '') {
            return null;
        }

        $recipientEmpId = isset($payload['recipient_employee_id']) && $payload['recipient_employee_id'] !== null
            ? (int)$payload['recipient_employee_id']
            : null;
        $entityType = isset($payload['entity_type']) && $payload['entity_type'] !== ''
            ? substr(trim((string)$payload['entity_type']), 0, 50)
            : null;
        $entityId = isset($payload['entity_id']) && $payload['entity_id'] !== null
            ? (int)$payload['entity_id']
            : null;
        $actionUrl = isset($payload['action_url']) && $payload['action_url'] !== ''
            ? substr(trim((string)$payload['action_url']), 0, 255)
            : null;
        $nowUtc = gmdate('Y-m-d H:i:s');

        try {
            $chk = $pdo->prepare("SELECT id FROM hrms_notifications WHERE recipient_admin_id = ? AND event_key = ? LIMIT 1");
            $chk->execute([$recipientAdminId, $eventKey]);
            $existingId = $chk->fetchColumn();
            if ($existingId) {
                return (int)$existingId;
            }

            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $ignoreKw = ($driver === 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
            $sql = "{$ignoreKw} INTO hrms_notifications (
                recipient_admin_id, recipient_employee_id, category, event_type, event_key,
                title, message, entity_type, entity_id, action_url, is_read, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)";
            $st = $pdo->prepare($sql);
            $st->execute([
                $recipientAdminId,
                $recipientEmpId,
                $category,
                $eventType,
                $eventKey,
                $title,
                $message,
                $entityType,
                $entityId,
                $actionUrl,
                $nowUtc,
            ]);
            $newId = ($st->rowCount() > 0) ? (int)$pdo->lastInsertId() : 0;
            if ($newId > 0) {
                return $newId;
            }
            $chk->execute([$recipientAdminId, $eventKey]);
            $id2 = $chk->fetchColumn();
            return $id2 ? (int)$id2 : null;
        } catch (Throwable $e) {
            error_log('hrms_create_notification failed: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('hrms_notify_staff')) {
    function hrms_notify_staff(
        PDO $pdo,
        int $employee_id,
        string $category,
        string $event_type,
        string $title,
        string $message,
        ?string $entity_type = null,
        ?int $entity_id = null,
        ?string $action_url = null,
        ?string $event_key = null
    ): ?int {
        if ($employee_id <= 0) {
            return null;
        }
        $st = $pdo->prepare(
            "SELECT e.admin_id, a.status AS admin_status
             FROM employees e
             INNER JOIN admins a ON a.id = e.admin_id
             WHERE e.id = ? LIMIT 1"
        );
        $st->execute([$employee_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['admin_id']) || ($row['admin_status'] ?? '') !== 'active') {
            return null;
        }
        return hrms_create_notification($pdo, [
            'recipient_admin_id'    => (int)$row['admin_id'],
            'recipient_employee_id' => $employee_id,
            'category'              => $category,
            'event_type'            => $event_type,
            'event_key'             => $event_key,
            'title'                 => $title,
            'message'               => $message,
            'entity_type'           => $entity_type,
            'entity_id'             => $entity_id,
            'action_url'            => $action_url,
        ]);
    }
}

if (!function_exists('hrms_notify_authorized_admins')) {
    /**
     * Notify active Super Admins and active Admins explicitly holding any listed permission in `hrms_admin_permissions`.
     * Never grants or notifies based on `admins.permissions = 'ALL'`.
     */
    function hrms_notify_authorized_admins(
        PDO $pdo,
        array $required_perms,
        string $category,
        string $event_type,
        string $title,
        string $message,
        ?string $entity_type = null,
        ?int $entity_id = null,
        ?string $action_url = null,
        ?string $event_key_prefix = null,
        ?int $exclude_admin_id = null
    ): int {
        if (!function_exists('hrms_schema_ready') || !hrms_schema_ready($pdo)) {
            return 0;
        }
        $catalog = function_exists('hrms_permission_catalog') ? hrms_permission_catalog() : [];
        $perms = [];
        foreach ($required_perms as $p) {
            $k = trim((string)$p);
            if (isset($catalog[$k])) {
                $perms[] = $k;
            }
        }

        try {
            if (!empty($perms)) {
                $ph = implode(',', array_fill(0, count($perms), '?'));
                $sql = "SELECT DISTINCT a.id
                        FROM admins a
                        LEFT JOIN hrms_admin_permissions hap ON hap.admin_id = a.id AND hap.permission_key IN ({$ph})
                        WHERE a.status = 'active' AND (a.role = 'super_admin' OR hap.admin_id IS NOT NULL)";
                $st = $pdo->prepare($sql);
                $st->execute($perms);
            } else {
                $st = $pdo->query("SELECT id FROM admins WHERE status = 'active' AND role = 'super_admin'");
            }
            $adminIds = $st ? $st->fetchAll(PDO::FETCH_COLUMN) : [];
        } catch (Throwable $e) {
            return 0;
        }

        $sent = 0;
        foreach ($adminIds as $aidRaw) {
            $aid = (int)$aidRaw;
            if ($aid <= 0 || ($exclude_admin_id !== null && $aid === $exclude_admin_id)) {
                continue;
            }
            $evKey = ($event_key_prefix !== null && $event_key_prefix !== '')
                ? substr($event_key_prefix . ':adm:' . $aid, 0, 120)
                : null;
            $created = hrms_create_notification($pdo, [
                'recipient_admin_id'    => $aid,
                'recipient_employee_id' => null,
                'category'              => $category,
                'event_type'            => $event_type,
                'event_key'             => $evKey,
                'title'                 => $title,
                'message'               => $message,
                'entity_type'           => $entity_type,
                'entity_id'             => $entity_id,
                'action_url'            => $action_url,
            ]);
            if ($created !== null) {
                $sent++;
            }
        }
        return $sent;
    }
}

if (!function_exists('hrms_count_unread_notifications')) {
    function hrms_count_unread_notifications(PDO $pdo, int $admin_id): int {
        if ($admin_id <= 0 || !hrms_schema_ready($pdo)) {
            return 0;
        }
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM hrms_notifications WHERE recipient_admin_id = ? AND is_read = 0");
            $st->execute([$admin_id]);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('hrms_list_notifications_for_admin')) {
    function hrms_list_notifications_for_admin(
        PDO $pdo,
        int $admin_id,
        array $filters = [],
        int $page = 1,
        int $per_page = 20
    ): array {
        $page = max(1, $page);
        $per_page = max(5, min(100, $per_page));
        $w = ['recipient_admin_id = ?'];
        $p = [$admin_id];

        if (filter_var($filters['unread_only'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $w[] = 'is_read = 0';
        }
        $cat = trim((string)($filters['category'] ?? ''));
        if ($cat !== '') {
            $w[] = 'category = ?';
            $p[] = $cat;
        }
        $whereSql = implode(' AND ', $w);

        $cntSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_notifications WHERE {$whereSql}");
        $cntSt->execute($p);
        $total = (int)$cntSt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $per_page));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $per_page;

        $st = $pdo->prepare(
            "SELECT * FROM hrms_notifications
             WHERE {$whereSql}
             ORDER BY is_read ASC, created_at DESC, id DESC
             LIMIT {$per_page} OFFSET {$offset}"
        );
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return [
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $per_page,
            'total_pages' => $totalPages,
            'unread_count'=> hrms_count_unread_notifications($pdo, $admin_id),
        ];
    }
}

if (!function_exists('hrms_mark_notification_read')) {
    function hrms_mark_notification_read(PDO $pdo, int $notification_id, int $admin_id): bool {
        if ($notification_id <= 0 || $admin_id <= 0) {
            return false;
        }
        $chk = $pdo->prepare("SELECT id, is_read FROM hrms_notifications WHERE id = ? AND recipient_admin_id = ? LIMIT 1");
        $chk->execute([$notification_id, $admin_id]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        if ((int)$row['is_read'] === 1) {
            return true;
        }
        $nowUtc = gmdate('Y-m-d H:i:s');
        $st = $pdo->prepare(
            "UPDATE hrms_notifications SET is_read = 1, read_at = COALESCE(read_at, ?)
             WHERE id = ? AND recipient_admin_id = ? AND is_read = 0"
        );
        $st->execute([$nowUtc, $notification_id, $admin_id]);
        return true;
    }
}

if (!function_exists('hrms_mark_all_notifications_read')) {
    function hrms_mark_all_notifications_read(PDO $pdo, int $admin_id): int {
        if ($admin_id <= 0) {
            return 0;
        }
        $nowUtc = gmdate('Y-m-d H:i:s');
        $st = $pdo->prepare(
            "UPDATE hrms_notifications SET is_read = 1, read_at = COALESCE(read_at, ?)
             WHERE recipient_admin_id = ? AND is_read = 0"
        );
        $st->execute([$nowUtc, $admin_id]);
        return $st->rowCount();
    }
}
