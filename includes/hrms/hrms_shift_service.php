<?php
/**
 * PEPP ERP — HRMS Shift Management & Weekly Off Pattern Service
 *
 * Supports Fixed, Flexible, and Overnight shifts plus Weekly Off rules
 * (Sunday, Every Sat, 2nd Sat, 4th Sat, Alternate Odd/Even, Custom Days).
 * Preserves historical shift assignments and attendance records strictly.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (!function_exists('hrms_calculate_shift_window')) {
    /**
     * Compute exact shift start/end DateTime strings in the configured business timezone for a given attendance_date.
     * For overnight shifts, `attendance_date` is the shift-start calendar date and `end_at` falls on +1 day.
     */
    function hrms_calculate_shift_window(array $shift, string $attendance_date, string $businessTimezone = 'Asia/Kolkata'): array {
        $tzName = trim($businessTimezone);
        if ($tzName === '' || !in_array($tzName, timezone_identifiers_list(), true)) {
            $tzName = 'Asia/Kolkata';
        }
        $tz = new DateTimeZone($tzName);
        $date = hrms_normalize_date($attendance_date, true, 'Attendance Date');
        $startTime = substr(trim((string)$shift['start_time']), 0, 8);
        $endTime = substr(trim((string)$shift['end_time']), 0, 8);
        if (preg_match('/^\d{2}:\d{2}$/', $startTime)) {
            $startTime .= ':00';
        }
        if (preg_match('/^\d{2}:\d{2}$/', $endTime)) {
            $endTime .= ':00';
        }
        $isOvernight = !empty($shift['is_overnight']) || ($endTime < $startTime);

        $startDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' ' . $startTime, $tz);
        if (!$startDt) {
            throw new InvalidArgumentException('Invalid shift start time format.');
        }
        $endDate = $isOvernight ? $startDt->modify('+1 day')->format('Y-m-d') : $date;
        $endDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $endDate . ' ' . $endTime, $tz);
        if (!$endDt) {
            throw new InvalidArgumentException('Invalid shift end time format.');
        }

        $grossMinutes = (int)round(($endDt->getTimestamp() - $startDt->getTimestamp()) / 60);
        $breakMinutes = max(0, (int)($shift['break_minutes'] ?? 0));
        $netMinutes = max(0, $grossMinutes - $breakMinutes);

        return [
            'start_at'      => $startDt->format('Y-m-d H:i:s'),
            'end_at'        => $endDt->format('Y-m-d H:i:s'),
            'gross_minutes' => $grossMinutes,
            'net_minutes'   => $netMinutes,
            'is_overnight'  => $isOvernight ? 1 : 0,
        ];
    }
}

if (!function_exists('hrms_list_shifts')) {
    function hrms_list_shifts(PDO $pdo, array $filters = []): array {
        $w = ['1=1'];
        $p = [];
        $status = trim((string)($filters['status'] ?? ''));
        if (in_array($status, ['active', 'inactive'], true)) {
            $w[] = 's.status = ?';
            $p[] = $status;
        }
        $type = trim((string)($filters['shift_type'] ?? ''));
        if (in_array($type, ['fixed', 'flexible', 'overnight'], true)) {
            $w[] = 's.shift_type = ?';
            $p[] = $type;
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $w[] = '(s.shift_name LIKE ? OR s.shift_code LIKE ?)';
            $p[] = $like;
            $p[] = $like;
        }
        $today = date('Y-m-d');
        $sql = "SELECT s.*,
                    (SELECT COUNT(*) FROM hrms_staff_shifts ss
                     WHERE ss.shift_id = s.id AND ss.effective_from <= ? AND (ss.effective_to IS NULL OR ss.effective_to >= ?)
                    ) AS active_assigned_count,
                    (SELECT COUNT(*) FROM hrms_staff_shifts ss_all WHERE ss_all.shift_id = s.id) AS total_assigned_count,
                    (SELECT COUNT(*) FROM hrms_attendance_records ar WHERE ar.shift_id = s.id) AS historical_records_count,
                    (SELECT COUNT(*) FROM hrms_overtime_requests otr WHERE otr.shift_id = s.id) AS overtime_requests_count
                FROM hrms_shifts s
                WHERE " . implode(' AND ', $w) . "
                ORDER BY CASE WHEN s.status = 'active' THEN 0 ELSE 1 END, s.shift_name ASC, s.id ASC";
        $st = $pdo->prepare($sql);
        $st->execute(array_merge([$today, $today], $p));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('hrms_save_shift')) {
    function hrms_save_shift(PDO $pdo, array $input): array {
        $shiftId = !empty($input['id']) ? (int)$input['id'] : 0;
        $code = strtoupper(trim((string)($input['shift_code'] ?? '')));
        $name = trim((string)($input['shift_name'] ?? ''));
        $type = trim((string)($input['shift_type'] ?? 'fixed'));
        $rawStatus = trim((string)($input['status'] ?? 'active'));
        $status = in_array($rawStatus, ['active', 'inactive'], true) ? $rawStatus : 'active';

        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,29}$/', $code)) {
            throw new InvalidArgumentException('Shift Code must be 2-30 characters (uppercase letters, numbers, hyphens, underscores).');
        }
        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('Shift Name is required (max 150 characters).');
        }
        if (!in_array($type, ['fixed', 'flexible', 'overnight'], true)) {
            throw new InvalidArgumentException('Invalid shift type.');
        }

        $startTime = hrms_normalize_time($input['start_time'] ?? '', true, 'Start Time');
        $endTime = hrms_normalize_time($input['end_time'] ?? '', true, 'End Time');

        if ($endTime === $startTime) {
            throw new InvalidArgumentException('Shift End Time cannot be identical to Start Time.');
        }
        if ($type === 'fixed' && $endTime <= $startTime) {
            throw new InvalidArgumentException('For Fixed daytime shifts, End Time must be later than Start Time. Use Overnight shift type for cross-midnight shifts.');
        }
        if ($type === 'overnight' && $endTime >= $startTime) {
            throw new InvalidArgumentException('For Overnight shifts, End Time must be earlier than Start Time (ending on the next calendar day).');
        }

        $isOvernight = ($type === 'overnight' || $endTime < $startTime) ? 1 : 0;
        $breakMinutes = (int)($input['break_minutes'] ?? 0);
        $expectedMinutes = (int)($input['expected_work_minutes'] ?? 0);
        $halfDayMinutes = (int)($input['min_half_day_minutes'] ?? 0);
        $fullDayMinutes = (int)($input['min_full_day_minutes'] ?? 0);
        $lateGrace = (int)($input['late_grace_minutes'] ?? 15);
        $earlyGrace = (int)($input['early_checkout_grace_minutes'] ?? 10);
        $autoDelay = (int)($input['auto_checkout_delay_minutes'] ?? 60);

        if ($breakMinutes < 0 || $breakMinutes > 480) {
            throw new InvalidArgumentException('Break duration must be between 0 and 480 minutes.');
        }
        if ($expectedMinutes < 60 || $expectedMinutes > 960) {
            throw new InvalidArgumentException('Expected working duration must be between 60 and 960 minutes.');
        }
        if ($halfDayMinutes < 30 || $halfDayMinutes > $fullDayMinutes) {
            throw new InvalidArgumentException('Minimum half-day duration must be at least 30 minutes and cannot exceed full-day duration.');
        }
        if ($fullDayMinutes > $expectedMinutes) {
            throw new InvalidArgumentException('Minimum full-day duration cannot exceed expected working duration.');
        }
        if ($lateGrace < 0 || $lateGrace > 240 || $earlyGrace < 0 || $earlyGrace > 240) {
            throw new InvalidArgumentException('Grace periods must be between 0 and 240 minutes.');
        }
        if ($autoDelay < 0 || $autoDelay > 720) {
            throw new InvalidArgumentException('Auto-checkout delay must be between 0 and 720 minutes.');
        }

        // For non-flexible shifts, check net window consistency
        $previewWindow = hrms_calculate_shift_window([
            'start_time'    => $startTime,
            'end_time'      => $endTime,
            'is_overnight'  => $isOvernight,
            'break_minutes' => $breakMinutes,
        ], '2026-01-01');
        if ($type !== 'flexible' && $expectedMinutes > $previewWindow['gross_minutes']) {
            throw new InvalidArgumentException('Expected working duration cannot exceed total shift span (' . $previewWindow['gross_minutes'] . ' minutes).');
        }

        $dup = $pdo->prepare("SELECT id FROM hrms_shifts WHERE shift_code = ? AND id != ? LIMIT 1");
        $dup->execute([$code, $shiftId]);
        if ($dup->fetchColumn()) {
            throw new InvalidArgumentException("Shift Code '{$code}' already exists.");
        }

        $before = null;
        if ($shiftId > 0) {
            $stOld = $pdo->prepare("SELECT * FROM hrms_shifts WHERE id = ? LIMIT 1");
            $stOld->execute([$shiftId]);
            $before = $stOld->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new RuntimeException('Shift not found.');
            }
        }

        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');

        if ($shiftId > 0) {
            $upd = $pdo->prepare(
                "UPDATE hrms_shifts SET
                    shift_code = ?, shift_name = ?, shift_type = ?, start_time = ?, end_time = ?,
                    is_overnight = ?, break_minutes = ?, expected_work_minutes = ?,
                    min_half_day_minutes = ?, min_full_day_minutes = ?,
                    late_grace_minutes = ?, early_checkout_grace_minutes = ?, auto_checkout_delay_minutes = ?,
                    status = ?, updated_by_admin_id = ?, updated_at = ?
                 WHERE id = ?"
            );
            $upd->execute([
                $code, $name, $type, $startTime, $endTime,
                $isOvernight, $breakMinutes, $expectedMinutes,
                $halfDayMinutes, $fullDayMinutes,
                $lateGrace, $earlyGrace, $autoDelay,
                $status, $actor['admin_id'], $now, $shiftId,
            ]);
            $savedId = $shiftId;
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO hrms_shifts (
                    shift_code, shift_name, shift_type, start_time, end_time,
                    is_overnight, break_minutes, expected_work_minutes,
                    min_half_day_minutes, min_full_day_minutes,
                    late_grace_minutes, early_checkout_grace_minutes, auto_checkout_delay_minutes,
                    status, created_by_admin_id, updated_by_admin_id, created_at, updated_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $ins->execute([
                $code, $name, $type, $startTime, $endTime,
                $isOvernight, $breakMinutes, $expectedMinutes,
                $halfDayMinutes, $fullDayMinutes,
                $lateGrace, $earlyGrace, $autoDelay,
                $status, $actor['admin_id'], $actor['admin_id'], $now, $now,
            ]);
            $savedId = (int)$pdo->lastInsertId();
        }

        $stNew = $pdo->prepare("SELECT * FROM hrms_shifts WHERE id = ? LIMIT 1");
        $stNew->execute([$savedId]);
        $after = $stNew->fetch(PDO::FETCH_ASSOC);

        // Historical hrms_attendance_records are intentionally untouched when shift templates change
        hrms_log_audit($pdo, [
            'entity_type' => 'hrms_shifts',
            'entity_id'   => $savedId,
            'action_type' => $shiftId > 0 ? 'shift_updated' : 'shift_created',
            'before'      => $before,
            'after'       => $after,
            'summary'     => ($shiftId > 0 ? 'Updated' : 'Created') . " shift {$code} ({$name})",
        ]);

        return $after ?: ['id' => $savedId];
    }
}

if (!function_exists('hrms_delete_shift_if_unused')) {
    function hrms_delete_shift_if_unused(PDO $pdo, int $shift_id): void {
        $st = $pdo->prepare("SELECT * FROM hrms_shifts WHERE id = ? LIMIT 1");
        $st->execute([$shift_id]);
        $shift = $st->fetch(PDO::FETCH_ASSOC);
        if (!$shift) {
            throw new RuntimeException('Shift not found.');
        }

        $refs = 0;
        foreach ([
            "SELECT COUNT(*) FROM hrms_staff_shifts WHERE shift_id = ?",
            "SELECT COUNT(*) FROM hrms_attendance_records WHERE shift_id = ?",
            "SELECT COUNT(*) FROM hrms_overtime_requests WHERE shift_id = ?",
        ] as $sql) {
            $c = $pdo->prepare($sql);
            $c->execute([$shift_id]);
            $refs += (int)$c->fetchColumn();
        }

        if ($refs > 0) {
            throw new RuntimeException(
                "Cannot delete shift \"{$shift['shift_name']}\": it is referenced by historical shift assignments or attendance/overtime records. Use Deactivate instead."
            );
        }

        $pdo->prepare("DELETE FROM hrms_shifts WHERE id = ?")->execute([$shift_id]);
        hrms_log_audit($pdo, [
            'entity_type' => 'hrms_shifts',
            'entity_id'   => $shift_id,
            'action_type' => 'shift_deleted',
            'before'      => $shift,
            'summary'     => "Deleted unused shift {$shift['shift_code']}",
        ]);
    }
}

if (!function_exists('hrms_build_staff_shift_filter_sql')) {
    function hrms_build_staff_shift_filter_sql(array $filters = []): array {
        $w = ['1=1'];
        $p = [];
        if (!empty($filters['employee_id'])) {
            $w[] = 'ss.employee_id = ?';
            $p[] = (int)$filters['employee_id'];
        }
        if (!empty($filters['shift_id'])) {
            $w[] = 'ss.shift_id = ?';
            $p[] = (int)$filters['shift_id'];
        }
        if (isset($filters['is_primary']) && ($filters['is_primary'] === '0' || $filters['is_primary'] === '1')) {
            $w[] = 'ss.is_primary = ?';
            $p[] = (int)$filters['is_primary'];
        }
        $state = trim((string)($filters['state'] ?? ''));
        $today = date('Y-m-d');
        if ($state === 'active') {
            $w[] = 'ss.effective_from <= ? AND (ss.effective_to IS NULL OR ss.effective_to >= ?)';
            $p[] = $today;
            $p[] = $today;
        } elseif ($state === 'upcoming') {
            $w[] = 'ss.effective_from > ?';
            $p[] = $today;
        } elseif ($state === 'closed') {
            $w[] = 'ss.effective_to IS NOT NULL AND ss.effective_to < ?';
            $p[] = $today;
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $w[] = '(e.full_name LIKE ? OR e.employee_id LIKE ? OR s.shift_name LIKE ? OR s.shift_code LIKE ?)';
            array_push($p, $like, $like, $like, $like);
        }
        return [implode(' AND ', $w), $p];
    }
}

if (!function_exists('hrms_list_staff_shift_assignments')) {
    function hrms_list_staff_shift_assignments(PDO $pdo, array $filters = []): array {
        [$whereSql, $p] = hrms_build_staff_shift_filter_sql($filters);
        $sql = "SELECT ss.*, e.employee_id AS emp_code, e.full_name, e.application_for, e.department,
                       s.shift_code, s.shift_name, s.shift_type, s.start_time, s.end_time, s.is_overnight
                FROM hrms_staff_shifts ss
                INNER JOIN employees e ON e.id = ss.employee_id
                INNER JOIN hrms_shifts s ON s.id = ss.shift_id
                WHERE {$whereSql}
                ORDER BY ss.effective_from DESC, ss.id DESC";
        $st = $pdo->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('hrms_list_staff_shift_assignments_paginated')) {
    function hrms_list_staff_shift_assignments_paginated(PDO $pdo, array $filters = [], int $page = 1, int $per_page = 25): array {
        $page = max(1, $page);
        $per_page = max(5, min(100, $per_page));
        [$whereSql, $p] = hrms_build_staff_shift_filter_sql($filters);

        $cntSt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM hrms_staff_shifts ss
             INNER JOIN employees e ON e.id = ss.employee_id
             INNER JOIN hrms_shifts s ON s.id = ss.shift_id
             WHERE {$whereSql}"
        );
        $cntSt->execute($p);
        $total = (int)$cntSt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $per_page));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $per_page;

        $sql = "SELECT ss.*, e.employee_id AS emp_code, e.full_name, e.application_for, e.department,
                       s.shift_code, s.shift_name, s.shift_type, s.start_time, s.end_time, s.is_overnight
                FROM hrms_staff_shifts ss
                INNER JOIN employees e ON e.id = ss.employee_id
                INNER JOIN hrms_shifts s ON s.id = ss.shift_id
                WHERE {$whereSql}
                ORDER BY ss.effective_from DESC, ss.id DESC
                LIMIT {$per_page} OFFSET {$offset}";
        $st = $pdo->prepare($sql);
        $st->execute($p);
        return [
            'rows'        => $st->fetchAll(PDO::FETCH_ASSOC),
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $per_page,
            'total_pages' => $totalPages,
        ];
    }
}

if (!function_exists('hrms_assert_no_shift_attendance_conflict')) {
    /**
     * Unconditionally block shift closure or reassignment when attendance records,
     * active check-ins, or open breaks exist in the affected window.
     */
    function hrms_assert_no_shift_attendance_conflict(
        PDO $pdo,
        int $employee_id,
        string $conflict_from_date,
        ?string $upper_bound_date = null,
        ?int $restrict_shift_id = null,
        ?int $restrict_assignment_id = null,
        int $allow_target_shift_id = 0,
        string $active_from_date = '',
        string $error_message = ''
    ): void {
        $actCheckDate = $active_from_date !== '' ? $active_from_date : $conflict_from_date;
        $hasPhase3 = function_exists('hrms_phase3_schema_ready') && hrms_phase3_schema_ready($pdo);
        $shiftAssignCol = $hasPhase3 ? 'ar.shift_assignment_id' : 'NULL AS shift_assignment_id';
        $openBreakCond = $hasPhase3
            ? " OR EXISTS (SELECT 1 FROM hrms_attendance_breaks b WHERE b.attendance_record_id = ar.id AND b.break_ended_utc IS NULL)"
            : "";
        $activeSt = $pdo->prepare(
            "SELECT ar.id, ar.attendance_date, ar.shift_id, {$shiftAssignCol}
             FROM hrms_attendance_records ar
             WHERE ar.employee_id = ?
               AND (
                   (ar.check_in_at IS NOT NULL AND ar.check_out_at IS NULL AND ar.is_auto_checked_out = 0)"
                   . $openBreakCond . "
               )
             ORDER BY ar.attendance_date DESC, ar.id DESC" . hrms_for_update_clause($pdo)
        );
        $activeSt->execute([$employee_id]);
        foreach ($activeSt->fetchAll(PDO::FETCH_ASSOC) as $act) {
            $actDate = (string)$act['attendance_date'];
            if ($restrict_assignment_id !== null && (int)($act['shift_assignment_id'] ?? 0) !== $restrict_assignment_id && (int)($act['shift_id'] ?? 0) !== (int)$restrict_shift_id) {
                continue;
            }
            if ($actDate >= $actCheckDate && ($upper_bound_date === null || $actDate <= $upper_bound_date)) {
                throw new InvalidArgumentException(
                    $error_message ?: "Cannot modify shift assignment while an active check-in or open break is open for {$actDate}. Complete checkout first.",
                    409
                );
            }
        }

        $sql = "SELECT ar.id, ar.shift_id, {$shiftAssignCol}, ar.attendance_date
                FROM hrms_attendance_records ar
                WHERE ar.employee_id = ?
                  AND ar.attendance_date >= ?";
        $params = [$employee_id, $conflict_from_date];
        if ($upper_bound_date !== null) {
            $sql .= " AND ar.attendance_date <= ?";
            $params[] = $upper_bound_date;
        }
        $sql .= " ORDER BY ar.attendance_date DESC, ar.id DESC" . hrms_for_update_clause($pdo);
        $usedSt = $pdo->prepare($sql);
        $usedSt->execute($params);
        foreach ($usedSt->fetchAll(PDO::FETCH_ASSOC) as $u) {
            if ($allow_target_shift_id > 0 && (int)$u['shift_id'] === $allow_target_shift_id) {
                continue;
            }
            if ($restrict_assignment_id !== null && (int)($u['shift_assignment_id'] ?? 0) !== $restrict_assignment_id && (int)($u['shift_id'] ?? 0) !== (int)$restrict_shift_id) {
                continue;
            }
            throw new InvalidArgumentException(
                $error_message ?: "Cannot modify shift assignment because attendance records already exist on or after {$conflict_from_date}.",
                409
            );
        }
    }
}

if (!function_exists('hrms_assign_staff_shift')) {
    function hrms_assign_staff_shift(PDO $pdo, array $input): array {
        $employeeId = (int)($input['employee_id'] ?? 0);
        $shiftId = (int)($input['shift_id'] ?? 0);
        $isPrimary = !empty($input['is_primary']) ? 1 : 0;
        $from = hrms_normalize_date($input['effective_from'] ?? '', true, 'Effective From');
        $to = hrms_normalize_date($input['effective_to'] ?? null, false, 'Effective To');
        $remarks = trim((string)($input['remarks'] ?? ''));

        if ($employeeId <= 0 || $shiftId <= 0) {
            throw new InvalidArgumentException('Both staff member and shift are required.');
        }
        if ($to !== null && $to < $from) {
            throw new InvalidArgumentException('Effective To date cannot precede Effective From date.');
        }

        $empSt = $pdo->prepare("SELECT id, employee_id, full_name FROM employees WHERE id = ? LIMIT 1");
        $empSt->execute([$employeeId]);
        $emp = $empSt->fetch(PDO::FETCH_ASSOC);
        if (!$emp) {
            throw new RuntimeException('Selected employee not found.');
        }

        $shSt = $pdo->prepare("SELECT id, shift_code, shift_name, status FROM hrms_shifts WHERE id = ? LIMIT 1");
        $shSt->execute([$shiftId]);
        $shift = $shSt->fetch(PDO::FETCH_ASSOC);
        if (!$shift || $shift['status'] !== 'active') {
            throw new InvalidArgumentException('Selected shift must exist and be active.');
        }

        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');
        $autoClosePrevious = !empty($input['auto_close_previous']);

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles BEFORE reading/locking attendance records or shifts
            $pLock = $pdo->prepare("SELECT id FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $pLock->execute([$employeeId]);

            if ($isPrimary === 1) {
                $prevDay = DateTimeImmutable::createFromFormat('!Y-m-d', $from, new DateTimeZone('UTC'))
                    ->modify('-1 day')->format('Y-m-d');

                // Unconditional attendance/active-session guard independent of auto_close_previous or existing explicit rows
                hrms_assert_no_shift_attendance_conflict(
                    $pdo,
                    $employeeId,
                    $from,
                    null,
                    null,
                    null,
                    $shiftId,
                    $autoClosePrevious ? $prevDay : $from,
                    "Cannot assign primary shift starting {$from} because attendance records or an active check-in/open break already exist."
                );

                $existingSt = $pdo->prepare("SELECT * FROM hrms_staff_shifts WHERE employee_id = ? AND is_primary = 1 ORDER BY effective_from ASC" . hrms_for_update_clause($pdo));
                $existingSt->execute([$employeeId]);
                $existing = $existingSt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($existing as $ex) {
                    if ($autoClosePrevious && $ex['effective_to'] === null && $ex['effective_from'] < $from) {
                        $pdo->prepare("UPDATE hrms_staff_shifts SET effective_to = ?, updated_at = ? WHERE id = ?")
                            ->execute([$prevDay, $now, (int)$ex['id']]);
                        $ex['effective_to'] = $prevDay;
                    } elseif ($autoClosePrevious && $ex['effective_from'] === $from && (int)$ex['shift_id'] !== $shiftId) {
                        $pdo->prepare("DELETE FROM hrms_staff_shifts WHERE id = ?")->execute([(int)$ex['id']]);
                        hrms_log_audit($pdo, [
                            'entity_type' => 'hrms_staff_shifts',
                            'entity_id'   => (int)$ex['id'],
                            'employee_id' => $employeeId,
                            'action_type' => 'shift_assignment_replaced',
                            'before'      => $ex,
                            'summary'     => "Replaced unconsumed same-day primary shift assignment #{$ex['id']} starting {$from}",
                        ]);
                        continue;
                    }
                    if (hrms_intervals_overlap($from, $to, (string)$ex['effective_from'], $ex['effective_to'] ?: null)) {
                        throw new InvalidArgumentException(
                            "Primary shift dates ({$from} to " . ($to ?? 'Ongoing') . ") overlap with existing assignment ({$ex['effective_from']} to " . ($ex['effective_to'] ?? 'Ongoing') . ")."
                        );
                    }
                }
            }

            $dupExact = $pdo->prepare("SELECT id FROM hrms_staff_shifts WHERE employee_id = ? AND shift_id = ? AND effective_from = ? LIMIT 1");
            $dupExact->execute([$employeeId, $shiftId, $from]);
            if ($dupExact->fetchColumn()) {
                throw new InvalidArgumentException("This shift is already assigned to {$emp['full_name']} starting {$from}.");
            }

            $ins = $pdo->prepare(
                "INSERT INTO hrms_staff_shifts (employee_id, shift_id, effective_from, effective_to, is_primary, remarks, created_by_admin_id, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $ins->execute([$employeeId, $shiftId, $from, $to, $isPrimary, $remarks ?: null, $actor['admin_id'], $now, $now]);
            $newId = (int)$pdo->lastInsertId();

            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_staff_shifts',
                'entity_id'   => $newId,
                'employee_id' => $employeeId,
                'action_type' => 'shift_assigned',
                'after'       => [
                    'employee_id'    => $employeeId,
                    'shift_id'       => $shiftId,
                    'shift_code'     => $shift['shift_code'],
                    'effective_from' => $from,
                    'effective_to'   => $to,
                    'is_primary'     => $isPrimary,
                ],
                'summary'     => "Assigned shift {$shift['shift_code']} to {$emp['full_name']} ({$emp['employee_id']}) from {$from}",
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
            return ['id' => $newId];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_close_staff_shift')) {
    function hrms_close_staff_shift(PDO $pdo, int $assignment_id, string $effective_to): void {
        $end = hrms_normalize_date($effective_to, true, 'End Date');
        $hintSt = $pdo->prepare("SELECT employee_id FROM hrms_staff_shifts WHERE id = ? LIMIT 1");
        $hintSt->execute([$assignment_id]);
        $hintEmpId = (int)$hintSt->fetchColumn();
        if ($hintEmpId <= 0) {
            throw new RuntimeException('Shift assignment not found.', 404);
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles before attendance records and shift rows
            $pLock = $pdo->prepare("SELECT id FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $pLock->execute([$hintEmpId]);

            $st = $pdo->prepare("SELECT * FROM hrms_staff_shifts WHERE id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $st->execute([$assignment_id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new RuntimeException('Shift assignment not found.', 404);
            }
            if ((int)$row['employee_id'] !== $hintEmpId) {
                throw new RuntimeException('Shift assignment owner changed concurrently.', 409);
            }
            if ($end < (string)$row['effective_from']) {
                throw new InvalidArgumentException('End Date cannot be earlier than Effective From (' . $row['effective_from'] . ').');
            }
            $nextDayAfterEnd = DateTimeImmutable::createFromFormat('!Y-m-d', $end, new DateTimeZone('UTC'))
                ->modify('+1 day')->format('Y-m-d');
            $prevTo = !empty($row['effective_to']) ? (string)$row['effective_to'] : null;
            $isPrimary = ((int)$row['is_primary'] === 1);

            hrms_assert_no_shift_attendance_conflict(
                $pdo,
                (int)$row['employee_id'],
                $nextDayAfterEnd,
                $prevTo,
                $isPrimary ? null : (int)$row['shift_id'],
                $isPrimary ? null : $assignment_id,
                0,
                $end,
                "Cannot close shift assignment effective {$end} because attendance records, an active check-in, or an open break exists on or after {$end}."
            );

            if ($isPrimary) {
                $otherSt = $pdo->prepare(
                    "SELECT id, effective_from, effective_to FROM hrms_staff_shifts
                     WHERE employee_id = ? AND is_primary = 1 AND id != ?" . hrms_for_update_clause($pdo)
                );
                $otherSt->execute([(int)$row['employee_id'], $assignment_id]);
                foreach ($otherSt->fetchAll(PDO::FETCH_ASSOC) as $other) {
                    if (hrms_intervals_overlap((string)$row['effective_from'], $end, (string)$other['effective_from'], $other['effective_to'] ?: null)) {
                        throw new InvalidArgumentException(
                            "Updated End Date ({$end}) overlaps with another primary shift assignment ({$other['effective_from']} to " . ($other['effective_to'] ?? 'Ongoing') . ")."
                        );
                    }
                }
            }
            $now = date('Y-m-d H:i:s');
            $pdo->prepare("UPDATE hrms_staff_shifts SET effective_to = ?, updated_at = ? WHERE id = ?")
                ->execute([$end, $now, $assignment_id]);

            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_staff_shifts',
                'entity_id'   => $assignment_id,
                'employee_id' => (int)$row['employee_id'],
                'action_type' => 'shift_assignment_closed',
                'before'      => $row,
                'after'       => array_merge($row, ['effective_to' => $end]),
                'summary'     => "Closed shift assignment #{$assignment_id} effective_to={$end}",
            ]);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

// ── Weekly Off Pattern Management ─────────────────────────────────────────

if (!function_exists('hrms_weekly_off_day_labels')) {
    function hrms_weekly_off_day_labels(): array {
        return [
            0 => 'Sunday',
            1 => 'Monday',
            2 => 'Tuesday',
            3 => 'Wednesday',
            4 => 'Thursday',
            5 => 'Friday',
            6 => 'Saturday',
        ];
    }
}

if (!function_exists('hrms_weekly_off_occurrence_labels')) {
    function hrms_weekly_off_occurrence_labels(): array {
        return [
            0 => 'Every Week',
            1 => '1st Week of Month',
            2 => '2nd Week of Month',
            3 => '3rd Week of Month',
            4 => '4th Week of Month',
            5 => '5th Week of Month',
            6 => 'Alternate Odd (1st, 3rd, 5th)',
            7 => 'Alternate Even (2nd, 4th)',
        ];
    }
}

if (!function_exists('hrms_is_weekly_off_date')) {
    /**
     * Evaluate whether a YYYY-MM-DD date matches a weekly-off pattern's rules.
     * Returns 'full', 'half', or null.
     */
    function hrms_is_weekly_off_date(array $rules, string $date_ymd): ?string {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date_ymd, new DateTimeZone('Asia/Kolkata'));
        if (!$dt) {
            return null;
        }
        $dow = (int)$dt->format('w');
        $nth = (int)ceil(((int)$dt->format('j')) / 7);
        $result = null;

        foreach ($rules as $rule) {
            if ((int)$rule['day_of_week'] !== $dow) {
                continue;
            }
            $occ = (int)$rule['week_occurrence'];
            $matches = ($occ === 0)
                || ($occ >= 1 && $occ <= 5 && $occ === $nth)
                || ($occ === 6 && ($nth % 2 === 1))
                || ($occ === 7 && ($nth % 2 === 0));

            if ($matches) {
                $offType = ($rule['off_type'] ?? 'full') === 'half' ? 'half' : 'full';
                if ($offType === 'full') {
                    return 'full';
                }
                $result = 'half';
            }
        }
        return $result;
    }
}

if (!function_exists('hrms_list_weekly_off_patterns')) {
    function hrms_list_weekly_off_patterns(PDO $pdo): array {
        $patterns = $pdo->query(
            "SELECT p.*,
                (SELECT COUNT(*) FROM hrms_staff_profiles sp WHERE sp.weekly_off_pattern_id = p.id) AS assigned_staff_count
             FROM hrms_weekly_off_patterns p
             ORDER BY p.is_default DESC, CASE WHEN p.status='active' THEN 0 ELSE 1 END, p.pattern_name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $rules = $pdo->query("SELECT * FROM hrms_weekly_off_rules ORDER BY pattern_id ASC, day_of_week ASC, week_occurrence ASC")
            ->fetchAll(PDO::FETCH_ASSOC);
        $byPattern = [];
        foreach ($rules as $r) {
            $byPattern[(int)$r['pattern_id']][] = $r;
        }
        foreach ($patterns as &$pat) {
            $pat['rules'] = $byPattern[(int)$pat['id']] ?? [];
        }
        unset($pat);
        return $patterns;
    }
}

if (!function_exists('hrms_save_weekly_off_pattern')) {
    function hrms_save_weekly_off_pattern(PDO $pdo, array $input): array {
        $id = !empty($input['id']) ? (int)$input['id'] : 0;
        $code = strtoupper(trim((string)($input['pattern_code'] ?? '')));
        $name = trim((string)($input['pattern_name'] ?? ''));
        $desc = trim((string)($input['description'] ?? ''));
        $dept = trim((string)($input['applicable_department'] ?? ''));
        $isDefault = !empty($input['is_default']) ? 1 : 0;
        $rawStatus = trim((string)($input['status'] ?? 'active'));
        $status = in_array($rawStatus, ['active', 'inactive'], true) ? $rawStatus : 'active';
        $rawRules = (array)($input['rules'] ?? []);

        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,39}$/', $code)) {
            throw new InvalidArgumentException('Pattern Code must be 2-40 uppercase alphanumeric, hyphen, or underscore characters.');
        }
        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('Pattern Name is required.');
        }
        if ($isDefault === 1 && $status !== 'active') {
            throw new InvalidArgumentException('Default weekly off pattern must be active.');
        }

        $cleanRules = [];
        $seenRuleKeys = [];
        foreach ($rawRules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $dow = isset($rule['day_of_week']) ? (int)$rule['day_of_week'] : -1;
            $occ = isset($rule['week_occurrence']) ? (int)$rule['week_occurrence'] : 0;
            $offType = ($rule['off_type'] ?? 'full') === 'half' ? 'half' : 'full';
            if ($dow < 0 || $dow > 6 || $occ < 0 || $occ > 7) {
                throw new InvalidArgumentException('Invalid weekday or week occurrence in weekly off rules.');
            }
            $rk = $dow . ':' . $occ;
            if (!isset($seenRuleKeys[$rk])) {
                $seenRuleKeys[$rk] = true;
                $cleanRules[] = ['day_of_week' => $dow, 'week_occurrence' => $occ, 'off_type' => $offType];
            }
        }
        if (empty($cleanRules)) {
            throw new InvalidArgumentException('Add at least one weekly off rule.');
        }

        $dup = $pdo->prepare("SELECT id FROM hrms_weekly_off_patterns WHERE pattern_code = ? AND id != ? LIMIT 1");
        $dup->execute([$code, $id]);
        if ($dup->fetchColumn()) {
            throw new InvalidArgumentException("Pattern Code '{$code}' already exists.");
        }

        $before = null;
        if ($id > 0) {
            $oldSt = $pdo->prepare("SELECT * FROM hrms_weekly_off_patterns WHERE id = ? LIMIT 1");
            $oldSt->execute([$id]);
            $before = $oldSt->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new RuntimeException('Weekly off pattern not found.');
            }
            $rSt = $pdo->prepare("SELECT * FROM hrms_weekly_off_rules WHERE pattern_id = ?");
            $rSt->execute([$id]);
            $before['rules'] = $rSt->fetchAll(PDO::FETCH_ASSOC);
        }

        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if ($id > 0 && (int)($before['is_default'] ?? 0) === 1 && ($isDefault === 0 || $status !== 'active')) {
                $otherDefSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_weekly_off_patterns WHERE is_default = 1 AND status = 'active' AND id != ?" . hrms_for_update_clause($pdo));
                $otherDefSt->execute([$id]);
                if ((int)$otherDefSt->fetchColumn() === 0) {
                    throw new InvalidArgumentException('Cannot demote or deactivate the sole active default weekly off pattern. Mark another active pattern as default first.');
                }
            }
            if ($isDefault === 1) {
                $pdo->exec("UPDATE hrms_weekly_off_patterns SET is_default = 0");
            }

            if ($id > 0) {
                $pdo->prepare(
                    "UPDATE hrms_weekly_off_patterns SET
                        pattern_code = ?, pattern_name = ?, description = ?, applicable_department = ?,
                        is_default = ?, status = ?, updated_by_admin_id = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([$code, $name, $desc ?: null, $dept ?: null, $isDefault, $status, $actor['admin_id'], $now, $id]);
                $savedId = $id;
                $pdo->prepare("DELETE FROM hrms_weekly_off_rules WHERE pattern_id = ?")->execute([$savedId]);
            } else {
                $pdo->prepare(
                    "INSERT INTO hrms_weekly_off_patterns (
                        pattern_code, pattern_name, description, applicable_department, is_default, status,
                        created_by_admin_id, updated_by_admin_id, created_at, updated_at
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                )->execute([$code, $name, $desc ?: null, $dept ?: null, $isDefault, $status, $actor['admin_id'], $actor['admin_id'], $now, $now]);
                $savedId = (int)$pdo->lastInsertId();
            }

            $insRule = $pdo->prepare("INSERT INTO hrms_weekly_off_rules (pattern_id, day_of_week, week_occurrence, off_type) VALUES (?, ?, ?, ?)");
            foreach ($cleanRules as $cr) {
                $insRule->execute([$savedId, $cr['day_of_week'], $cr['week_occurrence'], $cr['off_type']]);
            }

            $after = ['id' => $savedId, 'pattern_code' => $code, 'pattern_name' => $name, 'is_default' => $isDefault, 'status' => $status, 'rules' => $cleanRules];
            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_weekly_off_patterns',
                'entity_id'   => $savedId,
                'action_type' => $id > 0 ? 'weekly_off_updated' : 'weekly_off_created',
                'before'      => $before,
                'after'       => $after,
                'summary'     => ($id > 0 ? 'Updated' : 'Created') . " weekly off pattern {$code} ({$name})",
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
            return $after;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_assign_staff_weekly_off')) {
    function hrms_assign_staff_weekly_off(PDO $pdo, int $employee_id, ?int $pattern_id, ?string $from, ?string $to): void {
        if ($employee_id <= 0) {
            throw new InvalidArgumentException('Select a valid employee.');
        }
        $effFrom = hrms_normalize_date($from, false, 'Effective From');
        $effTo = hrms_normalize_date($to, false, 'Effective To');
        if ($effFrom !== null && $effTo !== null && $effTo < $effFrom) {
            throw new InvalidArgumentException('Effective To date cannot precede Effective From date.');
        }

        if ($pattern_id !== null && $pattern_id > 0) {
            $chk = $pdo->prepare("SELECT id, status FROM hrms_weekly_off_patterns WHERE id = ? LIMIT 1");
            $chk->execute([$pattern_id]);
            $pat = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$pat) {
                throw new InvalidArgumentException('Selected weekly off pattern not found.');
            }
            if (($pat['status'] ?? '') !== 'active') {
                throw new InvalidArgumentException('Selected weekly off pattern is inactive.');
            }
        } else {
            $pattern_id = null;
        }

        // Load existing profile or initialize safe disabled defaults
        $stEmp = $pdo->prepare("SELECT id, employee_id, full_name, application_for FROM employees WHERE id = ? LIMIT 1");
        $stEmp->execute([$employee_id]);
        $emp = $stEmp->fetch(PDO::FETCH_ASSOC);
        if (!$emp) {
            throw new RuntimeException('Employee not found.');
        }

        if (!function_exists('hrms_map_employee_category') && file_exists(__DIR__ . '/hrms_staff_service.php')) {
            require_once __DIR__ . '/hrms_staff_service.php';
        }

        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $stProf = $pdo->prepare("SELECT * FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $stProf->execute([$employee_id]);
            $before = $stProf->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($before) {
                $pdo->prepare(
                    "UPDATE hrms_staff_profiles SET
                        weekly_off_pattern_id = ?, weekly_off_effective_from = ?, weekly_off_effective_to = ?,
                        updated_by_admin_id = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([$pattern_id, $effFrom, $effTo, $actor['admin_id'], $now, (int)$before['id']]);
                $profileId = (int)$before['id'];
            } else {
                $appFor = (string)($emp['application_for'] ?? 'employee');
                $cat = function_exists('hrms_map_employee_category')
                    ? hrms_map_employee_category($appFor)
                    : ($appFor === 'intern' ? 'intern' : ($appFor === 'faculty' ? 'faculty_salaried' : 'employee'));
                $pdo->prepare(
                    "INSERT INTO hrms_staff_profiles (
                        employee_id, staff_category, attendance_eligible, payroll_enabled,
                        weekly_off_pattern_id, weekly_off_effective_from, weekly_off_effective_to,
                        created_by_admin_id, updated_by_admin_id, created_at, updated_at
                     ) VALUES (?, ?, 0, 0, ?, ?, ?, ?, ?, ?, ?)"
                )->execute([$employee_id, $cat, $pattern_id, $effFrom, $effTo, $actor['admin_id'], $actor['admin_id'], $now, $now]);
                $profileId = (int)$pdo->lastInsertId();
            }

            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_staff_profiles',
                'entity_id'   => $profileId,
                'employee_id' => $employee_id,
                'action_type' => 'weekly_off_assigned',
                'before'      => $before ? ['weekly_off_pattern_id' => $before['weekly_off_pattern_id'], 'from' => $before['weekly_off_effective_from'], 'to' => $before['weekly_off_effective_to']] : null,
                'after'       => ['weekly_off_pattern_id' => $pattern_id, 'from' => $effFrom, 'to' => $effTo],
                'summary'     => "Assigned weekly off pattern #" . ($pattern_id ?? 'Default') . " to {$emp['full_name']} ({$emp['employee_id']})",
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
