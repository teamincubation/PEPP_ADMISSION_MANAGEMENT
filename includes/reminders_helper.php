<?php
/**
 * PEPP Learning — Task Reminders & Accountability Module Helper Library
 * Authoritative backend service handling task management, life-cycle auditing,
 * assignment tracking, timer revalidations, and persistent notifications.
 *
 * TIMEZONE: All recurrence, midnight activation, overdue, and due-time logic
 * uses the authoritative ERP business timezone below. Browser timezone must
 * never determine server-side recurrence behavior.
 */
if (!defined('PEPP_ERP_TIMEZONE')) {
    define('PEPP_ERP_TIMEZONE', 'Asia/Kolkata');
}
date_default_timezone_set(PEPP_ERP_TIMEZONE);

if (!function_exists('admins_table_exists')) {
    function admins_table_exists(PDO $pdo): bool {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                return (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='admins'")->fetchColumn();
            } else {
                return (bool)$pdo->query("SHOW TABLES LIKE 'admins'")->fetchColumn();
            }
        } catch (Exception $e) {
            return false;
        }
    }
}

if (!function_exists('reminders_table_exists')) {
    function reminders_table_exists(PDO $pdo): bool {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                return (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='reminders'")->fetchColumn();
            } else {
                return (bool)$pdo->query("SHOW TABLES LIKE 'reminders'")->fetchColumn();
            }
        } catch (Exception $ex) {
            return false;
        }
    }
}

if (!function_exists('ensure_task_reminders_schema')) {
    function ensure_task_reminders_schema(PDO $pdo, bool $force = false): bool {
        static $checked_pdos = [];
        $pdoKey = spl_object_hash($pdo);
        if (isset($checked_pdos[$pdoKey]) && !$force) {
            return true;
        }

        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'mysql') {
                // 1. task_reminder_types
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `task_reminder_types` (
                        `id` INT AUTO_INCREMENT PRIMARY KEY,
                        `name` VARCHAR(100) NOT NULL,
                        `description` TEXT NULL,
                        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                        `created_by_admin_id` INT NULL,
                        `created_by_username` VARCHAR(100) NULL,
                        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        `updated_at` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
                        UNIQUE KEY `uniq_task_type_name` (`name`),
                        INDEX `idx_trt_status_name` (`is_active`, `name`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                ");

                // 2. Base reminders table creation / extension
                if (!$pdo->query("SHOW TABLES LIKE 'reminders'")->fetchColumn()) {
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS `reminders` (
                            `id` INT AUTO_INCREMENT PRIMARY KEY,
                            `title` VARCHAR(255) NOT NULL,
                            `notes` TEXT NULL,
                            `remind_at` DATETIME NOT NULL,
                            `status` VARCHAR(50) NOT NULL DEFAULT 'pending',
                            `created_by` VARCHAR(100) NULL,
                            `created_by_admin_id` INT NULL,
                            `created_by_username` VARCHAR(100) NULL,
                            `assigned_to` VARCHAR(100) NULL,
                            `assigned_to_admin_id` INT NULL,
                            `assigned_to_username` VARCHAR(100) NULL,
                            `assigned_by_admin_id` INT NULL,
                            `assigned_by_username` VARCHAR(100) NULL,
                            `assigned_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
                            `task_type_id` INT NULL,
                            `completed_at` DATETIME NULL,
                            `completed_by` VARCHAR(100) NULL,
                            `completed_by_admin_id` INT NULL,
                            `completed_by_username` VARCHAR(100) NULL,
                            `latest_remarks` TEXT NULL,
                            `email_sent` TINYINT(1) NOT NULL DEFAULT 0,
                            `last_status_updated_at` DATETIME NULL,
                            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                            `updated_at` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
                            INDEX `idx_rem_type` (`task_type_id`),
                            INDEX `idx_rem_assignee_status` (`assigned_to_admin_id`, `status`),
                            INDEX `idx_rem_creator` (`created_by_admin_id`, `status`),
                            INDEX `idx_rem_due_time` (`remind_at`, `status`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                    ");
                } else {
                    $requiredCols = [
                        'task_type_id' => "INT NULL",
                        'created_by_admin_id' => "INT NULL",
                        'created_by_username' => "VARCHAR(100) NULL",
                        'assigned_by_admin_id' => "INT NULL",
                        'assigned_by_username' => "VARCHAR(100) NULL",
                        'assigned_to_admin_id' => "INT NULL",
                        'assigned_to_username' => "VARCHAR(100) NULL",
                        'assigned_at' => "DATETIME NULL",
                        'completed_by_admin_id' => "INT NULL",
                        'completed_by_username' => "VARCHAR(100) NULL",
                        'completed_at' => "DATETIME NULL",
                        'latest_remarks' => "TEXT NULL",
                        'email_sent' => "TINYINT(1) NOT NULL DEFAULT 0",
                        'last_status_updated_at' => "DATETIME NULL",
                        // Recurrence columns
                        'recurrence_type' => "VARCHAR(20) NOT NULL DEFAULT 'none'",
                        'recurrence_weekdays' => "VARCHAR(50) NULL",
                        'recurrence_month_days' => "VARCHAR(100) NULL",
                        'recurrence_start_date' => "DATE NULL",
                        'recurrence_end_date' => "DATE NULL",
                        'recurrence_series_id' => "INT NULL",
                        'recurrence_stopped_at' => "DATETIME NULL",
                        'occurrence_date' => "DATE NULL",
                        'is_series_parent' => "TINYINT(1) NOT NULL DEFAULT 0",
                        // Soft delete columns
                        'deleted_at' => "DATETIME NULL",
                        'deleted_by_admin_id' => "INT NULL",
                        'deleted_by_username' => "VARCHAR(100) NULL"
                    ];
                    foreach ($requiredCols as $colName => $colDef) {
                        try {
                            $chk = $pdo->query("SHOW COLUMNS FROM `reminders` LIKE '{$colName}'")->fetch();
                            if (!$chk) {
                                $pdo->exec("ALTER TABLE `reminders` ADD COLUMN `{$colName}` {$colDef}");
                            }
                        } catch (Throwable $eCol) {}
                    }

                    try {
                        $statusCol = $pdo->query("SHOW COLUMNS FROM `reminders` LIKE 'status'")->fetch();
                        if ($statusCol && strpos(strtolower((string)$statusCol['Type']), 'enum') !== false) {
                            $pdo->exec("ALTER TABLE `reminders` MODIFY COLUMN `status` VARCHAR(50) NOT NULL DEFAULT 'pending'");
                        }
                    } catch (Throwable $eStat) {}

                    $indexesToCreate = [
                        'idx_rem_type' => 'ALTER TABLE `reminders` ADD INDEX `idx_rem_type` (`task_type_id`)',
                        'idx_rem_assignee_status' => 'ALTER TABLE `reminders` ADD INDEX `idx_rem_assignee_status` (`assigned_to_admin_id`, `status`)',
                        'idx_rem_creator' => 'ALTER TABLE `reminders` ADD INDEX `idx_rem_creator` (`created_by_admin_id`, `status`)',
                        'idx_rem_due_time' => 'ALTER TABLE `reminders` ADD INDEX `idx_rem_due_time` (`remind_at`, `status`)',
                        'idx_rem_series' => 'ALTER TABLE `reminders` ADD INDEX `idx_rem_series` (`recurrence_series_id`)',
                        'idx_rem_occurrence' => 'ALTER TABLE `reminders` ADD INDEX `idx_rem_occurrence` (`occurrence_date`)',
                        'idx_rem_parent' => 'ALTER TABLE `reminders` ADD INDEX `idx_rem_parent` (`is_series_parent`, `recurrence_type`)',
                        'idx_rem_status' => 'ALTER TABLE `reminders` ADD INDEX `idx_rem_status` (`status`)',
                        'idx_rem_deleted' => 'ALTER TABLE `reminders` ADD INDEX `idx_rem_deleted` (`deleted_at`)'
                    ];
                    foreach ($indexesToCreate as $idxName => $alterSql) {
                        try {
                            $idxChk = $pdo->query("SHOW INDEX FROM `reminders` WHERE Key_name = '{$idxName}'")->fetch();
                            if (!$idxChk) {
                                $pdo->exec($alterSql);
                            }
                        } catch (Throwable $eIdx) {}
                    }

                    // Concurrency-safe unique constraint: one occurrence per (series, date)
                    try {
                        $ukChk = $pdo->query("SHOW INDEX FROM `reminders` WHERE Key_name = 'uniq_series_occurrence'")->fetch();
                        if (!$ukChk) {
                            $pdo->exec("ALTER TABLE `reminders` ADD UNIQUE KEY `uniq_series_occurrence` (`recurrence_series_id`, `occurrence_date`)");
                        }
                    } catch (Throwable $eUk) {}
                }

                // 3. task_reminder_assignments
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `task_reminder_assignments` (
                        `id` INT AUTO_INCREMENT PRIMARY KEY,
                        `task_id` INT NOT NULL,
                        `assigned_by_admin_id` INT NULL,
                        `assigned_by_username` VARCHAR(100) NULL,
                        `assigned_to_admin_id` INT NULL,
                        `assigned_to_username` VARCHAR(100) NULL,
                        `assigned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        `ended_at` DATETIME NULL,
                        `is_current` TINYINT(1) NOT NULL DEFAULT 1,
                        INDEX `idx_tra_task` (`task_id`, `is_current`),
                        INDEX `idx_tra_assignee` (`assigned_to_admin_id`, `is_current`),
                        INDEX `idx_tra_assigned_by` (`assigned_by_admin_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                ");

                // 4. task_reminder_status_history
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `task_reminder_status_history` (
                        `id` INT AUTO_INCREMENT PRIMARY KEY,
                        `task_id` INT NOT NULL,
                        `event_type` VARCHAR(50) NOT NULL,
                        `old_status` VARCHAR(50) NULL,
                        `new_status` VARCHAR(50) NULL,
                        `changed_by_admin_id` INT NULL,
                        `changed_by_username` VARCHAR(100) NULL,
                        `remarks` TEXT NULL,
                        `details_json` TEXT NULL,
                        `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        INDEX `idx_trsh_task_time` (`task_id`, `changed_at`),
                        INDEX `idx_trsh_event` (`event_type`),
                        INDEX `idx_trsh_changed_by` (`changed_by_admin_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                ");

                // 5. task_reminder_notifications
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `task_reminder_notifications` (
                        `id` INT AUTO_INCREMENT PRIMARY KEY,
                        `task_id` INT NOT NULL,
                        `recipient_admin_id` INT NULL,
                        `recipient_username` VARCHAR(64) NOT NULL,
                        `sender_admin_id` INT NULL,
                        `sender_username` VARCHAR(64) NULL,
                        `notification_type` VARCHAR(32) NOT NULL,
                        `event_key` VARCHAR(64) NOT NULL,
                        `message` TEXT NULL,
                        `is_read` TINYINT(1) NOT NULL DEFAULT 0,
                        `is_dismissed` TINYINT(1) NOT NULL DEFAULT 0,
                        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        `read_at` DATETIME NULL,
                        UNIQUE KEY `uniq_task_event_notif` (`task_id`, `recipient_username`, `notification_type`, `event_key`),
                        INDEX `idx_trn_recipient_unread` (`recipient_username`, `is_read`, `created_at`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                ");

                // 6. Seed initial task types
                $cntTypes = (int)$pdo->query("SELECT COUNT(*) FROM `task_reminder_types`")->fetchColumn();
                if ($cntTypes === 0) {
                    $pdo->exec("
                        INSERT IGNORE INTO `task_reminder_types` (`name`, `description`, `is_active`, `created_by_username`, `created_at`) VALUES
                        ('Daily Task Reminder', 'Routine daily reminders and operational duties', 1, 'System', NOW()),
                        ('Mentoring', 'Student academic mentoring, progress review and counseling sessions', 1, 'System', NOW()),
                        ('Session Scheduling', 'Scheduling online batches, faculty lectures, and mega tests', 1, 'System', NOW()),
                        ('Student Follow-up', 'Calling students regarding admission, attendance, and general queries', 1, 'System', NOW()),
                        ('Payment Follow-up', 'Fee installment recovery, payment verification, and voucher review', 1, 'System', NOW()),
                        ('Academic Task', 'Curriculum planning, question paper design, and study material uploads', 1, 'System', NOW()),
                        ('Administrative Task', 'Office paperwork, certificate generation, and staff coordination', 1, 'System', NOW()),
                        ('Meeting', 'Internal staff, academic committee, and management meetings', 1, 'System', NOW()),
                        ('Documentation', 'Student records, onboarding verifications, and compliance filing', 1, 'System', NOW()),
                        ('General Task', 'General administrative task and miscellaneous reminders', 1, 'System', NOW()),
                        ('Other', 'Custom tasks not covered in standard categories', 1, 'System', NOW());
                    ");
                }

                // 7. In-place backfill for legacy reminders
                $generalTypeId = (int)$pdo->query("SELECT `id` FROM `task_reminder_types` WHERE `name` = 'General Task' LIMIT 1")->fetchColumn();
                if ($generalTypeId > 0) {
                    $pdo->exec("UPDATE `reminders` SET `task_type_id` = {$generalTypeId} WHERE `task_type_id` IS NULL");
                }
                $pdo->exec("UPDATE `reminders` SET `created_by_username` = `created_by` WHERE `created_by_username` IS NULL AND `created_by` IS NOT NULL");
                $pdo->exec("UPDATE `reminders` SET `assigned_to_username` = `assigned_to` WHERE `assigned_to_username` IS NULL AND `assigned_to` IS NOT NULL");
                $pdo->exec("UPDATE `reminders` SET `assigned_by_username` = `created_by` WHERE `assigned_by_username` IS NULL AND `created_by` IS NOT NULL");
                $pdo->exec("UPDATE `reminders` SET `completed_by_username` = `completed_by` WHERE `completed_by_username` IS NULL AND `completed_by` IS NOT NULL");

                try {
                    if ($pdo->query("SHOW TABLES LIKE 'admins'")->fetchColumn()) {
                        $admins = $pdo->query("SELECT id, username FROM admins")->fetchAll(PDO::FETCH_ASSOC);
                        $stmtUpdCreator = $pdo->prepare("UPDATE reminders SET created_by_admin_id = ? WHERE created_by_admin_id IS NULL AND created_by_username = ?");
                        $stmtUpdAssignee = $pdo->prepare("UPDATE reminders SET assigned_to_admin_id = ? WHERE assigned_to_admin_id IS NULL AND assigned_to_username = ?");
                        $stmtUpdAssigner = $pdo->prepare("UPDATE reminders SET assigned_by_admin_id = ? WHERE assigned_by_admin_id IS NULL AND assigned_by_username = ?");
                        $stmtUpdCompleter = $pdo->prepare("UPDATE reminders SET completed_by_admin_id = ? WHERE completed_by_admin_id IS NULL AND completed_by_username = ?");
                        foreach ($admins as $adm) {
                            $stmtUpdCreator->execute([$adm['id'], $adm['username']]);
                            $stmtUpdAssignee->execute([$adm['id'], $adm['username']]);
                            $stmtUpdAssigner->execute([$adm['id'], $adm['username']]);
                            $stmtUpdCompleter->execute([$adm['id'], $adm['username']]);
                        }
                    }
                } catch (Throwable $eAdm) {}

                try {
                    $pdo->exec("
                        INSERT IGNORE INTO `task_reminder_assignments` (`task_id`, `assigned_by_admin_id`, `assigned_by_username`, `assigned_to_admin_id`, `assigned_to_username`, `assigned_at`, `is_current`)
                        SELECT r.`id`, r.`created_by_admin_id`, r.`created_by_username`, r.`assigned_to_admin_id`, r.`assigned_to_username`, COALESCE(r.`created_at`, NOW()), 1
                        FROM `reminders` r
                        WHERE NOT EXISTS (SELECT 1 FROM `task_reminder_assignments` tra WHERE tra.`task_id` = r.`id`);
                    ");
                    $pdo->exec("
                        INSERT IGNORE INTO `task_reminder_status_history` (`task_id`, `event_type`, `old_status`, `new_status`, `changed_by_admin_id`, `changed_by_username`, `remarks`, `changed_at`)
                        SELECT r.`id`, 'CREATED', NULL, r.`status`, r.`created_by_admin_id`, 'SYSTEM MIGRATION', 'Initial migration from legacy reminders', COALESCE(r.`created_at`, NOW())
                        FROM `reminders` r
                        WHERE NOT EXISTS (SELECT 1 FROM `task_reminder_status_history` trsh WHERE trsh.`task_id` = r.`id`);
                    ");
                } catch (Throwable $eHist) {}
            } else {
                // SQLite compatibility for tests
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `reminders` (
                        `id` INTEGER PRIMARY KEY AUTOINCREMENT,
                        `title` VARCHAR(255) NOT NULL,
                        `notes` TEXT NULL,
                        `remind_at` DATETIME NOT NULL,
                        `status` VARCHAR(50) NOT NULL DEFAULT 'pending',
                        `created_by` VARCHAR(100) NULL,
                        `created_by_admin_id` INTEGER NULL,
                        `created_by_username` VARCHAR(100) NULL,
                        `assigned_to` VARCHAR(100) NULL,
                        `assigned_to_admin_id` INTEGER NULL,
                        `assigned_to_username` VARCHAR(100) NULL,
                        `assigned_by_admin_id` INTEGER NULL,
                        `assigned_by_username` VARCHAR(100) NULL,
                        `assigned_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                        `task_type_id` INTEGER NULL,
                        `completed_at` DATETIME NULL,
                        `completed_by` VARCHAR(100) NULL,
                        `completed_by_admin_id` INTEGER NULL,
                        `completed_by_username` VARCHAR(100) NULL,
                        `latest_remarks` TEXT NULL,
                        `email_sent` INTEGER NOT NULL DEFAULT 0,
                        `last_status_updated_at` DATETIME NULL,
                        `recurrence_type` VARCHAR(10) NOT NULL DEFAULT 'none',
                        `recurrence_weekdays` VARCHAR(20) NULL,
                        `recurrence_month_days` VARCHAR(50) NULL,
                        `recurrence_start_date` DATE NULL,
                        `recurrence_end_date` DATE NULL,
                        `recurrence_series_id` INTEGER NULL,
                        `recurrence_stopped_at` DATETIME NULL,
                        `occurrence_date` DATE NULL,
                        `is_series_parent` INTEGER NOT NULL DEFAULT 0,
                        `deleted_at` DATETIME NULL,
                        `deleted_by_admin_id` INTEGER NULL,
                        `deleted_by_username` VARCHAR(100) NULL,
                        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                        `updated_at` DATETIME NULL
                    );
                    CREATE TABLE IF NOT EXISTS `task_reminder_types` (
                        `id` INTEGER PRIMARY KEY AUTOINCREMENT,
                        `name` VARCHAR(100) NOT NULL UNIQUE,
                        `description` TEXT NULL,
                        `is_active` INTEGER NOT NULL DEFAULT 1,
                        `created_by_admin_id` INTEGER NULL,
                        `created_by_username` VARCHAR(100) NULL,
                        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                        `updated_at` DATETIME NULL
                    );
                    CREATE TABLE IF NOT EXISTS `task_reminder_assignments` (
                        `id` INTEGER PRIMARY KEY AUTOINCREMENT,
                        `task_id` INTEGER NOT NULL,
                        `assigned_by_admin_id` INTEGER NULL,
                        `assigned_by_username` VARCHAR(100) NULL,
                        `assigned_to_admin_id` INTEGER NULL,
                        `assigned_to_username` VARCHAR(100) NULL,
                        `assigned_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                        `ended_at` DATETIME NULL,
                        `is_current` INTEGER NOT NULL DEFAULT 1
                    );
                    CREATE TABLE IF NOT EXISTS `task_reminder_status_history` (
                        `id` INTEGER PRIMARY KEY AUTOINCREMENT,
                        `task_id` INTEGER NOT NULL,
                        `event_type` VARCHAR(50) NOT NULL,
                        `old_status` VARCHAR(50) NULL,
                        `new_status` VARCHAR(50) NULL,
                        `changed_by_admin_id` INTEGER NULL,
                        `changed_by_username` VARCHAR(100) NULL,
                        `remarks` TEXT NULL,
                        `details_json` TEXT NULL,
                        `changed_at` DATETIME DEFAULT CURRENT_TIMESTAMP
                    );
                    CREATE TABLE IF NOT EXISTS `task_reminder_notifications` (
                        `id` INTEGER PRIMARY KEY AUTOINCREMENT,
                        `task_id` INTEGER NOT NULL,
                        `recipient_admin_id` INTEGER NULL,
                        `recipient_username` VARCHAR(64) NOT NULL,
                        `sender_admin_id` INTEGER NULL,
                        `sender_username` VARCHAR(64) NULL,
                        `notification_type` VARCHAR(32) NOT NULL,
                        `event_key` VARCHAR(64) NOT NULL,
                        `message` TEXT NULL,
                        `is_read` INTEGER NOT NULL DEFAULT 0,
                        `is_dismissed` INTEGER NOT NULL DEFAULT 0,
                        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                        `read_at` DATETIME NULL
                    );
                ");

                // SQLite: Upgrade existing reminders table with missing columns
                $sqliteCols = [
                    'task_type_id' => "INTEGER NULL",
                    'created_by_admin_id' => "INTEGER NULL",
                    'created_by_username' => "VARCHAR(100) NULL",
                    'assigned_by_admin_id' => "INTEGER NULL",
                    'assigned_by_username' => "VARCHAR(100) NULL",
                    'assigned_to_admin_id' => "INTEGER NULL",
                    'assigned_to_username' => "VARCHAR(100) NULL",
                    'assigned_at' => "DATETIME NULL",
                    'completed_by_admin_id' => "INTEGER NULL",
                    'completed_by_username' => "VARCHAR(100) NULL",
                    'completed_at' => "DATETIME NULL",
                    'latest_remarks' => "TEXT NULL",
                    'email_sent' => "INTEGER NOT NULL DEFAULT 0",
                    'last_status_updated_at' => "DATETIME NULL",
                    // Recurrence columns
                    'recurrence_type' => "VARCHAR(20) NOT NULL DEFAULT 'none'",
                    'recurrence_weekdays' => "VARCHAR(50) NULL",
                    'recurrence_month_days' => "VARCHAR(100) NULL",
                    'recurrence_start_date' => "DATE NULL",
                    'recurrence_end_date' => "DATE NULL",
                    'recurrence_series_id' => "INTEGER NULL",
                    'recurrence_stopped_at' => "DATETIME NULL",
                    'occurrence_date' => "DATE NULL",
                    'is_series_parent' => "INTEGER NOT NULL DEFAULT 0",
                    // Soft delete columns
                    'deleted_at' => "DATETIME NULL",
                    'deleted_by_admin_id' => "INTEGER NULL",
                    'deleted_by_username' => "VARCHAR(100) NULL"
                ];
                foreach ($sqliteCols as $colName => $colDef) {
                    try {
                        $pdo->query("SELECT `{$colName}` FROM `reminders` LIMIT 1");
                    } catch (Exception $eSqliteCol) {
                        try {
                            $pdo->exec("ALTER TABLE `reminders` ADD COLUMN `{$colName}` {$colDef}");
                        } catch (Exception $eAdd) {}
                    }
                }

                // SQLite: Concurrency-safe unique index for occurrences
                try {
                    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS `uniq_series_occurrence` ON `reminders` (`recurrence_series_id`, `occurrence_date`)");
                } catch (Throwable $eSqliteIdx) {}

                // Seed SQLite default types
                $cnt = (int)$pdo->query("SELECT COUNT(*) FROM `task_reminder_types`")->fetchColumn();
                if ($cnt === 0) {
                    $defaultTypes = [
                        ['Daily Task Reminder', 'Routine daily reminders and operational duties'],
                        ['Mentoring', 'Student academic mentoring, progress review and counseling sessions'],
                        ['Session Scheduling', 'Scheduling online batches, faculty lectures, and mega tests'],
                        ['Student Follow-up', 'Calling students regarding admission, attendance, and general queries'],
                        ['Payment Follow-up', 'Fee installment recovery, payment verification, and voucher review'],
                        ['Academic Task', 'Curriculum planning, question paper design, and study material uploads'],
                        ['Administrative Task', 'Office paperwork, certificate generation, and staff coordination'],
                        ['Meeting', 'Internal staff, academic committee, and management meetings'],
                        ['Documentation', 'Student records, onboarding verifications, and compliance filing'],
                        ['General Task', 'General administrative task and miscellaneous reminders'],
                        ['Other', 'Custom tasks not covered in standard categories']
                    ];
                    $stmtIns = $pdo->prepare("INSERT OR IGNORE INTO `task_reminder_types` (`name`, `description`, `is_active`, `created_by_username`, `created_at`) VALUES (?, ?, 1, 'System', datetime('now'))");
                    foreach ($defaultTypes as $dt) {
                        $stmtIns->execute([$dt[0], $dt[1]]);
                    }
                }
            }

            $checked_pdos[$pdoKey] = true;
            return true;
        } catch (Throwable $e) {
            error_log("ensure_task_reminders_schema error: " . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('task_reminders_ensure_schema')) {
    function task_reminders_ensure_schema(PDO $pdo): void {
        ensure_task_reminders_schema($pdo);
    }
}

/**
 * Resolve admin identity (both ID and Username).
 */
function task_reminder_get_admin_identity(PDO $pdo, ?string $username = null, ?int $admin_id = null): array {
    $resolved = [
        'id' => $admin_id ?? 0,
        'username' => $username ?? '',
        'full_name' => $username ?? 'System Admin',
        'role' => 'admin',
        'status' => 'active'
    ];

    if (!admins_table_exists($pdo)) {
        return $resolved;
    }

    try {
        if ($admin_id && $admin_id > 0) {
            $stmt = $pdo->prepare("SELECT id, username, full_name, role, status FROM admins WHERE id = ? LIMIT 1");
            $stmt->execute([$admin_id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return [
                    'id' => (int)$row['id'],
                    'username' => $row['username'],
                    'full_name' => $row['full_name'] ?: $row['username'],
                    'role' => $row['role'] ?? 'admin',
                    'status' => $row['status'] ?? 'active'
                ];
            }
        } elseif (!empty($username)) {
            $stmt = $pdo->prepare("SELECT id, username, full_name, role, status FROM admins WHERE username = ? LIMIT 1");
            $stmt->execute([$username]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return [
                    'id' => (int)$row['id'],
                    'username' => $row['username'],
                    'full_name' => $row['full_name'] ?: $row['username'],
                    'role' => $row['role'] ?? 'admin',
                    'status' => $row['status'] ?? 'active'
                ];
            }
        }
    } catch (Exception $e) {
        error_log("task_reminder_get_admin_identity error: " . $e->getMessage());
    }

    return $resolved;
}

/**
 * Task Types Management Functions
 */
function task_types_get_all(PDO $pdo, bool $only_active = true): array {
    task_reminders_ensure_schema($pdo);
    try {
        $sql = "SELECT id, name, description, is_active, created_by_username, created_at FROM task_reminder_types";
        if ($only_active) {
            $sql .= " WHERE is_active = 1";
        }
        $sql .= " ORDER BY name ASC";
        $stmt = $pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        error_log("task_types_get_all error: " . $e->getMessage());
        return [];
    }
}

function task_types_get_by_id(PDO $pdo, int $id): ?array {
    try {
        $stmt = $pdo->prepare("SELECT * FROM task_reminder_types WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Exception $e) {
        error_log("task_types_get_by_id error: " . $e->getMessage());
        return null;
    }
}

function task_types_save(PDO $pdo, array $data, ?int $admin_id, string $username): array {
    task_reminders_ensure_schema($pdo);
    $id = isset($data['id']) ? (int)$data['id'] : 0;
    $name = trim($data['name'] ?? '');
    $description = trim($data['description'] ?? '');
    $is_active = isset($data['is_active']) ? (int)(bool)$data['is_active'] : 1;

    if ($name === '') {
        return ['success' => false, 'message' => 'Task Type name is required.'];
    }

    // Normalized uniqueness check: LOWER(TRIM(name))
    try {
        $chkSql = "SELECT id, name FROM task_reminder_types WHERE LOWER(TRIM(name)) = LOWER(?)";
        if ($id > 0) {
            $chkSql .= " AND id != " . (int)$id;
        }
        $chkSql .= " LIMIT 1";
        $stmtChk = $pdo->prepare($chkSql);
        $stmtChk->execute([$name]);
        if ($stmtChk->fetch()) {
            return ['success' => false, 'message' => 'A Task Type with this name already exists.'];
        }

        $now = date('Y-m-d H:i:s');
        if ($id > 0) {
            $stmt = $pdo->prepare("UPDATE task_reminder_types SET name = ?, description = ?, is_active = ?, updated_at = ? WHERE id = ?");
            $stmt->execute([$name, $description, $is_active, $now, $id]);
            return ['success' => true, 'id' => $id, 'message' => 'Task Type updated successfully.'];
        } else {
            $stmt = $pdo->prepare("INSERT INTO task_reminder_types (name, description, is_active, created_by_admin_id, created_by_username, created_at) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$name, $description, $is_active, $admin_id, $username, $now]);
            $newId = (int)$pdo->lastInsertId();
            return ['success' => true, 'id' => $newId, 'message' => 'Task Type created successfully.'];
        }
    } catch (Exception $e) {
        error_log("task_types_save error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Database error: ' . $e->getMessage()];
    }
}

function task_types_toggle_active(PDO $pdo, int $id, bool $is_active): bool {
    try {
        $now = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("UPDATE task_reminder_types SET is_active = ?, updated_at = ? WHERE id = ?");
        return $stmt->execute([(int)$is_active, $now, $id]);
    } catch (Exception $e) {
        error_log("task_types_toggle_active error: " . $e->getMessage());
        return false;
    }
}

function task_types_usage_count(PDO $pdo, int $id): int {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM reminders WHERE task_type_id = ?");
        $stmt->execute([$id]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Task Reminders — Lightweight Header Summary
 * Operational counts (pending, overdue, due_task_ids) are strictly scoped to tasks assigned
 * to the logged-in admin for both Normal Admins and Super Admins.
 */
function task_reminders_get_summary(PDO $pdo, int $admin_id, string $admin_username, bool $is_super_admin = false): array {
    task_reminders_ensure_schema($pdo);
    $res = [
        'pending_count' => 0,
        'overdue_count' => 0,
        'in_progress_count' => 0,
        'actionable_count' => 0,
        'due_count' => 0,
        'assigned_by_me_pending' => 0,
        'new_notifications' => 0,
        'unread_completions_count' => 0,
        'due_task_ids' => [],
        'server_time' => date('Y-m-d H:i:s'),
        'is_super_admin' => $is_super_admin
    ];

    if (!reminders_table_exists($pdo)) {
        return $res;
    }

    try {
        $now = time();

        // 1. Operational counts: Strictly tasks currently assigned to the logged-in admin (Assignee only)
        $sql = "SELECT id, remind_at, status FROM reminders
                WHERE status IN ('pending', 'in_progress')
                AND (is_series_parent = 0 OR is_series_parent IS NULL)
                AND (assigned_to_admin_id = ? OR ((assigned_to_admin_id IS NULL OR assigned_to_admin_id = 0) AND (assigned_to_username = ? OR assigned_to = ? OR assigned_to = '__ALL__')))";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$admin_id, $admin_username, $admin_username]);
        $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($tasks as $t) {
            $remindTime = strtotime($t['remind_at']);
            $isOverdue = ($remindTime < $now);

            if ($t['status'] === 'in_progress') {
                $res['in_progress_count']++;
            } else {
                $res['pending_count']++;
            }

            if ($isOverdue) {
                $res['overdue_count']++;
            }

            if ($remindTime <= $now) {
                $res['due_count']++;
                $res['due_task_ids'][] = (int)$t['id'];
            }
        }
        $res['actionable_count'] = $res['pending_count'] + $res['in_progress_count'];

        // 2. Monitoring delegation count
        if ($is_super_admin) {
            // Super Admin monitoring oversight count
            $stmtAssigned = $pdo->query("SELECT COUNT(*) FROM reminders
                WHERE status IN ('pending', 'in_progress')
                AND (is_series_parent = 0 OR is_series_parent IS NULL)");
            $res['assigned_by_me_pending'] = (int)$stmtAssigned->fetchColumn();
        } else {
            // Normal Admin: Delegated by this admin as actual assigner
            $stmtAssigned = $pdo->prepare("SELECT COUNT(*) FROM reminders
                WHERE status IN ('pending', 'in_progress')
                AND (is_series_parent = 0 OR is_series_parent IS NULL)
                AND (assigned_by_admin_id = ? OR ((assigned_by_admin_id IS NULL OR assigned_by_admin_id = 0) AND (assigned_by_username = ? OR ((assigned_by_username IS NULL OR assigned_by_username = '') AND (created_by_admin_id = ? OR created_by_username = ?)))))
                AND (assigned_to_admin_id != ? OR ((assigned_to_admin_id IS NULL OR assigned_to_admin_id = 0) AND assigned_to_username != ? AND assigned_to != ?))");
            $stmtAssigned->execute([
                $admin_id, $admin_username, $admin_id, $admin_username,
                $admin_id, $admin_username, $admin_username
            ]);
            $res['assigned_by_me_pending'] = (int)$stmtAssigned->fetchColumn();
        }

        // 3. Unread notifications for this admin
        try {
            $stmtNotif = $pdo->prepare("SELECT COUNT(*) FROM task_reminder_notifications
                WHERE (recipient_admin_id = ? OR (recipient_admin_id IS NULL AND recipient_username = ?)) AND is_read = 0");
            $stmtNotif->execute([$admin_id, $admin_username]);
            $res['new_notifications'] = (int)$stmtNotif->fetchColumn();

            // Unread completion notifications specifically
            $stmtCompNotif = $pdo->prepare("SELECT COUNT(*) FROM task_reminder_notifications
                WHERE (recipient_admin_id = ? OR (recipient_admin_id IS NULL AND recipient_username = ?))
                AND notification_type = 'TASK_COMPLETED'
                AND is_read = 0");
            $stmtCompNotif->execute([$admin_id, $admin_username]);
            $res['unread_completions_count'] = (int)$stmtCompNotif->fetchColumn();
        } catch (Exception $eN) {}

    } catch (Exception $e) {
        error_log("task_reminders_get_summary error: " . $e->getMessage());
    }

    return $res;
}

/**
 * Authoritative Server Due Verification
 * Checks if a specific task is genuinely due, pending/in_progress, and assigned to the current admin.
 * Operational due alerts strictly belong to the current assignee (no blanket Super Admin bypass).
 */
function task_reminders_verify_due_alert(PDO $pdo, int $task_id, int $admin_id, string $admin_username, bool $is_super_admin = false): ?array {
    task_reminders_ensure_schema($pdo);
    if (!reminders_table_exists($pdo) || $task_id <= 0) {
        return null;
    }

    try {
        $nowDate = date('Y-m-d H:i:s');
        $sql = "SELECT r.*, tt.name as task_type_name
                FROM reminders r
                LEFT JOIN task_reminder_types tt ON tt.id = r.task_type_id
                WHERE r.id = ?
                AND r.status IN ('pending', 'in_progress')
                AND (r.is_series_parent = 0 OR r.is_series_parent IS NULL)
                AND r.remind_at <= ?
                AND (r.assigned_to_admin_id = ? OR (r.assigned_to_admin_id IS NULL AND (r.assigned_to_username = ? OR r.assigned_to = ? OR r.assigned_to = '__ALL__')))
                LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$task_id, $nowDate, $admin_id, $admin_username, $admin_username]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$task) {
            return null;
        }

        // Format task for popup display
        $task['is_overdue'] = (strtotime($task['remind_at']) < time());
        $task['display_status'] = $task['is_overdue'] ? 'overdue' : $task['status'];
        $task['formatted_due'] = date('d M Y, h:i A', strtotime($task['remind_at']));
        $task['task_type_name'] = $task['task_type_name'] ?: 'General Task';

        return $task;
    } catch (Exception $e) {
        error_log("task_reminders_verify_due_alert error: " . $e->getMessage());
        return null;
    }
}

/**
 * List "My Tasks" for current logged-in admin with derived overdue state & date filters.
 */
function task_reminders_list_my_tasks(PDO $pdo, int $admin_id, string $admin_username, array $filters = [], bool $is_super_admin = false): array {
    task_reminders_ensure_schema($pdo);
    if (!reminders_table_exists($pdo)) {
        return [];
    }

    try {
        $nowDate = date('Y-m-d H:i:s');
        $todayDate = date('Y-m-d');
        $tomorrowDate = date('Y-m-d', strtotime('+1 day'));
        $mondayThisWeek = date('Y-m-d', strtotime('monday this week'));
        $sundayThisWeek = date('Y-m-d', strtotime('sunday this week'));

        $where = ["(r.is_series_parent = 0 OR r.is_series_parent IS NULL)", "r.status != 'deleted'"];
        $params = [];

        if ($is_super_admin && !empty($filters['all_tasks'])) {
            // Global tasks for Super Admin if explicitly requested
        } else {
            // Strictly assigned to current admin
            $where[] = "(r.assigned_to_admin_id = ? OR ((r.assigned_to_admin_id IS NULL OR r.assigned_to_admin_id = 0) AND (r.assigned_to_username = ? OR r.assigned_to = ? OR r.assigned_to = '__ALL__')))";
            $params[] = $admin_id;
            $params[] = $admin_username;
            $params[] = $admin_username;
        }

        // Filter by status tab if given
        $status_filter = strtolower(trim($filters['status'] ?? ''));
        if ($status_filter === 'pending') {
            $where[] = "r.status = 'pending'";
        } elseif ($status_filter === 'upcoming') {
            $where[] = "r.status = 'pending' AND r.remind_at >= '{$nowDate}'";
        } elseif ($status_filter === 'in_progress') {
            $where[] = "r.status = 'in_progress'";
        } elseif ($status_filter === 'overdue') {
            $where[] = "r.status IN ('pending', 'in_progress') AND r.remind_at < '{$nowDate}'";
        } elseif ($status_filter === 'completed') {
            $where[] = "r.status = 'completed'";
        } elseif ($status_filter === 'cancelled') {
            $where[] = "r.status = 'cancelled'";
        } elseif ($status_filter === 'active') {
            $where[] = "r.status IN ('pending', 'in_progress')";
        }

        if (!empty($filters['task_type_id'])) {
            $where[] = "r.task_type_id = ?";
            $params[] = (int)$filters['task_type_id'];
        }

        // Apply Date Filters (Today, Tomorrow, This Week, Overdue, Custom)
        $date_preset = strtolower(trim($filters['date_preset'] ?? $filters['date_filter'] ?? ''));
        if ($date_preset === 'today') {
            $where[] = "r.remind_at >= '{$todayDate} 00:00:00' AND r.remind_at <= '{$todayDate} 23:59:59'";
        } elseif ($date_preset === 'tomorrow') {
            $where[] = "r.remind_at >= '{$tomorrowDate} 00:00:00' AND r.remind_at <= '{$tomorrowDate} 23:59:59'";
        } elseif ($date_preset === 'this_week') {
            $where[] = "r.remind_at >= '{$mondayThisWeek} 00:00:00' AND r.remind_at <= '{$sundayThisWeek} 23:59:59'";
        } elseif ($date_preset === 'overdue') {
            $where[] = "r.status IN ('pending', 'in_progress') AND r.remind_at < '{$nowDate}'";
        } elseif ($date_preset === 'custom' || !empty($filters['date_from']) || !empty($filters['date_to'])) {
            if (!empty($filters['date_from'])) {
                $where[] = "r.remind_at >= ?";
                $params[] = trim($filters['date_from']) . ' 00:00:00';
            }
            if (!empty($filters['date_to'])) {
                $where[] = "r.remind_at <= ?";
                $params[] = trim($filters['date_to']) . ' 23:59:59';
            }
        }

        if (!empty($filters['search'])) {
            $where[] = "(r.title LIKE ? OR r.notes LIKE ?)";
            $params[] = '%' . trim($filters['search']) . '%';
            $params[] = '%' . trim($filters['search']) . '%';
        }

        $sql = "SELECT r.*, tt.name as task_type_name
                FROM reminders r
                LEFT JOIN task_reminder_types tt ON tt.id = r.task_type_id
                WHERE " . implode(" AND ", $where) . "
                ORDER BY
                    CASE
                        WHEN r.status IN ('pending', 'in_progress') AND r.remind_at < '{$nowDate}' THEN 1
                        WHEN r.status = 'in_progress' THEN 2
                        WHEN r.status = 'pending' THEN 3
                        ELSE 4
                    END,
                    r.remind_at ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $now = time();
        foreach ($rows as &$r) {
            $r['task_type_name'] = $r['task_type_name'] ?: 'General Task';
            $remindTimestamp = strtotime($r['remind_at']);
            $isOverdue = ($r['status'] === 'pending' || $r['status'] === 'in_progress') && ($remindTimestamp < $now);
            $r['is_overdue'] = $isOverdue;
            $r['display_status'] = ($r['status'] === 'completed' || $r['status'] === 'cancelled') ? $r['status'] : ($isOverdue ? 'overdue' : $r['status']);
            $r['formatted_due'] = date('d M Y, h:i A', $remindTimestamp);
            $r['formatted_created'] = date('d M Y, h:i A', strtotime($r['created_at']));
            $r['formatted_completed'] = !empty($r['completed_at']) ? date('d M Y, h:i A', strtotime($r['completed_at'])) : null;
        }

        return $rows;
    } catch (Exception $e) {
        error_log("task_reminders_list_my_tasks error: " . $e->getMessage());
        return [];
    }
}

/**
 * List "Assigned by Me" Tasks (Admin A monitoring tasks assigned to Admin B).
 * Super Admins have global visibility with multi-filtering.
 */
function task_reminders_list_assigned_by_me(PDO $pdo, int $admin_id, string $admin_username, array $filters = [], bool $is_super_admin = false): array {
    task_reminders_ensure_schema($pdo);
    if (!reminders_table_exists($pdo)) {
        return [];
    }

    try {
        $nowDate = date('Y-m-d H:i:s');
        $todayDate = date('Y-m-d');
        $tomorrowDate = date('Y-m-d', strtotime('+1 day'));
        $mondayThisWeek = date('Y-m-d', strtotime('monday this week'));
        $sundayThisWeek = date('Y-m-d', strtotime('sunday this week'));

        $where = ["(r.is_series_parent = 0 OR r.is_series_parent IS NULL)", "r.status != 'deleted'"];
        $params = [];

        if (!$is_super_admin) {
            // Normal Admin: Strictly tasks where they are the actual assigner
            $where[] = "(r.assigned_by_admin_id = ? OR ((r.assigned_by_admin_id IS NULL OR r.assigned_by_admin_id = 0) AND (r.assigned_by_username = ? OR ((r.assigned_by_username IS NULL OR r.assigned_by_username = '') AND (r.created_by_admin_id = ? OR r.created_by_username = ?)))))";
            $params[] = $admin_id;
            $params[] = $admin_username;
            $params[] = $admin_id;
            $params[] = $admin_username;
        } else {
            // Super Admin: Global oversight by default. If a specific assigner is selected in filter, apply it.
            if (!empty($filters['assigned_by_username'])) {
                $where[] = "(r.assigned_by_username = ? OR (r.assigned_by_username IS NULL AND (r.created_by_username = ? OR r.created_by = ?)))";
                $params[] = $filters['assigned_by_username'];
                $params[] = $filters['assigned_by_username'];
                $params[] = $filters['assigned_by_username'];
            }
        }

        $status_filter = strtolower(trim($filters['status'] ?? ''));
        if ($status_filter === 'pending') {
            $where[] = "r.status = 'pending'";
        } elseif ($status_filter === 'upcoming') {
            $where[] = "r.status = 'pending' AND r.remind_at >= '{$nowDate}'";
        } elseif ($status_filter === 'in_progress') {
            $where[] = "r.status = 'in_progress'";
        } elseif ($status_filter === 'overdue') {
            $where[] = "r.status IN ('pending', 'in_progress') AND r.remind_at < '{$nowDate}'";
        } elseif ($status_filter === 'completed') {
            $where[] = "r.status = 'completed'";
        } elseif ($status_filter === 'cancelled') {
            $where[] = "r.status = 'cancelled'";
        } elseif ($status_filter === 'active') {
            $where[] = "r.status IN ('pending', 'in_progress')";
        }

        if (!empty($filters['assigned_to_username'])) {
            $where[] = "(r.assigned_to_username = ? OR r.assigned_to = ?)";
            $params[] = $filters['assigned_to_username'];
            $params[] = $filters['assigned_to_username'];
        }

        if (!empty($filters['task_type_id'])) {
            $where[] = "r.task_type_id = ?";
            $params[] = (int)$filters['task_type_id'];
        }

        // Apply Date Filters (Today, Tomorrow, This Week, Overdue, Custom)
        $date_preset = strtolower(trim($filters['date_preset'] ?? $filters['date_filter'] ?? ''));
        if ($date_preset === 'today') {
            $where[] = "r.remind_at >= '{$todayDate} 00:00:00' AND r.remind_at <= '{$todayDate} 23:59:59'";
        } elseif ($date_preset === 'tomorrow') {
            $where[] = "r.remind_at >= '{$tomorrowDate} 00:00:00' AND r.remind_at <= '{$tomorrowDate} 23:59:59'";
        } elseif ($date_preset === 'this_week') {
            $where[] = "r.remind_at >= '{$mondayThisWeek} 00:00:00' AND r.remind_at <= '{$sundayThisWeek} 23:59:59'";
        } elseif ($date_preset === 'overdue') {
            $where[] = "r.status IN ('pending', 'in_progress') AND r.remind_at < '{$nowDate}'";
        } elseif ($date_preset === 'custom' || !empty($filters['date_from']) || !empty($filters['date_to'])) {
            if (!empty($filters['date_from'])) {
                $where[] = "r.remind_at >= ?";
                $params[] = trim($filters['date_from']) . ' 00:00:00';
            }
            if (!empty($filters['date_to'])) {
                $where[] = "r.remind_at <= ?";
                $params[] = trim($filters['date_to']) . ' 23:59:59';
            }
        }

        if (!empty($filters['search'])) {
            $where[] = "(r.title LIKE ? OR r.notes LIKE ?)";
            $params[] = '%' . trim($filters['search']) . '%';
            $params[] = '%' . trim($filters['search']) . '%';
        }

        $whereClause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

        $sql = "SELECT r.*, tt.name as task_type_name
                FROM reminders r
                LEFT JOIN task_reminder_types tt ON tt.id = r.task_type_id
                {$whereClause}
                ORDER BY r.created_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $now = time();
        foreach ($rows as &$r) {
            $r['task_type_name'] = $r['task_type_name'] ?: 'General Task';
            $remindTimestamp = strtotime($r['remind_at']);
            $isOverdue = ($r['status'] === 'pending' || $r['status'] === 'in_progress') && ($remindTimestamp < $now);
            $r['is_overdue'] = $isOverdue;
            $r['display_status'] = ($r['status'] === 'completed' || $r['status'] === 'cancelled') ? $r['status'] : ($isOverdue ? 'overdue' : $r['status']);
            $r['formatted_due'] = date('d M Y, h:i A', $remindTimestamp);
            $r['formatted_created'] = date('d M Y, h:i A', strtotime($r['created_at']));
            $r['formatted_completed'] = !empty($r['completed_at']) ? date('d M Y, h:i A', strtotime($r['completed_at'])) : null;
        }

        return $rows;
    } catch (Exception $e) {
        error_log("task_reminders_list_assigned_by_me error: " . $e->getMessage());
        return [];
    }
}

/**
 * Task Details & Complete Timeline (with Authorization & IDOR check).
 */
function task_reminders_get_details(PDO $pdo, int $task_id, int $admin_id, string $admin_username, bool $is_super_admin = false): ?array {
    task_reminders_ensure_schema($pdo);
    if (!reminders_table_exists($pdo) || $task_id <= 0) {
        return null;
    }

    try {
        $stmt = $pdo->prepare("SELECT r.*, tt.name as task_type_name
            FROM reminders r
            LEFT JOIN task_reminder_types tt ON tt.id = r.task_type_id
            WHERE r.id = ? LIMIT 1");
        $stmt->execute([$task_id]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$task) {
            return null;
        }

        // Authorization check: Is current user Creator, Actual Assigner, Current Assignee, or Super Admin?
        $isCreator = (($admin_id > 0 && !empty($task['created_by_admin_id']) && (int)$task['created_by_admin_id'] === $admin_id) || (empty($task['created_by_admin_id']) && ($task['created_by_username'] === $admin_username || $task['created_by'] === $admin_username)));
        $isAssigner = (($admin_id > 0 && !empty($task['assigned_by_admin_id']) && (int)$task['assigned_by_admin_id'] === $admin_id) || (empty($task['assigned_by_admin_id']) && $task['assigned_by_username'] === $admin_username));
        $isAssignee = (($admin_id > 0 && !empty($task['assigned_to_admin_id']) && (int)$task['assigned_to_admin_id'] === $admin_id) || (empty($task['assigned_to_admin_id']) && ($task['assigned_to_username'] === $admin_username || $task['assigned_to'] === $admin_username || $task['assigned_to'] === '__ALL__')));

        if (!$is_super_admin && !$isCreator && !$isAssigner && !$isAssignee) {
            return null; // IDOR protected
        }

        $now = time();
        $remindTimestamp = strtotime($task['remind_at']);
        $isOverdue = ($task['status'] === 'pending' || $task['status'] === 'in_progress') && ($remindTimestamp < $now);
        $task['is_overdue'] = $isOverdue;
        $task['display_status'] = ($task['status'] === 'completed' || $task['status'] === 'cancelled') ? $task['status'] : ($isOverdue ? 'overdue' : $task['status']);
        $task['formatted_due'] = date('d M Y, h:i A', $remindTimestamp);
        $task['formatted_created'] = date('d M Y, h:i A', strtotime($task['created_at']));
        $task['formatted_completed'] = !empty($task['completed_at']) ? date('d M Y, h:i A', strtotime($task['completed_at'])) : null;
        $task['task_type_name'] = $task['task_type_name'] ?: 'General Task';

        // Load immutable assignment history
        $stmtAss = $pdo->prepare("SELECT * FROM task_reminder_assignments WHERE task_id = ? ORDER BY assigned_at ASC, id ASC");
        $stmtAss->execute([$task_id]);
        $assignments = $stmtAss->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($assignments as &$a) {
            $a['formatted_assigned_at'] = date('d M Y, h:i A', strtotime($a['assigned_at']));
            $a['formatted_ended_at'] = !empty($a['ended_at']) ? date('d M Y, h:i A', strtotime($a['ended_at'])) : null;
        }

        // Load immutable status history
        $stmtHist = $pdo->prepare("SELECT * FROM task_reminder_status_history WHERE task_id = ? ORDER BY changed_at ASC, id ASC");
        $stmtHist->execute([$task_id]);
        $history = $stmtHist->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($history as &$h) {
            $h['formatted_time'] = date('d M Y, h:i A', strtotime($h['changed_at']));
        }

        return [
            'task' => $task,
            'assignments' => $assignments,
            'history' => $history,
            'is_creator' => $isCreator,
            'is_assigner' => $isAssigner,
            'is_assignee' => $isAssignee,
            'is_super_admin' => $is_super_admin,
            'can_delete' => $is_super_admin,
            'is_deleted' => ($task['status'] === 'deleted')
        ];
    } catch (Exception $e) {
        error_log("task_reminders_get_details error: " . $e->getMessage());
        return null;
    }
}

/**
 * Task Reminders — Scoped Lifecycle History (Tab 3) with Date Filters
 */
function task_reminders_list_history(PDO $pdo, array $filters = [], int $limit = 100, int $offset = 0, ?int $admin_id = null, ?string $admin_username = null, bool $is_super_admin = false): array {
    task_reminders_ensure_schema($pdo);
    if (!reminders_table_exists($pdo)) {
        return [];
    }

    try {
        $todayDate = date('Y-m-d');
        $tomorrowDate = date('Y-m-d', strtotime('+1 day'));
        $mondayThisWeek = date('Y-m-d', strtotime('monday this week'));
        $sundayThisWeek = date('Y-m-d', strtotime('sunday this week'));

        $where = [];
        $params = [];

        // Scoping for normal admin: Creator, Actual Assigner, or Current Assignee
        if (!$is_super_admin && $admin_id !== null && $admin_username !== null) {
            $where[] = "(
                r.assigned_to_admin_id = ? OR (r.assigned_to_admin_id IS NULL AND (r.assigned_to_username = ? OR r.assigned_to = ?))
                OR r.assigned_by_admin_id = ? OR (r.assigned_by_admin_id IS NULL AND r.assigned_by_username = ?)
                OR r.created_by_admin_id = ? OR (r.created_by_admin_id IS NULL AND (r.created_by_username = ? OR r.created_by = ?))
            )";
            $params[] = $admin_id;
            $params[] = $admin_username;
            $params[] = $admin_username;
            $params[] = $admin_id;
            $params[] = $admin_username;
            $params[] = $admin_id;
            $params[] = $admin_username;
            $params[] = $admin_username;
        }

        if (!empty($filters['event_type'])) {
            $where[] = "trsh.event_type = ?";
            $params[] = strtoupper(trim($filters['event_type']));
        }

        if (!empty($filters['task_id'])) {
            $where[] = "trsh.task_id = ?";
            $params[] = (int)$filters['task_id'];
        }

        if (!empty($filters['admin'])) {
            $where[] = "(trsh.changed_by_username = ? OR r.created_by_username = ? OR r.assigned_to_username = ? OR r.assigned_by_username = ?)";
            $params[] = $filters['admin'];
            $params[] = $filters['admin'];
            $params[] = $filters['admin'];
            $params[] = $filters['admin'];
        }

        // Apply Date Filters (Today, Tomorrow, This Week, Custom)
        $date_preset = strtolower(trim($filters['date_preset'] ?? $filters['date_filter'] ?? ''));
        if ($date_preset === 'today') {
            $where[] = "trsh.changed_at >= '{$todayDate} 00:00:00' AND trsh.changed_at <= '{$todayDate} 23:59:59'";
        } elseif ($date_preset === 'tomorrow') {
            $where[] = "trsh.changed_at >= '{$tomorrowDate} 00:00:00' AND trsh.changed_at <= '{$tomorrowDate} 23:59:59'";
        } elseif ($date_preset === 'this_week') {
            $where[] = "trsh.changed_at >= '{$mondayThisWeek} 00:00:00' AND trsh.changed_at <= '{$sundayThisWeek} 23:59:59'";
        } elseif ($date_preset === 'custom' || !empty($filters['date_from']) || !empty($filters['date_to'])) {
            if (!empty($filters['date_from'])) {
                $where[] = "trsh.changed_at >= ?";
                $params[] = trim($filters['date_from']) . ' 00:00:00';
            }
            if (!empty($filters['date_to'])) {
                $where[] = "trsh.changed_at <= ?";
                $params[] = trim($filters['date_to']) . ' 23:59:59';
            }
        }

        $whereClause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

        $sql = "SELECT trsh.*, r.title as task_title, r.remind_at, r.status as task_status,
                       r.created_by_username as creator, r.assigned_to_username as assignee,
                       r.assigned_by_username as assigner,
                       tt.name as task_type_name
                FROM task_reminder_status_history trsh
                JOIN reminders r ON r.id = trsh.task_id
                LEFT JOIN task_reminder_types tt ON tt.id = r.task_type_id
                {$whereClause}
                ORDER BY trsh.changed_at DESC, trsh.id DESC
                LIMIT {$limit} OFFSET {$offset}";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $r['task_type_name'] = $r['task_type_name'] ?: 'General Task';
            $r['formatted_time'] = date('d M Y, h:i A', strtotime($r['changed_at']));
            $r['formatted_due'] = date('d M Y, h:i A', strtotime($r['remind_at']));
        }

        return $rows;
    } catch (Exception $e) {
        error_log("task_reminders_list_history error: " . $e->getMessage());
        return [];
    }
}

/**
 * Task Creation (Mandatory task_type_id, Immutable Assignment & History).
 */
function task_reminders_create(PDO $pdo, array $data, int $creator_admin_id, string $creator_username): array {
    task_reminders_ensure_schema($pdo);
    $task_type_id = isset($data['task_type_id']) ? (int)$data['task_type_id'] : 0;
    $title = trim($data['title'] ?? '');
    $notes = trim($data['notes'] ?? '');
    $remind_at = trim($data['remind_at'] ?? '');
    $assigned_to_username = trim($data['assigned_to'] ?? $data['assigned_to_username'] ?? $creator_username);

    // Recurrence fields (defaults to 'none' for one-time tasks)
    $recurrence_type = trim($data['recurrence_type'] ?? 'none');
    $recurrence_weekdays = trim($data['recurrence_weekdays'] ?? '');
    $recurrence_month_days = trim($data['recurrence_month_days'] ?? '');
    $recurrence_start_date = trim($data['recurrence_start_date'] ?? '');
    $recurrence_end_date = trim($data['recurrence_end_date'] ?? '');
    $recurrence_due_time = trim($data['recurrence_due_time'] ?? '10:00');

    if ($task_type_id <= 0) {
        return ['success' => false, 'message' => 'Task Type is required.'];
    }

    // Verify task type is active or exists
    $typeInfo = task_types_get_by_id($pdo, $task_type_id);
    if (!$typeInfo) {
        return ['success' => false, 'message' => 'Selected Task Type does not exist.'];
    }
    if (!$typeInfo['is_active']) {
        return ['success' => false, 'message' => 'Selected Task Type is inactive.'];
    }

    if ($title === '') {
        return ['success' => false, 'message' => 'Task / Activity title is required.'];
    }

    if ($remind_at === '' || !strtotime($remind_at)) {
        if ($recurrence_type !== 'none') {
            $startDate = (!empty($recurrence_start_date) && strtotime($recurrence_start_date)) ? date('Y-m-d', strtotime($recurrence_start_date)) : date('Y-m-d');
            $dueTime = $recurrence_due_time ?: '10:00';
            $remind_at = $startDate . ' ' . (strlen($dueTime) === 5 ? $dueTime . ':00' : $dueTime);
        } else {
            return ['success' => false, 'message' => 'Valid Due Date & Time is required.'];
        }
    }

    // Standardize datetime
    $due_datetime = date('Y-m-d H:i:s', strtotime($remind_at));

    // Resolve Assignee Admin ID
    $assigneeIdent = task_reminder_get_admin_identity($pdo, $assigned_to_username);
    $assigned_to_admin_id = $assigneeIdent['id'];
    $assigned_to_username = $assigneeIdent['username'] ?: $assigned_to_username;

    // Validate recurrence fields
    if (!in_array($recurrence_type, ['none', 'daily', 'weekly', 'monthly'])) {
        $recurrence_type = 'none';
    }

    if ($recurrence_type === 'weekly' && empty($recurrence_weekdays)) {
        return ['success' => false, 'message' => 'Weekly recurrence requires at least one weekday selected.'];
    }
    if ($recurrence_type === 'monthly' && empty($recurrence_month_days)) {
        return ['success' => false, 'message' => 'Monthly recurrence requires at least one day selected.'];
    }

    // For recurring tasks, validate and default start_date
    $is_recurring = ($recurrence_type !== 'none');
    if ($is_recurring) {
        if (empty($recurrence_start_date) || !strtotime($recurrence_start_date)) {
            $recurrence_start_date = date('Y-m-d'); // Default to today
        } else {
            $recurrence_start_date = date('Y-m-d', strtotime($recurrence_start_date));
        }
        if (!empty($recurrence_end_date) && strtotime($recurrence_end_date)) {
            $recurrence_end_date = date('Y-m-d', strtotime($recurrence_end_date));
            if ($recurrence_end_date < $recurrence_start_date) {
                return ['success' => false, 'message' => 'End date cannot be before start date.'];
            }
        } else {
            $recurrence_end_date = null; // Never ends
        }
    }

    try {
        $nowDate = date('Y-m-d H:i:s');

        if ($is_recurring) {
            // === CREATE SERIES PARENT ===
            $stmt = $pdo->prepare("
                INSERT INTO reminders (
                    task_type_id, title, notes, remind_at,
                    created_by_admin_id, created_by_username, created_by,
                    assigned_by_admin_id, assigned_by_username,
                    assigned_to_admin_id, assigned_to_username, assigned_to,
                    assigned_at, status, email_sent,
                    recurrence_type, recurrence_weekdays, recurrence_month_days,
                    recurrence_start_date, recurrence_end_date,
                    is_series_parent, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?, ?, ?, ?, 1, ?)
            ");
            $stmt->execute([
                $task_type_id, $title, $notes, $due_datetime,
                $creator_admin_id, $creator_username, $creator_username,
                $creator_admin_id, $creator_username,
                $assigned_to_admin_id, $assigned_to_username, $assigned_to_username,
                $nowDate,
                $recurrence_type,
                $recurrence_weekdays ?: null,
                $recurrence_month_days ?: null,
                $recurrence_start_date,
                $recurrence_end_date,
                $nowDate
            ]);
            $seriesId = (int)$pdo->lastInsertId();

            // Lifecycle event for series creation
            $detailsJson = json_encode([
                'task_type_id' => $task_type_id,
                'task_type_name' => $typeInfo['name'],
                'title' => $title,
                'recurrence_type' => $recurrence_type,
                'recurrence_start' => $recurrence_start_date,
                'recurrence_end' => $recurrence_end_date,
                'assigned_to' => $assigned_to_username
            ]);
            $pdo->prepare("
                INSERT INTO task_reminder_status_history (
                    task_id, event_type, old_status, new_status,
                    changed_by_admin_id, changed_by_username, remarks, details_json, changed_at
                ) VALUES (?, 'SERIES_CREATED', NULL, 'active', ?, ?, 'Recurring series created', ?, ?)
            ")->execute([$seriesId, $creator_admin_id, $creator_username, $detailsJson, $nowDate]);

            // TASK_ASSIGNED notification for assignee (one per series)
            if ($assigned_to_username !== $creator_username && $assigned_to_username !== '__ALL__') {
                try {
                    $recLabel = ucfirst($recurrence_type);
                    $startLabel = date('d M', strtotime($recurrence_start_date));
                    $eventKey = "TASK_ASSIGNED:series:{$seriesId}";
                    $notifMsg = "{$creator_username} assigned you a recurring task: {$title} ({$recLabel}, starts {$startLabel})";

                    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                    if ($driver === 'mysql') {
                        $pdo->prepare("
                            INSERT INTO task_reminder_notifications (
                                task_id, recipient_admin_id, recipient_username,
                                sender_admin_id, sender_username,
                                notification_type, event_key, message, is_read, created_at
                            ) VALUES (?, ?, ?, ?, ?, 'TASK_ASSIGNED', ?, ?, 0, ?)
                            ON DUPLICATE KEY UPDATE id = id
                        ")->execute([
                            $seriesId, $assigned_to_admin_id, $assigned_to_username,
                            $creator_admin_id, $creator_username,
                            $eventKey, $notifMsg, $nowDate
                        ]);
                    } else {
                        $pdo->prepare("
                            INSERT OR IGNORE INTO task_reminder_notifications (
                                task_id, recipient_admin_id, recipient_username,
                                sender_admin_id, sender_username,
                                notification_type, event_key, message, is_read, created_at
                            ) VALUES (?, ?, ?, ?, ?, 'TASK_ASSIGNED', ?, ?, 0, ?)
                        ")->execute([
                            $seriesId, $assigned_to_admin_id, $assigned_to_username,
                            $creator_admin_id, $creator_username,
                            $eventKey, $notifMsg, $nowDate
                        ]);
                    }
                } catch (Exception $eNotif) {}
            }

            // Immediately materialize today's occurrence if start_date <= today
            if ($recurrence_start_date <= date('Y-m-d')) {
                task_reminders_materialize_occurrences($pdo);
            }

            return [
                'success' => true,
                'task_id' => $seriesId,
                'is_series' => true,
                'message' => "Recurring {$recurrence_type} task created successfully."
            ];

        } else {
            // === CREATE ONE-TIME TASK (existing logic preserved) ===
            $stmt = $pdo->prepare("
                INSERT INTO reminders (
                    task_type_id, title, notes, remind_at,
                    created_by_admin_id, created_by_username, created_by,
                    assigned_by_admin_id, assigned_by_username,
                    assigned_to_admin_id, assigned_to_username, assigned_to,
                    assigned_at, status, email_sent, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 0, ?)
            ");
            $stmt->execute([
                $task_type_id, $title, $notes, $due_datetime,
                $creator_admin_id, $creator_username, $creator_username,
                $creator_admin_id, $creator_username,
                $assigned_to_admin_id, $assigned_to_username, $assigned_to_username,
                $nowDate, $nowDate
            ]);
            $taskId = (int)$pdo->lastInsertId();

            // 1. Insert Initial Assignment Record
            $stmtAss = $pdo->prepare("
                INSERT INTO task_reminder_assignments (
                    task_id, assigned_by_admin_id, assigned_by_username,
                    assigned_to_admin_id, assigned_to_username,
                    assigned_at, is_current
                ) VALUES (?, ?, ?, ?, ?, ?, 1)
            ");
            $stmtAss->execute([
                $taskId, $creator_admin_id, $creator_username,
                $assigned_to_admin_id, $assigned_to_username, $nowDate
            ]);

            // 2. Insert CREATED Lifecycle Event in History
            $detailsJson = json_encode([
                'task_type_id' => $task_type_id,
                'task_type_name' => $typeInfo['name'],
                'title' => $title,
                'remind_at' => $due_datetime,
                'assigned_to' => $assigned_to_username
            ]);

            $stmtHist = $pdo->prepare("
                INSERT INTO task_reminder_status_history (
                    task_id, event_type, old_status, new_status,
                    changed_by_admin_id, changed_by_username, remarks, details_json, changed_at
                ) VALUES (?, 'CREATED', NULL, 'pending', ?, ?, 'Task created and assigned', ?, ?)
            ");
            $stmtHist->execute([$taskId, $creator_admin_id, $creator_username, $detailsJson, $nowDate]);

            // 3. Create Persistent Notification for Assignee if assigned to another admin
            if ($assigned_to_username !== $creator_username && $assigned_to_username !== '__ALL__') {
                try {
                    $eventKey = 'assigned:' . date('YmdHis');
                    $stmtNotif = $pdo->prepare("
                        INSERT INTO task_reminder_notifications (
                            task_id, recipient_admin_id, recipient_username,
                            sender_admin_id, sender_username,
                            notification_type, event_key, message, is_read, created_at
                        ) VALUES (?, ?, ?, ?, ?, 'TASK_ASSIGNED', ?, ?, 0, ?)
                    ");
                    $stmtNotif->execute([
                        $taskId, $assigned_to_admin_id, $assigned_to_username,
                        $creator_admin_id, $creator_username,
                        $eventKey, "You have been assigned a new task: {$title} by {$creator_username}",
                        $nowDate
                    ]);
                } catch (Exception $eNotif) {}
            }

            return [
                'success' => true,
                'task_id' => $taskId,
                'message' => 'Task Reminder created successfully.'
            ];
        }
    } catch (Exception $e) {
        error_log("task_reminders_create error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to create task: ' . $e->getMessage()];
    }
}

/**
 * Task Editing (Creator or Super Admin can edit Type, Title, Notes, Due Time, Assignee).
 * Terminal states (Completed, Cancelled) cannot be edited.
 */
function task_reminders_edit(PDO $pdo, int $task_id, array $data, int $editor_admin_id, string $editor_username, bool $is_super_admin = false): array {
    if (!reminders_table_exists($pdo) || $task_id <= 0) {
        return ['success' => false, 'message' => 'Invalid task ID.'];
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM reminders WHERE id = ? LIMIT 1");
        $stmt->execute([$task_id]);
        $oldTask = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$oldTask) {
            return ['success' => false, 'message' => 'Task not found.'];
        }

        // Rule 5: Completed and Cancelled tasks are terminal states and cannot be edited
        if ($oldTask['status'] === 'completed' || $oldTask['status'] === 'cancelled') {
            return ['success' => false, 'message' => "Cannot edit a {$oldTask['status']} task."];
        }

        // Authorization check: Only Task Creator, Actual Assigner, or Super Admin can edit
        $isCreator = ($oldTask['created_by_admin_id'] == $editor_admin_id || ($oldTask['created_by_admin_id'] === null && ($oldTask['created_by_username'] === $editor_username || $oldTask['created_by'] === $editor_username)));
        $isAssigner = ($oldTask['assigned_by_admin_id'] == $editor_admin_id || ($oldTask['assigned_by_admin_id'] === null && $oldTask['assigned_by_username'] === $editor_username));
        if (!$is_super_admin && !$isCreator && !$isAssigner) {
            return ['success' => false, 'message' => 'You are not authorized to edit this task.'];
        }

        $task_type_id = isset($data['task_type_id']) ? (int)$data['task_type_id'] : (int)$oldTask['task_type_id'];
        $title = isset($data['title']) ? trim($data['title']) : $oldTask['title'];
        $notes = isset($data['notes']) ? trim($data['notes']) : $oldTask['notes'];
        $remind_at = isset($data['remind_at']) && trim($data['remind_at']) ? date('Y-m-d H:i:s', strtotime($data['remind_at'])) : $oldTask['remind_at'];
        $new_assignee_username = isset($data['assigned_to']) ? trim($data['assigned_to']) : $oldTask['assigned_to_username'];

        if ($task_type_id <= 0) {
            return ['success' => false, 'message' => 'Task Type is required.'];
        }
        if ($title === '') {
            return ['success' => false, 'message' => 'Task title is required.'];
        }

        $changes = [];
        if ($oldTask['task_type_id'] != $task_type_id) {
            $changes['task_type_id'] = ['old' => $oldTask['task_type_id'], 'new' => $task_type_id];
        }
        if ($oldTask['title'] !== $title) {
            $changes['title'] = ['old' => $oldTask['title'], 'new' => $title];
        }
        if ($oldTask['notes'] !== $notes) {
            $changes['notes'] = ['old' => $oldTask['notes'], 'new' => $notes];
        }
        if ($oldTask['remind_at'] !== $remind_at) {
            $changes['remind_at'] = ['old' => $oldTask['remind_at'], 'new' => $remind_at];
        }

        // Check if reassignment occurred as part of edit
        $assigneeChanged = false;
        if (!empty($new_assignee_username) && $new_assignee_username !== $oldTask['assigned_to_username'] && $new_assignee_username !== $oldTask['assigned_to']) {
            $assigneeChanged = true;
            $newAssigneeIdent = task_reminder_get_admin_identity($pdo, $new_assignee_username);
            $new_assignee_admin_id = $newAssigneeIdent['id'];
            $new_assignee_username = $newAssigneeIdent['username'] ?: $new_assignee_username;
            $changes['assigned_to'] = ['old' => $oldTask['assigned_to_username'], 'new' => $new_assignee_username];
        } else {
            $new_assignee_admin_id = $oldTask['assigned_to_admin_id'];
            $new_assignee_username = $oldTask['assigned_to_username'];
        }

        $nowDate = date('Y-m-d H:i:s');
        // Update reminders table
        $stmtUpd = $pdo->prepare("
            UPDATE reminders SET
                task_type_id = ?, title = ?, notes = ?, remind_at = ?,
                assigned_to_admin_id = ?, assigned_to_username = ?, assigned_to = ?,
                email_sent = (CASE WHEN remind_at != ? THEN 0 ELSE email_sent END),
                last_status_updated_at = ?
            WHERE id = ?
        ");
        $stmtUpd->execute([
            $task_type_id, $title, $notes, $remind_at,
            $new_assignee_admin_id, $new_assignee_username, $new_assignee_username,
            $oldTask['remind_at'], $nowDate, $task_id
        ]);

        // If assignee changed, update assignment history
        if ($assigneeChanged) {
            $pdo->prepare("UPDATE task_reminder_assignments SET is_current = 0, ended_at = ? WHERE task_id = ? AND is_current = 1")->execute([$nowDate, $task_id]);
            $stmtAss = $pdo->prepare("
                INSERT INTO task_reminder_assignments (
                    task_id, assigned_by_admin_id, assigned_by_username,
                    assigned_to_admin_id, assigned_to_username,
                    assigned_at, is_current
                ) VALUES (?, ?, ?, ?, ?, ?, 1)
            ");
            $stmtAss->execute([
                $task_id, $editor_admin_id, $editor_username,
                $new_assignee_admin_id, $new_assignee_username, $nowDate
            ]);
        }

        // Log EDITED history event
        $detailsJson = json_encode($changes);
        $stmtHist = $pdo->prepare("
            INSERT INTO task_reminder_status_history (
                task_id, event_type, old_status, new_status,
                changed_by_admin_id, changed_by_username, remarks, details_json, changed_at
            ) VALUES (?, 'EDITED', ?, ?, ?, ?, 'Task details updated', ?, ?)
        ");
        $stmtHist->execute([
            $task_id, $oldTask['status'], $oldTask['status'],
            $editor_admin_id, $editor_username, $detailsJson, $nowDate
        ]);

        return ['success' => true, 'message' => 'Task updated successfully.'];
    } catch (Exception $e) {
        error_log("task_reminders_edit error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to edit task: ' . $e->getMessage()];
    }
}

/**
 * Task Reassignment (Immutable assignment record updates).
 */
function task_reminders_reassign(PDO $pdo, int $task_id, string $new_assignee_username, int $assigner_admin_id, string $assigner_username, bool $is_super_admin = false): array {
    if (!reminders_table_exists($pdo) || $task_id <= 0) {
        return ['success' => false, 'message' => 'Invalid task ID.'];
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM reminders WHERE id = ? LIMIT 1");
        $stmt->execute([$task_id]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$task) {
            return ['success' => false, 'message' => 'Task not found.'];
        }

        if ($task['status'] === 'completed' || $task['status'] === 'cancelled') {
            return ['success' => false, 'message' => "Cannot reassign a {$task['status']} task."];
        }

        $isCreator = (($assigner_admin_id > 0 && !empty($task['created_by_admin_id']) && (int)$task['created_by_admin_id'] === $assigner_admin_id) || (empty($task['created_by_admin_id']) && ($task['created_by_username'] === $assigner_username || $task['created_by'] === $assigner_username)));
        $isAssigner = (($assigner_admin_id > 0 && !empty($task['assigned_by_admin_id']) && (int)$task['assigned_by_admin_id'] === $assigner_admin_id) || (empty($task['assigned_by_admin_id']) && $task['assigned_by_username'] === $assigner_username));
        if (!$is_super_admin && !$isCreator && !$isAssigner) {
            return ['success' => false, 'message' => 'Only the task creator, assigner, or super admin can reassign this task.'];
        }

        $newAssigneeIdent = task_reminder_get_admin_identity($pdo, $new_assignee_username);
        $new_assignee_admin_id = $newAssigneeIdent['id'];
        $new_assignee_username = $newAssigneeIdent['username'] ?: $new_assignee_username;

        if ($task['assigned_to_username'] === $new_assignee_username) {
            return ['success' => false, 'message' => 'Task is already assigned to this admin.'];
        }

        $nowDate = date('Y-m-d H:i:s');
        // 1. Mark previous current assignment ended
        $pdo->prepare("UPDATE task_reminder_assignments SET is_current = 0, ended_at = ? WHERE task_id = ? AND is_current = 1")->execute([$nowDate, $task_id]);

        // 2. Insert new assignment
        $stmtAss = $pdo->prepare("
            INSERT INTO task_reminder_assignments (
                task_id, assigned_by_admin_id, assigned_by_username,
                assigned_to_admin_id, assigned_to_username,
                assigned_at, is_current
            ) VALUES (?, ?, ?, ?, ?, ?, 1)
        ");
        $stmtAss->execute([
            $task_id, $assigner_admin_id, $assigner_username,
            $new_assignee_admin_id, $new_assignee_username, $nowDate
        ]);

        // 3. Update reminders record
        $stmtUpd = $pdo->prepare("
            UPDATE reminders SET
                assigned_by_admin_id = ?, assigned_by_username = ?,
                assigned_to_admin_id = ?, assigned_to_username = ?, assigned_to = ?,
                assigned_at = ?, last_status_updated_at = ?
            WHERE id = ?
        ");
        $stmtUpd->execute([
            $assigner_admin_id, $assigner_username,
            $new_assignee_admin_id, $new_assignee_username, $new_assignee_username,
            $nowDate, $nowDate, $task_id
        ]);

        // 4. Log REASSIGNED lifecycle history
        $detailsJson = json_encode([
            'old_assignee' => $task['assigned_to_username'],
            'new_assignee' => $new_assignee_username
        ]);
        $stmtHist = $pdo->prepare("
            INSERT INTO task_reminder_status_history (
                task_id, event_type, old_status, new_status,
                changed_by_admin_id, changed_by_username, remarks, details_json, changed_at
            ) VALUES (?, 'REASSIGNED', ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtHist->execute([
            $task_id, $task['status'], $task['status'],
            $assigner_admin_id, $assigner_username,
            "Reassigned from {$task['assigned_to_username']} to {$new_assignee_username}",
            $detailsJson, $nowDate
        ]);

        // 5. Send notification to new assignee
        try {
            $eventKey = 'reassigned:' . date('YmdHis');
            $stmtNotif = $pdo->prepare("
                INSERT INTO task_reminder_notifications (
                    task_id, recipient_admin_id, recipient_username,
                    sender_admin_id, sender_username,
                    notification_type, event_key, message, is_read, created_at
                ) VALUES (?, ?, ?, ?, ?, 'TASK_REASSIGNED', ?, ?, 0, ?)
            ");
            $stmtNotif->execute([
                $task_id, $new_assignee_admin_id, $new_assignee_username,
                $assigner_admin_id, $assigner_username,
                $eventKey, "Task '{$task['title']}' has been reassigned to you by {$assigner_username}",
                $nowDate
            ]);
        } catch (Exception $eN) {}

        return ['success' => true, 'message' => "Task reassigned to {$new_assignee_username} successfully."];
    } catch (Exception $e) {
        error_log("task_reminders_reassign error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to reassign task: ' . $e->getMessage()];
    }
}

/**
 * Task Postpone (Updates due time, resets email flag, logs POSTPONED with old/new due time and reason).
 */
function task_reminders_postpone(PDO $pdo, int $task_id, string $new_remind_at, string $reason, int $admin_id, string $admin_username, bool $is_super_admin = false): array {
    if (!reminders_table_exists($pdo) || $task_id <= 0) {
        return ['success' => false, 'message' => 'Invalid task ID.'];
    }

    if (empty($new_remind_at) || !strtotime($new_remind_at)) {
        return ['success' => false, 'message' => 'Valid new due date and time is required.'];
    }

    $formattedNewTime = date('Y-m-d H:i:s', strtotime($new_remind_at));

    try {
        $stmt = $pdo->prepare("SELECT * FROM reminders WHERE id = ? LIMIT 1");
        $stmt->execute([$task_id]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$task) {
            return ['success' => false, 'message' => 'Task not found.'];
        }

        if ($task['status'] === 'completed' || $task['status'] === 'cancelled') {
            return ['success' => false, 'message' => "Cannot postpone a {$task['status']} task."];
        }

        // Authorization: Assignee, Assigner, Creator, or Super Admin
        $isCreator = (($admin_id > 0 && !empty($task['created_by_admin_id']) && (int)$task['created_by_admin_id'] === $admin_id) || (empty($task['created_by_admin_id']) && ($task['created_by_username'] === $admin_username || $task['created_by'] === $admin_username)));
        $isAssigner = (($admin_id > 0 && !empty($task['assigned_by_admin_id']) && (int)$task['assigned_by_admin_id'] === $admin_id) || (empty($task['assigned_by_admin_id']) && $task['assigned_by_username'] === $admin_username));
        $isAssignee = (($admin_id > 0 && !empty($task['assigned_to_admin_id']) && (int)$task['assigned_to_admin_id'] === $admin_id) || (empty($task['assigned_to_admin_id']) && ($task['assigned_to_username'] === $admin_username || $task['assigned_to'] === $admin_username || $task['assigned_to'] === '__ALL__')));

        if (!$is_super_admin && !$isCreator && !$isAssigner && !$isAssignee) {
            return ['success' => false, 'message' => 'You are not authorized to postpone this task.'];
        }

        $nowDate = date('Y-m-d H:i:s');
        $oldRemindAt = $task['remind_at'];

        // Update reminder row (snooze_until removed — column does not exist)
        $stmtUpd = $pdo->prepare("
            UPDATE reminders SET
                remind_at = ?, email_sent = 0,
                latest_remarks = (CASE WHEN ? != '' THEN ? ELSE latest_remarks END),
                last_status_updated_at = ?
            WHERE id = ?
        ");
        $stmtUpd->execute([$formattedNewTime, $reason, $reason, $nowDate, $task_id]);

        // Log POSTPONED history event
        $detailsJson = json_encode([
            'old_remind_at' => $oldRemindAt,
            'new_remind_at' => $formattedNewTime,
            'reason' => $reason
        ]);
        $stmtHist = $pdo->prepare("
            INSERT INTO task_reminder_status_history (
                task_id, event_type, old_status, new_status,
                changed_by_admin_id, changed_by_username, remarks, details_json, changed_at
            ) VALUES (?, 'POSTPONED', ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtHist->execute([
            $task_id, $task['status'], $task['status'],
            $admin_id, $admin_username,
            $reason ? "Postponed: " . $reason : "Postponed to " . date('d M, h:i A', strtotime($formattedNewTime)),
            $detailsJson, $nowDate
        ]);

        return [
            'success' => true,
            'new_remind_at' => $formattedNewTime,
            'formatted_time' => date('d M Y, h:i A', strtotime($formattedNewTime)),
            'message' => 'Task postponed successfully.'
        ];
    } catch (Exception $e) {
        error_log("task_reminders_postpone error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to postpone task: ' . $e->getMessage()];
    }
}

/**
 * Task Status Transitions (Pending -> In Progress, In Progress -> Completed, Cancelled).
 * When completed: permanent completed_at timestamp, completion notification to Original Creator.
 */
function task_reminders_update_status(PDO $pdo, int $task_id, string $new_status, string $remarks, int $admin_id, string $admin_username, bool $is_super_admin = false): array {
    if (!reminders_table_exists($pdo) || $task_id <= 0) {
        return ['success' => false, 'message' => 'Invalid task ID.'];
    }

    $valid_statuses = ['pending', 'in_progress', 'completed', 'cancelled'];
    $new_status = strtolower(trim($new_status));
    if (!in_array($new_status, $valid_statuses, true)) {
        return ['success' => false, 'message' => 'Invalid status transition.'];
    }

    try {
        $nowDate = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("SELECT * FROM reminders WHERE id = ? LIMIT 1");
        $stmt->execute([$task_id]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$task) {
            return ['success' => false, 'message' => 'Task not found.'];
        }

        // Terminal state enforcement: Completed and Cancelled tasks cannot be altered
        if ($task['status'] === 'completed' || $task['status'] === 'cancelled') {
            return ['success' => false, 'message' => "Cannot change status of a {$task['status']} task."];
        }

        $old_status = $task['status'];
        if ($old_status === $new_status) {
            // Adding a remark without changing status
            if ($remarks !== '') {
                $stmtHist = $pdo->prepare("
                    INSERT INTO task_reminder_status_history (
                        task_id, event_type, old_status, new_status,
                        changed_by_admin_id, changed_by_username, remarks, changed_at
                    ) VALUES (?, 'REMARK_ADDED', ?, ?, ?, ?, ?, ?)
                ");
                $stmtHist->execute([$task_id, $old_status, $new_status, $admin_id, $admin_username, $remarks, $nowDate]);
                $pdo->prepare("UPDATE reminders SET latest_remarks = ?, last_status_updated_at = ? WHERE id = ?")->execute([$remarks, $nowDate, $task_id]);
                return ['success' => true, 'message' => 'Remark added successfully.'];
            }
            return ['success' => true, 'message' => 'Status unchanged.'];
        }

        // Authorization: Assignee, Assigner, Creator, or Super Admin
        $isCreator = (($admin_id > 0 && !empty($task['created_by_admin_id']) && (int)$task['created_by_admin_id'] === $admin_id) || (empty($task['created_by_admin_id']) && ($task['created_by_username'] === $admin_username || $task['created_by'] === $admin_username)));
        $isAssigner = (($admin_id > 0 && !empty($task['assigned_by_admin_id']) && (int)$task['assigned_by_admin_id'] === $admin_id) || (empty($task['assigned_by_admin_id']) && $task['assigned_by_username'] === $admin_username));
        $isAssignee = (($admin_id > 0 && !empty($task['assigned_to_admin_id']) && (int)$task['assigned_to_admin_id'] === $admin_id) || (empty($task['assigned_to_admin_id']) && ($task['assigned_to_username'] === $admin_username || $task['assigned_to'] === $admin_username || $task['assigned_to'] === '__ALL__')));

        if (!$is_super_admin && !$isCreator && !$isAssigner && !$isAssignee) {
            return ['success' => false, 'message' => 'You are not authorized to update this task.'];
        }

        $event_type = 'STARTED';
        if ($new_status === 'completed') {
            $event_type = 'COMPLETED';
        } elseif ($new_status === 'cancelled') {
            $event_type = 'CANCELLED';
        }

        // Update reminders record
        if ($new_status === 'completed') {
            $stmtUpd = $pdo->prepare("
                UPDATE reminders SET
                    status = 'completed',
                    completed_by_admin_id = ?,
                    completed_by_username = ?,
                    completed_by = ?,
                    completed_at = ?,
                    latest_remarks = (CASE WHEN ? != '' THEN ? ELSE latest_remarks END),
                    last_status_updated_at = ?
                WHERE id = ?
            ");
            $stmtUpd->execute([$admin_id, $admin_username, $admin_username, $nowDate, $remarks, $remarks, $nowDate, $task_id]);
        } else {
            $stmtUpd = $pdo->prepare("
                UPDATE reminders SET
                    status = ?,
                    latest_remarks = (CASE WHEN ? != '' THEN ? ELSE latest_remarks END),
                    last_status_updated_at = ?
                WHERE id = ?
            ");
            $stmtUpd->execute([$new_status, $remarks, $remarks, $nowDate, $task_id]);
        }

        // Log Lifecycle Status History
        $stmtHist = $pdo->prepare("
            INSERT INTO task_reminder_status_history (
                task_id, event_type, old_status, new_status,
                changed_by_admin_id, changed_by_username, remarks, changed_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtHist->execute([$task_id, $event_type, $old_status, $new_status, $admin_id, $admin_username, $remarks, $nowDate]);

        // If COMPLETED, generate persistent TASK_COMPLETED notification for Task Creator
        if ($new_status === 'completed') {
            $creator_admin_id = $task['created_by_admin_id'];
            $creator_username = $task['created_by_username'] ?: $task['created_by'];

            // Only send if completer is not the creator or if creator is valid
            if (!empty($creator_username) && $creator_username !== $admin_username) {
                try {
                    $eventKey = 'completed:' . $task_id . ':' . date('YmdHi');
                    $notifMsg = "Task '{$task['title']}' was completed by {$admin_username}" . ($remarks ? ": \"{$remarks}\"" : ".");
                    $stmtNotif = $pdo->prepare("
                        INSERT INTO task_reminder_notifications (
                            task_id, recipient_admin_id, recipient_username,
                            sender_admin_id, sender_username,
                            notification_type, event_key, message, is_read, created_at
                        ) VALUES (?, ?, ?, ?, ?, 'TASK_COMPLETED', ?, ?, 0, ?)
                    ");
                    $stmtNotif->execute([
                        $task_id, $creator_admin_id, $creator_username,
                        $admin_id, $admin_username,
                        $eventKey, $notifMsg, $nowDate
                    ]);
                } catch (Exception $eNotif) {
                    error_log("Completion notification error: " . $eNotif->getMessage());
                }
            }
        }

        return [
            'success' => true,
            'old_status' => $old_status,
            'new_status' => $new_status,
            'message' => "Task status updated to " . ucfirst(str_replace('_', ' ', $new_status)) . "."
        ];
    } catch (Exception $e) {
        error_log("task_reminders_update_status error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to update status: ' . $e->getMessage()];
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// RECURRING TASK ENGINE — Concurrency-Safe Occurrence Materializer
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Compute all eligible occurrence dates for a recurring series from start to today.
 * Returns array of 'Y-m-d' date strings.
 *
 * Rules:
 * - Daily: every date from start to today
 * - Weekly: only dates matching recurrence_weekdays (0=Sun..6=Sat)
 * - Monthly: only dates matching recurrence_month_days (1-31 or 'last')
 *   - Invalid dates (Feb 30, Apr 31) are skipped, NOT adjusted
 *   - 'last' computes the actual last day of each month
 */
function task_reminders_compute_occurrence_dates(array $series, string $today_ymd): array {
    $type = $series['recurrence_type'] ?? 'none';
    if ($type === 'none') return [];

    $startDate = $series['recurrence_start_date'] ?? null;
    $endDate   = $series['recurrence_end_date'] ?? null;
    $stoppedAt = $series['recurrence_stopped_at'] ?? null;

    if (!$startDate) return [];

    // Determine the effective end date
    $effectiveEnd = $today_ymd;
    if ($endDate && $endDate < $effectiveEnd) {
        $effectiveEnd = $endDate;
    }
    // If series was stopped, don't create occurrences for dates after the stop
    if ($stoppedAt) {
        $stoppedDate = substr($stoppedAt, 0, 10); // Y-m-d portion
        if ($stoppedDate < $effectiveEnd) {
            $effectiveEnd = $stoppedDate;
        }
    }

    if ($startDate > $effectiveEnd) return [];

    $dates = [];
    $current = $startDate;

    switch ($type) {
        case 'daily':
            while ($current <= $effectiveEnd) {
                $dates[] = $current;
                $current = date('Y-m-d', strtotime($current . ' +1 day'));
            }
            break;

        case 'weekly':
            $weekdays = array_map('intval', array_filter(explode(',', $series['recurrence_weekdays'] ?? ''), 'strlen'));
            if (empty($weekdays)) return [];
            while ($current <= $effectiveEnd) {
                $dow = (int)date('w', strtotime($current)); // 0=Sun..6=Sat
                if (in_array($dow, $weekdays, true)) {
                    $dates[] = $current;
                }
                $current = date('Y-m-d', strtotime($current . ' +1 day'));
            }
            break;

        case 'monthly':
            $monthDaysRaw = $series['recurrence_month_days'] ?? '';
            $parts = array_filter(array_map('trim', explode(',', $monthDaysRaw)), 'strlen');
            if (empty($parts)) return [];

            $hasLast = in_array('last', $parts, true);
            $numericDays = array_map('intval', array_filter($parts, function($p) { return $p !== 'last' && is_numeric($p); }));

            // Iterate month by month from start to effective end
            $curYear  = (int)date('Y', strtotime($startDate));
            $curMonth = (int)date('m', strtotime($startDate));
            $endYear  = (int)date('Y', strtotime($effectiveEnd));
            $endMonth = (int)date('m', strtotime($effectiveEnd));

            while ($curYear < $endYear || ($curYear === $endYear && $curMonth <= $endMonth)) {
                $daysInMonth = (int)date('t', mktime(0, 0, 0, $curMonth, 1, $curYear));

                foreach ($numericDays as $day) {
                    if ($day < 1 || $day > $daysInMonth) continue; // Skip invalid (Feb 30, etc.)
                    $d = sprintf('%04d-%02d-%02d', $curYear, $curMonth, $day);
                    if ($d >= $startDate && $d <= $effectiveEnd) {
                        $dates[] = $d;
                    }
                }

                if ($hasLast) {
                    $d = sprintf('%04d-%02d-%02d', $curYear, $curMonth, $daysInMonth);
                    if ($d >= $startDate && $d <= $effectiveEnd) {
                        $dates[] = $d;
                    }
                }

                $curMonth++;
                if ($curMonth > 12) {
                    $curMonth = 1;
                    $curYear++;
                }
            }

            // Deduplicate and sort (in case 'last' and a specific day collide, e.g. day 28 in Feb)
            $dates = array_values(array_unique($dates));
            sort($dates);
            break;
    }

    return $dates;
}

/**
 * Materialize recurring task occurrences. Concurrency-safe and idempotent.
 *
 * Design:
 * - Queries all active series parents
 * - Computes eligible dates up to TODAY (never future)
 * - Uses database-level UNIQUE constraint (recurrence_series_id, occurrence_date) +
 *   targeted duplicate-key handling (NOT broad INSERT IGNORE) to guarantee exactly
 *   one occurrence per (series, date)
 * - Creates assignment records + CREATED history + TASK_AVAILABLE notification
 *   with idempotent event keys
 * - No arbitrary per-series date limit: every eligible missed date gets an occurrence
 * - Batches series processing (50 per call) with safe continuation across page loads
 *
 * @return int Number of newly materialized occurrences
 */
function task_reminders_materialize_occurrences(PDO $pdo): int {
    task_reminders_ensure_schema($pdo);
    if (!reminders_table_exists($pdo)) return 0;

    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $todayYmd = date('Y-m-d');
    $nowDate = date('Y-m-d H:i:s');
    $createdCount = 0;

    try {
        // Fetch active series parents (batched for performance)
        $sql = "SELECT * FROM reminders
                WHERE is_series_parent = 1
                AND status != 'deleted'
                AND recurrence_type != 'none'
                AND recurrence_stopped_at IS NULL
                AND recurrence_start_date IS NOT NULL
                AND recurrence_start_date <= ?
                AND (recurrence_end_date IS NULL OR recurrence_end_date >= ?)
                ORDER BY id ASC
                LIMIT 50";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$todayYmd, $todayYmd]);
        $seriesList = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($seriesList)) return 0;

        foreach ($seriesList as $series) {
            $seriesId = (int)$series['id'];
            $eligibleDates = task_reminders_compute_occurrence_dates($series, $todayYmd);
            if (empty($eligibleDates)) continue;

            // Extract the authoritative time component from the parent's remind_at
            $parentTime = date('H:i:s', strtotime($series['remind_at']));

            // Get existing occurrence dates for this series (to skip already-created ones at app level
            // as a performance optimization; the DB constraint is the real safety net)
            $existStmt = $pdo->prepare("SELECT occurrence_date FROM reminders WHERE recurrence_series_id = ?");
            $existStmt->execute([$seriesId]);
            $existingDates = $existStmt->fetchAll(PDO::FETCH_COLUMN);
            $existingSet = array_flip($existingDates);

            foreach ($eligibleDates as $occDate) {
                // App-level skip (performance optimization only, not safety)
                if (isset($existingSet[$occDate])) continue;

                // Compute this occurrence's authoritative remind_at
                $remindAt = $occDate . ' ' . $parentTime;

                try {
                    // Concurrency-safe insert: use targeted duplicate-key handling
                    if ($driver === 'mysql') {
                        // MySQL: INSERT ... ON DUPLICATE KEY UPDATE id=id (no-op on conflict)
                        // This only suppresses duplicate-key violations on uniq_series_occurrence,
                        // NOT other database errors
                        $insStmt = $pdo->prepare("
                            INSERT INTO reminders (
                                title, notes, remind_at, status,
                                created_by, created_by_admin_id, created_by_username,
                                assigned_to, assigned_to_admin_id, assigned_to_username,
                                assigned_by_admin_id, assigned_by_username,
                                assigned_at, task_type_id, email_sent,
                                recurrence_type, recurrence_series_id, occurrence_date,
                                is_series_parent, created_at
                            ) VALUES (
                                ?, ?, ?, 'pending',
                                ?, ?, ?,
                                ?, ?, ?,
                                ?, ?,
                                ?, ?, 0,
                                'none', ?, ?,
                                0, ?
                            )
                            ON DUPLICATE KEY UPDATE id = id
                        ");
                    } else {
                        // SQLite: INSERT OR IGNORE only for the unique constraint
                        $insStmt = $pdo->prepare("
                            INSERT OR IGNORE INTO reminders (
                                title, notes, remind_at, status,
                                created_by, created_by_admin_id, created_by_username,
                                assigned_to, assigned_to_admin_id, assigned_to_username,
                                assigned_by_admin_id, assigned_by_username,
                                assigned_at, task_type_id, email_sent,
                                recurrence_type, recurrence_series_id, occurrence_date,
                                is_series_parent, created_at
                            ) VALUES (
                                ?, ?, ?, 'pending',
                                ?, ?, ?,
                                ?, ?, ?,
                                ?, ?,
                                ?, ?, 0,
                                'none', ?, ?,
                                0, ?
                            )
                        ");
                    }

                    $insStmt->execute([
                        $series['title'], $series['notes'], $remindAt,
                        $series['created_by'], $series['created_by_admin_id'], $series['created_by_username'],
                        $series['assigned_to'], $series['assigned_to_admin_id'], $series['assigned_to_username'],
                        $series['assigned_by_admin_id'], $series['assigned_by_username'],
                        $nowDate, $series['task_type_id'],
                        $seriesId, $occDate,
                        $nowDate
                    ]);

                    // Check if a row was actually inserted (vs duplicate-key no-op)
                    $rowsAffected = $insStmt->rowCount();
                    if ($rowsAffected === 0) continue; // Duplicate — another process already created it

                    $newOccId = (int)$pdo->lastInsertId();
                    $createdCount++;

                    // Create assignment record for this occurrence
                    try {
                        $pdo->prepare("
                            INSERT INTO task_reminder_assignments (
                                task_id, assigned_by_admin_id, assigned_by_username,
                                assigned_to_admin_id, assigned_to_username,
                                assigned_at, is_current
                            ) VALUES (?, ?, ?, ?, ?, ?, 1)
                        ")->execute([
                            $newOccId, $series['created_by_admin_id'], $series['created_by_username'],
                            $series['assigned_to_admin_id'], $series['assigned_to_username'], $nowDate
                        ]);
                    } catch (Throwable $eAss) {}

                    // Create CREATED lifecycle event
                    try {
                        $detailsJson = json_encode([
                            'series_id' => $seriesId,
                            'occurrence_date' => $occDate,
                            'remind_at' => $remindAt,
                            'recurrence_type' => $series['recurrence_type']
                        ]);
                        $pdo->prepare("
                            INSERT INTO task_reminder_status_history (
                                task_id, event_type, old_status, new_status,
                                changed_by_admin_id, changed_by_username, remarks, details_json, changed_at
                            ) VALUES (?, 'CREATED', NULL, 'pending', ?, 'SYSTEM', 'Recurring occurrence materialized', ?, ?)
                        ")->execute([$newOccId, $series['created_by_admin_id'], $detailsJson, $nowDate]);
                    } catch (Throwable $eHist) {}

                    // Create idempotent TASK_AVAILABLE notification for assignee
                    $assigneeUsername = $series['assigned_to_username'] ?: $series['assigned_to'];
                    if ($assigneeUsername && $assigneeUsername !== '__ALL__') {
                        try {
                            // Unique event key: guarantees idempotency even if crash occurs
                            // between occurrence creation and notification creation
                            $eventKey = "TASK_AVAILABLE:{$newOccId}";
                            $formattedTime = date('h:i A', strtotime($remindAt));
                            $notifMsg = "Today's task is available: {$series['title']}, due {$formattedTime}";

                            if ($driver === 'mysql') {
                                $pdo->prepare("
                                    INSERT INTO task_reminder_notifications (
                                        task_id, recipient_admin_id, recipient_username,
                                        sender_admin_id, sender_username,
                                        notification_type, event_key, message, is_read, created_at
                                    ) VALUES (?, ?, ?, ?, ?, 'TASK_AVAILABLE', ?, ?, 0, ?)
                                    ON DUPLICATE KEY UPDATE id = id
                                ")->execute([
                                    $newOccId, $series['assigned_to_admin_id'], $assigneeUsername,
                                    $series['created_by_admin_id'], $series['created_by_username'],
                                    $eventKey, $notifMsg, $nowDate
                                ]);
                            } else {
                                $pdo->prepare("
                                    INSERT OR IGNORE INTO task_reminder_notifications (
                                        task_id, recipient_admin_id, recipient_username,
                                        sender_admin_id, sender_username,
                                        notification_type, event_key, message, is_read, created_at
                                    ) VALUES (?, ?, ?, ?, ?, 'TASK_AVAILABLE', ?, ?, 0, ?)
                                ")->execute([
                                    $newOccId, $series['assigned_to_admin_id'], $assigneeUsername,
                                    $series['created_by_admin_id'], $series['created_by_username'],
                                    $eventKey, $notifMsg, $nowDate
                                ]);
                            }
                        } catch (Throwable $eNotif) {}
                    }

                } catch (Throwable $eIns) {
                    // Log unexpected errors (not duplicate key)
                    error_log("task_reminders_materialize occurrence insert error (series={$seriesId}, date={$occDate}): " . $eIns->getMessage());
                }
            }
        }
    } catch (Throwable $e) {
        error_log("task_reminders_materialize_occurrences error: " . $e->getMessage());
    }

    return $createdCount;
}

/**
 * Stop a recurring series. Sets recurrence_stopped_at, no occurrences deleted.
 * Only Creator, Assigner, or Super Admin can stop a series.
 */
function task_reminders_stop_series(PDO $pdo, int $series_parent_id, int $admin_id, string $admin_username, bool $is_super_admin = false): array {
    if (!reminders_table_exists($pdo) || $series_parent_id <= 0) {
        return ['success' => false, 'message' => 'Invalid series ID.'];
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM reminders WHERE id = ? AND is_series_parent = 1 LIMIT 1");
        $stmt->execute([$series_parent_id]);
        $series = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$series) {
            return ['success' => false, 'message' => 'Recurring series not found.'];
        }

        if ($series['recurrence_stopped_at']) {
            return ['success' => false, 'message' => 'This series is already stopped.'];
        }

        // Authorization: Creator, Assigner, or Super Admin
        $isCreator = (($admin_id > 0 && !empty($series['created_by_admin_id']) && (int)$series['created_by_admin_id'] === $admin_id) || (empty($series['created_by_admin_id']) && ($series['created_by_username'] === $admin_username || $series['created_by'] === $admin_username)));
        $isAssigner = (($admin_id > 0 && !empty($series['assigned_by_admin_id']) && (int)$series['assigned_by_admin_id'] === $admin_id) || (empty($series['assigned_by_admin_id']) && $series['assigned_by_username'] === $admin_username));
        if (!$is_super_admin && !$isCreator && !$isAssigner) {
            return ['success' => false, 'message' => 'Only the task creator, assigner, or super admin can stop this series.'];
        }

        $nowDate = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE reminders SET recurrence_stopped_at = ? WHERE id = ?")->execute([$nowDate, $series_parent_id]);

        // Log SERIES_STOPPED event
        $detailsJson = json_encode([
            'series_id' => $series_parent_id,
            'recurrence_type' => $series['recurrence_type'],
            'stopped_by' => $admin_username
        ]);
        $pdo->prepare("
            INSERT INTO task_reminder_status_history (
                task_id, event_type, old_status, new_status,
                changed_by_admin_id, changed_by_username, remarks, details_json, changed_at
            ) VALUES (?, 'SERIES_STOPPED', 'active', 'stopped', ?, ?, 'Recurring series stopped', ?, ?)
        ")->execute([$series_parent_id, $admin_id, $admin_username, $detailsJson, $nowDate]);

        return ['success' => true, 'message' => 'Recurring series stopped. No new occurrences will be created.'];
    } catch (Exception $e) {
        error_log("task_reminders_stop_series error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to stop series: ' . $e->getMessage()];
    }
}

/**
 * Get series info and occurrence history for monitoring view.
 */
function task_reminders_get_series_info(PDO $pdo, int $series_parent_id, int $admin_id, string $admin_username, bool $is_super_admin = false): ?array {
    if (!reminders_table_exists($pdo) || $series_parent_id <= 0) return null;

    try {
        $stmt = $pdo->prepare("SELECT r.*, tt.name as task_type_name FROM reminders r LEFT JOIN task_reminder_types tt ON tt.id = r.task_type_id WHERE r.id = ? AND r.is_series_parent = 1 LIMIT 1");
        $stmt->execute([$series_parent_id]);
        $series = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$series) return null;

        // Authorization: Creator, Assigner, Assignee, or Super Admin
        $isCreator = (($admin_id > 0 && !empty($series['created_by_admin_id']) && (int)$series['created_by_admin_id'] === $admin_id) || (empty($series['created_by_admin_id']) && ($series['created_by_username'] === $admin_username || $series['created_by'] === $admin_username)));
        $isAssigner = (($admin_id > 0 && !empty($series['assigned_by_admin_id']) && (int)$series['assigned_by_admin_id'] === $admin_id) || (empty($series['assigned_by_admin_id']) && $series['assigned_by_username'] === $admin_username));
        $isAssignee = (($admin_id > 0 && !empty($series['assigned_to_admin_id']) && (int)$series['assigned_to_admin_id'] === $admin_id) || (empty($series['assigned_to_admin_id']) && ($series['assigned_to_username'] === $admin_username || $series['assigned_to'] === $admin_username)));
        if (!$is_super_admin && !$isCreator && !$isAssigner && !$isAssignee) return null;

        // Get all materialized occurrences ordered by date
        $occStmt = $pdo->prepare("SELECT id, occurrence_date, remind_at, status, completed_at, completed_by_username FROM reminders WHERE recurrence_series_id = ? AND is_series_parent = 0 ORDER BY occurrence_date DESC");
        $occStmt->execute([$series_parent_id]);
        $occurrences = $occStmt->fetchAll(PDO::FETCH_ASSOC);

        $now = time();
        foreach ($occurrences as &$occ) {
            $occ['formatted_due'] = date('d M Y, h:i A', strtotime($occ['remind_at']));
            $occ['formatted_date'] = date('d M', strtotime($occ['occurrence_date']));
            $occ['is_overdue'] = in_array($occ['status'], ['pending', 'in_progress']) && strtotime($occ['remind_at']) < $now;
        }

        $series['task_type_name'] = $series['task_type_name'] ?: 'General Task';
        $series['is_stopped'] = !empty($series['recurrence_stopped_at']);
        $series['formatted_start'] = date('d M Y', strtotime($series['recurrence_start_date']));
        $series['formatted_end'] = $series['recurrence_end_date'] ? date('d M Y', strtotime($series['recurrence_end_date'])) : 'Never';

        return [
            'series' => $series,
            'occurrences' => $occurrences,
            'is_creator' => $isCreator,
            'is_assigner' => $isAssigner,
            'is_assignee' => $isAssignee,
            'is_super_admin' => $is_super_admin
        ];
    } catch (Exception $e) {
        error_log("task_reminders_get_series_info error: " . $e->getMessage());
        return null;
    }
}

/**
 * List recurring series for monitoring dashboard.
 * Returns series parent rows with occurrence status summary.
 */
function task_reminders_list_series(PDO $pdo, int $admin_id, string $admin_username, array $filters = [], bool $is_super_admin = false): array {
    task_reminders_ensure_schema($pdo);
    if (!reminders_table_exists($pdo)) return [];

    try {
        $where = ["r.is_series_parent = 1", "r.status != 'deleted'"];
        $params = [];

        // Scoping: Normal admin can see series where they are Creator, Assigner, or Assignee
        if (!$is_super_admin) {
            $where[] = "(
                r.assigned_by_admin_id = ? OR (r.assigned_by_admin_id IS NULL AND r.assigned_by_username = ?)
                OR r.created_by_admin_id = ? OR (r.created_by_admin_id IS NULL AND (r.created_by_username = ? OR r.created_by = ?))
                OR r.assigned_to_admin_id = ? OR (r.assigned_to_admin_id IS NULL AND (r.assigned_to_username = ? OR r.assigned_to = ?))
            )";
            $params[] = $admin_id;
            $params[] = $admin_username;
            $params[] = $admin_id;
            $params[] = $admin_username;
            $params[] = $admin_username;
            $params[] = $admin_id;
            $params[] = $admin_username;
            $params[] = $admin_username;
        } else {
            // Super Admin: Global overview; optional filter by specific assigner/creator
            if (!empty($filters['assigned_by_username'])) {
                $where[] = "(r.assigned_by_username = ? OR (r.assigned_by_username IS NULL AND (r.created_by_username = ? OR r.created_by = ?)))";
                $params[] = $filters['assigned_by_username'];
                $params[] = $filters['assigned_by_username'];
                $params[] = $filters['assigned_by_username'];
            }
        }

        $statusFilter = strtolower(trim($filters['status'] ?? 'active'));
        if ($statusFilter === 'active') {
            $where[] = "r.recurrence_stopped_at IS NULL";
        } elseif ($statusFilter === 'stopped') {
            $where[] = "r.recurrence_stopped_at IS NOT NULL";
        }

        if (!empty($filters['assigned_to_username'])) {
            $where[] = "(r.assigned_to_username = ? OR r.assigned_to = ?)";
            $params[] = $filters['assigned_to_username'];
            $params[] = $filters['assigned_to_username'];
        }

        $sql = "SELECT r.*, tt.name as task_type_name
                FROM reminders r
                LEFT JOIN task_reminder_types tt ON tt.id = r.task_type_id
                WHERE " . implode(" AND ", $where) . "
                ORDER BY r.created_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Enrich each series with occurrence stats
        foreach ($rows as &$row) {
            $row['task_type_name'] = $row['task_type_name'] ?: 'General Task';
            $row['is_stopped'] = !empty($row['recurrence_stopped_at']);
            $row['formatted_start'] = $row['recurrence_start_date'] ? date('d M Y', strtotime($row['recurrence_start_date'])) : '';
            $row['formatted_end'] = $row['recurrence_end_date'] ? date('d M Y', strtotime($row['recurrence_end_date'])) : 'Never';
            $row['recurrence_label'] = ucfirst($row['recurrence_type']);

            // Count occurrences by status
            $statsStmt = $pdo->prepare("
                SELECT status, COUNT(*) as cnt
                FROM reminders
                WHERE recurrence_series_id = ? AND is_series_parent = 0
                GROUP BY status
            ");
            $statsStmt->execute([$row['id']]);
            $stats = $statsStmt->fetchAll(PDO::FETCH_KEY_PAIR);
            $row['occurrence_stats'] = [
                'total' => array_sum($stats),
                'pending' => (int)($stats['pending'] ?? 0),
                'in_progress' => (int)($stats['in_progress'] ?? 0),
                'completed' => (int)($stats['completed'] ?? 0),
                'cancelled' => (int)($stats['cancelled'] ?? 0)
            ];
        }

        return $rows;
    } catch (Exception $e) {
        error_log("task_reminders_list_series error: " . $e->getMessage());
        return [];
    }
}

/**
 * Fetch unread notifications for current admin (for popups & badge).
 */
function task_reminders_get_unread_notifications(PDO $pdo, int $admin_id, string $admin_username): array {
    if (!reminders_table_exists($pdo)) {
        return [];
    }

    try {
        $stmt = $pdo->prepare("
            SELECT n.*, r.title as task_title, r.status as task_status, tt.name as task_type_name
            FROM task_reminder_notifications n
            JOIN reminders r ON r.id = n.task_id
            LEFT JOIN task_reminder_types tt ON tt.id = r.task_type_id
            WHERE (n.recipient_admin_id = ? OR n.recipient_username = ?)
            AND n.is_read = 0 AND n.is_dismissed = 0
            ORDER BY n.created_at DESC
            LIMIT 10
        ");
        $stmt->execute([$admin_id, $admin_username]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $r['formatted_time'] = date('d M Y, h:i A', strtotime($r['created_at']));
        }
        return $rows;
    } catch (Exception $e) {
        error_log("task_reminders_get_unread_notifications error: " . $e->getMessage());
        return [];
    }
}

/**
 * Dismiss / Mark Read a notification.
 */
function task_reminders_dismiss_notification(PDO $pdo, int $notification_id, int $admin_id, string $admin_username): bool {
    try {
        $nowDate = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("UPDATE task_reminder_notifications SET is_read = 1, is_dismissed = 1, read_at = ?
                               WHERE id = ? AND (recipient_admin_id = ? OR recipient_username = ?)");
        return $stmt->execute([$nowDate, $notification_id, $admin_id, $admin_username]);
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Mark notifications as read for current admin (e.g. on visiting task-reminders.php).
 */
function task_reminders_mark_notifications_read(PDO $pdo, int $admin_id, string $admin_username, ?string $type = null): bool {
    if (!reminders_table_exists($pdo)) return false;
    try {
        $nowDate = date('Y-m-d H:i:s');
        if ($type !== null) {
            $stmt = $pdo->prepare("UPDATE task_reminder_notifications
                                   SET is_read = 1, is_dismissed = 1, read_at = ?
                                   WHERE (recipient_admin_id = ? OR (recipient_admin_id IS NULL AND recipient_username = ?))
                                   AND notification_type = ?
                                   AND is_read = 0");
            return $stmt->execute([$nowDate, $admin_id, $admin_username, $type]);
        } else {
            $stmt = $pdo->prepare("UPDATE task_reminder_notifications
                                   SET is_read = 1, is_dismissed = 1, read_at = ?
                                   WHERE (recipient_admin_id = ? OR (recipient_admin_id IS NULL AND recipient_username = ?))
                                   AND is_read = 0");
            return $stmt->execute([$nowDate, $admin_id, $admin_username]);
        }
    } catch (Exception $e) {
        error_log("task_reminders_mark_notifications_read error: " . $e->getMessage());
        return false;
    }
}

/**
 * Super Admin Soft-Delete Task (Immutable Audit Trail Preserved).
 * Excludes task from all operational views without physically deleting rows.
 */
function task_reminders_delete(PDO $pdo, int $task_id, string $reason, int $admin_id, string $admin_username, bool $is_super_admin): array {
    if (!$is_super_admin) {
        return ['success' => false, 'message' => 'Unauthorized: Only Super Admin can delete tasks.'];
    }
    task_reminders_ensure_schema($pdo);
    if (!reminders_table_exists($pdo) || $task_id <= 0) {
        return ['success' => false, 'message' => 'Invalid task ID.'];
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM reminders WHERE id = ? LIMIT 1");
        $stmt->execute([$task_id]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$task) {
            return ['success' => false, 'message' => 'Task not found.'];
        }

        if ($task['status'] === 'deleted') {
            return ['success' => true, 'message' => 'Task is already deleted.'];
        }

        $old_status = $task['status'];
        $nowDate = date('Y-m-d H:i:s');

        // Safe soft-delete on reminders row
        $stmtUpd = $pdo->prepare("
            UPDATE reminders SET
                status = 'deleted',
                deleted_at = ?,
                deleted_by_admin_id = ?,
                deleted_by_username = ?,
                last_status_updated_at = ?
            WHERE id = ?
        ");
        $stmtUpd->execute([$nowDate, $admin_id, $admin_username, $nowDate, $task_id]);

        // If recurring series parent, also stop the series
        if (!empty($task['is_series_parent'])) {
            $stmtStop = $pdo->prepare("UPDATE reminders SET recurrence_stopped_at = COALESCE(recurrence_stopped_at, ?) WHERE id = ?");
            $stmtStop->execute([$nowDate, $task_id]);
        }

        // Record immutable DELETED event in status history
        $stmtHist = $pdo->prepare("
            INSERT INTO task_reminder_status_history (
                task_id, event_type, old_status, new_status,
                changed_by_admin_id, changed_by_username, remarks, changed_at
            ) VALUES (?, 'DELETED', ?, 'deleted', ?, ?, ?, ?)
        ");
        $stmtHist->execute([
            $task_id, $old_status, $admin_id, $admin_username,
            $reason ? "Deleted by Super Admin: {$reason}" : "Deleted by Super Admin ({$admin_username})",
            $nowDate
        ]);

        // Dismiss any active unread notifications for this task
        try {
            $stmtNotif = $pdo->prepare("UPDATE task_reminder_notifications SET is_read = 1, is_dismissed = 1, read_at = ? WHERE task_id = ? AND is_read = 0");
            $stmtNotif->execute([$nowDate, $task_id]);
        } catch (Exception $eN) {}

        return [
            'success' => true,
            'message' => 'Task deleted successfully.'
        ];
    } catch (Exception $e) {
        error_log("task_reminders_delete error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to delete task: ' . $e->getMessage()];
    }
}

/**
 * Backward-Compatible Wrappers for Legacy Subsystems
 */
function reminders_for($pdo, $admin, $statuses = ['pending']) {
    return task_reminders_list_my_tasks($pdo, 0, $admin, ['status' => implode(',', $statuses)]);
}

function reminders_due($pdo, $admin) {
    if (!reminders_table_exists($pdo)) return [];
    try {
        $nowDate = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("
            SELECT r.*, tt.name as task_type_name FROM reminders r
            LEFT JOIN task_reminder_types tt ON tt.id = r.task_type_id
            WHERE r.status IN ('pending', 'in_progress') AND r.remind_at <= ?
            AND (r.assigned_to = ? OR r.assigned_to_username = ? OR r.assigned_to = '__ALL__')
            ORDER BY r.remind_at ASC
        ");
        $stmt->execute([$nowDate, $admin, $admin]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

/**
 * @deprecated Due emails disabled. Task reminders now use in-app notifications exclusively.
 * Kept as no-op for backward compatibility with callers (e.g. admin_nav.php).
 */
function reminders_send_due_emails($pdo) {
    // DISABLED: Due emails replaced by in-app notification system.
    // The task_reminder_notifications table + header panel provide real-time alerts.
    return;
}

function reminders_email($recipients, $r) {
    $to = implode(', ', $recipients);
    $when = date('d M Y, h:i A', strtotime($r['remind_at']));
    $title = htmlspecialchars($r['title']);
    $notes = nl2br(htmlspecialchars($r['notes'] ?? ''));
    $subject = '=?UTF-8?B?' . base64_encode('Task Reminder: ' . $r['title'] . ' | PEPP Learning') . '?=';

    $html = '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f5f5f4;font-family:Segoe UI,Arial,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f4;padding:28px 12px;"><tr><td align="center">
<table role="presentation" width="540" cellpadding="0" cellspacing="0" style="max-width:540px;width:100%;background:#fff;border-radius:16px;overflow:hidden;border:1px solid #e7e5e4;">
  <tr><td style="background:#E8980C;padding:22px 30px;">
      <div style="font-size:22px;font-weight:800;color:#fff;letter-spacing:-0.5px;">pepp <span style="font-weight:400;font-size:12px;letter-spacing:3px;">LEARNING</span></div>
      <div style="font-size:12px;color:rgba(255,255,255,.85);margin-top:2px;">Task Reminders &amp; Accountability</div>
  </td></tr>
  <tr><td style="padding:28px 30px 8px;">
      <div style="display:inline-block;background:#fef3c7;color:#b45309;font-size:12px;font-weight:700;border-radius:50px;padding:5px 14px;">&#9200; Task Due Alert</div>
      <h1 style="font-size:19px;color:#1f2937;margin:16px 0 6px;">' . $title . '</h1>
      <p style="font-size:13px;color:#9ca3af;margin:0 0 14px;">Scheduled for ' . $when . '</p>
      ' . ($notes ? '<div style="font-size:14px;color:#374151;line-height:1.6;background:#fafaf9;border:1px solid #e7e5e4;border-radius:10px;padding:14px 16px;">' . $notes . '</div>' : '') . '
  </td></tr>
  <tr><td style="padding:14px 30px 26px;">
      <p style="font-size:12.5px;color:#9ca3af;line-height:1.6;margin:0;">Open the PEPP admin console to update status, postpone, or complete this task.<br>This mailbox is not monitored - please do not reply.</p>
  </td></tr>
  <tr><td style="background:#1c1917;padding:14px 30px;text-align:center;">
      <div style="font-size:11px;color:#a8a29e;">&copy; ' . date('Y') . ' PEPP Learning - Labinc Education Pvt. Ltd.</div>
  </td></tr>
</table></td></tr></table></body></html>';

    $text = "Task Reminder Due - PEPP Learning\n\n{$r['title']}\nScheduled: {$when}\n\n" . ($r['notes'] ?? '') . "\n\nOpen the PEPP admin console to manage this task.";

    require_once __DIR__ . '/mailer.php';
    try {
        pepp_mail($to, $subject, $html, $text, [], pepp_mail_from_address(), pepp_mail_from_name());
    } catch (Exception $e) {
        error_log('reminder mail: ' . $e->getMessage());
    }
}

/**
 * Authoritative Report Data Aggregator for Super Admin Work & Performance Reports
 *
 * Implements:
 * 1. Decoupled event filter semantics (DB status is never conflated with filtered activity)
 * 2. Explicit report_activity_date strictly bounded within selected date range
 * 3. Strict separation of Postponed Tasks vs Postponement Events
 * 4. Hybrid task-centric retrieval preventing omission of postponed/pending tasks
 * 5. Intelligent same-day similar task grouping without loss of times, notes, or remarks
 */
function task_reminders_get_history_report_data(
    PDO $pdo,
    array $filters = [],
    ?int $admin_id = null,
    ?string $admin_username = null,
    bool $is_super_admin = false
): array {
    task_reminders_ensure_schema($pdo);
    if (!reminders_table_exists($pdo)) {
        return [
            'scope' => [],
            'summary' => [],
            'task_types' => [],
            'admins' => [],
            'days' => []
        ];
    }

    try {
        // 1. Resolve normalized filters
        $event_type = strtoupper(trim($filters['event_type'] ?? ''));
        $valid_events = ['CREATED', 'ASSIGNED', 'REASSIGNED', 'STARTED', 'POSTPONED', 'COMPLETED', 'CANCELLED'];
        if (!in_array($event_type, $valid_events, true)) {
            $event_type = '';
        }

        $admin_filter = trim($filters['admin'] ?? '');
        $date_preset = strtolower(trim($filters['date_preset'] ?? $filters['date_filter'] ?? ''));
        $raw_date_from = trim($filters['date_from'] ?? '');
        $raw_date_to = trim($filters['date_to'] ?? '');

        $resolved_date_from = null;
        $resolved_date_to = null;

        $todayDate = date('Y-m-d');
        $tomorrowDate = date('Y-m-d', strtotime('+1 day'));
        $mondayThisWeek = date('Y-m-d', strtotime('monday this week'));
        $sundayThisWeek = date('Y-m-d', strtotime('sunday this week'));

        if ($date_preset === 'today') {
            $resolved_date_from = $todayDate;
            $resolved_date_to = $todayDate;
        } elseif ($date_preset === 'tomorrow') {
            $resolved_date_from = $tomorrowDate;
            $resolved_date_to = $tomorrowDate;
        } elseif ($date_preset === 'this_week') {
            $resolved_date_from = $mondayThisWeek;
            $resolved_date_to = $sundayThisWeek;
        } elseif ($date_preset === 'custom' || !empty($raw_date_from) || !empty($raw_date_to)) {
            $resolved_date_from = !empty($raw_date_from) ? $raw_date_from : $raw_date_to;
            $resolved_date_to = !empty($raw_date_to) ? $raw_date_to : $raw_date_from;
        }

        if ($resolved_date_from && $resolved_date_to && $resolved_date_from > $resolved_date_to) {
            $tmp = $resolved_date_from;
            $resolved_date_from = $resolved_date_to;
            $resolved_date_to = $tmp;
        }

        $startTs = $resolved_date_from ? ($resolved_date_from . ' 00:00:00') : null;
        $endTs = $resolved_date_to ? ($resolved_date_to . ' 23:59:59') : null;

        // Human-readable labels
        $admin_full_name = '';
        if (!empty($admin_filter)) {
            try {
                if (admins_table_exists($pdo)) {
                    $stAdm = $pdo->prepare("SELECT full_name, username FROM admins WHERE username = ? LIMIT 1");
                    $stAdm->execute([$admin_filter]);
                    $admRow = $stAdm->fetch(PDO::FETCH_ASSOC);
                    if ($admRow) {
                        $admin_full_name = $admRow['full_name'] ?: $admRow['username'];
                    }
                }
            } catch (Exception $eAdm) {}
            if (!$admin_full_name) {
                $admin_full_name = $admin_filter;
            }
        }

        $period_label = 'All Time / Complete History';
        if ($resolved_date_from && $resolved_date_to) {
            if ($resolved_date_from === $resolved_date_to) {
                $period_label = date('d M Y', strtotime($resolved_date_from));
            } else {
                $period_label = date('d M Y', strtotime($resolved_date_from)) . ' — ' . date('d M Y', strtotime($resolved_date_to));
            }
        }

        $scope = [
            'event_type' => $event_type,
            'event_label' => !empty($event_type) ? ucfirst(strtolower($event_type)) : 'All Events',
            'admin' => $admin_filter,
            'admin_label' => !empty($admin_filter) ? $admin_full_name : 'All Admins',
            'date_preset' => $date_preset,
            'date_from' => $resolved_date_from,
            'date_to' => $resolved_date_to,
            'period_label' => $period_label,
            'generated_at' => date('d M Y, h:i A'),
            'generated_by' => $admin_username ? ($is_super_admin ? "Super Admin ({$admin_username})" : $admin_username) : 'Super Admin'
        ];

        // 2. Resolve matching task IDs
        $where = [];
        $params = [];

        // Exclude templates and soft deleted
        $where[] = "(r.is_series_parent = 0 OR r.is_series_parent IS NULL)";
        $where[] = "r.deleted_at IS NULL";
        $where[] = "r.status != 'deleted'";

        // Non-super admin security scoping
        if (!$is_super_admin && $admin_id !== null && $admin_username !== null) {
            $where[] = "(
                r.assigned_to_admin_id = ? OR (r.assigned_to_admin_id IS NULL AND (r.assigned_to_username = ? OR r.assigned_to = ?))
                OR r.assigned_by_admin_id = ? OR (r.assigned_by_admin_id IS NULL AND r.assigned_by_username = ?)
                OR r.created_by_admin_id = ? OR (r.created_by_admin_id IS NULL AND (r.created_by_username = ? OR r.created_by = ?))
            )";
            for ($i = 0; $i < 8; $i++) {
                $params[] = ($i === 0 || $i === 3 || $i === 5) ? $admin_id : $admin_username;
            }
        }

        // Admin filter
        if (!empty($admin_filter)) {
            $where[] = "(r.assigned_to_username = ? OR r.assigned_to = ? OR r.created_by_username = ? OR r.created_by = ? OR r.assigned_by_username = ? OR trsh.changed_by_username = ?)";
            $params[] = $admin_filter;
            $params[] = $admin_filter;
            $params[] = $admin_filter;
            $params[] = $admin_filter;
            $params[] = $admin_filter;
            $params[] = $admin_filter;
        }

        // Date and Event Scoping
        if (!empty($event_type)) {
            // Specific event filter
            $where[] = "trsh.event_type = ?";
            $params[] = $event_type;

            if ($startTs !== null && $endTs !== null) {
                $where[] = "trsh.changed_at >= ? AND trsh.changed_at <= ?";
                $params[] = $startTs;
                $params[] = $endTs;
            }
        } else {
            // "All Events" (Task-Centric Hybrid: Due in range, Completed in range, or Active in range)
            if ($startTs !== null && $endTs !== null) {
                $where[] = "(
                    (r.remind_at >= ? AND r.remind_at <= ?)
                    OR (r.completed_at >= ? AND r.completed_at <= ?)
                    OR (trsh.changed_at >= ? AND trsh.changed_at <= ?)
                )";
                $params[] = $startTs;
                $params[] = $endTs;
                $params[] = $startTs;
                $params[] = $endTs;
                $params[] = $startTs;
                $params[] = $endTs;
            }
        }

        $whereClause = "WHERE " . implode(" AND ", $where);

        $sqlIds = "SELECT DISTINCT r.id as task_id
                   FROM reminders r
                   LEFT JOIN task_reminder_status_history trsh ON trsh.task_id = r.id
                   {$whereClause}";

        $stmtIds = $pdo->prepare($sqlIds);
        $stmtIds->execute($params);
        $taskIds = $stmtIds->fetchAll(PDO::FETCH_COLUMN);

        if (empty($taskIds)) {
            return [
                'scope' => $scope,
                'summary' => [
                    'total_tasks' => 0,
                    'completed' => 0,
                    'pending' => 0,
                    'in_progress' => 0,
                    'overdue' => 0,
                    'open_total' => 0,
                    'postponed_tasks' => 0,
                    'postponement_events' => 0,
                    'completion_rate' => 0.0,
                    'active_task_types' => 0,
                    'working_days' => 0
                ],
                'task_types' => [],
                'admins' => [],
                'days' => []
            ];
        }

        // 3. Hydrate tasks and history
        $inPlaceholders = implode(',', array_fill(0, count($taskIds), '?'));

        $sqlTasks = "SELECT r.*, tt.name as task_type_name
                     FROM reminders r
                     LEFT JOIN task_reminder_types tt ON tt.id = r.task_type_id
                     WHERE r.id IN ({$inPlaceholders})
                     ORDER BY r.remind_at ASC, r.id ASC";
        $stmtTasks = $pdo->prepare($sqlTasks);
        $stmtTasks->execute($taskIds);
        $tasksRaw = $stmtTasks->fetchAll(PDO::FETCH_ASSOC);

        $sqlHist = "SELECT * FROM task_reminder_status_history
                    WHERE task_id IN ({$inPlaceholders})
                    ORDER BY changed_at ASC, id ASC";
        $stmtHist = $pdo->prepare($sqlHist);
        $stmtHist->execute($taskIds);
        $allHistRows = $stmtHist->fetchAll(PDO::FETCH_ASSOC);

        $historyByTask = [];
        foreach ($allHistRows as $h) {
            $historyByTask[(int)$h['task_id']][] = $h;
        }

        // 4. Evaluate each task's period status, postponement counts, and explicit report_activity_date
        $processedTasks = [];
        $nowTs = time();

        foreach ($tasksRaw as $task) {
            $tid = (int)$task['id'];
            $tEvents = $historyByTask[$tid] ?? [];

            // Filter history events falling within [startTs, endTs]
            $inRangeEvents = [];
            $inRangePostponeEvents = 0;
            $lifetimePostponeEvents = 0;
            $inRangeCompletedEvents = [];

            foreach ($tEvents as $ev) {
                if ($ev['event_type'] === 'POSTPONED') {
                    $lifetimePostponeEvents++;
                }

                $evTs = $ev['changed_at'];
                $isInRange = ($startTs === null || ($evTs >= $startTs && $evTs <= $endTs));
                if ($isInRange) {
                    $inRangeEvents[] = $ev;
                    if ($ev['event_type'] === 'POSTPONED') {
                        $inRangePostponeEvents++;
                    } elseif ($ev['event_type'] === 'COMPLETED') {
                        $inRangeCompletedEvents[] = $ev;
                    }
                }
            }

            // Determine period status and explicit report_activity_date
            $periodStatus = 'pending';
            $isCompletedInPeriod = false;
            $reportActivityDate = $todayDate;
            $completedAtTs = null;
            $completerUsername = null;
            $completionRemarks = '';

            if (!empty($event_type)) {
                // Event-filter mode: driven strictly by matching history event in range
                $matchingEvents = array_filter($inRangeEvents, function($e) use ($event_type) {
                    return $e['event_type'] === $event_type;
                });
                $firstMatch = reset($matchingEvents);
                if ($firstMatch) {
                    $reportActivityDate = date('Y-m-d', strtotime($firstMatch['changed_at']));
                } elseif ($resolved_date_from) {
                    $reportActivityDate = $resolved_date_from;
                }

                if ($event_type === 'COMPLETED') {
                    $periodStatus = 'completed';
                    $isCompletedInPeriod = true;
                    $completedAtTs = $firstMatch ? $firstMatch['changed_at'] : $task['completed_at'];
                    $completerUsername = $firstMatch ? ($firstMatch['changed_by_username'] ?: $task['completed_by_username']) : $task['completed_by_username'];
                    $completionRemarks = $firstMatch ? ($firstMatch['remarks'] ?: $task['latest_remarks']) : $task['latest_remarks'];
                } elseif ($event_type === 'POSTPONED') {
                    $periodStatus = 'pending';
                    $isCompletedInPeriod = false;
                } elseif ($event_type === 'CANCELLED') {
                    $periodStatus = 'cancelled';
                    $isCompletedInPeriod = false;
                } elseif ($event_type === 'STARTED') {
                    $periodStatus = 'in_progress';
                    $isCompletedInPeriod = false;
                } else {
                    $periodStatus = ($task['status'] === 'in_progress') ? 'in_progress' : 'pending';
                    $isCompletedInPeriod = false;
                }
            } else {
                // All Events mode
                $hasCompletedInRange = !empty($inRangeCompletedEvents)
                    || (!empty($task['completed_at']) && ($startTs === null || ($task['completed_at'] >= $startTs && $task['completed_at'] <= $endTs)));

                if ($hasCompletedInRange) {
                    $periodStatus = 'completed';
                    $isCompletedInPeriod = true;
                    $latestComp = !empty($inRangeCompletedEvents) ? end($inRangeCompletedEvents) : null;
                    $completedAtTs = $latestComp ? $latestComp['changed_at'] : $task['completed_at'];
                    $completerUsername = $latestComp ? ($latestComp['changed_by_username'] ?: $task['completed_by_username']) : $task['completed_by_username'];
                    $completionRemarks = $latestComp ? ($latestComp['remarks'] ?: $task['latest_remarks']) : $task['latest_remarks'];
                    $reportActivityDate = date('Y-m-d', strtotime($completedAtTs));
                } else {
                    $isCompletedInPeriod = false;
                    if ($task['status'] === 'cancelled') {
                        $periodStatus = 'cancelled';
                        $reportActivityDate = !empty($inRangeEvents) ? date('Y-m-d', strtotime(end($inRangeEvents)['changed_at'])) : date('Y-m-d', strtotime($task['remind_at']));
                    } elseif ($inRangePostponeEvents > 0) {
                        $periodStatus = 'pending';
                        $postponeEvents = array_filter($inRangeEvents, function($e) { return $e['event_type'] === 'POSTPONED'; });
                        $latestPostpone = end($postponeEvents);
                        $reportActivityDate = date('Y-m-d', strtotime($latestPostpone['changed_at']));
                    } elseif ($startTs === null || ($task['remind_at'] >= $startTs && $task['remind_at'] <= $endTs)) {
                        $isOverdue = strtotime($task['remind_at']) < $nowTs;
                        $periodStatus = ($task['status'] === 'in_progress') ? 'in_progress' : ($isOverdue ? 'overdue' : 'pending');
                        $reportActivityDate = date('Y-m-d', strtotime($task['remind_at']));
                    } elseif (!empty($inRangeEvents)) {
                        $firstEv = reset($inRangeEvents);
                        $reportActivityDate = date('Y-m-d', strtotime($firstEv['changed_at']));
                        $periodStatus = ($task['status'] === 'in_progress') ? 'in_progress' : 'pending';
                    } else {
                        $reportActivityDate = $resolved_date_from ?: date('Y-m-d', strtotime($task['remind_at']));
                        $periodStatus = 'pending';
                    }
                }
            }

            // Strictly clamp report_activity_date to [resolved_date_from, resolved_date_to]
            if ($resolved_date_from && $reportActivityDate < $resolved_date_from) {
                $reportActivityDate = $resolved_date_from;
            }
            if ($resolved_date_to && $reportActivityDate > $resolved_date_to) {
                $reportActivityDate = $resolved_date_to;
            }

            $taskPostponeCount = ($startTs !== null && $endTs !== null) ? $inRangePostponeEvents : $lifetimePostponeEvents;
            $wasPostponedInPeriod = ($inRangePostponeEvents > 0);

            $processedTasks[] = [
                'id' => $tid,
                'title' => $task['title'],
                'notes' => $task['notes'] ?? '',
                'remind_at' => $task['remind_at'],
                'scheduled_time' => date('h:i A', strtotime($task['remind_at'])),
                'task_type_id' => (int)($task['task_type_id'] ?? 0),
                'task_type_name' => $task['task_type_name'] ?: 'General Task',
                'assigned_to_username' => $task['assigned_to_username'] ?: ($task['assigned_to'] ?: 'Unassigned'),
                'created_by_username' => $task['created_by_username'] ?: ($task['created_by'] ?: 'System'),
                'assigned_by_username' => $task['assigned_by_username'] ?: $task['created_by_username'],
                'period_status' => $periodStatus,
                'is_completed' => $isCompletedInPeriod,
                'completed_at' => $completedAtTs ? date('d M Y, h:i A', strtotime($completedAtTs)) : null,
                'completed_by' => $completerUsername,
                'completion_remarks' => $completionRemarks ?: ($task['latest_remarks'] ?? ''),
                'latest_remarks' => $task['latest_remarks'] ?? '',
                'postpone_events_count' => $taskPostponeCount,
                'was_postponed' => $wasPostponedInPeriod,
                'lifetime_postpone_events' => $lifetimePostponeEvents,
                'report_activity_date' => $reportActivityDate,
            ];
        }

        // 5. Aggregate Executive Summary Metrics
        $totalTasks = count($processedTasks);
        $completedCount = 0;
        $pendingCount = 0;
        $inProgressCount = 0;
        $overdueCount = 0;
        $cancelledCount = 0;
        $postponedTasksCount = 0;
        $totalPostponementEvents = 0;

        foreach ($processedTasks as $pt) {
            if ($pt['is_completed']) {
                $completedCount++;
            } elseif ($pt['period_status'] === 'in_progress') {
                $inProgressCount++;
            } elseif ($pt['period_status'] === 'overdue') {
                $overdueCount++;
            } elseif ($pt['period_status'] === 'cancelled') {
                $cancelledCount++;
            } else {
                $pendingCount++;
            }

            if ($pt['was_postponed']) {
                $postponedTasksCount++;
            }
            $totalPostponementEvents += $pt['postpone_events_count'];
        }

        $openTotal = $pendingCount + $inProgressCount + $overdueCount;
        $actionableTotal = $completedCount + $openTotal;
        $completionRate = $actionableTotal > 0 ? round(($completedCount / $actionableTotal) * 100, 1) : 0.0;

        // 6. Aggregate Task Type Analytics
        $typeMap = [];
        foreach ($processedTasks as $pt) {
            $tName = $pt['task_type_name'];
            if (!isset($typeMap[$tName])) {
                $typeMap[$tName] = [
                    'name' => $tName,
                    'total' => 0,
                    'completed' => 0,
                    'pending' => 0,
                    'postponed_tasks' => 0,
                    'postpone_events' => 0
                ];
            }
            $typeMap[$tName]['total']++;
            if ($pt['is_completed']) {
                $typeMap[$tName]['completed']++;
            } else {
                $typeMap[$tName]['pending']++;
            }
            if ($pt['was_postponed']) {
                $typeMap[$tName]['postponed_tasks']++;
            }
            $typeMap[$tName]['postpone_events'] += $pt['postpone_events_count'];
        }
        foreach ($typeMap as &$tm) {
            $tmActionable = $tm['completed'] + $tm['pending'];
            $tm['completion_rate'] = $tmActionable > 0 ? round(($tm['completed'] / $tmActionable) * 100, 1) : 0.0;
        }
        unset($tm);
        uasort($typeMap, function($a, $b) { return $b['total'] <=> $a['total']; });

        // 7. Aggregate Admin Performance Breakdown (All Admins)
        $adminMap = [];
        foreach ($processedTasks as $pt) {
            $aName = $pt['assigned_to_username'];
            if (!isset($adminMap[$aName])) {
                $adminMap[$aName] = [
                    'username' => $aName,
                    'total' => 0,
                    'completed' => 0,
                    'pending' => 0,
                    'postponed_tasks' => 0,
                    'postpone_events' => 0
                ];
            }
            $adminMap[$aName]['total']++;
            if ($pt['is_completed']) {
                $adminMap[$aName]['completed']++;
            } else {
                $adminMap[$aName]['pending']++;
            }
            if ($pt['was_postponed']) {
                $adminMap[$aName]['postponed_tasks']++;
            }
            $adminMap[$aName]['postpone_events'] += $pt['postpone_events_count'];
        }
        foreach ($adminMap as &$am) {
            $amActionable = $am['completed'] + $am['pending'];
            $am['completion_rate'] = $amActionable > 0 ? round(($am['completed'] / $amActionable) * 100, 1) : 0.0;
        }
        unset($am);
        uasort($adminMap, function($a, $b) { return $b['total'] <=> $a['total']; });

        // 8. Daily Grouping and Similar Task Consolidation
        $daysMap = [];
        foreach ($processedTasks as $pt) {
            $d = $pt['report_activity_date'];
            if (!isset($daysMap[$d])) {
                $daysMap[$d] = [
                    'date' => $d,
                    'formatted_date' => date('d M Y', strtotime($d)),
                    'day_name' => date('l', strtotime($d)),
                    'total' => 0,
                    'completed' => 0,
                    'pending' => 0,
                    'postponed_tasks' => 0,
                    'postpone_events' => 0,
                    'tasks' => []
                ];
            }
            $daysMap[$d]['total']++;
            if ($pt['is_completed']) {
                $daysMap[$d]['completed']++;
            } else {
                $daysMap[$d]['pending']++;
            }
            if ($pt['was_postponed']) {
                $daysMap[$d]['postponed_tasks']++;
            }
            $daysMap[$d]['postpone_events'] += $pt['postpone_events_count'];
            $daysMap[$d]['tasks'][] = $pt;
        }

        // Sort days chronologically ASC
        ksort($daysMap);

        // Within each day, group similar tasks
        foreach ($daysMap as &$dayObj) {
            $dActionable = $dayObj['completed'] + $dayObj['pending'];
            $dayObj['completion_rate'] = $dActionable > 0 ? round(($dayObj['completed'] / $dActionable) * 100, 1) : 0.0;

            $groupedBuckets = [];
            foreach ($dayObj['tasks'] as $t) {
                $normTitle = strtolower(trim($t['title']));
                $gKey = $normTitle . '|' . $t['task_type_id'] . '|' . strtolower(trim($t['assigned_to_username']));
                if (!isset($groupedBuckets[$gKey])) {
                    $groupedBuckets[$gKey] = [
                        'group_key' => $gKey,
                        'title' => $t['title'],
                        'task_type_id' => $t['task_type_id'],
                        'task_type_name' => $t['task_type_name'],
                        'assigned_to_username' => $t['assigned_to_username'],
                        'occurrences' => 0,
                        'completed' => 0,
                        'pending' => 0,
                        'postponed_tasks' => 0,
                        'postpone_events' => 0,
                        'items' => [],
                        'notes_list' => [],
                        'remarks_list' => []
                    ];
                }
                $groupedBuckets[$gKey]['occurrences']++;
                if ($t['is_completed']) {
                    $groupedBuckets[$gKey]['completed']++;
                } else {
                    $groupedBuckets[$gKey]['pending']++;
                }
                if ($t['was_postponed']) {
                    $groupedBuckets[$gKey]['postponed_tasks']++;
                }
                $groupedBuckets[$gKey]['postpone_events'] += $t['postpone_events_count'];
                $groupedBuckets[$gKey]['items'][] = $t;

                if (!empty($t['notes']) && !in_array($t['notes'], $groupedBuckets[$gKey]['notes_list'], true)) {
                    $groupedBuckets[$gKey]['notes_list'][] = $t['notes'];
                }
                $rText = $t['completion_remarks'] ?: $t['latest_remarks'];
                if (!empty($rText) && !in_array($rText, $groupedBuckets[$gKey]['remarks_list'], true)) {
                    $groupedBuckets[$gKey]['remarks_list'][] = $rText;
                }
            }

            $dayObj['groups'] = array_values($groupedBuckets);
            unset($dayObj['tasks']);
        }
        unset($dayObj);

        return [
            'scope' => $scope,
            'summary' => [
                'total_tasks' => $totalTasks,
                'completed' => $completedCount,
                'pending' => $pendingCount,
                'in_progress' => $inProgressCount,
                'overdue' => $overdueCount,
                'open_total' => $openTotal,
                'postponed_tasks' => $postponedTasksCount,
                'postponement_events' => $totalPostponementEvents,
                'completion_rate' => $completionRate,
                'active_task_types' => count($typeMap),
                'working_days' => count($daysMap)
            ],
            'task_types' => array_values($typeMap),
            'admins' => array_values($adminMap),
            'days' => array_values($daysMap)
        ];

    } catch (Exception $e) {
        error_log("task_reminders_get_history_report_data error: " . $e->getMessage());
        return [
            'scope' => [],
            'summary' => [],
            'task_types' => [],
            'admins' => [],
            'days' => []
        ];
    }
}

