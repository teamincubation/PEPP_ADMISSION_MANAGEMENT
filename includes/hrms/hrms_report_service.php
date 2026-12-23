<?php
/**
 * PEPP ERP — HRMS Attendance Reporting & CSV-Formula-Safe Export Service (Phase 3)
 *
 * Implements 8 reports with server-side pagination and permission-checked CSV export.
 * Strictly prohibits exposing GPS coordinates in general reports/CSV exports and
 * neutralizes spreadsheet formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`).
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (!function_exists('hrms_report_catalog')) {
    function hrms_report_catalog(): array {
        return [
            'daily'           => ['label' => 'Daily Attendance Report',       'icon' => 'fas fa-calendar-day'],
            'monthly'         => ['label' => 'Monthly Attendance Report',     'icon' => 'fas fa-calendar-alt'],
            'employee'        => ['label' => 'Employee-Wise Attendance',      'icon' => 'fas fa-user-check'],
            'department'      => ['label' => 'Department-Wise Summary',       'icon' => 'fas fa-building'],
            'late'            => ['label' => 'Late Arrival Report',           'icon' => 'fas fa-clock'],
            'early_departure' => ['label' => 'Early Departure Report',        'icon' => 'fas fa-person-walking-arrow-right'],
            'incomplete'      => ['label' => 'Incomplete Attendance Report',  'icon' => 'fas fa-triangle-exclamation'],
            'regularization'  => ['label' => 'Regularization History',        'icon' => 'fas fa-clock-rotate-left'],
            'leave'           => ['label' => 'Leave & LWP Report',            'icon' => 'fas fa-calendar-minus'],
        ];
    }
}

if (!function_exists('hrms_csv_escape_cell')) {
    /**
     * Neutralize spreadsheet CSV formula injection and multi-line/control tricks (Excel / Google Sheets / LibreOffice).
     */
    function hrms_csv_escape_cell($value): string {
        $str = (string)($value ?? '');
        if ($str === '') {
            return '';
        }
        // Normalize line breaks and Unicode line/paragraph separators into spaces so cells cannot forge extra CSV rows
        $str = str_replace(["\r\n", "\r", "\n", "\xE2\x80\xA8", "\xE2\x80\xA9"], ' ', $str);
        // Strip invisible BOM/zero-width/control characters when checking leading formula triggers
        $stripped = preg_replace('/^[\x00-\x20\p{Z}\p{Cf}]+/u', '', $str);
        $stripped = is_string($stripped) ? $stripped : ltrim($str, "\x00..\x20\x7F..\xFF");
        $first = $stripped !== '' ? $stripped[0] : '';
        if (in_array($first, ['=', '+', '-', '@'], true) || in_array($str[0], ['=', '+', '-', '@', "\t"], true)) {
            return "'" . $str;
        }
        return $str;
    }
}

if (!function_exists('hrms_build_report_query_parts')) {
    function hrms_build_report_query_parts(array $filters): array {
        $w = ['1=1'];
        $p = [];

        $month = trim((string)($filters['month'] ?? ''));
        $fromDate = !empty($filters['from_date']) ? hrms_normalize_date((string)$filters['from_date'], false, 'From Date') : null;
        $toDate = !empty($filters['to_date']) ? hrms_normalize_date((string)$filters['to_date'], false, 'To Date') : null;
        $singleDate = !empty($filters['attendance_date']) ? hrms_normalize_date((string)$filters['attendance_date'], false, 'Date') : null;

        if ($month !== '') {
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
                throw new InvalidArgumentException('Invalid Month filter. Expected YYYY-MM.', 422);
            }
            // Explicit date filters override prefilled month selector
            if (!$fromDate && !$toDate && !$singleDate) {
                $fromDate = $month . '-01';
                $toDate = date('Y-m-t', strtotime($fromDate));
            }
        }

        if ($singleDate && !$fromDate && !$toDate) {
            $w[] = 'ar.attendance_date = ?';
            $p[] = $singleDate;
        } else {
            if ($fromDate) {
                $w[] = 'ar.attendance_date >= ?';
                $p[] = $fromDate;
            }
            if ($toDate) {
                $w[] = 'ar.attendance_date <= ?';
                $p[] = $toDate;
            }
        }
        if (!empty($filters['employee_id'])) {
            $w[] = 'ar.employee_id = ?';
            $p[] = (int)$filters['employee_id'];
        }
        if (!empty($filters['department'])) {
            $w[] = 'e.department = ?';
            $p[] = trim((string)$filters['department']);
        }
        if (!empty($filters['designation'])) {
            $w[] = 'e.designation = ?';
            $p[] = trim((string)$filters['designation']);
        }
        if (!empty($filters['shift_id'])) {
            $w[] = 'ar.shift_id = ?';
            $p[] = (int)$filters['shift_id'];
        }
        if (!empty($filters['status'])) {
            $s = trim((string)$filters['status']);
            if ($s === 'late') {
                $w[] = 'ar.is_late = 1';
            } elseif ($s === 'regularized') {
                $w[] = 'ar.is_regularized = 1';
            } else {
                $w[] = 'ar.attendance_status = ?';
                $p[] = $s;
            }
        }
        if (!empty($filters['source'])) {
            $w[] = 'ar.check_in_source = ?';
            $p[] = trim((string)$filters['source']);
        }
        return ['where' => implode(' AND ', $w), 'params' => $p];
    }
}

if (!function_exists('hrms_generate_report_data')) {
    /**
     * Generate paginated report dataset for all 8 required report types without exposing GPS coordinates.
     */
    function hrms_generate_report_data(PDO $pdo, string $report_type, array $filters = [], int $page = 1, int $per_page = 50, bool $all_rows = false): array {
        $catalog = hrms_report_catalog();
        if (!isset($catalog[$report_type])) {
            $report_type = 'daily';
        }
        $page = max(1, $page);
        $per_page = max(5, min(200, $per_page));
        $limitSql = $all_rows ? 'LIMIT 10000' : '';

        if ($report_type === 'leave') {
            $w = ['1=1'];
            $p = [];
            $from = !empty($filters['from_date']) ? hrms_normalize_date((string)$filters['from_date'], false, 'From Date') : null;
            $to = !empty($filters['to_date']) ? hrms_normalize_date((string)$filters['to_date'], false, 'To Date') : null;
            $month = trim((string)($filters['month'] ?? ''));
            if ($month !== '') {
                if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
                    throw new InvalidArgumentException('Invalid Month filter. Expected YYYY-MM.', 422);
                }
                if (!$from && !$to) {
                    $from = $month . '-01';
                    $to = date('Y-m-t', strtotime($from));
                }
            }
            if ($from) { $w[] = 'lr.end_date >= ?'; $p[] = $from; }
            if ($to) { $w[] = 'lr.start_date <= ?'; $p[] = $to; }
            if (!empty($filters['employee_id'])) { $w[] = 'lr.employee_id = ?'; $p[] = (int)$filters['employee_id']; }
            if (!empty($filters['department'])) { $w[] = 'e.department = ?'; $p[] = trim((string)$filters['department']); }
            if (!empty($filters['designation'])) { $w[] = 'e.designation = ?'; $p[] = trim((string)$filters['designation']); }
            if (!empty($filters['status']) && in_array($filters['status'], ['pending','returned','approved','rejected','cancelled','revoked'], true)) {
                $w[] = 'lr.status = ?'; $p[] = $filters['status'];
            }
            $whereSql = implode(' AND ', $w);
            $cntSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_leave_requests lr INNER JOIN employees e ON e.id = lr.employee_id WHERE {$whereSql}");
            $cntSt->execute($p);
            $total = (int)$cntSt->fetchColumn();
            $totalPages = max(1, (int)ceil($total / $per_page));
            if (!$all_rows) {
                if ($page > $totalPages) { $page = $totalPages; }
                $offset = ($page - 1) * $per_page;
                $limitSql = "LIMIT {$per_page} OFFSET {$offset}";
            }
            $sql = "SELECT lr.id, e.employee_id AS emp_code, e.full_name, COALESCE(e.department,'') AS department,
                           lr.leave_type, lr.start_date, lr.end_date, lr.day_portion,
                           lr.total_days, lr.paid_days, lr.lwp_days, lr.status,
                           COALESCE(rev.username, '') AS reviewer,
                           COALESCE(lr.reviewer_remarks, '') AS reviewer_remarks
                    FROM hrms_leave_requests lr
                    INNER JOIN employees e ON e.id = lr.employee_id
                    LEFT JOIN admins rev ON rev.id = lr.reviewed_by_admin_id
                    WHERE {$whereSql}
                    ORDER BY lr.start_date DESC, lr.id DESC {$limitSql}";
            $st = $pdo->prepare($sql);
            $st->execute($p);
            return [
                'report_type' => 'leave',
                'columns'     => ['ID', 'Emp Code', 'Employee Name', 'Department', 'Leave Type', 'Start Date', 'End Date', 'Portion', 'Total Days', 'Paid Days', 'LWP Days', 'Status', 'Reviewer', 'Remarks'],
                'keys'        => ['id', 'emp_code', 'full_name', 'department', 'leave_type', 'start_date', 'end_date', 'day_portion', 'total_days', 'paid_days', 'lwp_days', 'status', 'reviewer', 'reviewer_remarks'],
                'rows'        => $st->fetchAll(PDO::FETCH_ASSOC),
                'total'       => $total,
                'page'        => $page,
                'total_pages' => $totalPages,
            ];
        }

        if ($report_type === 'regularization') {
            $w = ['1=1'];
            $p = [];
            $from = !empty($filters['from_date']) ? hrms_normalize_date((string)$filters['from_date'], false, 'From Date') : null;
            $to = !empty($filters['to_date']) ? hrms_normalize_date((string)$filters['to_date'], false, 'To Date') : null;
            $month = trim((string)($filters['month'] ?? ''));
            if ($month !== '') {
                if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
                    throw new InvalidArgumentException('Invalid Month filter. Expected YYYY-MM.', 422);
                }
                if (!$from && !$to) {
                    $from = $month . '-01';
                    $to = date('Y-m-t', strtotime($from));
                }
            }
            if ($from) { $w[] = 'rr.attendance_date >= ?'; $p[] = $from; }
            if ($to) { $w[] = 'rr.attendance_date <= ?'; $p[] = $to; }
            if (!empty($filters['employee_id'])) { $w[] = 'rr.employee_id = ?'; $p[] = (int)$filters['employee_id']; }
            if (!empty($filters['department'])) { $w[] = 'e.department = ?'; $p[] = trim((string)$filters['department']); }
            if (!empty($filters['designation'])) { $w[] = 'e.designation = ?'; $p[] = trim((string)$filters['designation']); }
            if (!empty($filters['request_type'])) { $w[] = 'rr.request_type = ?'; $p[] = trim((string)$filters['request_type']); }
            if (!empty($filters['q'])) {
                $like = '%' . trim((string)$filters['q']) . '%';
                $w[] = '(e.employee_id LIKE ? OR e.full_name LIKE ? OR e.department LIKE ? OR rr.reason LIKE ?)';
                array_push($p, $like, $like, $like, $like);
            }
            if (!empty($filters['status']) && in_array($filters['status'], ['pending','approved','rejected','cancelled'], true)) {
                $w[] = 'rr.status = ?'; $p[] = $filters['status'];
            }
            $whereSql = implode(' AND ', $w);
            $cntSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_regularization_requests rr INNER JOIN employees e ON e.id = rr.employee_id WHERE {$whereSql}");
            $cntSt->execute($p);
            $total = (int)$cntSt->fetchColumn();
            $totalPages = max(1, (int)ceil($total / $per_page));
            if (!$all_rows) {
                if ($page > $totalPages) { $page = $totalPages; }
                $offset = ($page - 1) * $per_page;
                $limitSql = "LIMIT {$per_page} OFFSET {$offset}";
            }
            $sql = "SELECT rr.id, e.employee_id AS emp_code, e.full_name, COALESCE(e.department,'') AS department,
                           rr.attendance_date, rr.request_type, rr.original_check_in_at, rr.original_check_out_at,
                           rr.requested_check_in, rr.requested_check_out, rr.reason, rr.status,
                           COALESCE(rev.username, '') AS reviewer, rr.reviewed_at, rr.reviewer_remarks
                    FROM hrms_regularization_requests rr
                    INNER JOIN employees e ON e.id = rr.employee_id
                    LEFT JOIN admins rev ON rev.id = rr.reviewed_by_admin_id
                    WHERE {$whereSql}
                    ORDER BY rr.attendance_date DESC, rr.id DESC {$limitSql}";
            $st = $pdo->prepare($sql);
            $st->execute($p);
            return [
                'report_type' => 'regularization',
                'columns'     => ['ID', 'Emp Code', 'Employee Name', 'Department', 'Date', 'Type', 'Requested In', 'Requested Out', 'Reason', 'Status', 'Reviewer', 'Remarks'],
                'keys'        => ['id', 'emp_code', 'full_name', 'department', 'attendance_date', 'request_type', 'requested_check_in', 'requested_check_out', 'reason', 'status', 'reviewer', 'reviewer_remarks'],
                'rows'        => $st->fetchAll(PDO::FETCH_ASSOC),
                'total'       => $total,
                'page'        => $page,
                'total_pages' => $totalPages,
            ];
        }

        $qp = hrms_build_report_query_parts($filters);
        $extraWhere = '';
        if ($report_type === 'late') {
            $extraWhere = ' AND ar.is_late = 1';
        } elseif ($report_type === 'early_departure') {
            $extraWhere = ' AND ar.is_early_exit = 1';
        } elseif ($report_type === 'incomplete') {
            $extraWhere = " AND ar.attendance_status = 'incomplete'";
        }
        $whereSql = $qp['where'] . $extraWhere;

        if ($report_type === 'monthly' || $report_type === 'employee') {
            $cntSt = $pdo->prepare(
                "SELECT COUNT(DISTINCT ar.employee_id)
                 FROM hrms_attendance_records ar
                 INNER JOIN employees e ON e.id = ar.employee_id
                 WHERE {$whereSql}"
            );
            $cntSt->execute($qp['params']);
            $total = (int)$cntSt->fetchColumn();
            $totalPages = max(1, (int)ceil($total / $per_page));
            if (!$all_rows) {
                if ($page > $totalPages) { $page = $totalPages; }
                $offset = ($page - 1) * $per_page;
                $limitSql = "LIMIT {$per_page} OFFSET {$offset}";
            }
            $sql = "SELECT ar.employee_id AS emp_pk_id, e.employee_id AS emp_code, e.full_name, COALESCE(e.department,'') AS department, COALESCE(e.designation,'') AS designation,
                           COUNT(*) AS total_records,
                           COALESCE(SUM(CASE WHEN ar.attendance_status = 'present' THEN 1 ELSE 0 END), 0) AS present_days,
                           COALESCE(SUM(CASE WHEN ar.attendance_status = 'half_day' THEN 1 ELSE 0 END), 0) AS half_days,
                           COALESCE(SUM(CASE WHEN ar.attendance_status = 'incomplete' THEN 1 ELSE 0 END), 0) AS incomplete_days,
                           COALESCE(SUM(CASE WHEN ar.attendance_status = 'absent' THEN 1 ELSE 0 END), 0) AS absent_days,
                           COALESCE(SUM(CASE WHEN ar.attendance_status IN ('on_leave','half_leave','weekly_off','holiday') THEN 1 ELSE 0 END), 0) AS other_days,
                           COALESCE(SUM(CASE WHEN ar.is_late = 1 THEN 1 ELSE 0 END), 0) AS late_count,
                           COALESCE(SUM(CASE WHEN ar.is_early_exit = 1 THEN 1 ELSE 0 END), 0) AS early_exit_count,
                           COALESCE(SUM(CASE WHEN ar.is_regularized = 1 THEN 1 ELSE 0 END), 0) AS regularized_count,
                           COALESCE(SUM(ar.worked_minutes), 0) AS total_worked_minutes
                    FROM hrms_attendance_records ar
                    INNER JOIN employees e ON e.id = ar.employee_id
                    WHERE {$whereSql}
                    GROUP BY ar.employee_id, e.employee_id, e.full_name, e.department, e.designation
                    ORDER BY e.full_name ASC {$limitSql}";
            $st = $pdo->prepare($sql);
            $st->execute($qp['params']);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);

            // Attach approved Paid Leave vs LWP totals cleanly (strictly ignoring pending/returned)
            if (!empty($rows)) {
                $empIds = array_map(static function (array $r): int { return (int)$r['emp_pk_id']; }, $rows);
                $phE = implode(',', array_fill(0, count($empIds), '?'));
                $lvW = ["d.is_active = 1", "r.status = 'approved'", "d.employee_id IN ({$phE})"];
                $lvP = $empIds;
                $rFrom = !empty($filters['from_date']) ? hrms_normalize_date((string)$filters['from_date'], false, 'From Date') : null;
                $rTo   = !empty($filters['to_date']) ? hrms_normalize_date((string)$filters['to_date'], false, 'To Date') : null;
                $rMon  = trim((string)($filters['month'] ?? ''));
                if ($rMon !== '' && !$rFrom && !$rTo) {
                    $rFrom = $rMon . '-01';
                    $rTo   = date('Y-m-t', strtotime($rFrom));
                }
                if ($rFrom) { $lvW[] = 'd.leave_date >= ?'; $lvP[] = $rFrom; }
                if ($rTo)   { $lvW[] = 'd.leave_date <= ?'; $lvP[] = $rTo; }
                $lvSt = $pdo->prepare(
                    "SELECT d.employee_id,
                            COALESCE(SUM(CASE WHEN d.is_lwp = 0 THEN d.day_weight ELSE 0 END), 0) AS paid_leave_days,
                            COALESCE(SUM(CASE WHEN d.is_lwp = 1 THEN d.day_weight ELSE 0 END), 0) AS lwp_leave_days
                     FROM hrms_leave_request_days d
                     INNER JOIN hrms_leave_requests r ON r.id = d.leave_request_id
                     WHERE " . implode(' AND ', $lvW) . "
                     GROUP BY d.employee_id"
                );
                $lvSt->execute($lvP);
                $lvMap = [];
                foreach ($lvSt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                    $lvMap[(int)$lr['employee_id']] = $lr;
                }
                foreach ($rows as &$r) {
                    $eid = (int)$r['emp_pk_id'];
                    $r['paid_leave_days'] = number_format((float)($lvMap[$eid]['paid_leave_days'] ?? 0), 2, '.', '');
                    $r['lwp_leave_days']  = number_format((float)($lvMap[$eid]['lwp_leave_days'] ?? 0), 2, '.', '');
                }
                unset($r);
            }

            return [
                'report_type' => $report_type,
                'columns'     => ['Emp Code', 'Employee Name', 'Department', 'Designation', 'Records', 'Present', 'Half Day', 'Incomplete', 'Absent', 'Paid Leave', 'LWP', 'Other (Leave/Off/Hol)', 'Late', 'Early Exit', 'Regularized', 'Worked Mins'],
                'keys'        => ['emp_code', 'full_name', 'department', 'designation', 'total_records', 'present_days', 'half_days', 'incomplete_days', 'absent_days', 'paid_leave_days', 'lwp_leave_days', 'other_days', 'late_count', 'early_exit_count', 'regularized_count', 'total_worked_minutes'],
                'rows'        => $rows,
                'total'       => $total,
                'page'        => $page,
                'total_pages' => $totalPages,
            ];
        }

        if ($report_type === 'department') {
            $cntSt = $pdo->prepare(
                "SELECT COUNT(DISTINCT COALESCE(NULLIF(TRIM(e.department), ''), 'Unassigned'))
                 FROM hrms_attendance_records ar
                 INNER JOIN employees e ON e.id = ar.employee_id
                 WHERE {$whereSql}"
            );
            $cntSt->execute($qp['params']);
            $total = (int)$cntSt->fetchColumn();
            $totalPages = max(1, (int)ceil($total / $per_page));
            if (!$all_rows) {
                if ($page > $totalPages) { $page = $totalPages; }
                $offset = ($page - 1) * $per_page;
                $limitSql = "LIMIT {$per_page} OFFSET {$offset}";
            }
            $sql = "SELECT COALESCE(NULLIF(TRIM(e.department), ''), 'Unassigned') AS department_name,
                           COUNT(DISTINCT ar.employee_id) AS staff_count,
                           COUNT(*) AS total_records,
                           COALESCE(SUM(CASE WHEN ar.attendance_status = 'present' THEN 1 ELSE 0 END), 0) AS present_days,
                           COALESCE(SUM(CASE WHEN ar.attendance_status = 'half_day' THEN 1 ELSE 0 END), 0) AS half_days,
                           COALESCE(SUM(CASE WHEN ar.attendance_status = 'incomplete' THEN 1 ELSE 0 END), 0) AS incomplete_days,
                           COALESCE(SUM(CASE WHEN ar.attendance_status = 'absent' THEN 1 ELSE 0 END), 0) AS absent_days,
                           COALESCE(SUM(CASE WHEN ar.attendance_status IN ('on_leave','half_leave','weekly_off','holiday') THEN 1 ELSE 0 END), 0) AS other_days,
                           COALESCE(SUM(CASE WHEN ar.is_late = 1 THEN 1 ELSE 0 END), 0) AS late_count,
                           COALESCE(SUM(ar.worked_minutes), 0) AS total_worked_minutes
                    FROM hrms_attendance_records ar
                    INNER JOIN employees e ON e.id = ar.employee_id
                    WHERE {$whereSql}
                    GROUP BY COALESCE(NULLIF(TRIM(e.department), ''), 'Unassigned')
                    ORDER BY department_name ASC {$limitSql}";
            $st = $pdo->prepare($sql);
            $st->execute($qp['params']);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            return [
                'report_type' => 'department',
                'columns'     => ['Department', 'Staff Count', 'Records', 'Present', 'Half Day', 'Incomplete', 'Absent', 'Other (Leave/Off/Hol)', 'Late', 'Total Worked Mins'],
                'keys'        => ['department_name', 'staff_count', 'total_records', 'present_days', 'half_days', 'incomplete_days', 'absent_days', 'other_days', 'late_count', 'total_worked_minutes'],
                'rows'        => $rows,
                'total'       => $total,
                'page'        => $all_rows ? 1 : $page,
                'total_pages' => $all_rows ? 1 : $totalPages,
            ];
        }

        // Row-level attendance reports: daily, late, early_departure, incomplete (never includes GPS lat/lng!)
        $cntSt = $pdo->prepare(
            "SELECT COUNT(*) FROM hrms_attendance_records ar INNER JOIN employees e ON e.id = ar.employee_id WHERE {$whereSql}"
        );
        $cntSt->execute($qp['params']);
        $total = (int)$cntSt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $per_page));
        if (!$all_rows) {
            if ($page > $totalPages) { $page = $totalPages; }
            $offset = ($page - 1) * $per_page;
            $limitSql = "LIMIT {$per_page} OFFSET {$offset}";
        }
        $sql = "SELECT ar.employee_id AS emp_pk_id, ar.attendance_date, e.employee_id AS emp_code, e.full_name, COALESCE(e.department,'') AS department,
                       COALESCE(s.shift_code,'') AS shift_code, ar.check_in_at, ar.check_out_at,
                       ar.worked_minutes, ar.break_minutes, ar.late_minutes, ar.early_exit_minutes,
                       ar.attendance_status, ar.geofence_in_status, ar.geofence_out_status, ar.check_in_source, ar.is_auto_checked_out, ar.is_regularized
                FROM hrms_attendance_records ar
                INNER JOIN employees e ON e.id = ar.employee_id
                LEFT JOIN hrms_shifts s ON s.id = ar.shift_id
                WHERE {$whereSql}
                ORDER BY ar.attendance_date DESC, e.full_name ASC, ar.id DESC {$limitSql}";
        $st = $pdo->prepare($sql);
        $st->execute($qp['params']);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $empIds = [];
            $dates = [];
            foreach ($rows as $row) {
                $empIds[(int)$row['emp_pk_id']] = true;
                $dates[(string)$row['attendance_date']] = true;
            }
            $empList = array_keys($empIds);
            $dateList = array_keys($dates);
            $phE = implode(',', array_fill(0, count($empList), '?'));
            $phD = implode(',', array_fill(0, count($dateList), '?'));
            $lvSt = $pdo->prepare(
                "SELECT d.employee_id, d.leave_date, r.leave_type,
                        SUM(CASE WHEN d.is_lwp = 0 THEN d.day_weight ELSE 0 END) AS paid_w,
                        SUM(CASE WHEN d.is_lwp = 1 THEN d.day_weight ELSE 0 END) AS lwp_w
                 FROM hrms_leave_request_days d
                 INNER JOIN hrms_leave_requests r ON r.id = d.leave_request_id
                 WHERE d.is_active = 1 AND r.status = 'approved'
                   AND d.employee_id IN ({$phE}) AND d.leave_date IN ({$phD})
                 GROUP BY d.employee_id, d.leave_date, r.leave_type"
            );
            $lvSt->execute(array_merge($empList, $dateList));
            $lvMap = [];
            foreach ($lvSt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                $k = ((int)$lr['employee_id']) . '|' . (string)$lr['leave_date'];
                if (!isset($lvMap[$k])) {
                    $lvMap[$k] = ['paid' => 0.0, 'lwp' => 0.0, 'types' => []];
                }
                $lvMap[$k]['paid'] += (float)$lr['paid_w'];
                $lvMap[$k]['lwp'] += (float)$lr['lwp_w'];
                $lvMap[$k]['types'][(string)$lr['leave_type']] = true;
            }
            foreach ($rows as &$r) {
                $k = ((int)$r['emp_pk_id']) . '|' . (string)$r['attendance_date'];
                if (isset($lvMap[$k])) {
                    $info = $lvMap[$k];
                    $tStr = implode('+', array_keys($info['types']));
                    if ($info['paid'] > 0 && $info['lwp'] > 0) {
                        $r['leave_classification'] = sprintf('%s (%.2f Paid + %.2f LWP)', $tStr, $info['paid'], $info['lwp']);
                    } elseif ($info['lwp'] > 0) {
                        $r['leave_classification'] = sprintf('LWP (%.2fd)', $info['lwp']);
                    } else {
                        $r['leave_classification'] = sprintf('%s Paid (%.2fd)', $tStr, $info['paid']);
                    }
                } else {
                    $r['leave_classification'] = '';
                }
            }
            unset($r);
        }

        return [
            'report_type' => $report_type,
            'columns'     => ['Date', 'Emp Code', 'Employee Name', 'Department', 'Shift', 'Check In', 'Check Out', 'Worked Mins', 'Break Mins', 'Late Mins', 'Early Exit Mins', 'Status', 'Leave / LWP', 'In Validation', 'Out Validation', 'Source'],
            'keys'        => ['attendance_date', 'emp_code', 'full_name', 'department', 'shift_code', 'check_in_at', 'check_out_at', 'worked_minutes', 'break_minutes', 'late_minutes', 'early_exit_minutes', 'attendance_status', 'leave_classification', 'geofence_in_status', 'geofence_out_status', 'check_in_source'],
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $page,
            'total_pages' => $totalPages,
        ];
    }
}

if (!function_exists('hrms_build_report_csv_string')) {
    /**
     * Build sanitized CSV payload (used by both HTTP export download & automated security tests).
     */
    function hrms_build_report_csv_string(PDO $pdo, string $report_type, array $filters = []): string {
        if (!can_hrms('can_export_attendance', $pdo)) {
            throw new RuntimeException('Access denied. Requires Export Attendance Reports permission.', 403);
        }
        $data = hrms_generate_report_data($pdo, $report_type, $filters, 1, 10000, true);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array_map('hrms_csv_escape_cell', $data['columns']), ',', '"', '');
        foreach ($data['rows'] as $row) {
            $line = [];
            foreach ($data['keys'] as $k) {
                $line[] = hrms_csv_escape_cell($row[$k] ?? '');
            }
            fputcsv($fh, $line, ',', '"', '');
        }
        rewind($fh);
        $csv = (string)stream_get_contents($fh);
        fclose($fh);

        if (function_exists('hrms_log_audit')) {
            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_reports',
                'entity_id'   => null,
                'action_type' => 'attendance_csv_exported',
                'after'       => ['report_type' => $report_type, 'filters' => $filters, 'row_count' => count($data['rows'])],
                'summary'     => "Exported {$report_type} attendance CSV (" . count($data['rows']) . " rows)",
            ]);
        }
        return $csv;
    }
}
