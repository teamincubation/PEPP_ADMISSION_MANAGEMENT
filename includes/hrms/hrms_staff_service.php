<?php
/**
 * PEPP ERP — HRMS Staff Eligibility & Admin-Link Diagnostics Service
 *
 * Reads authoritative employee records from `employees` without duplicating identity/banking data.
 * Enforces strict separation between attendance eligibility and monthly payroll eligibility.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (!function_exists('hrms_active_employment_statuses')) {
    function hrms_active_employment_statuses(): array {
        return ['active', 'probation', 'contract', 'notice_period', 'on_leave'];
    }
}

if (!function_exists('hrms_attendance_modes')) {
    function hrms_attendance_modes(): array {
        return [
            'geofence_gps'  => 'Geofence GPS (Location + Fence Check)',
            'gps_only'      => 'GPS Capture Only (No Fence Block)',
            'office_exempt' => 'Office Exempt (Manual Fence Override)',
            'web_only'      => 'Web Only (No GPS Required)',
        ];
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

if (!function_exists('hrms_list_active_employees_options')) {
    function hrms_list_active_employees_options(PDO $pdo, bool $generic_only = false): array {
        $where = $generic_only ? "WHERE application_for IN ('employee','intern')" : '';
        $sql = "SELECT id, employee_id, full_name, application_for, department, designation, joining_date, internship_ends_on, status, admin_id
                FROM employees
                {$where}
                ORDER BY CASE WHEN status IN ('active','probation','contract','notice_period','on_leave') THEN 0 ELSE 1 END, full_name ASC, id ASC";
        $st = $pdo->query($sql);
        return $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    }
}

if (!function_exists('hrms_get_staff_summary_kpis')) {
    function hrms_get_staff_summary_kpis(PDO $pdo): array {
        $today = date('Y-m-d');
        $sql = "SELECT
                    COUNT(*) AS total_employees,
                    SUM(CASE WHEN e.status IN ('active','probation','contract','notice_period','on_leave') THEN 1 ELSE 0 END) AS active_employees,
                    SUM(CASE WHEN COALESCE(p.attendance_eligible, 0) = 1 THEN 1 ELSE 0 END) AS attendance_eligible_count,
                    SUM(CASE WHEN COALESCE(p.attendance_eligible, 0) = 1
                              AND e.status IN ('active','probation','contract','notice_period','on_leave')
                              AND (p.eligibility_end_date IS NULL OR p.eligibility_end_date >= ?)
                              AND (e.application_for != 'intern' OR e.internship_ends_on IS NULL OR e.internship_ends_on >= ?)
                             THEN 1 ELSE 0 END) AS active_eligible_count,
                    SUM(CASE WHEN e.application_for = 'intern' AND COALESCE(p.attendance_eligible, 0) = 1 THEN 1 ELSE 0 END) AS eligible_interns_count,
                    SUM(CASE WHEN COALESCE(p.payroll_enabled, 0) = 1 THEN 1 ELSE 0 END) AS payroll_enabled_count,
                    SUM(CASE WHEN e.admin_id IS NULL AND e.application_for IN ('employee','intern') AND e.status IN ('active','probation','contract','notice_period','on_leave') THEN 1 ELSE 0 END) AS unlinked_active_count
                FROM employees e
                LEFT JOIN hrms_staff_profiles p ON p.employee_id = e.id";
        $st = $pdo->prepare($sql);
        $st->execute([$today, $today]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'total_employees'          => (int)($row['total_employees'] ?? 0),
            'active_employees'         => (int)($row['active_employees'] ?? 0),
            'attendance_eligible'      => (int)($row['attendance_eligible_count'] ?? 0),
            'active_eligible'          => (int)($row['active_eligible_count'] ?? 0),
            'eligible_interns'         => (int)($row['eligible_interns_count'] ?? 0),
            'payroll_enabled'          => (int)($row['payroll_enabled_count'] ?? 0),
            'unlinked_active'          => (int)($row['unlinked_active_count'] ?? 0),
        ];
    }
}

if (!function_exists('hrms_list_staff_with_profiles')) {
    function hrms_list_staff_with_profiles(PDO $pdo, array $filters = [], int $page = 1, int $per_page = 20): array {
        $page = max(1, $page);
        $per_page = max(5, min(100, $per_page));
        $today = date('Y-m-d');

        $w = ['1=1'];
        $p = [];

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $w[] = '(e.employee_id LIKE ? OR e.full_name LIKE ? OR e.email LIKE ? OR e.mobile_number LIKE ? OR e.designation LIKE ? OR COALESCE(a.username, \'\') LIKE ?)';
            array_push($p, $like, $like, $like, $like, $like, $like);
        }

        $cat = trim((string)($filters['category'] ?? ''));
        if (in_array($cat, ['employee', 'intern', 'faculty'], true)) {
            $w[] = 'e.application_for = ?';
            $p[] = $cat;
        }

        $dept = trim((string)($filters['department'] ?? ''));
        if ($dept !== '') {
            $w[] = 'e.department = ?';
            $p[] = $dept;
        }

        $empStatus = trim((string)($filters['emp_status'] ?? ''));
        if ($empStatus === 'active_group') {
            $w[] = "e.status IN ('active','probation','contract','notice_period','on_leave')";
        } elseif ($empStatus === 'inactive_group') {
            $w[] = "e.status NOT IN ('active','probation','contract','notice_period','on_leave')";
        } elseif ($empStatus !== '') {
            $w[] = 'e.status = ?';
            $p[] = $empStatus;
        }

        $elig = trim((string)($filters['eligibility'] ?? ''));
        if ($elig === 'eligible') {
            $w[] = 'COALESCE(p.attendance_eligible, 0) = 1';
        } elseif ($elig === 'disabled') {
            $w[] = 'COALESCE(p.attendance_eligible, 0) = 0';
        } elseif ($elig === 'unconfigured') {
            $w[] = 'p.id IS NULL';
        }

        $woFilter = trim((string)($filters['weekly_off_pattern_id'] ?? ''));
        if ($woFilter === 'unassigned') {
            $w[] = 'p.weekly_off_pattern_id IS NULL';
        } elseif ($woFilter !== '' && ctype_digit($woFilter) && (int)$woFilter > 0) {
            $woId = (int)$woFilter;
            $defWoSt = $pdo->query("SELECT id FROM hrms_weekly_off_patterns WHERE is_default = 1 AND status = 'active' ORDER BY id ASC LIMIT 1");
            $defWoId = $defWoSt ? (int)($defWoSt->fetchColumn() ?: 0) : 0;
            if ($defWoId > 0 && $woId === $defWoId) {
                $w[] = '(p.weekly_off_pattern_id = ? OR (p.weekly_off_pattern_id IS NULL AND COALESCE(p.attendance_eligible, 0) = 1))';
                $p[] = $woId;
            } else {
                $w[] = 'p.weekly_off_pattern_id = ?';
                $p[] = $woId;
            }
        }

        $whereSql = implode(' AND ', $w);

        $cntStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM employees e
             LEFT JOIN hrms_staff_profiles p ON p.employee_id = e.id
             LEFT JOIN admins a ON a.id = e.admin_id
             WHERE {$whereSql}"
        );
        $cntStmt->execute($p);
        $total = (int)$cntStmt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $per_page));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $per_page;

        $sql = "SELECT
                    e.id AS emp_id,
                    e.employee_id AS emp_code,
                    e.admin_id,
                    e.full_name,
                    e.email,
                    e.mobile_country_code,
                    e.mobile_number,
                    e.application_for,
                    e.designation,
                    e.department,
                    e.joining_date,
                    e.internship_ends_on,
                    e.internship_payment_status,
                    e.internship_payment_mode,
                    e.monthly_salary,
                    e.status AS emp_status,
                    e.photo,
                    a.username AS admin_username,
                    a.status AS admin_status,
                    a.role AS admin_role,
                    a.admin_type,
                    p.id AS profile_id,
                    p.staff_category,
                    COALESCE(p.attendance_eligible, 0) AS attendance_eligible,
                    COALESCE(p.payroll_enabled, 0) AS payroll_enabled,
                    p.reporting_manager_employee_id,
                    mgr.employee_id AS manager_emp_code,
                    mgr.full_name AS manager_name,
                    p.eligibility_start_date,
                    p.eligibility_end_date,
                    p.leave_cycle_anchor_date,
                    COALESCE(p.attendance_mode, 'geofence_gps') AS attendance_mode,
                    p.policy_id,
                    pol.policy_name,
                    p.leave_policy_id,
                    lpol.policy_name AS leave_policy_name,
                    p.weekly_off_pattern_id,
                    wop.pattern_name AS weekly_off_name,
                    p.weekly_off_effective_from,
                    p.weekly_off_effective_to
                FROM employees e
                LEFT JOIN hrms_staff_profiles p ON p.employee_id = e.id
                LEFT JOIN admins a ON a.id = e.admin_id
                LEFT JOIN employees mgr ON mgr.id = p.reporting_manager_employee_id
                LEFT JOIN hrms_policies pol ON pol.id = p.policy_id
                LEFT JOIN hrms_leave_policies lpol ON lpol.id = p.leave_policy_id
                LEFT JOIN hrms_weekly_off_patterns wop ON wop.id = p.weekly_off_pattern_id
                WHERE {$whereSql}
                ORDER BY COALESCE(p.attendance_eligible, 0) DESC, e.id DESC
                LIMIT {$per_page} OFFSET {$offset}";

        $st = $pdo->prepare($sql);
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $empIds = array_map(function ($r) { return (int)$r['emp_id']; }, $rows);
            $placeholders = implode(',', array_fill(0, count($empIds), '?'));

            // Active shift lookup for displayed rows
            $shiftMap = [];
            $shSql = "SELECT ss.employee_id, ss.shift_id, ss.effective_from, ss.effective_to, s.shift_name, s.shift_code, s.shift_type
                      FROM hrms_staff_shifts ss
                      INNER JOIN hrms_shifts s ON s.id = ss.shift_id
                      WHERE ss.employee_id IN ({$placeholders})
                        AND ss.is_primary = 1
                        AND ss.effective_from <= ?
                        AND (ss.effective_to IS NULL OR ss.effective_to >= ?)
                      ORDER BY ss.effective_from DESC, ss.id DESC";
            $shSt = $pdo->prepare($shSql);
            $shSt->execute(array_merge($empIds, [$today, $today]));
            foreach ($shSt->fetchAll(PDO::FETCH_ASSOC) as $sRow) {
                $eid = (int)$sRow['employee_id'];
                if (!isset($shiftMap[$eid])) {
                    $shiftMap[$eid] = $sRow;
                }
            }

            // Active geofence override lookup for displayed rows
            $geoMap = [];
            $gSql = "SELECT sg.employee_id, sg.override_mode, sg.geofence_id, sg.custom_radius_meters,
                            sg.effective_from, sg.effective_to, g.location_name, g.fence_code
                     FROM hrms_staff_geofences sg
                     LEFT JOIN hrms_geofences g ON g.id = sg.geofence_id
                     WHERE sg.employee_id IN ({$placeholders})
                       AND sg.status = 'active'
                       AND sg.effective_from <= ?
                       AND (sg.effective_to IS NULL OR sg.effective_to >= ?)
                     ORDER BY sg.effective_from DESC, sg.id DESC";
            $gSt = $pdo->prepare($gSql);
            $gSt->execute(array_merge($empIds, [$today, $today]));
            foreach ($gSt->fetchAll(PDO::FETCH_ASSOC) as $gRow) {
                $eid = (int)$gRow['employee_id'];
                if (!isset($geoMap[$eid])) {
                    $geoMap[$eid] = $gRow;
                }
            }

            foreach ($rows as &$r) {
                $eid = (int)$r['emp_id'];
                $r['active_shift'] = $shiftMap[$eid] ?? null;
                $r['active_geofence'] = $geoMap[$eid] ?? null;
            }
            unset($r);
        }

        return [
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $per_page,
            'total_pages' => $totalPages,
        ];
    }
}

if (!function_exists('hrms_save_staff_profile')) {
    function hrms_save_staff_profile(PDO $pdo, int $employee_id, array $input): array {
        if ($employee_id <= 0) {
            throw new InvalidArgumentException('Invalid employee ID.');
        }

        $stEmp = $pdo->prepare("SELECT * FROM employees WHERE id = ? LIMIT 1");
        $stEmp->execute([$employee_id]);
        $emp = $stEmp->fetch(PDO::FETCH_ASSOC);
        if (!$emp) {
            throw new RuntimeException('Authoritative employee record not found.');
        }

        // Strict Phase 2 Payroll Protection:
        // Do NOT auto-enroll payroll from employees.monthly_salary, faculty rates, or intern remuneration.
        if (!empty($input['payroll_enabled']) && (int)$input['payroll_enabled'] === 1) {
            throw new InvalidArgumentException(
                'Monthly payroll cannot be enabled until an explicit HRMS Salary Profile exists (Phase 5). Legacy salary, faculty session rates, and intern remuneration are never auto-enrolled.'
            );
        }

        $attendanceEligible = !empty($input['attendance_eligible']) ? 1 : 0;
        $staffCategory = hrms_map_employee_category((string)$emp['application_for']);

        $mode = trim((string)($input['attendance_mode'] ?? 'geofence_gps'));
        if (!array_key_exists($mode, hrms_attendance_modes())) {
            throw new InvalidArgumentException('Invalid attendance tracking mode.');
        }

        $eligStart = hrms_normalize_date($input['eligibility_start_date'] ?? null, false, 'Eligibility Start Date');
        $eligEnd = hrms_normalize_date($input['eligibility_end_date'] ?? null, false, 'Eligibility End Date');
        if ($eligStart !== null && $eligEnd !== null && $eligEnd < $eligStart) {
            throw new InvalidArgumentException('Eligibility End Date cannot be earlier than Eligibility Start Date.');
        }

        if ($attendanceEligible === 1 && $eligStart === null && !empty($emp['joining_date'])) {
            $eligStart = (string)$emp['joining_date'];
        }
        if ($attendanceEligible === 1 && $emp['application_for'] === 'intern' && $eligEnd === null && !empty($emp['internship_ends_on'])) {
            $eligEnd = (string)$emp['internship_ends_on'];
        }

        $leaveAnchor = hrms_normalize_date($input['leave_cycle_anchor_date'] ?? null, false, 'Leave Cycle Anchor Date');
        if ($leaveAnchor === null && !empty($emp['joining_date'])) {
            $leaveAnchor = (string)$emp['joining_date'];
        }

        $managerId = !empty($input['reporting_manager_employee_id']) ? (int)$input['reporting_manager_employee_id'] : null;
        if ($managerId !== null) {
            if ($managerId === $employee_id) {
                throw new InvalidArgumentException('An employee cannot be assigned as their own reporting manager.');
            }
            $chkMgr = $pdo->prepare("SELECT id FROM employees WHERE id = ? LIMIT 1");
            $chkMgr->execute([$managerId]);
            if (!$chkMgr->fetchColumn()) {
                throw new InvalidArgumentException('Selected reporting manager does not exist.');
            }
        }

        $policyId = !empty($input['policy_id']) ? (int)$input['policy_id'] : null;
        if ($policyId !== null) {
            $chk = $pdo->prepare("SELECT id FROM hrms_policies WHERE id = ? LIMIT 1");
            $chk->execute([$policyId]);
            if (!$chk->fetchColumn()) {
                throw new InvalidArgumentException('Selected attendance policy does not exist.');
            }
        }

        $leavePolicyId = !empty($input['leave_policy_id']) ? (int)$input['leave_policy_id'] : null;
        if ($leavePolicyId !== null) {
            $chk = $pdo->prepare("SELECT id FROM hrms_leave_policies WHERE id = ? LIMIT 1");
            $chk->execute([$leavePolicyId]);
            if (!$chk->fetchColumn()) {
                throw new InvalidArgumentException('Selected leave policy does not exist.');
            }
        }

        $woPatternId = !empty($input['weekly_off_pattern_id']) ? (int)$input['weekly_off_pattern_id'] : null;
        if ($woPatternId !== null) {
            $chk = $pdo->prepare("SELECT id FROM hrms_weekly_off_patterns WHERE id = ? LIMIT 1");
            $chk->execute([$woPatternId]);
            if (!$chk->fetchColumn()) {
                throw new InvalidArgumentException('Selected weekly off pattern does not exist.');
            }
        }

        $woFrom = hrms_normalize_date($input['weekly_off_effective_from'] ?? null, false, 'Weekly Off Effective From');
        $woTo = hrms_normalize_date($input['weekly_off_effective_to'] ?? null, false, 'Weekly Off Effective To');
        if ($woFrom !== null && $woTo !== null && $woTo < $woFrom) {
            throw new InvalidArgumentException('Weekly Off Effective To date cannot precede Effective From date.');
        }

        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');

        $beforeStmt = $pdo->prepare("SELECT * FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1");
        $beforeStmt->execute([$employee_id]);
        $before = $beforeStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if ($before) {
                $upd = $pdo->prepare(
                    "UPDATE hrms_staff_profiles SET
                        staff_category = ?,
                        attendance_eligible = ?,
                        payroll_enabled = 0,
                        reporting_manager_employee_id = ?,
                        eligibility_start_date = ?,
                        eligibility_end_date = ?,
                        leave_cycle_anchor_date = ?,
                        attendance_mode = ?,
                        policy_id = ?,
                        leave_policy_id = ?,
                        weekly_off_pattern_id = ?,
                        weekly_off_effective_from = ?,
                        weekly_off_effective_to = ?,
                        updated_by_admin_id = ?,
                        updated_at = ?
                     WHERE id = ?"
                );
                $upd->execute([
                    $staffCategory,
                    $attendanceEligible,
                    $managerId,
                    $eligStart,
                    $eligEnd,
                    $leaveAnchor,
                    $mode,
                    $policyId,
                    $leavePolicyId,
                    $woPatternId,
                    $woFrom,
                    $woTo,
                    $actor['admin_id'],
                    $now,
                    (int)$before['id'],
                ]);
                $profileId = (int)$before['id'];
            } else {
                $ins = $pdo->prepare(
                    "INSERT INTO hrms_staff_profiles (
                        employee_id, staff_category, attendance_eligible, payroll_enabled,
                        reporting_manager_employee_id, eligibility_start_date, eligibility_end_date,
                        leave_cycle_anchor_date, attendance_mode, policy_id, leave_policy_id,
                        weekly_off_pattern_id, weekly_off_effective_from, weekly_off_effective_to,
                        created_by_admin_id, updated_by_admin_id, created_at, updated_at
                     ) VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $ins->execute([
                    $employee_id,
                    $staffCategory,
                    $attendanceEligible,
                    $managerId,
                    $eligStart,
                    $eligEnd,
                    $leaveAnchor,
                    $mode,
                    $policyId,
                    $leavePolicyId,
                    $woPatternId,
                    $woFrom,
                    $woTo,
                    $actor['admin_id'],
                    $actor['admin_id'],
                    $now,
                    $now,
                ]);
                $profileId = (int)$pdo->lastInsertId();
            }

            $afterStmt = $pdo->prepare("SELECT * FROM hrms_staff_profiles WHERE id = ? LIMIT 1");
            $afterStmt->execute([$profileId]);
            $after = $afterStmt->fetch(PDO::FETCH_ASSOC);

            $actionType = $before ? 'staff_profile_updated' : 'staff_profile_created';
            $eligChanged = !$before || ((int)$before['attendance_eligible'] !== $attendanceEligible);
            if ($before && $eligChanged) {
                $actionType = $attendanceEligible ? 'staff_attendance_enabled' : 'staff_attendance_disabled';
            }

            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_staff_profiles',
                'entity_id'   => $profileId,
                'employee_id' => $employee_id,
                'action_type' => $actionType,
                'before'      => $before,
                'after'       => $after,
                'summary'     => ($attendanceEligible ? 'Enabled' : 'Disabled') . " HRMS attendance config for {$emp['full_name']} ({$emp['employee_id']})",
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
            hrms_clear_permission_cache();
            return ['profile_id' => $profileId, 'employee' => $emp, 'profile' => $after];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_get_admin_linking_diagnostics')) {
    function hrms_get_admin_linking_diagnostics(PDO $pdo): array {
        $today = date('Y-m-d');

        // 1. Active employee/intern records without linked admin account (faculty separated into informational bucket)
        $st1 = $pdo->query(
            "SELECT e.id, e.employee_id, e.full_name, e.email, e.mobile_number, e.application_for, e.department, e.designation, e.status,
                    COALESCE(p.attendance_eligible, 0) AS attendance_eligible
             FROM employees e
             LEFT JOIN hrms_staff_profiles p ON p.employee_id = e.id
             WHERE e.admin_id IS NULL
               AND e.application_for IN ('employee','intern')
               AND e.status IN ('active','probation','contract','notice_period','on_leave')
             ORDER BY CASE WHEN e.application_for = 'employee' THEN 0 ELSE 1 END, e.full_name ASC"
        );
        $unlinkedEmployees = $st1 ? $st1->fetchAll(PDO::FETCH_ASSOC) : [];

        // 1b. Active faculty records without linked admin account (informational only; non-salaried guest faculty use session attendance)
        $st1b = $pdo->query(
            "SELECT e.id, e.employee_id, e.full_name, e.email, e.mobile_number, e.application_for, e.department, e.designation, e.status,
                    COALESCE(p.attendance_eligible, 0) AS attendance_eligible
             FROM employees e
             LEFT JOIN hrms_staff_profiles p ON p.employee_id = e.id
             WHERE e.admin_id IS NULL
               AND e.application_for = 'faculty'
               AND e.status IN ('active','probation','contract','notice_period','on_leave')
             ORDER BY e.full_name ASC"
        );
        $unlinkedFaculty = $st1b ? $st1b->fetchAll(PDO::FETCH_ASSOC) : [];

        // 2. Active admin accounts without linked employee records
        $st2 = $pdo->query(
            "SELECT a.id, a.username, a.full_name, a.email, a.phone, a.role, a.admin_type, a.status, a.last_login_at
             FROM admins a
             LEFT JOIN employees e ON e.admin_id = a.id
             WHERE a.status = 'active'
               AND e.id IS NULL
             ORDER BY a.id ASC"
        );
        $unlinkedAdmins = $st2 ? $st2->fetchAll(PDO::FETCH_ASSOC) : [];

        // 3. Multiple possible employee matches (same email across staff categories OR duplicate admin_id links)
        $st3 = $pdo->query(
            "SELECT LOWER(TRIM(e.email)) AS norm_email, COUNT(*) AS match_count
             FROM employees e
             GROUP BY LOWER(TRIM(e.email))
             HAVING COUNT(*) > 1"
        );
        $dupEmailRows = $st3 ? $st3->fetchAll(PDO::FETCH_ASSOC) : [];
        $multipleMatches = [];
        foreach ($dupEmailRows as $dr) {
            $stDet = $pdo->prepare(
                "SELECT id, employee_id, full_name, email, mobile_number, application_for, status, admin_id
                 FROM employees WHERE LOWER(TRIM(email)) = ? ORDER BY id ASC"
            );
            $stDet->execute([$dr['norm_email']]);
            $multipleMatches[] = [
                'match_key' => 'email:' . $dr['norm_email'],
                'email'     => $dr['norm_email'],
                'count'     => (int)$dr['match_count'],
                'records'   => $stDet->fetchAll(PDO::FETCH_ASSOC),
            ];
        }

        // Also check potential email matches between unlinked active admins & unlinked active employees
        $potentialMatches = [];
        $stPot = $pdo->query(
            "SELECT a.id AS admin_id, a.username, a.full_name AS admin_name, a.email AS admin_email,
                    e.id AS emp_id, e.employee_id AS emp_code, e.full_name AS emp_name, e.application_for
             FROM admins a
             INNER JOIN employees e ON LOWER(TRIM(a.email)) = LOWER(TRIM(e.email))
             WHERE a.status = 'active'
               AND a.email IS NOT NULL AND a.email != ''
               AND e.admin_id IS NULL
               AND e.application_for IN ('employee','intern')
               AND e.status IN ('active','probation','contract','notice_period','on_leave')"
        );
        if ($stPot) {
            $potentialMatches = $stPot->fetchAll(PDO::FETCH_ASSOC);
        }

        // 4. Inactive linked accounts (either admin inactive OR employee terminated/inactive)
        $st4 = $pdo->query(
            "SELECT e.id AS emp_id, e.employee_id AS emp_code, e.full_name, e.application_for, e.status AS emp_status,
                    a.id AS admin_id, a.username, a.status AS admin_status,
                    COALESCE(p.attendance_eligible, 0) AS attendance_eligible
             FROM employees e
             INNER JOIN admins a ON a.id = e.admin_id
             LEFT JOIN hrms_staff_profiles p ON p.employee_id = e.id
             WHERE a.status != 'active'
                OR e.status NOT IN ('active','probation','contract','notice_period','on_leave')
             ORDER BY e.id DESC"
        );
        $inactiveLinked = $st4 ? $st4->fetchAll(PDO::FETCH_ASSOC) : [];

        // 5. Staff with expired attendance eligibility dates or ended internship
        $st5 = $pdo->prepare(
            "SELECT e.id AS emp_id, e.employee_id AS emp_code, e.full_name, e.application_for, e.status AS emp_status,
                    e.internship_ends_on, p.eligibility_start_date, p.eligibility_end_date, p.attendance_eligible
             FROM hrms_staff_profiles p
             INNER JOIN employees e ON e.id = p.employee_id
             WHERE p.attendance_eligible = 1
               AND (
                   (p.eligibility_end_date IS NOT NULL AND p.eligibility_end_date < ?)
                   OR (e.application_for = 'intern' AND e.internship_ends_on IS NOT NULL AND e.internship_ends_on < ?)
               )
             ORDER BY e.full_name ASC"
        );
        $st5->execute([$today, $today]);
        $expiredElig = $st5->fetchAll(PDO::FETCH_ASSOC);

        return [
            'unlinked_active_employees' => $unlinkedEmployees,
            'unlinked_active_faculty'   => $unlinkedFaculty,
            'unlinked_active_admins'    => $unlinkedAdmins,
            'multiple_employee_matches' => $multipleMatches,
            'potential_email_matches'   => $potentialMatches,
            'inactive_linked_accounts'  => $inactiveLinked,
            'expired_eligibility_staff' => $expiredElig,
        ];
    }
}

if (!function_exists('hrms_save_full_staff_configuration')) {
    /**
     * Atomically save staff profile eligibility/policies PLUS optional shift & geofence override from Staff Eligibility modal.
     */
    function hrms_save_full_staff_configuration(PDO $pdo, int $employee_id, array $input): array {
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $res = hrms_save_staff_profile($pdo, $employee_id, $input);

            $today = date('Y-m-d');

            // Optional primary shift assignment if shift_id provided and differs from current active primary shift
            $shiftId = isset($input['shift_id']) && $input['shift_id'] !== '' ? (int)$input['shift_id'] : 0;
            if ($shiftId > 0 && function_exists('hrms_assign_staff_shift')) {
                $curSt = $pdo->prepare(
                    "SELECT shift_id FROM hrms_staff_shifts
                     WHERE employee_id = ? AND is_primary = 1
                       AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)
                     ORDER BY effective_from DESC, id DESC LIMIT 1"
                );
                $curSt->execute([$employee_id, $today, $today]);
                $currentShiftId = (int)($curSt->fetchColumn() ?: 0);

                if ($currentShiftId !== $shiftId) {
                    $effFrom = !empty($input['shift_effective_from']) ? (string)$input['shift_effective_from'] : $today;
                    hrms_assign_staff_shift($pdo, [
                        'employee_id'         => $employee_id,
                        'shift_id'            => $shiftId,
                        'effective_from'      => $effFrom,
                        'effective_to'        => $input['shift_effective_to'] ?? null,
                        'is_primary'          => 1,
                        'auto_close_previous' => true,
                        'remarks'             => 'Configured from HRMS Staff Eligibility',
                    ]);
                }
            }

            // Optional geofence override synchronization (preserves future scheduled overrides & prevents overlap)
            if (array_key_exists('geofence_override_mode', $input) && function_exists('hrms_save_staff_geofence_override')) {
                $geoMode = trim((string)($input['geofence_override_mode'] ?? 'use_default'));
                $geoId = ($geoMode !== 'use_default' && $geoMode !== 'exempt' && !empty($input['geofence_id']))
                    ? (int)$input['geofence_id'] : null;
                $customRadius = ($geoMode === 'custom_radius' && ($input['custom_radius_meters'] ?? '') !== '')
                    ? (int)$input['custom_radius_meters'] : null;
                $newGeoFrom = !empty($input['geofence_effective_from'])
                    ? hrms_normalize_date($input['geofence_effective_from'], true, 'Geofence Effective From')
                    : $today;
                $rawGeoTo = $input['geofence_effective_to'] ?? null;
                $hasExplicitGeoTo = ($rawGeoTo !== null && trim((string)$rawGeoTo) !== '');
                $newGeoTo = hrms_normalize_date($rawGeoTo, false, 'Geofence Effective To');
                if ($newGeoTo !== null && $newGeoTo < $newGeoFrom) {
                    throw new InvalidArgumentException('Geofence Effective To date cannot precede Effective From date.');
                }

                $curGeoSt = $pdo->prepare(
                    "SELECT id, override_mode, geofence_id, custom_radius_meters, effective_from, effective_to
                     FROM hrms_staff_geofences
                     WHERE employee_id = ? AND status = 'active'
                       AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)
                     ORDER BY effective_from DESC, id DESC LIMIT 1"
                );
                $curGeoSt->execute([$employee_id, $newGeoFrom, $newGeoFrom]);
                $curGeo = $curGeoSt->fetch(PDO::FETCH_ASSOC);

                $changedGeo = false;
                if (!$curGeo && $geoMode !== 'use_default') {
                    $changedGeo = true;
                } elseif ($curGeo && (
                    $curGeo['override_mode'] !== $geoMode
                    || (int)($curGeo['geofence_id'] ?? 0) !== (int)($geoId ?? 0)
                    || (int)($curGeo['custom_radius_meters'] ?? 0) !== (int)($customRadius ?? 0)
                    || (!empty($input['geofence_effective_to']) && (string)($curGeo['effective_to'] ?? '') !== (string)$newGeoTo)
                )) {
                    $changedGeo = true;
                }

                if ($changedGeo) {
                    $tz = new DateTimeZone('Asia/Kolkata');
                    $prevDay = DateTimeImmutable::createFromFormat('!Y-m-d', $newGeoFrom, $tz)->modify('-1 day')->format('Y-m-d');
                    $nowTs = date('Y-m-d H:i:s');

                    $activeRowsSt = $pdo->prepare(
                        "SELECT * FROM hrms_staff_geofences WHERE employee_id = ? AND status = 'active' ORDER BY effective_from ASC, id ASC" . hrms_for_update_clause($pdo)
                    );
                    $activeRowsSt->execute([$employee_id]);
                    $earliestFutureFrom = null;

                    foreach ($activeRowsSt->fetchAll(PDO::FETCH_ASSOC) as $ov) {
                        $ovFrom = (string)$ov['effective_from'];
                        $ovTo = $ov['effective_to'] !== null ? (string)$ov['effective_to'] : null;

                        if ($ovFrom > $newGeoFrom) {
                            // Preserve future scheduled geofence overrides untouched
                            if ($earliestFutureFrom === null || $ovFrom < $earliestFutureFrom) {
                                $earliestFutureFrom = $ovFrom;
                            }
                            continue;
                        }
                        if ($ovTo !== null && $ovTo < $newGeoFrom) {
                            // Already concluded prior to new effective date
                            continue;
                        }
                        if ($ovFrom < $newGeoFrom) {
                            // Trim current override cleanly up to the day before the new setting
                            $pdo->prepare("UPDATE hrms_staff_geofences SET effective_to = ?, updated_at = ? WHERE id = ?")
                                ->execute([$prevDay, $nowTs, (int)$ov['id']]);
                            hrms_log_audit($pdo, [
                                'entity_type' => 'hrms_staff_geofences',
                                'entity_id'   => (int)$ov['id'],
                                'employee_id' => $employee_id,
                                'action_type' => 'geofence_override_closed',
                                'before'      => $ov,
                                'after'       => array_merge($ov, ['effective_to' => $prevDay]),
                                'summary'     => "Closed prior geofence override #{$ov['id']} on {$prevDay}",
                            ]);
                        } else {
                            // Same-day replacement
                            hrms_deactivate_staff_geofence_override($pdo, (int)$ov['id']);
                        }
                    }

                    if ($geoMode !== 'use_default') {
                        if (!$hasExplicitGeoTo && $earliestFutureFrom !== null) {
                            $newGeoTo = DateTimeImmutable::createFromFormat('!Y-m-d', $earliestFutureFrom, $tz)
                                ->modify('-1 day')->format('Y-m-d');
                        }
                        hrms_save_staff_geofence_override($pdo, [
                            'employee_id'          => $employee_id,
                            'override_mode'        => $geoMode,
                            'geofence_id'          => $geoId,
                            'custom_radius_meters' => $customRadius,
                            'effective_from'       => $newGeoFrom,
                            'effective_to'         => $newGeoTo,
                            'remarks'              => 'Configured from HRMS Staff Eligibility',
                        ]);
                    }
                }
            }

            if ($ownTx) {
                $pdo->commit();
            }
            return $res;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

