<?php
/**
 * PEPP ERP — HRMS Authentication, Granular Permissions, Sidebar Catalog & Self-Service Resolution
 *
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 * Authoritative rules:
 *  1. `admins.permissions = 'ALL'` NEVER grants HRMS administrative permissions.
 *  2. Super Admin (`role = 'super_admin'`) has full HRMS administrative access.
 *  3. Regular Admins only receive explicit grants stored in `hrms_admin_permissions`.
 *  4. `MY ATTENDANCE` visibility & self-service actions depend solely on an active
 *     attendance-eligible link in `employees` + `hrms_staff_profiles`, independent of admin perms.
 */

if (!function_exists('hrms_for_update_clause')) {
    function hrms_for_update_clause(PDO $pdo): string {
        try {
            return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        } catch (Throwable $e) {
            return '';
        }
    }
}

if (!function_exists('hrms_permission_catalog')) {
    function hrms_permission_catalog(): array {
        return [
            'can_view_attendance' => [
                'group'       => 'Attendance & Register',
                'label'       => 'View Attendance',
                'description' => 'View daily attendance register, staff attendance history, and attendance summaries.',
                'sensitive'   => false,
            ],
            'can_manage_attendance' => [
                'group'       => 'Attendance & Register',
                'label'       => 'Manage Attendance & Corrections',
                'description' => 'Perform audited manual attendance corrections and manage daily attendance entries.',
                'sensitive'   => true,
            ],
            'can_regularize_attendance' => [
                'group'       => 'Attendance & Register',
                'label'       => 'Approve Regularization',
                'description' => 'Approve or reject staff attendance regularization requests.',
                'sensitive'   => false,
            ],
            'can_export_attendance' => [
                'group'       => 'Attendance & Register',
                'label'       => 'Export Attendance Reports',
                'description' => 'Export attendance registers, leave logs, and reports (CSV/Excel/PDF).',
                'sensitive'   => false,
            ],
            'can_approve_leave' => [
                'group'       => 'Leave & Overtime',
                'label'       => 'Approve / Reject Leave',
                'description' => 'Review, approve, or reject employee L/CL/SL/LWP leave requests.',
                'sensitive'   => false,
            ],
            'can_manage_overtime' => [
                'group'       => 'Leave & Overtime',
                'label'       => 'Manage & Approve Overtime',
                'description' => 'Approve pre-shift extra duty requests and verify overtime duration.',
                'sensitive'   => false,
            ],
            'can_view_salary_details' => [
                'group'       => 'Payroll & Compensation',
                'label'       => 'View Salary Details',
                'description' => 'View confidential salary structures, payslips, and payroll breakdowns.',
                'sensitive'   => true,
            ],
            'can_calculate_payroll' => [
                'group'       => 'Payroll & Compensation',
                'label'       => 'Calculate Monthly Payroll',
                'description' => 'Generate draft monthly payroll calculations and adjustments.',
                'sensitive'   => true,
            ],
            'can_approve_payroll' => [
                'group'       => 'Payroll & Compensation',
                'label'       => 'Approve Monthly Payroll',
                'description' => 'Finalize and approve reviewed payroll records for payment.',
                'sensitive'   => true,
            ],
            'can_mark_salary_paid' => [
                'group'       => 'Payroll & Compensation',
                'label'       => 'Mark Salary as Paid',
                'description' => 'Record salary disbursement and post linked Accounts & Expenses entries.',
                'sensitive'   => true,
            ],
            'can_manage_shifts' => [
                'group'       => 'Attendance Settings',
                'label'       => 'Manage Shifts & Weekly Offs',
                'description' => 'Create/edit shift schedules, weekly off patterns, and assign staff shifts.',
                'sensitive'   => false,
            ],
            'can_manage_geofence' => [
                'group'       => 'Attendance Settings',
                'label'       => 'Manage Geofences & Overrides',
                'description' => 'Configure office GPS geofences, radius rules, and staff geofence overrides.',
                'sensitive'   => false,
            ],
            'can_manage_attendance_settings' => [
                'group'       => 'Attendance Settings',
                'label'       => 'Manage Attendance Settings',
                'description' => 'Manage staff eligibility, holidays, attendance policies, leave policies, and full settings.',
                'sensitive'   => true,
            ],
        ];
    }
}

if (!function_exists('hrms_sidebar_catalog')) {
    function hrms_sidebar_catalog(): array {
        return [
            'my-attendance' => [
                'id'    => 'my-attendance',
                'title' => 'My Attendance',
                'icon'  => 'fas fa-fingerprint',
                'items' => [
                    'my-attendance' => [
                        'label'        => 'My Dashboard',
                        'icon'         => 'fas fa-house-user',
                        'file'         => 'my-attendance.php',
                        'self_service' => true,
                    ],
                    'my-attendance-history' => [
                        'label'        => 'Attendance History',
                        'icon'         => 'fas fa-calendar-check',
                        'file'         => 'my-attendance-history.php',
                        'self_service' => true,
                    ],
                    'my-leaves' => [
                        'label'        => 'My Leaves',
                        'icon'         => 'fas fa-plane-departure',
                        'file'         => 'my-leaves.php',
                        'self_service' => true,
                    ],
                    'my-overtime' => [
                        'label'        => 'My Overtime',
                        'icon'         => 'fas fa-business-time',
                        'file'         => 'my-overtime.php',
                        'self_service' => true,
                    ],
                    'my-regularization' => [
                        'label'        => 'My Regularization',
                        'icon'         => 'fas fa-clock-rotate-left',
                        'file'         => 'my-regularization.php',
                        'self_service' => true,
                    ],
                    'my-payslips' => [
                        'label'        => 'My Payslips',
                        'icon'         => 'fas fa-file-invoice-dollar',
                        'file'         => 'my-payslips.php',
                        'self_service' => true,
                    ],
                    'my-hrms-notifications' => [
                        'label'        => 'My HRMS Notifications',
                        'icon'         => 'fas fa-bell',
                        'file'         => 'my-hrms-notifications.php',
                        'self_service' => true,
                        'allow_any_hrms' => true,
                    ],
                ],
            ],
            'attendance-management' => [
                'id'    => 'attendance-management',
                'title' => 'Attendance Management',
                'icon'  => 'fas fa-user-clock',
                'items' => [
                    'hrms-dashboard' => [
                        'label' => 'HRMS Dashboard',
                        'icon'  => 'fas fa-chart-line',
                        'file'  => 'hrms-dashboard.php',
                        'perms' => ['can_view_attendance', 'can_manage_attendance'],
                    ],
                    'hrms-register' => [
                        'label' => 'Attendance Register',
                        'icon'  => 'fas fa-table-list',
                        'file'  => 'hrms-attendance-register.php',
                        'perms' => ['can_view_attendance', 'can_manage_attendance'],
                    ],
                    'hrms-leaves' => [
                        'label' => 'Leave Management',
                        'icon'  => 'fas fa-calendar-minus',
                        'file'  => 'hrms-leave-management.php',
                        'perms' => ['can_approve_leave', 'can_view_attendance'],
                    ],
                    'hrms-regularization' => [
                        'label' => 'Regularization Approvals',
                        'icon'  => 'fas fa-clipboard-check',
                        'file'  => 'hrms-regularization-approvals.php',
                        'perms' => ['can_regularize_attendance', 'can_manage_attendance'],
                    ],
                    'hrms-overtime' => [
                        'label' => 'Overtime Approvals',
                        'icon'  => 'fas fa-stopwatch',
                        'file'  => 'hrms-overtime-approvals.php',
                        'perms' => ['can_manage_overtime', 'can_view_attendance'],
                    ],
                    'hrms-payroll' => [
                        'label' => 'Payroll',
                        'icon'  => 'fas fa-money-check-dollar',
                        'file'  => 'hrms-payroll.php',
                        'perms' => ['can_calculate_payroll', 'can_approve_payroll', 'can_mark_salary_paid', 'can_view_salary_details'],
                    ],
                    'hrms-reports' => [
                        'label' => 'Reports',
                        'icon'  => 'fas fa-file-export',
                        'file'  => 'hrms-reports.php',
                        'perms' => ['can_export_attendance', 'can_view_attendance'],
                    ],
                    'hrms-audit' => [
                        'label' => 'Audit Logs',
                        'icon'  => 'fas fa-shield-halved',
                        'file'  => 'hrms-audit-logs.php',
                        'perms' => ['can_manage_attendance_settings', 'can_manage_attendance'],
                    ],
                ],
            ],
            'attendance-settings' => [
                'id'    => 'attendance-settings',
                'title' => 'Attendance Settings',
                'icon'  => 'fas fa-sliders',
                'items' => [
                    'hrms-staff-settings' => [
                        'label' => 'Staff Eligibility',
                        'icon'  => 'fas fa-users-gear',
                        'file'  => 'hrms-staff-settings.php',
                        'perms' => ['can_manage_attendance_settings'],
                    ],
                    'hrms-shifts' => [
                        'label' => 'Shift Management',
                        'icon'  => 'fas fa-clock',
                        'file'  => 'hrms-shifts.php',
                        'perms' => ['can_manage_shifts', 'can_manage_attendance_settings'],
                    ],
                    'hrms-weekly-offs' => [
                        'label' => 'Weekly Offs',
                        'icon'  => 'fas fa-calendar-week',
                        'file'  => 'hrms-weekly-offs.php',
                        'perms' => ['can_manage_shifts', 'can_manage_attendance_settings'],
                    ],
                    'hrms-holidays' => [
                        'label' => 'Holiday Calendar',
                        'icon'  => 'fas fa-umbrella-beach',
                        'file'  => 'hrms-holidays.php',
                        'perms' => ['can_manage_attendance_settings'],
                    ],
                    'hrms-geofences' => [
                        'label' => 'Geofence Settings',
                        'icon'  => 'fas fa-location-dot',
                        'file'  => 'hrms-geofences.php',
                        'perms' => ['can_manage_geofence', 'can_manage_attendance_settings'],
                    ],
                    'hrms-policies' => [
                        'label' => 'Attendance Policies',
                        'icon'  => 'fas fa-scale-balanced',
                        'file'  => 'hrms-policies.php',
                        'perms' => ['can_manage_attendance_settings'],
                    ],
                    'hrms-leave-policies' => [
                        'label' => 'Leave Policies',
                        'icon'  => 'fas fa-book-medical',
                        'file'  => 'hrms-leave-policies.php',
                        'perms' => ['can_manage_attendance_settings'],
                    ],
                ],
            ],
        ];
    }
}

if (!function_exists('hrms_normalize_sidebar_sections')) {
    /**
     * Ensure the 3 HRMS sidebar sections appear once in canonical visual positions:
     * - `my-attendance` immediately after `overview` (or index 0 if absent)
     * - `attendance-management` & `attendance-settings` immediately before `system` (or after `academics`)
     * Preserves custom admin ordering for sections already stored in `$sections`.
     */
    function hrms_normalize_sidebar_sections(array $sections): array {
        $catalog = hrms_sidebar_catalog();
        $seenIds = [];
        $result = [];

        foreach ($sections as $sec) {
            if (!is_array($sec) || empty($sec['id'])) {
                continue;
            }
            $id = (string)$sec['id'];
            if (isset($seenIds[$id])) {
                continue;
            }
            $seenIds[$id] = true;
            if (isset($catalog[$id])) {
                $existingItems = array_values(array_unique(array_map('strval', (array)($sec['items'] ?? []))));
                foreach (array_keys($catalog[$id]['items']) as $expectedKey) {
                    if (!in_array($expectedKey, $existingItems, true)) {
                        $existingItems[] = $expectedKey;
                    }
                }
                $sec['items'] = $existingItems;
                if (empty($sec['title'])) {
                    $sec['title'] = $catalog[$id]['title'];
                }
                if (empty($sec['icon'])) {
                    $sec['icon'] = $catalog[$id]['icon'];
                }
            }
            $result[] = $sec;
        }

        $buildSection = static function (string $id) use ($catalog): array {
            $meta = $catalog[$id];
            return [
                'id'    => $meta['id'],
                'title' => $meta['title'],
                'icon'  => $meta['icon'],
                'items' => array_keys($meta['items']),
            ];
        };

        if (!isset($seenIds['my-attendance'])) {
            $mySec = $buildSection('my-attendance');
            $insertAt = 0;
            foreach ($result as $idx => $sec) {
                if (($sec['id'] ?? '') === 'overview') {
                    $insertAt = $idx + 1;
                    break;
                }
            }
            array_splice($result, $insertAt, 0, [$mySec]);
            $seenIds['my-attendance'] = true;
        }

        $mgmtSections = [];
        foreach (['attendance-management', 'attendance-settings'] as $mgmtId) {
            if (!isset($seenIds[$mgmtId])) {
                $mgmtSections[] = $buildSection($mgmtId);
                $seenIds[$mgmtId] = true;
            }
        }
        if (!empty($mgmtSections)) {
            $sysIdx = null;
            $acadIdx = null;
            foreach ($result as $idx => $sec) {
                if (($sec['id'] ?? '') === 'system' && $sysIdx === null) {
                    $sysIdx = $idx;
                }
                if (($sec['id'] ?? '') === 'academics') {
                    $acadIdx = $idx;
                }
            }
            if ($sysIdx !== null) {
                array_splice($result, $sysIdx, 0, $mgmtSections);
            } elseif ($acadIdx !== null) {
                array_splice($result, $acadIdx + 1, 0, $mgmtSections);
            } else {
                foreach ($mgmtSections as $newSec) {
                    $result[] = $newSec;
                }
            }
        }

        return $result;
    }
}

if (!function_exists('hrms_all_nav_items_flat')) {
    function hrms_all_nav_items_flat(): array {
        $flat = [];
        foreach (hrms_sidebar_catalog() as $secId => $sec) {
            foreach ($sec['items'] as $key => $meta) {
                $meta['section_id'] = $secId;
                $flat[$key] = $meta;
            }
        }
        return $flat;
    }
}

if (!function_exists('hrms_is_hrms_nav_key')) {
    function hrms_is_hrms_nav_key(string $key): bool {
        $flat = hrms_all_nav_items_flat();
        return isset($flat[$key]);
    }
}

if (!function_exists('hrms_nav_item_is_implemented')) {
    function hrms_nav_item_is_implemented(string $key): bool {
        $flat = hrms_all_nav_items_flat();
        if (!isset($flat[$key]['file'])) {
            return false;
        }
        $target = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $flat[$key]['file'];
        if (!is_file($target)) {
            return false;
        }
        // Wave 2A Leave routes activate only when Migration #72 schema is installed
        if (in_array($key, ['my-leaves', 'hrms-leaves'], true)) {
            return hrms_wave2a_schema_ready($GLOBALS['pdo'] ?? null);
        }
        return true;
    }
}

if (!function_exists('hrms_schema_ready')) {
    function hrms_schema_ready(?PDO $pdo): bool {
        if (!$pdo instanceof PDO) {
            return false;
        }
        $oid = spl_object_id($pdo);
        if (isset($GLOBALS['_hrms_schema_ready_cache'][$oid])) {
            return (bool)$GLOBALS['_hrms_schema_ready_cache'][$oid];
        }
        $required = ['hrms_admin_permissions', 'hrms_staff_profiles', 'hrms_shifts', 'hrms_policies'];
        $ok = true;
        foreach ($required as $tbl) {
            if (function_exists('pepp_table_exists')) {
                if (!pepp_table_exists($pdo, $tbl)) {
                    $ok = false;
                    break;
                }
            } else {
                try {
                    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                    if ($driver === 'sqlite') {
                        $st = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
                        $st->execute([$tbl]);
                        if (!$st->fetchColumn()) {
                            $ok = false;
                            break;
                        }
                    } else {
                        $st = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
                        $st->execute([$tbl]);
                        if ((int)$st->fetchColumn() === 0) {
                            $ok = false;
                            break;
                        }
                    }
                } catch (Throwable $e) {
                    $ok = false;
                    break;
                }
            }
        }
        $GLOBALS['_hrms_schema_ready_cache'][$oid] = $ok;
        return $ok;
    }
}

if (!function_exists('hrms_phase3_schema_ready')) {
    /**
     * Check whether Migration #71 Phase 3 tables exist (memoized per PDO connection).
     */
    function hrms_phase3_schema_ready(?PDO $pdo): bool {
        if (!$pdo instanceof PDO || !hrms_schema_ready($pdo)) {
            return false;
        }
        $oid = spl_object_id($pdo);
        if (isset($GLOBALS['_hrms_phase3_schema_ready_cache'][$oid])) {
            return (bool)$GLOBALS['_hrms_phase3_schema_ready_cache'][$oid];
        }
        $required = ['hrms_attendance_events', 'hrms_attendance_breaks', 'hrms_api_rate_limits'];
        $ok = true;
        foreach ($required as $tbl) {
            try {
                if (function_exists('pepp_table_exists')) {
                    if (!pepp_table_exists($pdo, $tbl)) {
                        $ok = false;
                        break;
                    }
                } else {
                    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                    if ($driver === 'sqlite') {
                        $st = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
                        $st->execute([$tbl]);
                        if (!$st->fetchColumn()) {
                            $ok = false;
                            break;
                        }
                    } else {
                        $st = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
                        $st->execute([$tbl]);
                        if ((int)$st->fetchColumn() === 0) {
                            $ok = false;
                            break;
                        }
                    }
                }
            } catch (Throwable $e) {
                $ok = false;
                break;
            }
        }
        $GLOBALS['_hrms_phase3_schema_ready_cache'][$oid] = $ok;
        return $ok;
    }
}

if (!function_exists('hrms_table_has_column')) {
    /**
     * Check safely whether a table exposes a specific column (cached per PDO, read-only).
     */
    function hrms_table_has_column(?PDO $pdo, string $table, string $column): bool {
        if (!$pdo instanceof PDO) {
            return false;
        }
        $oid = spl_object_id($pdo);
        $cacheKey = $oid . ':' . $table . ':' . $column;
        if (isset($GLOBALS['_hrms_col_cache'][$cacheKey])) {
            return (bool)$GLOBALS['_hrms_col_cache'][$cacheKey];
        }
        $found = false;
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $safeTbl = preg_replace('/[^A-Za-z0-9_]/', '', $table);
                $st = $pdo->query("PRAGMA table_info(`{$safeTbl}`)");
                if ($st) {
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $colRow) {
                        if (strcasecmp((string)($colRow['name'] ?? ''), $column) === 0) {
                            $found = true;
                            break;
                        }
                    }
                }
            } else {
                $st = $pdo->prepare(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1"
                );
                $st->execute([$table, $column]);
                $found = (bool)$st->fetchColumn();
            }
        } catch (Throwable $e) {
            $found = false;
        }
        $GLOBALS['_hrms_col_cache'][$cacheKey] = $found;
        return $found;
    }
}

if (!function_exists('hrms_wave2a_schema_ready')) {
    /**
     * Check whether Migration #72 Wave 2A Leave Management extensions exist (memoized per PDO).
     */
    function hrms_wave2a_schema_ready(?PDO $pdo): bool {
        if (!$pdo instanceof PDO || !hrms_schema_ready($pdo)) {
            return false;
        }
        $oid = spl_object_id($pdo);
        if (isset($GLOBALS['_hrms_wave2a_schema_ready_cache'][$oid])) {
            return (bool)$GLOBALS['_hrms_wave2a_schema_ready_cache'][$oid];
        }
        $requiredCols = ['returned_by_admin_id', 'revoked_by_admin_id', 'lwp_consent_given', 'idempotency_key'];
        $ok = true;
        foreach ($requiredCols as $col) {
            if (!hrms_table_has_column($pdo, 'hrms_leave_requests', $col)) {
                $ok = false;
                break;
            }
        }
        $GLOBALS['_hrms_wave2a_schema_ready_cache'][$oid] = $ok;
        return $ok;
    }
}

if (!function_exists('hrms_clear_permission_cache')) {
    function hrms_clear_permission_cache(?int $admin_id = null): void {
        if ($admin_id === null) {
            $GLOBALS['_hrms_perm_cache'] = [];
            $GLOBALS['_hrms_staff_profile_cache'] = [];
            $GLOBALS['_hrms_schema_ready_cache'] = [];
            $GLOBALS['_hrms_phase3_schema_ready_cache'] = [];
            $GLOBALS['_hrms_wave2a_schema_ready_cache'] = [];
            $GLOBALS['_hrms_col_cache'] = [];
            $GLOBALS['_hrms_admin_row_cache'] = [];
        } else {
            foreach ($GLOBALS['_hrms_perm_cache'] ?? [] as $k => $v) {
                if (strpos((string)$k, ':' . $admin_id) !== false) {
                    unset($GLOBALS['_hrms_perm_cache'][$k]);
                }
            }
            foreach ($GLOBALS['_hrms_staff_profile_cache'] ?? [] as $k => $v) {
                if (strpos((string)$k, ':' . $admin_id . ':') !== false) {
                    unset($GLOBALS['_hrms_staff_profile_cache'][$k]);
                }
            }
            foreach ($GLOBALS['_hrms_admin_row_cache'] ?? [] as $k => $v) {
                if (substr((string)$k, -strlen(':' . $admin_id)) === ':' . $admin_id) {
                    unset($GLOBALS['_hrms_admin_row_cache'][$k]);
                }
            }
        }
    }
}

if (!function_exists('hrms_get_admin_auth_row')) {
    /**
     * Per-request memoized admin status/role lookup to eliminate N+1 `SELECT ... FROM admins` queries.
     */
    function hrms_get_admin_auth_row(PDO $pdo, int $admin_id, bool $force_refresh = false): ?array {
        if ($admin_id <= 0 || !function_exists('admins_table_exists') || !admins_table_exists($pdo)) {
            return null;
        }
        $cacheKey = spl_object_id($pdo) . ':' . $admin_id;
        if (!$force_refresh && array_key_exists($cacheKey, $GLOBALS['_hrms_admin_row_cache'] ?? [])) {
            return $GLOBALS['_hrms_admin_row_cache'][$cacheKey];
        }
        try {
            $st = $pdo->prepare("SELECT id, role, status FROM admins WHERE id = ? LIMIT 1");
            $st->execute([$admin_id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            $result = is_array($row) ? $row : null;
            $GLOBALS['_hrms_admin_row_cache'][$cacheKey] = $result;
            return $result;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('hrms_get_admin_permissions')) {
    function hrms_get_admin_permissions(PDO $pdo, int $admin_id, bool $force_refresh = false): array {
        if ($admin_id <= 0 || !hrms_schema_ready($pdo)) {
            return [];
        }
        $cacheKey = spl_object_id($pdo) . ':' . $admin_id;
        if (!$force_refresh && isset($GLOBALS['_hrms_perm_cache'][$cacheKey])) {
            return $GLOBALS['_hrms_perm_cache'][$cacheKey];
        }
        try {
            $stmt = $pdo->prepare("SELECT permission_key FROM hrms_admin_permissions WHERE admin_id = ? ORDER BY permission_key ASC");
            $stmt->execute([$admin_id]);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $catalog = hrms_permission_catalog();
            $valid = [];
            foreach ($rows as $perm) {
                $p = trim((string)$perm);
                if (isset($catalog[$p])) {
                    $valid[] = $p;
                }
            }
            $valid = array_values(array_unique($valid));
            $GLOBALS['_hrms_perm_cache'][$cacheKey] = $valid;
            return $valid;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('hrms_current_actor')) {
    function hrms_current_actor(): array {
        global $admin_row;
        $adminId = isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : (isset($admin_row['id']) ? (int)$admin_row['id'] : 0);
        if (PHP_SAPI === 'cli' && empty($_SESSION['admin_logged_in']) && $adminId <= 0 && empty($admin_row['username'])) {
            return [
                'admin_id' => null,
                'username' => 'SYSTEM_CLI',
                'role'     => 'system',
            ];
        }
        $username = (string)($_SESSION['admin_username'] ?? ($admin_row['username'] ?? 'Admin'));
        $role = (string)($_SESSION['admin_role'] ?? ($admin_row['role'] ?? 'admin'));
        return [
            'admin_id' => $adminId > 0 ? $adminId : null,
            'username' => $username,
            'role'     => $role,
        ];
    }
}

if (!function_exists('hrms_is_current_admin_active')) {
    function hrms_is_current_admin_active(?PDO $pdo = null, ?int $admin_id = null): bool {
        global $admin_row;
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        if (!function_exists('is_admin_logged_in') || !is_admin_logged_in()) {
            return false;
        }
        $targetId = $admin_id ?? (isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : 0);
        if ($targetId <= 0) {
            return false;
        }
        if ($pdo instanceof PDO && function_exists('admins_table_exists') && admins_table_exists($pdo)) {
            $row = hrms_get_admin_auth_row($pdo, $targetId);
            return is_array($row) && (($row['status'] ?? '') === 'active');
        }
        if (is_array($admin_row) && (int)($admin_row['id'] ?? 0) === $targetId) {
            return ($admin_row['status'] ?? '') === 'active';
        }
        return false;
    }
}

if (!function_exists('can_hrms')) {
    /**
     * Check if current (or specified) admin holds an explicit HRMS permission.
     * IMPORTANT: `admins.permissions = 'ALL'` NEVER satisfies this check.
     */
    function can_hrms(string $permission, ?PDO $pdo = null, ?int $admin_id = null, ?string $role = null): bool {
        $catalog = hrms_permission_catalog();
        if (!isset($catalog[$permission])) {
            return false;
        }
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        if (!$pdo instanceof PDO) {
            return false;
        }

        // Resolve actor id and role from memoized live admins row so deactivated admins fail closed without N+1 queries
        $resolvedId = $admin_id ?? (isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : 0);
        $resolvedRole = $role;

        if ($resolvedId > 0 && function_exists('admins_table_exists') && admins_table_exists($pdo)) {
            $adm = hrms_get_admin_auth_row($pdo, $resolvedId);
            if (!$adm || ($adm['status'] ?? '') !== 'active') {
                return false;
            }
            if ($resolvedRole === null) {
                $resolvedRole = (string)($adm['role'] ?? 'admin');
            }
        } elseif ($admin_id === null) {
            if (!function_exists('is_admin_logged_in') || !is_admin_logged_in()) {
                return false;
            }
            if (!hrms_is_current_admin_active($pdo)) {
                return false;
            }
            if ($resolvedRole === null) {
                $resolvedRole = (string)($_SESSION['admin_role'] ?? 'admin');
            }
        }

        if ($resolvedRole === 'super_admin') {
            return true;
        }

        if ($resolvedId <= 0 || !hrms_schema_ready($pdo)) {
            return false;
        }

        $granted = hrms_get_admin_permissions($pdo, $resolvedId);
        return in_array($permission, $granted, true);
    }
}

if (!function_exists('can_hrms_any')) {
    function can_hrms_any(array $permissions, ?PDO $pdo = null, ?int $admin_id = null, ?string $role = null): bool {
        foreach ($permissions as $perm) {
            if (can_hrms((string)$perm, $pdo, $admin_id, $role)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('hrms_can_view_detailed_location')) {
    /**
     * Restrict exact GPS coordinates / accuracy / distance telemetry to authorized attendance/geofence roles.
     */
    function hrms_can_view_detailed_location(?PDO $pdo = null, ?int $admin_id = null, ?string $role = null): bool {
        return can_hrms_any(
            ['can_manage_attendance', 'can_manage_geofence', 'can_manage_attendance_settings'],
            $pdo,
            $admin_id,
            $role
        );
    }
}

if (!function_exists('hrms_resolve_admin_business_timezone')) {
    function hrms_resolve_admin_business_timezone(PDO $pdo, int $admin_id): string {
        $bizTz = 'Asia/Kolkata';
        if ($admin_id <= 0 || !hrms_schema_ready($pdo)) {
            return $bizTz;
        }
        try {
            if (function_exists('hrms_phase3_schema_ready') && hrms_phase3_schema_ready($pdo)) {
                $tzSt = $pdo->prepare(
                    "SELECT COALESCE(pol.business_timezone, def.business_timezone, 'Asia/Kolkata') AS tz
                     FROM hrms_staff_profiles p
                     INNER JOIN employees e ON e.id = p.employee_id
                     LEFT JOIN hrms_policies pol ON pol.id = p.policy_id
                     LEFT JOIN hrms_policies def ON def.is_default = 1 AND def.status = 'active'
                     WHERE e.admin_id = ? AND p.attendance_eligible = 1
                     ORDER BY CASE p.staff_category WHEN 'employee' THEN 1 WHEN 'intern' THEN 2 ELSE 3 END ASC, p.id ASC
                     LIMIT 1"
                );
                $tzSt->execute([$admin_id]);
                $candTz = $tzSt->fetchColumn();
                if (is_string($candTz) && $candTz !== '' && in_array($candTz, timezone_identifiers_list(), true)) {
                    $bizTz = $candTz;
                }
            }
        } catch (Throwable $e) {
            $bizTz = 'Asia/Kolkata';
        }
        return $bizTz;
    }
}

if (!function_exists('hrms_map_employee_category')) {
    function hrms_map_employee_category(string $application_for): string {
        if ($application_for === 'intern') {
            return 'intern';
        }
        if ($application_for === 'faculty') {
            return 'faculty_salaried';
        }
        return 'employee';
    }
}

if (!function_exists('get_attendance_staff_profile')) {
    /**
     * Resolve authoritative active + attendance-eligible employee profile for an admin account.
     * Respects dual-category employees deterministically (`employee` > `intern` > `faculty_salaried`),
     * checks active employment status, active admin status, eligibility date bounds, and intern end date.
     */
    function get_attendance_staff_profile(PDO $pdo, int $admin_id, ?string $as_of_date = null): ?array {
        if ($admin_id <= 0 || !hrms_schema_ready($pdo)) {
            return null;
        }
        $today = $as_of_date;
        if ($today === null || $today === '') {
            $bizTz = hrms_resolve_admin_business_timezone($pdo, $admin_id);
            $today = (new DateTimeImmutable('now', new DateTimeZone($bizTz)))->format('Y-m-d');
        }
        $cacheKey = spl_object_id($pdo) . ':' . $admin_id . ':' . $today;
        if (array_key_exists($cacheKey, $GLOBALS['_hrms_staff_profile_cache'] ?? [])) {
            return $GLOBALS['_hrms_staff_profile_cache'][$cacheKey];
        }

        try {
            if (function_exists('admins_table_exists') && admins_table_exists($pdo)) {
                $admRow = hrms_get_admin_auth_row($pdo, $admin_id);
                if (!$admRow || ($admRow['status'] ?? '') !== 'active') {
                    $GLOBALS['_hrms_staff_profile_cache'][$cacheKey] = null;
                    return null;
                }
            }

            $sql = "SELECT
                        p.*,
                        e.id AS emp_pk_id,
                        e.employee_id AS emp_code,
                        e.admin_id,
                        e.full_name,
                        e.email,
                        e.mobile_number,
                        e.department,
                        e.designation,
                        e.application_for,
                        e.joining_date,
                        e.internship_ends_on,
                        e.status AS employee_status,
                        e.photo
                    FROM hrms_staff_profiles p
                    INNER JOIN employees e ON e.id = p.employee_id
                    WHERE e.admin_id = ?
                      AND p.attendance_eligible = 1
                      AND e.status IN ('active','probation','contract','notice_period','on_leave')
                      AND (p.eligibility_start_date IS NULL OR p.eligibility_start_date <= ?)
                      AND (p.eligibility_end_date IS NULL OR p.eligibility_end_date >= ?)
                      AND (e.application_for != 'intern' OR e.internship_ends_on IS NULL OR e.internship_ends_on >= ?)
                    ORDER BY
                        CASE p.staff_category
                            WHEN 'employee' THEN 1
                            WHEN 'intern' THEN 2
                            ELSE 3
                        END ASC,
                        p.id ASC
                    LIMIT 1";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$admin_id, $today, $today, $today]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $result = is_array($row) ? $row : null;
            $GLOBALS['_hrms_staff_profile_cache'][$cacheKey] = $result;
            return $result;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('hrms_get_overnight_closure_profile')) {
    /**
     * Resolve staff attendance profile permitting post-midnight closure (check-out/break) ONLY when
     * the employee was eligible on yesterday's shift date AND still has an open unclosed overnight record.
     */
    function hrms_get_overnight_closure_profile(PDO $pdo, int $admin_id, ?DateTimeImmutable $overrideNowUtc = null): ?array {
        if ($admin_id <= 0 || !hrms_schema_ready($pdo)) {
            return null;
        }
        $bizTz = hrms_resolve_admin_business_timezone($pdo, $admin_id);
        $tzObj = new DateTimeZone($bizTz);
        $nowUtc = $overrideNowUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $localDt = $nowUtc->setTimezone($tzObj);

        $todayProfile = get_attendance_staff_profile($pdo, $admin_id, $localDt->format('Y-m-d'));
        if ($todayProfile) {
            return $todayProfile;
        }

        $yestDate = $localDt->modify('-1 day')->format('Y-m-d');
        $yestProfile = get_attendance_staff_profile($pdo, $admin_id, $yestDate);
        if (!$yestProfile) {
            return null;
        }

        try {
            $st = $pdo->prepare(
                "SELECT ar.id, ar.scheduled_end_at, ar.business_timezone
                 FROM hrms_attendance_records ar
                 INNER JOIN hrms_shifts s ON s.id = ar.shift_id
                 WHERE ar.employee_id = ?
                   AND ar.attendance_date = ?
                   AND ar.check_in_at IS NOT NULL
                   AND ar.check_out_at IS NULL
                   AND ar.is_auto_checked_out = 0
                   AND ar.payroll_locked = 0
                   AND (s.is_overnight = 1 OR ar.scheduled_end_at > ?)
                 ORDER BY ar.id DESC
                 LIMIT 1"
            );
            $st->execute([(int)$yestProfile['employee_id'], $yestDate, $yestDate . ' 23:59:59']);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($row) {
                $recTzName = trim((string)($row['business_timezone'] ?? '')) ?: $bizTz;
                $recTz = new DateTimeZone($recTzName);
                $schedEndDt = !empty($row['scheduled_end_at'])
                    ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$row['scheduled_end_at'], $recTz)
                    : false;
                if (!$schedEndDt || $nowUtc->getTimestamp() <= ($schedEndDt->getTimestamp() + 43200)) {
                    $yestProfile['overnight_closure_only'] = true;
                    return $yestProfile;
                }
            }
        } catch (Throwable $e) {
            return null;
        }
        return null;
    }
}

if (!function_exists('is_attendance_eligible_staff')) {
    function is_attendance_eligible_staff(?PDO $pdo = null, ?int $admin_id = null, ?string $as_of_date = null, bool $allow_overnight_closure = false): bool {
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        if (!$pdo instanceof PDO) {
            return false;
        }
        $targetId = $admin_id ?? (isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : 0);
        if ($targetId <= 0) {
            return false;
        }
        if ($admin_id === null && (!function_exists('is_admin_logged_in') || !is_admin_logged_in())) {
            return false;
        }
        if ($allow_overnight_closure && ($as_of_date === null || $as_of_date === '')) {
            return hrms_get_overnight_closure_profile($pdo, $targetId) !== null;
        }
        return get_attendance_staff_profile($pdo, $targetId, $as_of_date) !== null;
    }
}

if (!function_exists('hrms_can_access_nav_key')) {
    /**
     * Evaluate sidebar visibility and page-key authorization for any HRMS nav key.
     * Returns null if $page_key is NOT an HRMS key (so core `can_access()` proceeds unchanged).
     */
    function hrms_can_access_nav_key(string $page_key, ?PDO $pdo = null): ?bool {
        $flat = hrms_all_nav_items_flat();
        if (!isset($flat[$page_key])) {
            return null;
        }
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        $meta = $flat[$page_key];
        if (!empty($meta['self_service'])) {
            if (!empty($meta['allow_any_hrms']) && can_hrms_any(array_keys(hrms_permission_catalog()), $pdo)) {
                return true;
            }
            return is_attendance_eligible_staff($pdo);
        }
        $perms = (array)($meta['perms'] ?? []);
        if (empty($perms)) {
            return function_exists('is_super_admin') ? is_super_admin() : false;
        }
        return can_hrms_any($perms, $pdo);
    }
}

if (!function_exists('hrms_render_forbidden_page')) {
    function hrms_render_forbidden_page(string $label, array $required_perms = []): void {
        if (PHP_SAPI !== 'cli') {
            http_response_code(403);
        }
        $isApi = (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false)
            || (isset($_SERVER['HTTP_ACCEPT']) && strpos(strtolower((string)$_SERVER['HTTP_ACCEPT']), 'application/json') !== false);
        if ($isApi) {
            if (PHP_SAPI !== 'cli' || trim((string)ini_get('error_log')) !== '') {
                error_log("HRMS 403 denied for {$label}: missing any of [" . implode(', ', $required_perms) . "]");
            }
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=UTF-8');
            }
            echo json_encode([
                'success' => false,
                'message' => "Access denied. Missing required HRMS permission for {$label}.",
            ]);
            exit();
        }
        echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<title>Access Restricted — HRMS</title>'
           . '<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;600;700&display=swap" rel="stylesheet">'
           . '<style>body{font-family:"DM Sans",sans-serif;background:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:20px}'
           . '.card{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:2.2rem;max-width:440px;text-align:center;box-shadow:0 10px 40px rgba(15,23,42,.08)}'
           . '.icon{width:56px;height:56px;border-radius:50%;background:#fee2e2;color:#b91c1c;display:flex;align-items:center;justify-content:center;margin:0 auto 1rem;font-size:1.4rem}'
           . 'h1{font-size:1.15rem;color:#1f2937;margin:0 0 .5rem}p{font-size:.875rem;color:#6b7280;margin:0 0 1.4rem}'
           . 'a{display:inline-block;background:#8b5cf6;color:#fff;text-decoration:none;font-weight:600;font-size:.85rem;border-radius:9px;padding:10px 22px}</style></head>'
           . '<body><div class="card"><div class="icon">&#9888;</div><h1>HRMS Access Restricted</h1>'
           . '<p>Your account does not hold the required granular HRMS permission for <strong>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</strong>.<br>'
           . 'Ask a Super Administrator to grant this permission in Admin Management.</p>'
           . '<a href="dashboard.php">Go to Dashboard</a></div></body></html>';
        exit();
    }
}

if (!function_exists('require_hrms_permission')) {
    function require_hrms_permission(string $permission): void {
        global $pdo;
        if (!can_hrms($permission, $pdo ?? null)) {
            $catalog = hrms_permission_catalog();
            $label = $catalog[$permission]['label'] ?? $permission;
            hrms_render_forbidden_page($label, [$permission]);
        }
    }
}

if (!function_exists('require_hrms_any_permission')) {
    function require_hrms_any_permission(array $permissions, string $label = 'HRMS Module'): void {
        global $pdo;
        if (!can_hrms_any($permissions, $pdo ?? null)) {
            hrms_render_forbidden_page($label, $permissions);
        }
    }
}

if (!function_exists('hrms_self_service_route_allowlist')) {
    /**
     * Exact canonical app-relative script paths permitted for self-service attendance exemption.
     */
    function hrms_self_service_route_allowlist(): array {
        return [
            'my-attendance.php',
            'my-attendance-history.php',
            'my-leaves.php',
            'my-overtime.php',
            'my-regularization.php',
            'my-payslips.php',
            'my-hrms-notifications.php',
            'api/v1/hrms/my-punch.php',
            'api/v1/hrms/my-attendance.php',
            'api/v1/hrms/attendance-status.php',
            'api/v1/hrms/attendance-history.php',
            'api/v1/hrms/regularization.php',
            'api/v1/hrms/notifications.php',
            'api/v1/hrms/my-leaves.php',
            'api/v1/hrms/leave-attachment.php',
            'api/v1/hrms/my-overtime.php',
            'api/v1/hrms/my-regularization.php',
            'api/v1/hrms/my-payslips.php',
            'api/v1/hrms/my-notifications.php',
        ];
    }
}

if (!function_exists('hrms_get_validated_request_script')) {
    /**
     * Validate and resolve the canonical application-relative PHP script path (lowercase, e.g. 'hrms-policies.php'
     * or 'api/v1/hrms/my-punch.php'). Fails closed (returns null) on any traversal, encoding, PATH_INFO,
     * multi-PHP segment, missing/outside SCRIPT_FILENAME, or SCRIPT_NAME/SCRIPT_FILENAME mismatch.
     *
     * The optional override parameters apply ONLY when PHP_SAPI === 'cli' for automated tests.
     */
    function hrms_get_validated_request_script(?array $overrideServer = null, ?bool $forceHttpMode = null): ?string {
        $isCli = (PHP_SAPI === 'cli');
        $server = $_SERVER;
        $enforceHttpFileCheck = !$isCli;

        if ($isCli) {
            if (is_array($overrideServer)) {
                $server = $overrideServer;
                $enforceHttpFileCheck = ($forceHttpMode === true) || ($forceHttpMode !== false);
            } elseif (isset($GLOBALS['_hrms_test_server_override']) && is_array($GLOBALS['_hrms_test_server_override'])) {
                $server = $GLOBALS['_hrms_test_server_override'];
                $enforceHttpFileCheck = ($forceHttpMode === true) || !empty($GLOBALS['_hrms_test_force_http_mode']);
            } elseif ($forceHttpMode === true || !empty($GLOBALS['_hrms_test_force_http_mode'])) {
                $enforceHttpFileCheck = true;
            }
        }

        $rawScriptName = (string)($server['SCRIPT_NAME'] ?? '');
        if ($rawScriptName === '') {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $rawScriptName) === 1) {
            return null;
        }
        if (strpos($rawScriptName, '?') !== false || strpos($rawScriptName, '#') !== false) {
            return null;
        }
        // Reject any percent-encoded sequences rather than decoding ambiguous paths
        if (strpos($rawScriptName, '%') !== false) {
            return null;
        }
        if (strpos($rawScriptName, '\\') !== false || strpos($rawScriptName, '//') !== false || substr($rawScriptName, -1) === '/') {
            return null;
        }
        if (trim((string)($server['PATH_INFO'] ?? '')) !== '' || trim((string)($server['ORIG_PATH_INFO'] ?? '')) !== '') {
            return null;
        }

        $lowerName = strtolower($rawScriptName);
        if (substr_count($lowerName, '.php') !== 1 || substr($lowerName, -4) !== '.php') {
            return null;
        }

        $trimmedName = ltrim($rawScriptName, '/');
        if ($trimmedName === '') {
            return null;
        }

        $segments = explode('/', $trimmedName);
        $segCount = count($segments);
        foreach ($segments as $idx => $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return null;
            }
            if (preg_match('/^[A-Za-z0-9._-]+$/', $seg) !== 1) {
                return null;
            }
            if ($idx < $segCount - 1 && strpos(strtolower($seg), '.php') !== false) {
                return null;
            }
        }

        $realAppRoot = realpath(dirname(__DIR__, 2));
        if ($realAppRoot === false) {
            return null;
        }
        $normAppRoot = rtrim(str_replace('\\', '/', $realAppRoot), '/');
        $isWin = (DIRECTORY_SEPARATOR === '\\');
        $rootPrefix = $normAppRoot . '/';
        $appDirName = basename($normAppRoot);

        if ($enforceHttpFileCheck) {
            $rawScriptFile = (string)($server['SCRIPT_FILENAME'] ?? '');
            if ($rawScriptFile === '' || strpos($rawScriptFile, "\0") !== false) {
                return null;
            }
            $realScriptFile = realpath($rawScriptFile);
            if ($realScriptFile === false || !is_file($realScriptFile)) {
                return null;
            }
            $normScriptFile = str_replace('\\', '/', $realScriptFile);
            $insideRoot = $isWin
                ? (stripos($normScriptFile, $rootPrefix) === 0)
                : (strpos($normScriptFile, $rootPrefix) === 0);
            if (!$insideRoot) {
                return null;
            }

            $relFromFile = substr($normScriptFile, strlen($rootPrefix));
            if ($relFromFile === '' || strpos($relFromFile, '\\') !== false) {
                return null;
            }

            $expectedCandidates = null;
            if (!empty($server['DOCUMENT_ROOT'])) {
                $realDocRoot = realpath((string)$server['DOCUMENT_ROOT']);
                if ($realDocRoot !== false) {
                    $normDocRoot = rtrim(str_replace('\\', '/', $realDocRoot), '/');
                    $docEqualsApp = $isWin
                        ? (strcasecmp($normAppRoot, $normDocRoot) === 0)
                        : ($normAppRoot === $normDocRoot);
                    $docPrefix = $normDocRoot . '/';
                    $docContainsApp = $isWin
                        ? (stripos($normAppRoot, $docPrefix) === 0)
                        : (strpos($normAppRoot, $docPrefix) === 0);
                    if ($docEqualsApp) {
                        $expectedCandidates = [$relFromFile];
                    } elseif ($docContainsApp) {
                        $mountPrefix = trim(substr($normAppRoot, strlen($docPrefix)), '/');
                        $expectedCandidates = [($mountPrefix !== '' ? $mountPrefix . '/' : '') . $relFromFile];
                    } else {
                        $expectedCandidates = [$relFromFile, $appDirName . '/' . $relFromFile];
                    }
                }
            }
            if ($expectedCandidates === null) {
                $expectedCandidates = [$relFromFile, $appDirName . '/' . $relFromFile];
            }

            $matched = false;
            foreach ($expectedCandidates as $cand) {
                if ($isWin ? (strcasecmp($trimmedName, $cand) === 0) : ($trimmedName === $cand)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return null;
            }
            return strtolower($relFromFile);
        }

        $relPath = $trimmedName;
        $appPrefix = $appDirName . '/';
        $hasAppPrefix = $isWin
            ? (stripos($relPath, $appPrefix) === 0)
            : (strpos($relPath, $appPrefix) === 0);
        if ($hasAppPrefix) {
            $relPath = substr($relPath, strlen($appPrefix));
        }
        if ($relPath === '') {
            return null;
        }
        return strtolower($relPath);
    }
}

if (!function_exists('hrms_is_self_service_exempt')) {
    /**
     * Narrowly scoped exemption ONLY for authenticated, attendance-eligible self-service pages (`my-*`).
     * Never exempts admin pages (`hrms-*`, `admin-management.php`, `employee-management.php`, etc.),
     * never trusts client headers or REQUEST_URI substrings, and never weakens auth, CSRF, or role checks.
     */
    function hrms_is_self_service_exempt(?PDO $pdo = null): bool {
        if (!defined('PEPP_SELF_SERVICE_HRMS') || PEPP_SELF_SERVICE_HRMS !== true) {
            return false;
        }
        $relScript = hrms_get_validated_request_script();
        if ($relScript === null || !in_array($relScript, hrms_self_service_route_allowlist(), true)) {
            return false;
        }
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        if (!function_exists('is_admin_logged_in') || !is_admin_logged_in()) {
            return false;
        }
        if (!hrms_is_current_admin_active($pdo)) {
            return false;
        }
        $allowOvernight = in_array($relScript, ['my-attendance.php', 'api/v1/hrms/attendance-status.php', 'api/v1/hrms/my-punch.php'], true);
        return is_attendance_eligible_staff($pdo, null, null, $allowOvernight);
    }
}

if (!function_exists('hrms_settings_route_permission_map')) {
    function hrms_settings_route_permission_map(): array {
        return [
            'hrms-policies.php'       => ['can_manage_attendance_settings'],
            'hrms-shifts.php'         => ['can_manage_shifts', 'can_manage_attendance_settings'],
            'hrms-weekly-offs.php'    => ['can_manage_shifts', 'can_manage_attendance_settings'],
            'hrms-holidays.php'       => ['can_manage_attendance_settings'],
            'hrms-geofences.php'      => ['can_manage_geofence', 'can_manage_attendance_settings'],
            'hrms-leave-policies.php' => ['can_manage_attendance_settings'],
            'hrms-staff-settings.php' => ['can_manage_attendance_settings'],
        ];
    }
}

if (!function_exists('hrms_is_authorized_settings_route')) {
    /**
     * Authorize granular HRMS Settings POST mutations independently of legacy `admins.permissions` `can_edit`.
     * Scoped strictly to canonical Phase 2 HRMS settings scripts and active admins holding manage permission for that route.
     */
    function hrms_is_authorized_settings_route(?PDO $pdo = null): bool {
        $relScript = hrms_get_validated_request_script();
        $map = hrms_settings_route_permission_map();
        if ($relScript === null || !isset($map[$relScript])) {
            return false;
        }
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        if (!hrms_is_current_admin_active($pdo)) {
            return false;
        }
        return can_hrms_any($map[$relScript], $pdo);
    }
}

if (!function_exists('hrms_is_holiday_import_action')) {
    /**
     * Distinguish Holiday CSV import/template download from data export (`can_export`).
     */
    function hrms_is_holiday_import_action(string $action, ?PDO $pdo = null): bool {
        $relScript = hrms_get_validated_request_script();
        if ($relScript !== 'hrms-holidays.php') {
            return false;
        }
        $allowedActions = [
            'preview_holiday_import', 'commit_holiday_import', 'clear_holiday_preview', 'download_holiday_template',
            'preview_csv', 'commit_csv', 'clear_csv_preview', 'download_sample_csv',
        ];
        if (!in_array(strtolower(trim($action)), $allowedActions, true)) {
            return false;
        }
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        return hrms_is_current_admin_active($pdo) && can_hrms('can_manage_attendance_settings', $pdo);
    }
}

if (!function_exists('hrms_attendance_route_permission_map')) {
    function hrms_attendance_route_permission_map(): array {
        $allPerms = array_keys(hrms_permission_catalog());
        return [
            'hrms-attendance-register.php'       => ['can_manage_attendance'],
            'hrms-regularization-approvals.php'  => ['can_regularize_attendance', 'can_manage_attendance'],
            'hrms-leave-management.php'          => ['can_approve_leave', 'can_manage_attendance_settings'],
            'my-hrms-notifications.php'          => $allPerms,
            'api/v1/hrms/admin-attendance.php'   => ['can_manage_attendance'],
            'api/v1/hrms/regularization.php'     => ['can_regularize_attendance', 'can_manage_attendance'],
            'api/v1/hrms/admin-leaves.php'       => ['can_approve_leave', 'can_manage_attendance_settings'],
            'api/v1/hrms/notifications.php'      => $allPerms,
        ];
    }
}

if (!function_exists('hrms_attendance_view_route_permission_map')) {
    function hrms_attendance_view_route_permission_map(): array {
        return [
            'hrms-dashboard.php'                => ['can_view_attendance', 'can_manage_attendance'],
            'hrms-attendance-register.php'      => ['can_view_attendance', 'can_manage_attendance'],
            'hrms-leave-management.php'         => ['can_approve_leave', 'can_view_attendance'],
            'hrms-regularization-approvals.php' => ['can_regularize_attendance', 'can_manage_attendance'],
            'hrms-reports.php'                  => ['can_export_attendance', 'can_view_attendance'],
            'hrms-audit-logs.php'               => ['can_manage_attendance_settings', 'can_manage_attendance'],
        ];
    }
}

if (!function_exists('hrms_is_authorized_attendance_view_route')) {
    function hrms_is_authorized_attendance_view_route(?PDO $pdo = null): bool {
        $relScript = hrms_get_validated_request_script();
        $map = hrms_attendance_view_route_permission_map();
        if ($relScript === null || !isset($map[$relScript])) {
            return false;
        }
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        return hrms_is_current_admin_active($pdo) && can_hrms_any($map[$relScript], $pdo);
    }
}

if (!function_exists('hrms_is_authorized_attendance_export_route')) {
    function hrms_is_authorized_attendance_export_route(?PDO $pdo = null): bool {
        $relScript = hrms_get_validated_request_script();
        if (!in_array($relScript, ['hrms-reports.php', 'hrms-attendance-register.php', 'hrms-leave-management.php'], true)) {
            return false;
        }
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        return hrms_is_current_admin_active($pdo) && can_hrms('can_export_attendance', $pdo);
    }
}

if (!function_exists('hrms_can_view_audit_gps')) {
    /**
     * Restrict precise GPS coordinate display inside Audit Logs strictly to geofence/settings/super admins.
     */
    function hrms_can_view_audit_gps(?PDO $pdo = null): bool {
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        return can_hrms_any(['can_manage_geofence', 'can_manage_attendance_settings'], $pdo);
    }
}

if (!function_exists('hrms_redact_sensitive_location_data')) {
    /**
     * Recursively redact GPS coordinates, accuracy, distances, and IP telemetry from arrays or JSON strings.
     *
     * @param mixed $data
     * @return mixed
     */
    function hrms_redact_sensitive_location_data($data, bool $allowDetailed = false) {
        if ($allowDetailed) {
            return $data;
        }
        $sensitivePattern = '/^(lat|lng|lon|latitude|longitude|accuracy|check_in_latitude|check_in_longitude|check_in_accuracy|check_out_latitude|check_out_longitude|check_out_accuracy|gps_accuracy_meters|distance_meters|ip_address)$/i';
        if (is_string($data)) {
            $trim = trim($data);
            if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
                $decoded = json_decode($trim, true);
                if (is_array($decoded)) {
                    $cleaned = hrms_redact_sensitive_location_data($decoded, false);
                    return json_encode($cleaned, JSON_UNESCAPED_UNICODE);
                }
            }
            return preg_replace('/\s*\([^)]*\d+\s*m\s+away;\s*limit\s+\d+\s*m\)/i', '', $data);
        }
        if (is_array($data)) {
            $out = [];
            foreach ($data as $k => $v) {
                if (is_string($k) && preg_match($sensitivePattern, $k)) {
                    $out[$k] = null;
                } elseif (is_string($k) && strtolower($k) === 'rejection_reason' && is_string($v)) {
                    $out[$k] = preg_replace('/\s*\([^)]*\d+\s*m\s+away;\s*limit\s+\d+\s*m\)/i', '', $v);
                } else {
                    $out[$k] = hrms_redact_sensitive_location_data($v, false);
                }
            }
            return $out;
        }
        return $data;
    }
}

if (!function_exists('hrms_is_authorized_attendance_edit_route')) {
    /**
     * Authorize Phase 3 Attendance Management edits/approvals strictly on canonical HRMS routes.
     */
    function hrms_is_authorized_attendance_edit_route(?PDO $pdo = null): bool {
        $relScript = hrms_get_validated_request_script();
        $map = hrms_attendance_route_permission_map();
        if ($relScript === null || !isset($map[$relScript])) {
            return false;
        }
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        if (!hrms_is_current_admin_active($pdo)) {
            return false;
        }
        return can_hrms_any($map[$relScript], $pdo);
    }
}

if (!function_exists('hrms_is_authorized_attendance_reject_action')) {
    /**
     * Authorize regularization and leave reject/return/revoke/cancel actions strictly on canonical HRMS routes.
     */
    function hrms_is_authorized_attendance_reject_action(string $action, ?PDO $pdo = null): bool {
        $relScript = hrms_get_validated_request_script();
        $act = strtolower(trim($action));
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        if (!hrms_is_current_admin_active($pdo)) {
            return false;
        }
        if (in_array($relScript, ['hrms-regularization-approvals.php', 'api/v1/hrms/regularization.php'], true)) {
            if (!in_array($act, ['reject', 'reject_regularization', 'cancel', 'cancel_regularization'], true)) {
                return false;
            }
            return can_hrms_any(['can_regularize_attendance', 'can_manage_attendance'], $pdo);
        }
        if (in_array($relScript, ['hrms-leave-management.php', 'api/v1/hrms/admin-leaves.php'], true)) {
            if (!in_array($act, ['reject', 'return_for_correction', 'revoke_approved', 'cancel'], true)) {
                return false;
            }
            return can_hrms('can_approve_leave', $pdo);
        }
        return false;
    }
}

if (!function_exists('hrms_is_authorized_attendance_export_action')) {
    /**
     * Authorize CSV attendance & leave report exports via `can_export_attendance` permission on canonical routes.
     */
    function hrms_is_authorized_attendance_export_action(string $action, ?PDO $pdo = null): bool {
        $relScript = hrms_get_validated_request_script();
        if (!in_array($relScript, ['hrms-reports.php', 'hrms-attendance-register.php', 'hrms-leave-management.php'], true)) {
            return false;
        }
        $act = strtolower(trim($action));
        if (!in_array($act, ['export_csv', 'export_attendance', 'export_report', 'download_csv', 'export_leaves_csv'], true)) {
            return false;
        }
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        return hrms_is_current_admin_active($pdo) && can_hrms('can_export_attendance', $pdo);
    }
}

if (!function_exists('hrms_save_admin_permissions')) {
    /**
     * Persist granular HRMS permissions for an admin without modifying `admins.permissions`.
     */
    function hrms_save_admin_permissions(
        PDO $pdo,
        int $target_admin_id,
        array $requested_keys,
        int $actor_admin_id,
        string $actor_username
    ): array {
        if ($target_admin_id <= 0 || !hrms_schema_ready($pdo)) {
            return ['before' => [], 'after' => [], 'changed' => false];
        }
        $stAdm = $pdo->prepare("SELECT id, username, role FROM admins WHERE id = ? LIMIT 1");
        $stAdm->execute([$target_admin_id]);
        $target = $stAdm->fetch(PDO::FETCH_ASSOC);
        if (!$target || ($target['role'] ?? '') === 'super_admin') {
            return ['before' => [], 'after' => [], 'changed' => false];
        }

        $catalog = hrms_permission_catalog();
        $clean = [];
        foreach ($requested_keys as $rawKey) {
            $k = trim((string)$rawKey);
            if (isset($catalog[$k])) {
                $clean[] = $k;
            }
        }
        $clean = array_values(array_unique($clean));
        sort($clean);

        $before = hrms_get_admin_permissions($pdo, $target_admin_id, true);
        sort($before);

        if ($before === $clean) {
            return ['before' => $before, 'after' => $clean, 'changed' => false];
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare("DELETE FROM hrms_admin_permissions WHERE admin_id = ?")->execute([$target_admin_id]);
            if (!empty($clean)) {
                $now = date('Y-m-d H:i:s');
                $ins = $pdo->prepare(
                    "INSERT INTO hrms_admin_permissions (admin_id, permission_key, granted_by_admin_id, granted_by_username, granted_at)
                     VALUES (?, ?, ?, ?, ?)"
                );
                foreach ($clean as $permKey) {
                    $ins->execute([
                        $target_admin_id,
                        $permKey,
                        $actor_admin_id > 0 ? $actor_admin_id : null,
                        $actor_username,
                        $now,
                    ]);
                }
            }
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        hrms_clear_permission_cache($target_admin_id);

        if (function_exists('hrms_log_audit')) {
            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_admin_permissions',
                'entity_id'   => $target_admin_id,
                'action_type' => 'hrms_permissions_updated',
                'before'      => ['admin_username' => $target['username'], 'permissions' => $before],
                'after'       => ['admin_username' => $target['username'], 'permissions' => $clean],
                'reason'      => 'Admin Management HRMS permissions update',
                'summary'     => "Updated HRMS permissions for admin \"{$target['username']}\" (" . count($clean) . " active)",
            ]);
        }

        return ['before' => $before, 'after' => $clean, 'changed' => true];
    }
}

if (!function_exists('hrms_normalize_date')) {
    function hrms_normalize_date(?string $raw, bool $required = false, string $fieldLabel = 'Date'): ?string {
        $v = trim((string)$raw);
        if ($v === '') {
            if ($required) {
                throw new InvalidArgumentException("{$fieldLabel} is required.");
            }
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v, new DateTimeZone('Asia/Kolkata'));
        $errors = DateTimeImmutable::getLastErrors();
        if (!$dt || ($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0 || $dt->format('Y-m-d') !== $v) {
            throw new InvalidArgumentException("Invalid {$fieldLabel} format (expected YYYY-MM-DD).");
        }
        return $v;
    }
}

if (!function_exists('hrms_normalize_time')) {
    function hrms_normalize_time(?string $raw, bool $required = false, string $fieldLabel = 'Time'): ?string {
        $v = trim((string)$raw);
        if ($v === '') {
            if ($required) {
                throw new InvalidArgumentException("{$fieldLabel} is required.");
            }
            return null;
        }
        if (preg_match('/^\d{2}:\d{2}$/', $v)) {
            $v .= ':00';
        }
        if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $v)) {
            throw new InvalidArgumentException("Invalid {$fieldLabel} format (expected HH:MM).");
        }
        $dt = DateTimeImmutable::createFromFormat('!H:i:s', $v, new DateTimeZone('Asia/Kolkata'));
        $errors = DateTimeImmutable::getLastErrors();
        if (!$dt || ($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0 || $dt->format('H:i:s') !== $v) {
            throw new InvalidArgumentException("Invalid {$fieldLabel} value.");
        }
        return $v;
    }
}

if (!function_exists('hrms_intervals_overlap')) {
    function hrms_intervals_overlap(string $startA, ?string $endA, string $startB, ?string $endB): bool {
        $effEndA = ($endA !== null && $endA !== '') ? $endA : '9999-12-31';
        $effEndB = ($endB !== null && $endB !== '') ? $endB : '9999-12-31';
        return ($startA <= $effEndB) && ($startB <= $effEndA);
    }
}

if (!function_exists('hrms_toggle_entity_status')) {
    function hrms_toggle_entity_status(PDO $pdo, string $table, int $id): array {
        $allowMap = [
            'hrms_shifts'              => ['label_col' => 'shift_name',    'label' => 'Shift',             'default_col' => null],
            'hrms_weekly_off_patterns' => ['label_col' => 'pattern_name',  'label' => 'Weekly off pattern','default_col' => 'is_default'],
            'hrms_holidays'            => ['label_col' => 'holiday_name',  'label' => 'Holiday',           'default_col' => null],
            'hrms_geofences'           => ['label_col' => 'location_name', 'label' => 'Geofence',          'default_col' => 'is_default_office'],
            'hrms_policies'            => ['label_col' => 'policy_name',   'label' => 'Attendance policy', 'default_col' => 'is_default'],
            'hrms_leave_policies'      => ['label_col' => 'policy_name',   'label' => 'Leave policy',      'default_col' => 'is_default'],
        ];
        if (!isset($allowMap[$table]) || $id <= 0) {
            throw new InvalidArgumentException('Invalid target record.');
        }
        $meta = $allowMap[$table];
        $labelCol = $meta['label_col'];
        $defaultCol = $meta['default_col'];
        $defaultSelect = $defaultCol !== null ? ", `{$defaultCol}` AS is_default_flag" : '';

        $actor = hrms_current_actor();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $st = $pdo->prepare("SELECT id, status, `{$labelCol}` AS label_val{$defaultSelect} FROM `{$table}` WHERE id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new RuntimeException($meta['label'] . ' not found.');
            }
            $oldStatus = (string)$row['status'];
            $newStatus = ($oldStatus === 'active') ? 'inactive' : 'active';
            if ($newStatus === 'inactive' && (int)($row['is_default_flag'] ?? 0) === 1) {
                throw new RuntimeException("Cannot deactivate the active default {$meta['label']}. Set another active record as default first.");
            }
            $now = date('Y-m-d H:i:s');
            $pdo->prepare("UPDATE `{$table}` SET status = ?, updated_by_admin_id = ?, updated_at = ? WHERE id = ?")
                ->execute([$newStatus, $actor['admin_id'], $now, $id]);

            hrms_log_audit($pdo, [
                'entity_type' => $table,
                'entity_id'   => $id,
                'action_type' => 'status_toggled',
                'before'      => ['status' => $oldStatus],
                'after'       => ['status' => $newStatus],
                'summary'     => "{$meta['label']} \"{$row['label_val']}\" changed to {$newStatus}",
            ]);
            if ($ownTx) {
                $pdo->commit();
            }
            return ['id' => $id, 'old_status' => $oldStatus, 'new_status' => $newStatus, 'label' => $row['label_val']];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_render_not_migrated_notice')) {
    function hrms_render_not_migrated_notice(string $page_title, string $active_page): void {
        global $pdo, $admin_username, $admin_role, $admin_perms, $admin_row;
        if (!($pdo instanceof PDO)) {
            if (!headers_sent() && PHP_SAPI !== 'cli') {
                http_response_code(503);
            }
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8') . '</title></head>'
               . '<body style="font-family:sans-serif;padding:24px;"><h2>HRMS Database Schema Not Installed Yet</h2>'
               . '<p>Database connection unavailable or Migration #70 has not been applied for <strong>' . htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8') . '</strong>.</p>'
               . '</body></html>';
            return;
        }
        $page_sub = 'Migration #70 Required';
        include dirname(__DIR__) . '/admin_nav.php';
        echo '<div class="alert alert-warn" style="margin-top:8px;">'
           . '<i class="fas fa-database"></i>'
           . '<div><strong>HRMS Database Schema Not Installed Yet</strong><br>'
           . 'Please review and run <code>database-update-70-hrms-attendance-leave-core.sql</code> manually via phpMyAdmin or MySQL CLI before configuring <strong>' . htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8') . '</strong>.'
           . '</div></div>';
        include dirname(__DIR__) . '/admin_footer.php';
        if (PHP_SAPI !== 'cli') {
            exit();
        }
    }
}

if (!function_exists('hrms_scalar_str')) {
    function hrms_scalar_str($value, string $default = ''): string {
        return (is_scalar($value) && !is_bool($value)) ? trim((string)$value) : $default;
    }
}

if (!function_exists('hrms_strict_positive_int')) {
    function hrms_strict_positive_int($value, string $label = 'ID'): int {
        if (is_int($value)) {
            if ($value <= 0) {
                throw new InvalidArgumentException("Invalid {$label}.", 422);
            }
            return $value;
        }
        if (!is_scalar($value) || is_bool($value)) {
            throw new InvalidArgumentException("Invalid non-scalar {$label}.", 422);
        }
        $s = trim((string)$value);
        if ($s === '' || !preg_match('/^\d+\z/', $s) || (int)$s <= 0) {
            throw new InvalidArgumentException("Invalid {$label}.", 422);
        }
        return (int)$s;
    }
}

if (!function_exists('hrms_require_scalar_input')) {
    function hrms_require_scalar_input($value, string $fieldLabel, string $default = ''): string {
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_scalar($value) || is_bool($value)) {
            throw new InvalidArgumentException("Invalid non-scalar {$fieldLabel}.", 422);
        }
        return trim((string)$value);
    }
}

if (!function_exists('hrms_first_accessible_url')) {
    /**
     * Resolve the first accessible HRMS landing page for the currently signed-in admin/staff user.
     */
    function hrms_first_accessible_url(?PDO $pdo = null): ?string {
        $pdo = $pdo ?? ($GLOBALS['pdo'] ?? null);
        $hrmsUrls = [
            'my-attendance'         => 'my-attendance.php',
            'hrms-dashboard'        => 'hrms-dashboard.php',
            'hrms-register'         => 'hrms-attendance-register.php',
            'hrms-leaves'           => 'hrms-leave-management.php',
            'hrms-regularization'   => 'hrms-regularization-approvals.php',
            'hrms-reports'          => 'hrms-reports.php',
            'hrms-audit'            => 'hrms-audit-logs.php',
            'hrms-staff-settings'   => 'hrms-staff-settings.php',
            'hrms-shifts'           => 'hrms-shifts.php',
            'hrms-weekly-offs'      => 'hrms-weekly-offs.php',
            'hrms-holidays'         => 'hrms-holidays.php',
            'hrms-geofences'        => 'hrms-geofences.php',
            'hrms-policies'         => 'hrms-policies.php',
            'hrms-leave-policies'   => 'hrms-leave-policies.php',
            'my-attendance-history' => 'my-attendance-history.php',
            'my-leaves'             => 'my-leaves.php',
            'my-regularization'     => 'my-regularization.php',
            'my-hrms-notifications' => 'my-hrms-notifications.php',
        ];
        foreach ($hrmsUrls as $hrmsKey => $hrmsUrl) {
            if (!hrms_nav_item_is_implemented($hrmsKey)) {
                continue;
            }
            if (hrms_can_access_nav_key($hrmsKey, $pdo) === true) {
                return $hrmsUrl;
            }
        }
        return null;
    }
}

require_once __DIR__ . '/hrms_audit_logger.php';

