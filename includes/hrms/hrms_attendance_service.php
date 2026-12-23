<?php
/**
 * PEPP ERP — HRMS Daily Attendance, Status Engine, GPS/Geofence, Breaks & Auto-Checkout Service (Phase 3)
 *
 * Authoritative design guarantees:
 *  - Server UTC time (`gmdate` / UTC DateTimeImmutable) is always stored alongside business-local IST timestamps.
 *  - Overnight shifts map deterministically to the shift-start `attendance_date` and never split/duplicate at midnight.
 *  - Client-submitted `employee_id` and timestamps are NEVER trusted.
 *  - Reuses existing Phase 2 tables, `hrms_geofence_service.php`, `hrms_shift_service.php`, `hrms_audit_logger.php`.
 *  - Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

require_once __DIR__ . '/hrms_auth.php';
require_once __DIR__ . '/hrms_geofence_service.php';
require_once __DIR__ . '/hrms_shift_service.php';
require_once __DIR__ . '/hrms_notification_service.php';

if (!function_exists('hrms_for_update_clause')) {
    function hrms_for_update_clause(PDO $pdo): string {
        try {
            return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        } catch (Throwable $e) {
            return '';
        }
    }
}

if (!function_exists('hrms_now_utc')) {
    function hrms_now_utc(?DateTimeImmutable $override = null): DateTimeImmutable {
        if ($override !== null) {
            return $override->setTimezone(new DateTimeZone('UTC'));
        }
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}

if (!function_exists('hrms_safe_timezone')) {
    function hrms_safe_timezone(?string $tzName): DateTimeZone {
        $name = trim((string)$tzName);
        if ($name === '') {
            $name = 'Asia/Kolkata';
        }
        try {
            return new DateTimeZone($name);
        } catch (Throwable $e) {
            return new DateTimeZone('Asia/Kolkata');
        }
    }
}

if (!function_exists('hrms_utc_to_local_str')) {
    function hrms_utc_to_local_str(string $utcDateTime, string $tzName = 'Asia/Kolkata'): string {
        $dt = new DateTimeImmutable($utcDateTime, new DateTimeZone('UTC'));
        return $dt->setTimezone(hrms_safe_timezone($tzName))->format('Y-m-d H:i:s');
    }
}

if (!function_exists('hrms_local_to_utc_str')) {
    function hrms_local_to_utc_str(string $localDateTime, string $tzName = 'Asia/Kolkata'): string {
        $dt = new DateTimeImmutable($localDateTime, hrms_safe_timezone($tzName));
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}

if (!function_exists('hrms_resolve_employee_policy')) {
    function hrms_resolve_employee_policy(PDO $pdo, int $employee_id, ?array $profile = null): array {
        $defaults = [
            'id'                                 => 0,
            'policy_name'                        => 'Standard Office Policy',
            'is_default'                         => 1,
            'late_grace_minutes'                 => 15,
            'late_allowed_per_month'             => 3,
            'repeated_late_threshold'            => 3,
            'late_conversion_mode'               => 'half_day',
            'late_deduction_type'                => 'none',
            'late_deduction_value'               => 0.00,
            'late_max_monthly_deduction'         => 0.00,
            'early_exit_grace_minutes'           => 10,
            'early_exit_min_work_minutes'        => 240,
            'early_exit_half_day_threshold_minutes' => 240,
            'early_exit_deduction_type'          => 'none',
            'early_exit_deduction_value'         => 0.00,
            'half_day_min_minutes'               => 240,
            'full_day_min_minutes'               => 420,
            'half_day_deduction_ratio'           => 0.50,
            'auto_absent_enabled'                => 1,
            'absent_lop_ratio'                   => 1.00,
            'exclude_holidays_from_lop'          => 1,
            'exclude_weekly_offs_from_lop'       => 1,
            'overtime_enabled'                   => 1,
            'overtime_min_minutes'               => 30,
            'overtime_max_daily_minutes'         => 240,
            'overtime_max_monthly_minutes'       => 2400,
            'overtime_rate_multiplier'           => 1.50,
            'overtime_auto_checkout_grace_minutes' => 15,
            'auto_checkout_delay_minutes'        => 60,
            'regular_auto_checkout_policy'       => 'cap_shift_end',
            'overtime_auto_checkout_policy'      => 'cap_approved_end',
            'regularization_window_days'         => 7,
            'regularization_require_approval'    => 1,
            'regularization_require_evidence'    => 0,
            'payroll_calc_basis'                 => 'calendar_days',
            'default_expense_type'               => 'Salary',
            'business_timezone'                  => 'Asia/Kolkata',
            'break_tracking_enabled'             => 0,
            'paid_breaks'                        => 0,
            'max_break_minutes'                  => 60,
            'allow_self_regularization_approval' => 0,
            'gps_timeout_ms'                     => 15000,
            'gps_max_age_ms'                     => 30000,
            'gps_max_accuracy_meters'            => 150,
            'notification_config'                => function_exists('hrms_default_notification_config') ? hrms_default_notification_config() : [],
        ];

        $policyId = null;
        if ($profile !== null && !empty($profile['policy_id'])) {
            $policyId = (int)$profile['policy_id'];
        } elseif ($employee_id > 0) {
            $stP = $pdo->prepare("SELECT policy_id FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1");
            $stP->execute([$employee_id]);
            $pid = $stP->fetchColumn();
            if ($pid) {
                $policyId = (int)$pid;
            }
        }

        $row = null;
        if ($policyId !== null && $policyId > 0) {
            $st = $pdo->prepare("SELECT * FROM hrms_policies WHERE id = ? AND status = 'active' LIMIT 1");
            $st->execute([$policyId]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$row) {
            $stDef = $pdo->query("SELECT * FROM hrms_policies WHERE is_default = 1 AND status = 'active' ORDER BY id ASC LIMIT 1");
            $row = $stDef ? ($stDef->fetch(PDO::FETCH_ASSOC) ?: null) : null;
        }
        if (!$row) {
            $stAny = $pdo->query("SELECT * FROM hrms_policies WHERE status = 'active' ORDER BY id ASC LIMIT 1");
            $row = $stAny ? ($stAny->fetch(PDO::FETCH_ASSOC) ?: null) : null;
        }

        if ($row) {
            $merged = array_merge($defaults, $row);
            $decoded = !empty($row['notification_config_json'])
                ? json_decode((string)$row['notification_config_json'], true)
                : [];
            if (is_array($decoded)) {
                $merged['notification_config'] = array_merge($defaults['notification_config'], $decoded);
            }
            if (empty($merged['business_timezone'])) {
                $merged['business_timezone'] = 'Asia/Kolkata';
            }
            return $merged;
        }
        return $defaults;
    }
}

if (!function_exists('hrms_effective_thresholds')) {
    /**
     * Merge Policy + Shift rules without hard-coding thresholds.
     * Staff-assigned non-default policy takes precedence over default shift; non-default shift overrides default policy.
     */
    function hrms_effective_thresholds(array $policy, ?array $shift): array {
        $polIsDefault = (int)($policy['is_default'] ?? 1) === 1;
        $hasShift = is_array($shift) && !empty($shift['id']);
        $shiftIsCustom = $hasShift && (($shift['shift_code'] ?? '') !== 'DAY-STD');

        $useShiftOverPolicy = $hasShift && ($polIsDefault && $shiftIsCustom);

        $lateGrace = $useShiftOverPolicy
            ? (int)($shift['late_grace_minutes'] ?? $policy['late_grace_minutes'] ?? 15)
            : (int)($policy['late_grace_minutes'] ?? ($shift['late_grace_minutes'] ?? 15));
        $earlyGrace = $useShiftOverPolicy
            ? (int)($shift['early_checkout_grace_minutes'] ?? $policy['early_exit_grace_minutes'] ?? 10)
            : (int)($policy['early_exit_grace_minutes'] ?? ($shift['early_checkout_grace_minutes'] ?? 10));
        $halfDayMin = $useShiftOverPolicy
            ? (int)($shift['min_half_day_minutes'] ?? $policy['half_day_min_minutes'] ?? 240)
            : (int)($policy['half_day_min_minutes'] ?? ($shift['min_half_day_minutes'] ?? 240));
        $fullDayMin = $useShiftOverPolicy
            ? (int)($shift['min_full_day_minutes'] ?? $policy['full_day_min_minutes'] ?? 420)
            : (int)($policy['full_day_min_minutes'] ?? ($shift['min_full_day_minutes'] ?? 420));
        $autoDelay = $useShiftOverPolicy
            ? (int)($shift['auto_checkout_delay_minutes'] ?? $policy['auto_checkout_delay_minutes'] ?? 60)
            : (int)($policy['auto_checkout_delay_minutes'] ?? ($shift['auto_checkout_delay_minutes'] ?? 60));

        return [
            'late_grace_minutes'                    => max(0, $lateGrace),
            'early_exit_grace_minutes'              => max(0, $earlyGrace),
            'half_day_min_minutes'                  => max(1, $halfDayMin),
            'full_day_min_minutes'                  => max(1, max($halfDayMin, $fullDayMin)),
            'early_exit_half_day_threshold_minutes' => max(0, (int)($policy['early_exit_half_day_threshold_minutes'] ?? $halfDayMin)),
            'early_exit_min_work_minutes'           => max(0, (int)($policy['early_exit_min_work_minutes'] ?? $halfDayMin)),
            'auto_checkout_delay_minutes'           => max(0, $autoDelay),
            'paid_breaks'                           => !empty($policy['paid_breaks']),
            'break_tracking_enabled'                => !empty($policy['break_tracking_enabled']),
            'max_break_minutes'                     => max(0, (int)($policy['max_break_minutes'] ?? 60)),
        ];
    }
}

if (!function_exists('hrms_resolve_applicable_shift')) {
    function hrms_resolve_applicable_shift(PDO $pdo, int $employee_id, string $attendance_date, string $businessTimezone = 'Asia/Kolkata'): ?array {
        $date = hrms_normalize_date($attendance_date, true, 'Attendance Date');
        $st = $pdo->prepare(
            "SELECT ss.id AS shift_assignment_id, ss.effective_from, ss.effective_to,
                    s.*
             FROM hrms_staff_shifts ss
             INNER JOIN hrms_shifts s ON s.id = ss.shift_id
             WHERE ss.employee_id = ?
               AND ss.is_primary = 1
               AND ss.effective_from <= ?
               AND (ss.effective_to IS NULL OR ss.effective_to >= ?)
             ORDER BY ss.effective_from DESC, ss.id DESC
             LIMIT 1"
        );
        $st->execute([$employee_id, $date, $date]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $stDef = $pdo->query(
                "SELECT NULL AS shift_assignment_id, s.*
                 FROM hrms_shifts s
                 WHERE s.status = 'active'
                 ORDER BY CASE WHEN s.shift_code = 'DAY-STD' THEN 0 ELSE 1 END, s.id ASC
                 LIMIT 1"
            );
            $row = $stDef ? ($stDef->fetch(PDO::FETCH_ASSOC) ?: null) : null;
        }
        if (!$row) {
            return null;
        }
        $win = hrms_calculate_shift_window($row, $date, $businessTimezone);
        $row['shift_assignment_id'] = !empty($row['shift_assignment_id']) ? (int)$row['shift_assignment_id'] : null;
        $row['scheduled_start_at'] = $win['start_at'];
        $row['scheduled_end_at'] = $win['end_at'];
        $row['gross_minutes'] = $win['gross_minutes'];
        $row['net_minutes'] = $win['net_minutes'];
        $row['is_overnight'] = $win['is_overnight'];
        return $row;
    }
}

if (!function_exists('hrms_clamp_break_end_timestamps')) {
    /**
     * Ensure auto-closed break end timestamps never precede break start timestamps.
     */
    function hrms_clamp_break_end_timestamps(array $openBreakRow, string $checkoutLocal, string $checkoutUtc, string $bizTz): array {
        $rawStartUtc = trim((string)($openBreakRow['break_started_utc'] ?? ''));
        $rawStartLocal = trim((string)($openBreakRow['break_started_at'] ?? ''));
        $bStartTs = $rawStartUtc !== '' ? strtotime($rawStartUtc . ' UTC') : false;
        $bOutTs = strtotime($checkoutUtc . ' UTC');
        if ($bStartTs !== false && $bOutTs !== false && $bOutTs < $bStartTs) {
            return [
                'break_ended_at'   => $rawStartLocal !== '' ? $rawStartLocal : hrms_utc_to_local_str($rawStartUtc, $bizTz),
                'break_ended_utc'  => $rawStartUtc,
                'duration_minutes' => 0,
            ];
        }
        $dur = ($bStartTs !== false && $bOutTs !== false) ? max(0, (int)floor(($bOutTs - $bStartTs) / 60)) : 0;
        return [
            'break_ended_at'   => $checkoutLocal,
            'break_ended_utc'  => $checkoutUtc,
            'duration_minutes' => $dur,
        ];
    }
}

if (!function_exists('hrms_is_open_record_within_active_window')) {
    function hrms_is_open_record_within_active_window(array $openRec, DateTimeImmutable $nowUtc, string $fallbackTz = 'Asia/Kolkata'): bool {
        $attDate = (string)($openRec['attendance_date'] ?? '');
        if ($attDate === '') {
            return false;
        }
        $recTz = hrms_safe_timezone((string)($openRec['business_timezone'] ?? $fallbackTz));
        $openRecLocalDate = $nowUtc->setTimezone($recTz)->format('Y-m-d');
        if ($attDate >= $openRecLocalDate) {
            return true;
        }
        if (!empty($openRec['scheduled_end_at'])) {
            $schedEndDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$openRec['scheduled_end_at'], $recTz);
            if ($schedEndDt) {
                return ($nowUtc->getTimestamp() <= ($schedEndDt->getTimestamp() + 43200));
            }
        }
        return false;
    }
}

if (!function_exists('hrms_resolve_attendance_context')) {
    /**
     * Resolve authoritative local `attendance_date`, active open record (if any), and shift for `nowUtc`.
     * Prevents midnight duplicate records and handles cross-midnight overnight shifts.
     */
    function hrms_resolve_attendance_context(PDO $pdo, int $employee_id, DateTimeImmutable $nowUtc, string $businessTz = 'Asia/Kolkata'): array {
        $tz = hrms_safe_timezone($businessTz);
        $nowLocal = $nowUtc->setTimezone($tz);
        $todayLocal = $nowLocal->format('Y-m-d');
        $yesterdayLocal = $nowLocal->modify('-1 day')->format('Y-m-d');

        // 1. Open un-checked-out (non-auto-closed) record takes top precedence while active within reasonable window.
        $openSt = $pdo->prepare(
            "SELECT * FROM hrms_attendance_records
             WHERE employee_id = ? AND check_in_at IS NOT NULL AND check_out_at IS NULL AND is_auto_checked_out = 0
             ORDER BY attendance_date DESC, id DESC
             LIMIT 1"
        );
        $openSt->execute([$employee_id]);
        $openRec = $openSt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($openRec && hrms_is_open_record_within_active_window($openRec, $nowUtc, $tz->getName())) {
            $attDate = (string)$openRec['attendance_date'];
            $recTz = hrms_safe_timezone((string)($openRec['business_timezone'] ?? $tz->getName()));
            $shSt = $pdo->prepare("SELECT * FROM hrms_shifts WHERE id = ? LIMIT 1");
            $shSt->execute([(int)$openRec['shift_id']]);
            $shift = $shSt->fetch(PDO::FETCH_ASSOC) ?: hrms_resolve_applicable_shift($pdo, $employee_id, $attDate, $recTz->getName());
            if ($shift && !isset($shift['scheduled_start_at'])) {
                $win = hrms_calculate_shift_window($shift, $attDate, $recTz->getName());
                $shift['scheduled_start_at'] = $win['start_at'];
                $shift['scheduled_end_at'] = $win['end_at'];
                $shift['is_overnight'] = $win['is_overnight'];
            }
            return [
                'attendance_date' => $attDate,
                'shift'           => $shift,
                'open_record'     => $openRec,
                'now_utc_str'     => $nowUtc->format('Y-m-d H:i:s'),
                'now_local_str'   => $nowLocal->format('Y-m-d H:i:s'),
                'business_tz'     => $tz->getName(),
            ];
        }

        // 2. Check if nowLocal falls inside yesterday's ongoing overnight shift window (no record yet on yesterday or late check-in after midnight)
        $yestShift = hrms_resolve_applicable_shift($pdo, $employee_id, $yesterdayLocal, $tz->getName());
        if ($yestShift && !empty($yestShift['is_overnight'])) {
            $yEndDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$yestShift['scheduled_end_at'], $tz);
            if ($yEndDt) {
                $cutoffDt = $yEndDt->modify('+120 minutes');
                if ($nowLocal <= $cutoffDt) {
                    $chkYest = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE employee_id = ? AND attendance_date = ? LIMIT 1");
                    $chkYest->execute([$employee_id, $yesterdayLocal]);
                    $yRec = $chkYest->fetch(PDO::FETCH_ASSOC) ?: null;
                    if (!$yRec || ($yRec['check_out_at'] === null && $yRec['attendance_status'] === 'incomplete' && (int)($yRec['is_auto_checked_out'] ?? 0) === 0)) {
                        return [
                            'attendance_date' => $yesterdayLocal,
                            'shift'           => $yestShift,
                            'open_record'     => null,
                            'now_utc_str'     => $nowUtc->format('Y-m-d H:i:s'),
                            'now_local_str'   => $nowLocal->format('Y-m-d H:i:s'),
                            'business_tz'     => $tz->getName(),
                        ];
                    }
                }
            }
        }

        // 3. Default to today's business-local calendar date
        $todayShift = hrms_resolve_applicable_shift($pdo, $employee_id, $todayLocal, $tz->getName());
        return [
            'attendance_date' => $todayLocal,
            'shift'           => $todayShift,
            'open_record'     => null,
            'now_utc_str'     => $nowUtc->format('Y-m-d H:i:s'),
            'now_local_str'   => $nowLocal->format('Y-m-d H:i:s'),
            'business_tz'     => $tz->getName(),
        ];
    }
}

if (!function_exists('hrms_get_approved_leave_for_date')) {
    /**
     * Resolve active APPROVED leave day segments for `(employee_id, date)`.
     * Strictly ignores `pending`, `returned`, `rejected`, `cancelled`, and `revoked` requests.
     */
    function hrms_get_approved_leave_for_date(PDO $pdo, int $employee_id, string $date): ?array {
        if ($employee_id <= 0 || !hrms_schema_ready($pdo)) {
            return null;
        }
        try {
            $st = $pdo->prepare(
                "SELECT d.leave_request_id, d.leave_date, d.day_portion, d.day_weight, d.is_lwp, r.leave_type
                 FROM hrms_leave_request_days d
                 INNER JOIN hrms_leave_requests r ON r.id = d.leave_request_id
                 WHERE d.employee_id = ?
                   AND d.leave_date = ?
                   AND d.is_active = 1
                   AND r.status = 'approved'
                 ORDER BY d.id ASC"
            );
            $st->execute([$employee_id, $date]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (empty($rows)) {
                return null;
            }
            $paidUnits = 0;
            $lwpUnits = 0;
            $types = [];
            $portions = [];
            $reqIds = [];
            foreach ($rows as $r) {
                $u = (int)round(((float)$r['day_weight']) * 100);
                if ((int)$r['is_lwp'] === 1) {
                    $lwpUnits += $u;
                } else {
                    $paidUnits += $u;
                }
                $types[(string)$r['leave_type']] = true;
                $portions[] = (string)$r['day_portion'];
                $reqIds[(int)$r['leave_request_id']] = true;
            }
            $totalUnits = $paidUnits + $lwpUnits;
            $typeLabel = implode('+', array_keys($types));
            if ($paidUnits > 0 && $lwpUnits > 0) {
                $classification = sprintf('%s (%.2f Paid + %.2f LWP)', $typeLabel, $paidUnits / 100, $lwpUnits / 100);
            } elseif ($lwpUnits > 0) {
                $classification = sprintf('LWP (%.2fd)', $lwpUnits / 100);
            } else {
                $classification = sprintf('%s Paid (%.2fd)', $typeLabel, $paidUnits / 100);
            }
            return [
                'employee_id'    => $employee_id,
                'leave_date'     => $date,
                'total_units'    => $totalUnits,
                'paid_units'     => $paidUnits,
                'lwp_units'      => $lwpUnits,
                'total_days'     => number_format($totalUnits / 100, 2, '.', ''),
                'paid_days'      => number_format($paidUnits / 100, 2, '.', ''),
                'lwp_days'       => number_format($lwpUnits / 100, 2, '.', ''),
                'is_full_day'    => ($totalUnits >= 100),
                'leave_types'    => array_keys($types),
                'portions'       => array_values(array_unique($portions)),
                'request_ids'    => array_keys($reqIds),
                'classification' => $classification,
            ];
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('hrms_sync_approved_leave_to_attendance')) {
    /**
     * Reflect newly approved leave days cleanly into derived `hrms_attendance_records`.
     * Caller holds active TX + Canonical Lock 1 (hrms_staff_profiles).
     * Never modifies payroll-locked attendance and never overwrites recorded punches on full-day conflicts.
     */
    function hrms_sync_approved_leave_to_attendance(PDO $pdo, int $leave_request_id): void {
        $reqSt = $pdo->prepare("SELECT id, employee_id, leave_type, status FROM hrms_leave_requests WHERE id = ? LIMIT 1");
        $reqSt->execute([$leave_request_id]);
        $req = $reqSt->fetch(PDO::FETCH_ASSOC);
        if (!$req || (string)$req['status'] !== 'approved') {
            return;
        }
        $empId = (int)$req['employee_id'];
        $dSt = $pdo->prepare(
            "SELECT DISTINCT leave_date FROM hrms_leave_request_days
             WHERE leave_request_id = ? AND is_active = 1
             ORDER BY leave_date ASC"
        );
        $dSt->execute([$leave_request_id]);
        $dates = $dSt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if (empty($dates)) {
            return;
        }

        $policy = hrms_resolve_employee_policy($pdo, $empId);
        $bizTz = (string)($policy['business_timezone'] ?? 'Asia/Kolkata');
        $nowLocal = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(hrms_safe_timezone($bizTz))->format('Y-m-d H:i:s');

        foreach ($dates as $attDate) {
            $attDate = (string)$attDate;
            $agg = hrms_get_approved_leave_for_date($pdo, $empId, $attDate);
            if (!$agg) {
                continue;
            }
            $targetStatus = $agg['is_full_day'] ? 'on_leave' : 'half_leave';
            $leaveTag = 'Approved Leave #' . implode(',#', $agg['request_ids']) . ': ' . $agg['classification'];

            $lockSt = $pdo->prepare(
                "SELECT * FROM hrms_attendance_records
                 WHERE employee_id = ? AND attendance_date = ?
                 ORDER BY id DESC LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $lockSt->execute([$empId, $attDate]);
            $existing = $lockSt->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($existing) {
                if ((int)($existing['payroll_locked'] ?? 0) === 1) {
                    throw new RuntimeException("Cannot sync approved leave to {$attDate}: attendance record is payroll-locked.", 409);
                }
                if ($agg['is_full_day'] && !empty($existing['check_in_at'])) {
                    throw new RuntimeException("Cannot approve full-day leave on {$attDate}: recorded attendance punches exist.", 409);
                }
                if (!$agg['is_full_day'] && !empty($existing['check_in_at']) && !empty($existing['check_out_at']) && (string)$existing['attendance_status'] === 'present') {
                    throw new RuntimeException("Cannot approve half-day leave on {$attDate}: full-day present attendance is already recorded.", 409);
                }
                $baseRem = trim((string)($existing['remarks'] ?? ''));
                $newRem = ($baseRem !== '' && strpos($baseRem, 'Approved Leave #') === false)
                    ? ($baseRem . ' | ' . $leaveTag)
                    : $leaveTag;
                $pdo->prepare(
                    "UPDATE hrms_attendance_records
                     SET attendance_status = ?, remarks = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([$targetStatus, substr($newRem, 0, 1000), $nowLocal, (int)$existing['id']]);
            } else {
                $shift = hrms_resolve_applicable_shift($pdo, $empId, $attDate, $bizTz);
                if (!$shift || empty($shift['id'])) {
                    continue;
                }
                $hasPhase3 = hrms_phase3_schema_ready($pdo);
                if ($hasPhase3) {
                    $pdo->prepare(
                        "INSERT INTO hrms_attendance_records (
                            employee_id, attendance_date, business_timezone, shift_id, shift_assignment_id,
                            scheduled_start_at, scheduled_end_at,
                            worked_minutes, break_minutes, regular_minutes, approved_overtime_minutes,
                            late_minutes, early_exit_minutes, attendance_status,
                            is_late, is_early_exit, is_auto_checked_out, is_regularized,
                            geofence_in_status, geofence_out_status, remarks, created_at, updated_at
                         ) VALUES (?, ?, ?, ?, ?, ?, ?, 0, 0, 0, 0, 0, 0, ?, 0, 0, 0, 0, 'not_applicable', 'not_applicable', ?, ?, ?)"
                    )->execute([
                        $empId, $attDate, $bizTz, (int)$shift['id'], $shift['shift_assignment_id'] ?? null,
                        $shift['scheduled_start_at'], $shift['scheduled_end_at'],
                        $targetStatus, substr($leaveTag, 0, 1000), $nowLocal, $nowLocal,
                    ]);
                } else {
                    $pdo->prepare(
                        "INSERT INTO hrms_attendance_records (
                            employee_id, attendance_date, shift_id,
                            scheduled_start_at, scheduled_end_at,
                            worked_minutes, regular_minutes, approved_overtime_minutes,
                            late_minutes, early_exit_minutes, attendance_status,
                            is_late, is_early_exit, is_auto_checked_out,
                            geofence_in_status, geofence_out_status, remarks, created_at, updated_at
                         ) VALUES (?, ?, ?, ?, ?, 0, 0, 0, 0, 0, ?, 0, 0, 0, 'not_applicable', 'not_applicable', ?, ?, ?)"
                    )->execute([
                        $empId, $attDate, (int)$shift['id'],
                        $shift['scheduled_start_at'], $shift['scheduled_end_at'],
                        $targetStatus, substr($leaveTag, 0, 1000), $nowLocal, $nowLocal,
                    ]);
                }
            }
        }
    }
}

if (!function_exists('hrms_revert_revoked_leave_attendance')) {
    /**
     * Reconcile derived attendance records cleanly when an approved leave is revoked.
     * Preserves all recorded punches, regularization history, and payroll-locked rows.
     */
    function hrms_revert_revoked_leave_attendance(PDO $pdo, int $leave_request_id, array $revoked_dates, int $employee_id): void {
        if (empty($revoked_dates) || $employee_id <= 0) {
            return;
        }
        $dates = array_values(array_unique(array_map('strval', $revoked_dates)));
        sort($dates);
        $policy = hrms_resolve_employee_policy($pdo, $employee_id);
        $bizTz = (string)($policy['business_timezone'] ?? 'Asia/Kolkata');
        $nowLocal = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(hrms_safe_timezone($bizTz))->format('Y-m-d H:i:s');
        $hasPhase3 = hrms_phase3_schema_ready($pdo);

        foreach ($dates as $attDate) {
            $lockSt = $pdo->prepare(
                "SELECT * FROM hrms_attendance_records
                 WHERE employee_id = ? AND attendance_date = ?
                 ORDER BY id DESC LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $lockSt->execute([$employee_id, $attDate]);
            $rec = $lockSt->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$rec) {
                continue;
            }
            if ((int)($rec['payroll_locked'] ?? 0) === 1) {
                throw new RuntimeException("Cannot revert attendance for {$attDate}: record is payroll-locked.", 409);
            }
            $recId = (int)$rec['id'];

            // Check if another active approved leave still covers this date (e.g., complementary half-day)
            $remLeave = hrms_get_approved_leave_for_date($pdo, $employee_id, $attDate);
            if ($remLeave !== null) {
                $targetSt = $remLeave['is_full_day'] ? 'on_leave' : 'half_leave';
                $tag = 'Approved Leave #' . implode(',#', $remLeave['request_ids']) . ': ' . $remLeave['classification'];
                $pdo->prepare("UPDATE hrms_attendance_records SET attendance_status = ?, remarks = ?, updated_at = ? WHERE id = ?")
                    ->execute([$targetSt, $tag, $nowLocal, $recId]);
                continue;
            }

            if (empty($rec['check_in_at']) && in_array((string)$rec['attendance_status'], ['on_leave', 'half_leave'], true)) {
                // Only remove pure leave-derived rows with zero child punch/event/regularization references
                $refCount = 0;
                $cP = $pdo->prepare("SELECT COUNT(*) FROM hrms_attendance_punches WHERE attendance_record_id = ?");
                $cP->execute([$recId]);
                $refCount += (int)$cP->fetchColumn();
                $cR = $pdo->prepare("SELECT COUNT(*) FROM hrms_regularization_requests WHERE attendance_record_id = ?");
                $cR->execute([$recId]);
                $refCount += (int)$cR->fetchColumn();
                if ($hasPhase3) {
                    $cE = $pdo->prepare("SELECT COUNT(*) FROM hrms_attendance_events WHERE attendance_record_id = ?");
                    $cE->execute([$recId]);
                    $refCount += (int)$cE->fetchColumn();
                }
                if ($refCount === 0) {
                    $pdo->prepare("DELETE FROM hrms_attendance_records WHERE id = ?")->execute([$recId]);
                } else {
                    $pdo->prepare("UPDATE hrms_attendance_records SET attendance_status = 'absent', remarks = ?, updated_at = ? WHERE id = ?")
                        ->execute(["Leave #{$leave_request_id} revoked (historical attendance references preserved)", $nowLocal, $recId]);
                }
            } elseif (!empty($rec['check_in_at']) && in_array((string)$rec['attendance_status'], ['on_leave', 'half_leave'], true)) {
                // Employee had actual punches (e.g. worked half day on half-leave); recompute status from punches cleanly
                $shSt = $pdo->prepare("SELECT * FROM hrms_shifts WHERE id = ? LIMIT 1");
                $shSt->execute([(int)$rec['shift_id']]);
                $shift = $shSt->fetch(PDO::FETCH_ASSOC) ?: null;
                $inUtc = !empty($rec['check_in_at_utc']) ? (string)$rec['check_in_at_utc'] : hrms_local_to_utc_str((string)$rec['check_in_at'], $bizTz);
                $outUtc = !empty($rec['check_out_at_utc']) ? (string)$rec['check_out_at_utc'] : (!empty($rec['check_out_at']) ? hrms_local_to_utc_str((string)$rec['check_out_at'], $bizTz) : null);
                $recomputed = hrms_determine_attendance_status(
                    $inUtc,
                    $outUtc,
                    (int)$rec['worked_minutes'],
                    (int)$rec['early_exit_minutes'],
                    $policy,
                    $shift
                );
                $pdo->prepare("UPDATE hrms_attendance_records SET attendance_status = ?, remarks = ?, updated_at = ? WHERE id = ?")
                    ->execute([$recomputed, "Leave #{$leave_request_id} revoked; status recomputed from recorded punches", $nowLocal, $recId]);
            }
        }
    }
}

if (!function_exists('hrms_is_holiday_for_employee')) {
    function hrms_is_holiday_for_employee(PDO $pdo, array $employee, string $attendance_date): ?array {
        $date = hrms_normalize_date($attendance_date, true, 'Date');
        $st = $pdo->prepare("SELECT * FROM hrms_holidays WHERE holiday_date = ? AND status = 'active' ORDER BY id ASC");
        $st->execute([$date]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return null;
        }
        $dept = trim((string)($employee['department'] ?? ''));
        $cat = trim((string)($employee['staff_category'] ?? hrms_map_employee_category((string)($employee['application_for'] ?? 'employee'))));

        foreach ($rows as $h) {
            $depts = !empty($h['applicable_departments_json']) ? json_decode((string)$h['applicable_departments_json'], true) : [];
            $cats = !empty($h['applicable_categories_json']) ? json_decode((string)$h['applicable_categories_json'], true) : [];
            if (is_array($depts) && !empty($depts) && ($dept === '' || !in_array($dept, $depts, true))) {
                continue;
            }
            if (is_array($cats) && !empty($cats) && !in_array($cat, $cats, true)) {
                continue;
            }
            return $h;
        }
        return null;
    }
}

if (!function_exists('hrms_is_weekly_off_for_employee')) {
    function hrms_is_weekly_off_for_employee(PDO $pdo, array $profile, string $attendance_date): ?string {
        $patternId = !empty($profile['weekly_off_pattern_id']) ? (int)$profile['weekly_off_pattern_id'] : null;
        if ($patternId !== null) {
            $effFrom = $profile['weekly_off_effective_from'] ?? null;
            $effTo = $profile['weekly_off_effective_to'] ?? null;
            if (($effFrom && $attendance_date < $effFrom) || ($effTo && $attendance_date > $effTo)) {
                $patternId = null;
            } else {
                $stChk = $pdo->prepare("SELECT status FROM hrms_weekly_off_patterns WHERE id = ? LIMIT 1");
                $stChk->execute([$patternId]);
                if ((string)$stChk->fetchColumn() !== 'active') {
                    $patternId = null;
                }
            }
        }
        if ($patternId === null) {
            $stDef = $pdo->query("SELECT id FROM hrms_weekly_off_patterns WHERE is_default = 1 AND status = 'active' ORDER BY id ASC LIMIT 1");
            $defId = $stDef ? $stDef->fetchColumn() : null;
            $patternId = $defId ? (int)$defId : null;
        }
        if (!$patternId) {
            return null;
        }
        $rSt = $pdo->prepare("SELECT * FROM hrms_weekly_off_rules WHERE pattern_id = ?");
        $rSt->execute([$patternId]);
        $rules = $rSt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rules)) {
            return null;
        }
        return hrms_is_weekly_off_date($rules, $attendance_date);
    }
}

if (!function_exists('hrms_resolve_applicable_geofence')) {
    function hrms_resolve_applicable_geofence(PDO $pdo, int $employee_id, string $attendance_date, string $attendance_mode): array {
        if ($attendance_mode === 'web_only') {
            return ['mode' => 'web_only', 'required' => false, 'geofence' => null, 'effective_radius' => null, 'enforcement_mode' => 'exempt', 'geofence_applicable' => false, 'missing_geofence' => false];
        }
        if ($attendance_mode === 'office_exempt') {
            return ['mode' => 'office_exempt', 'required' => false, 'geofence' => null, 'effective_radius' => null, 'enforcement_mode' => 'exempt', 'geofence_applicable' => false, 'missing_geofence' => false];
        }
        if ($attendance_mode === 'gps_only') {
            return ['mode' => 'gps_only', 'required' => true, 'geofence' => null, 'effective_radius' => null, 'enforcement_mode' => 'gps_only', 'geofence_applicable' => false, 'missing_geofence' => false];
        }

        // Check effective-dated staff geofence override first
        $ovSt = $pdo->prepare(
            "SELECT * FROM hrms_staff_geofences
             WHERE employee_id = ? AND status = 'active'
               AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)
             ORDER BY effective_from DESC, id DESC LIMIT 1"
        );
        $ovSt->execute([$employee_id, $attendance_date, $attendance_date]);
        $ov = $ovSt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($ov) {
            $ovMode = (string)$ov['override_mode'];
            if ($ovMode === 'exempt') {
                return ['mode' => 'geofence_exempt', 'required' => false, 'geofence' => null, 'effective_radius' => null, 'enforcement_mode' => 'exempt', 'geofence_applicable' => false, 'missing_geofence' => false];
            }
            if ($ovMode === 'assign_geofence' && empty($ov['geofence_id'])) {
                return [
                    'mode'                => 'missing_override_geofence',
                    'required'            => true,
                    'geofence'            => null,
                    'effective_radius'    => null,
                    'enforcement_mode'    => 'missing_geofence',
                    'geofence_applicable' => true,
                    'missing_geofence'    => true,
                ];
            }
            $targetGeo = null;
            if (!empty($ov['geofence_id'])) {
                $gSt = $pdo->prepare("SELECT * FROM hrms_geofences WHERE id = ? AND status = 'active' LIMIT 1");
                $gSt->execute([(int)$ov['geofence_id']]);
                $targetGeo = $gSt->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$targetGeo) {
                    return [
                        'mode'                => 'missing_override_geofence',
                        'required'            => true,
                        'geofence'            => null,
                        'effective_radius'    => null,
                        'enforcement_mode'    => 'missing_geofence',
                        'geofence_applicable' => true,
                        'missing_geofence'    => true,
                    ];
                }
            }
            if (!$targetGeo) {
                $gDef = $pdo->query("SELECT * FROM hrms_geofences WHERE is_default_office = 1 AND status = 'active' ORDER BY id ASC LIMIT 1");
                $targetGeo = $gDef ? ($gDef->fetch(PDO::FETCH_ASSOC) ?: null) : null;
            }
            if ($targetGeo) {
                $radius = ($ovMode === 'custom_radius' && !empty($ov['custom_radius_meters']))
                    ? (int)$ov['custom_radius_meters']
                    : (int)$targetGeo['radius_meters'];
                return [
                    'mode'                => $ovMode,
                    'required'            => true,
                    'geofence'            => $targetGeo,
                    'effective_radius'    => $radius,
                    'enforcement_mode'    => (string)($targetGeo['enforcement_mode'] ?? 'strict'),
                    'geofence_applicable' => true,
                    'missing_geofence'    => false,
                ];
            }
            return [
                'mode'                => 'no_active_geofence',
                'required'            => true,
                'geofence'            => null,
                'effective_radius'    => null,
                'enforcement_mode'    => 'missing_geofence',
                'geofence_applicable' => true,
                'missing_geofence'    => true,
            ];
        }

        // Default active office geofence
        $gDef = $pdo->query("SELECT * FROM hrms_geofences WHERE is_default_office = 1 AND status = 'active' ORDER BY id ASC LIMIT 1");
        $defGeo = $gDef ? ($gDef->fetch(PDO::FETCH_ASSOC) ?: null) : null;
        if (!$defGeo) {
            return [
                'mode'                => 'no_active_geofence',
                'required'            => true,
                'geofence'            => null,
                'effective_radius'    => null,
                'enforcement_mode'    => 'missing_geofence',
                'geofence_applicable' => true,
                'missing_geofence'    => true,
            ];
        }
        return [
            'mode'                => 'default',
            'required'            => true,
            'geofence'            => $defGeo,
            'effective_radius'    => (int)$defGeo['radius_meters'],
            'enforcement_mode'    => (string)($defGeo['enforcement_mode'] ?? 'strict'),
            'geofence_applicable' => true,
            'missing_geofence'    => false,
        ];
    }
}

if (!function_exists('hrms_detect_punch_anomalies')) {
    function hrms_detect_punch_anomalies(PDO $pdo, int $employee_id, ?float $lat, ?float $lng, DateTimeImmutable $nowUtc, string $businessTimezone = 'Asia/Kolkata'): array {
        $flags = [];
        if ($lat === null || $lng === null) {
            return $flags;
        }
        try {
            $st = $pdo->prepare(
                "SELECT punched_at_utc, punched_at, latitude, longitude
                 FROM hrms_attendance_punches
                 WHERE employee_id = ? AND is_accepted = 1 AND latitude IS NOT NULL AND longitude IS NOT NULL
                 ORDER BY id DESC LIMIT 1"
            );
            $st->execute([$employee_id]);
            $prev = $st->fetch(PDO::FETCH_ASSOC);
            if ($prev && $prev['latitude'] !== null && $prev['longitude'] !== null) {
                $prevTimeStr = !empty($prev['punched_at_utc'])
                    ? (string)$prev['punched_at_utc']
                    : hrms_local_to_utc_str((string)$prev['punched_at'], $businessTimezone);
                $prevDt = new DateTimeImmutable($prevTimeStr, new DateTimeZone('UTC'));
                $elapsedSec = max(1, $nowUtc->getTimestamp() - $prevDt->getTimestamp());
                $distMeters = hrms_haversine_meters((float)$prev['latitude'], (float)$prev['longitude'], $lat, $lng);
                if ($elapsedSec < 3600 && $distMeters > 100000) {
                    $flags[] = 'IMPOSSIBLE_TRAVEL';
                }
            }
        } catch (Throwable $e) {
            // Non-blocking anomaly check
        }
        return $flags;
    }
}

if (!function_exists('hrms_validate_gps_and_geofence')) {
    /**
     * Validate GPS coordinates, reported accuracy, and Haversine geofence containment server-side.
     */
    function hrms_validate_gps_and_geofence(
        PDO $pdo,
        int $employee_id,
        array $profile,
        array $policy,
        string $attendance_date,
        array $gpsInput,
        DateTimeImmutable $nowUtc
    ): array {
        $attMode = (string)($profile['attendance_mode'] ?? 'geofence_gps');
        $geoCfg = hrms_resolve_applicable_geofence($pdo, $employee_id, $attendance_date, $attMode);

        if (!$geoCfg['required']) {
            return [
                'ok'               => true,
                'code'             => $geoCfg['enforcement_mode'] === 'exempt' ? 'exempt' : 'not_required',
                'geofence_status'  => $geoCfg['enforcement_mode'] === 'exempt' ? 'exempt' : 'not_applicable',
                'record_geo_status'=> $geoCfg['enforcement_mode'] === 'exempt' ? 'exempt' : 'not_applicable',
                'geofence_id'      => null,
                'geofence_name'    => null,
                'distance_meters'  => null,
                'latitude'         => null,
                'longitude'        => null,
                'accuracy'         => null,
                'anomaly_flags'    => [],
                'message'          => $geoCfg['enforcement_mode'] === 'exempt'
                    ? 'Location check exempt per configuration.'
                    : 'Web attendance mode enabled (location not required).',
            ];
        }

        if (!empty($geoCfg['missing_geofence'])) {
            return [
                'ok'               => false,
                'code'             => 'geofence_not_configured',
                'geofence_status'  => 'not_applicable',
                'record_geo_status'=> 'not_applicable',
                'geofence_id'      => null,
                'geofence_name'    => null,
                'distance_meters'  => null,
                'latitude'         => null,
                'longitude'        => null,
                'accuracy'         => null,
                'anomaly_flags'    => ['GEOFENCE_NOT_CONFIGURED'],
                'message'          => 'Geofence enforcement is active, but no active assigned or default office geofence is available.',
            ];
        }

        $clientErr = trim((string)($gpsInput['gps_error_code'] ?? ''));
        if ($clientErr === 'permission_denied') {
            return [
                'ok'               => false,
                'code'             => 'location_permission_denied',
                'geofence_status'  => 'not_applicable',
                'record_geo_status'=> 'not_applicable',
                'geofence_id'      => null,
                'geofence_name'    => null,
                'distance_meters'  => null,
                'latitude'         => null,
                'longitude'        => null,
                'accuracy'         => null,
                'anomaly_flags'    => ['GPS_PERMISSION_DENIED'],
                'message'          => 'Location permission denied. Enable browser location permission to mark attendance.',
            ];
        }
        if ($clientErr !== '') {
            return [
                'ok'               => false,
                'code'             => 'unable_to_determine_location',
                'geofence_status'  => 'not_applicable',
                'record_geo_status'=> 'not_applicable',
                'geofence_id'      => null,
                'geofence_name'    => null,
                'distance_meters'  => null,
                'latitude'         => null,
                'longitude'        => null,
                'accuracy'         => null,
                'anomaly_flags'    => ['GPS_UNAVAILABLE'],
                'message'          => 'Unable to determine your location. Please retry outdoors or with GPS enabled.',
            ];
        }

        $rawLat = $gpsInput['latitude'] ?? null;
        $rawLng = $gpsInput['longitude'] ?? null;
        $rawAcc = $gpsInput['accuracy'] ?? ($gpsInput['gps_accuracy_meters'] ?? null);

        if ($rawLat === null || $rawLat === '' || $rawLng === null || $rawLng === '') {
            return [
                'ok'               => false,
                'code'             => 'unable_to_determine_location',
                'geofence_status'  => 'not_applicable',
                'record_geo_status'=> 'not_applicable',
                'geofence_id'      => null,
                'geofence_name'    => null,
                'distance_meters'  => null,
                'latitude'         => null,
                'longitude'        => null,
                'accuracy'         => null,
                'anomaly_flags'    => ['MISSING_COORDINATES'],
                'message'          => 'GPS coordinates are required for attendance verification.',
            ];
        }

        try {
            [$lat, $lng] = hrms_validate_lat_lng($rawLat, $rawLng);
        } catch (InvalidArgumentException $e) {
            return [
                'ok'               => false,
                'code'             => 'invalid_coordinates',
                'geofence_status'  => 'not_applicable',
                'record_geo_status'=> 'not_applicable',
                'geofence_id'      => null,
                'geofence_name'    => null,
                'distance_meters'  => null,
                'latitude'         => null,
                'longitude'        => null,
                'accuracy'         => null,
                'anomaly_flags'    => ['INVALID_COORDINATES'],
                'message'          => $e->getMessage(),
            ];
        }

        if ($rawAcc === null || $rawAcc === '' || is_bool($rawAcc) || !is_numeric($rawAcc) || !is_finite((float)$rawAcc)) {
            return [
                'ok'               => false,
                'code'             => 'gps_accuracy_insufficient',
                'geofence_status'  => 'not_applicable',
                'record_geo_status'=> 'not_applicable',
                'geofence_id'      => null,
                'geofence_name'    => null,
                'distance_meters'  => null,
                'latitude'         => $lat,
                'longitude'        => $lng,
                'accuracy'         => null,
                'anomaly_flags'    => ['MISSING_ACCURACY'],
                'message'          => 'GPS accuracy reading is missing or invalid.',
            ];
        }
        $accuracyFloat = (float)$rawAcc;
        if ($accuracyFloat <= 0 || $accuracyFloat > 100000) {
            return [
                'ok'               => false,
                'code'             => 'gps_accuracy_insufficient',
                'geofence_status'  => 'not_applicable',
                'record_geo_status'=> 'not_applicable',
                'geofence_id'      => null,
                'geofence_name'    => null,
                'distance_meters'  => null,
                'latitude'         => $lat,
                'longitude'        => $lng,
                'accuracy'         => null,
                'anomaly_flags'    => ['INVALID_ACCURACY'],
                'message'          => 'Reported GPS accuracy value is invalid.',
            ];
        }
        $accuracy = round($accuracyFloat, 2);

        $geofence = $geoCfg['geofence'];
        $maxAcc = $geofence
            ? (int)($geofence['max_gps_accuracy_meters'] ?? ($policy['gps_max_accuracy_meters'] ?? 150))
            : (int)($policy['gps_max_accuracy_meters'] ?? 150);

        if ($accuracy > $maxAcc) {
            return [
                'ok'               => false,
                'code'             => 'gps_accuracy_insufficient',
                'geofence_status'  => 'not_applicable',
                'record_geo_status'=> 'not_applicable',
                'geofence_id'      => $geofence ? (int)$geofence['id'] : null,
                'geofence_name'    => $geofence ? (string)$geofence['location_name'] : null,
                'distance_meters'  => null,
                'latitude'         => $lat,
                'longitude'        => $lng,
                'accuracy'         => $accuracy,
                'anomaly_flags'    => ['LOW_GPS_ACCURACY'],
                'message'          => "GPS accuracy ({$accuracy}m) exceeds maximum allowed threshold ({$maxAcc}m).",
            ];
        }

        $bizTz = (string)($policy['business_timezone'] ?? 'Asia/Kolkata');
        $anomalies = hrms_detect_punch_anomalies($pdo, $employee_id, $lat, $lng, $nowUtc, $bizTz);
        if (!$geoCfg['geofence_applicable'] || !$geofence) {
            return [
                'ok'               => true,
                'code'             => 'gps_verified',
                'geofence_status'  => 'not_applicable',
                'record_geo_status'=> 'not_applicable',
                'geofence_id'      => null,
                'geofence_name'    => null,
                'distance_meters'  => null,
                'latitude'         => $lat,
                'longitude'        => $lng,
                'accuracy'         => $accuracy,
                'anomaly_flags'    => $anomalies,
                'message'          => 'GPS location captured.',
            ];
        }

        $dist = hrms_haversine_meters(
            (float)$geofence['latitude'],
            (float)$geofence['longitude'],
            $lat,
            $lng
        );
        $radius = (int)($geoCfg['effective_radius'] ?? $geofence['radius_meters']);
        $inside = ($dist <= (float)$radius);

        if ($inside) {
            return [
                'ok'               => true,
                'code'             => 'inside_geofence',
                'geofence_status'  => 'inside',
                'record_geo_status'=> 'inside',
                'geofence_id'      => (int)$geofence['id'],
                'geofence_name'    => (string)$geofence['location_name'],
                'distance_meters'  => $dist,
                'latitude'         => $lat,
                'longitude'        => $lng,
                'accuracy'         => $accuracy,
                'anomaly_flags'    => $anomalies,
                'message'          => 'Inside permitted geofence (' . $geofence['location_name'] . ').',
            ];
        }

        if ($geoCfg['enforcement_mode'] === 'warning') {
            $anomalies[] = 'OUTSIDE_GEOFENCE_WARNING';
            return [
                'ok'               => true,
                'code'             => 'outside_geofence_warning',
                'geofence_status'  => 'outside_flagged',
                'record_geo_status'=> 'outside_flagged',
                'geofence_id'      => (int)$geofence['id'],
                'geofence_name'    => (string)$geofence['location_name'],
                'distance_meters'  => $dist,
                'latitude'         => $lat,
                'longitude'        => $lng,
                'accuracy'         => $accuracy,
                'anomaly_flags'    => array_values(array_unique($anomalies)),
                'message'          => 'Checked outside geofence (' . $geofence['location_name'] . '); flagged for review per warning policy.',
            ];
        }

        return [
            'ok'               => false,
            'code'             => 'outside_geofence',
            'geofence_status'  => 'outside_blocked',
            'record_geo_status'=> 'not_applicable',
            'geofence_id'      => (int)$geofence['id'],
            'geofence_name'    => (string)$geofence['location_name'],
            'distance_meters'  => $dist,
            'latitude'         => $lat,
            'longitude'        => $lng,
            'accuracy'         => $accuracy,
            'anomaly_flags'    => array_values(array_unique(array_merge($anomalies, ['OUTSIDE_GEOFENCE']))),
            'message'          => 'Location is outside the permitted office geofence. Please move closer to your assigned workplace and try again.',
        ];
    }
}

if (!function_exists('hrms_calculate_late_minutes')) {
    function hrms_calculate_late_minutes(?string $check_in_local, ?string $scheduled_start_local, int $late_grace_minutes, string $shift_type = 'fixed', string $businessTimezone = 'Asia/Kolkata'): int {
        if ($shift_type === 'flexible' || empty($check_in_local) || empty($scheduled_start_local)) {
            return 0;
        }
        $tz = hrms_safe_timezone($businessTimezone);
        $inDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$check_in_local, $tz);
        $schedDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$scheduled_start_local, $tz);
        if (!$inDt || !$schedDt) {
            return 0;
        }
        $inTs = $inDt->getTimestamp();
        $schedTs = $schedDt->getTimestamp();
        $graceCutoff = $schedTs + (max(0, $late_grace_minutes) * 60);
        if ($inTs <= $graceCutoff) {
            return 0;
        }
        return (int)floor(($inTs - $schedTs) / 60);
    }
}

if (!function_exists('hrms_calculate_early_exit_minutes')) {
    function hrms_calculate_early_exit_minutes(?string $check_out_local, ?string $scheduled_end_local, int $early_grace_minutes, string $shift_type = 'fixed', string $businessTimezone = 'Asia/Kolkata'): int {
        if ($shift_type === 'flexible' || empty($check_out_local) || empty($scheduled_end_local)) {
            return 0;
        }
        $tz = hrms_safe_timezone($businessTimezone);
        $outDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$check_out_local, $tz);
        $schedDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$scheduled_end_local, $tz);
        if (!$outDt || !$schedDt) {
            return 0;
        }
        $outTs = $outDt->getTimestamp();
        $schedEndTs = $schedDt->getTimestamp();
        $graceCutoff = $schedEndTs - (max(0, $early_grace_minutes) * 60);
        if ($outTs >= $graceCutoff) {
            return 0;
        }
        return (int)floor(($schedEndTs - $outTs) / 60);
    }
}

if (!function_exists('hrms_calculate_break_minutes')) {
    function hrms_calculate_break_minutes(PDO $pdo, int $attendance_record_id): int {
        if ($attendance_record_id <= 0 || !hrms_phase3_schema_ready($pdo)) {
            return 0;
        }
        $st = $pdo->prepare("SELECT break_started_utc, break_ended_utc, duration_minutes FROM hrms_attendance_breaks WHERE attendance_record_id = ? AND break_ended_utc IS NOT NULL");
        $st->execute([$attendance_record_id]);
        $totalSec = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $sTs = !empty($b['break_started_utc']) ? strtotime((string)$b['break_started_utc'] . ' UTC') : false;
            $eTs = !empty($b['break_ended_utc']) ? strtotime((string)$b['break_ended_utc'] . ' UTC') : false;
            if ($sTs !== false && $eTs !== false && $eTs > $sTs) {
                $totalSec += ($eTs - $sTs);
            } else {
                $totalSec += max(0, (int)($b['duration_minutes'] ?? 0)) * 60;
            }
        }
        return max(0, (int)floor($totalSec / 60));
    }
}

if (!function_exists('hrms_calculate_worked_minutes')) {
    function hrms_calculate_worked_minutes(?string $check_in_utc, ?string $check_out_utc, int $break_minutes = 0, bool $paid_breaks = false, int $max_break_minutes = 0): int {
        if (empty($check_in_utc) || empty($check_out_utc)) {
            return 0;
        }
        $inTs = strtotime($check_in_utc . ' UTC');
        $outTs = strtotime($check_out_utc . ' UTC');
        if ($inTs === false || $outTs === false || $outTs <= $inTs) {
            return 0;
        }
        $gross = (int)floor(($outTs - $inTs) / 60);
        $brk = max(0, $break_minutes);
        if ($paid_breaks) {
            if ($max_break_minutes > 0 && $brk > $max_break_minutes) {
                return max(0, $gross - ($brk - $max_break_minutes));
            }
            return max(0, $gross);
        }
        return max(0, $gross - $brk);
    }
}

if (!function_exists('hrms_determine_attendance_status')) {
    function hrms_determine_attendance_status(
        ?string $check_in_utc,
        ?string $check_out_utc,
        int $worked_minutes,
        int $early_exit_minutes,
        array $policy,
        ?array $shift = null
    ): string {
        if (empty($check_in_utc)) {
            return 'absent';
        }
        if (empty($check_out_utc)) {
            return 'incomplete';
        }
        $thr = hrms_effective_thresholds($policy, $shift);
        if ($worked_minutes < $thr['half_day_min_minutes']) {
            return 'absent';
        }
        if ($worked_minutes < $thr['full_day_min_minutes']) {
            return 'half_day';
        }
        if ($early_exit_minutes > 0 && ($worked_minutes < $thr['early_exit_half_day_threshold_minutes'] || $worked_minutes < $thr['early_exit_min_work_minutes'])) {
            return 'half_day';
        }
        return 'present';
    }
}

if (!function_exists('hrms_sanitize_self_service_record')) {
    function hrms_sanitize_self_service_record(?array $record): ?array {
        if (!$record) {
            return null;
        }
        $sensitive = [
            'check_in_latitude', 'check_in_longitude', 'check_in_accuracy',
            'check_out_latitude', 'check_out_longitude', 'check_out_accuracy',
        ];
        foreach ($sensitive as $k) {
            if (array_key_exists($k, $record)) {
                $record[$k] = null;
            }
        }
        return $record;
    }
}

if (!function_exists('hrms_check_and_increment_rate_limit')) {
    function hrms_check_and_increment_rate_limit(PDO $pdo, string $rate_key, string $endpoint, int $max_hits = 15, int $window_seconds = 60, ?DateTimeImmutable $nowUtc = null): void {
        if (!hrms_phase3_schema_ready($pdo)) {
            return;
        }
        $now = hrms_now_utc($nowUtc);
        $bucketTs = (int)(floor($now->getTimestamp() / max(1, $window_seconds)) * max(1, $window_seconds));
        $winStart = gmdate('Y-m-d H:i:s', $bucketTs);
        $nowStr = $now->format('Y-m-d H:i:s');
        $key = substr($rate_key, 0, 160);
        $ep = substr($endpoint, 0, 80);

        $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'mysql') {
            $pdo->prepare(
                "INSERT INTO hrms_api_rate_limits (rate_key, endpoint, window_start_utc, hit_count, last_hit_utc)
                 VALUES (?, ?, ?, 1, ?)
                 ON DUPLICATE KEY UPDATE
                    hit_count = hit_count + 1,
                    last_hit_utc = VALUES(last_hit_utc)"
            )->execute([$key, $ep, $winStart, $nowStr]);
        } else {
            $pdo->prepare(
                "INSERT INTO hrms_api_rate_limits (rate_key, endpoint, window_start_utc, hit_count, last_hit_utc)
                 VALUES (?, ?, ?, 1, ?)
                 ON CONFLICT(rate_key, endpoint, window_start_utc) DO UPDATE SET
                    hit_count = hrms_api_rate_limits.hit_count + 1,
                    last_hit_utc = excluded.last_hit_utc"
            )->execute([$key, $ep, $winStart, $nowStr]);
        }

        $chk = $pdo->prepare("SELECT hit_count FROM hrms_api_rate_limits WHERE rate_key = ? AND endpoint = ? AND window_start_utc = ? LIMIT 1");
        $chk->execute([$key, $ep, $winStart]);
        $hits = (int)$chk->fetchColumn();
        if ($hits > $max_hits) {
            throw new RuntimeException('Too many attendance requests. Please wait a minute before trying again.', 429);
        }
    }
}

if (!function_exists('hrms_scoped_idempotency_key')) {
    function hrms_scoped_idempotency_key(string $eventType, ?string $rawKey): ?string {
        $trimmed = trim((string)$rawKey);
        if ($trimmed === '') {
            return null;
        }
        $prefix = strtoupper(trim($eventType)) . ':';
        if (strpos($trimmed, $prefix) === 0) {
            return substr($trimmed, 0, 80);
        }
        return substr($prefix . $trimmed, 0, 80);
    }
}

if (!function_exists('hrms_record_attendance_event')) {
    function hrms_record_attendance_event(PDO $pdo, array $eventData): int {
        $nowUtc = $eventData['event_at_utc'] ?? gmdate('Y-m-d H:i:s');
        $tz = (string)($eventData['business_timezone'] ?? 'Asia/Kolkata');
        $nowLocal = $eventData['event_at_local'] ?? hrms_utc_to_local_str($nowUtc, $tz);
        $actor = function_exists('hrms_current_actor') ? hrms_current_actor() : ['admin_id' => null, 'username' => 'System'];

        $idempKey = isset($eventData['idempotency_key']) && trim((string)$eventData['idempotency_key']) !== ''
            ? substr(trim((string)$eventData['idempotency_key']), 0, 80)
            : null;
        $metaJson = null;
        if (isset($eventData['metadata']) && $eventData['metadata'] !== null) {
            $metaJson = is_string($eventData['metadata'])
                ? $eventData['metadata']
                : json_encode($eventData['metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $pdo->prepare(
            "INSERT INTO hrms_attendance_events (
                attendance_record_id, employee_id, attendance_date, event_type,
                event_at_utc, event_at_local, business_timezone,
                actor_admin_id, actor_username, source,
                latitude, longitude, gps_accuracy_meters, geofence_id, distance_meters,
                idempotency_key, audit_log_id, metadata_json, created_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            !empty($eventData['attendance_record_id']) ? (int)$eventData['attendance_record_id'] : null,
            (int)$eventData['employee_id'],
            (string)$eventData['attendance_date'],
            (string)$eventData['event_type'],
            $nowUtc,
            $nowLocal,
            $tz,
            $eventData['actor_admin_id'] ?? $actor['admin_id'],
            $eventData['actor_username'] ?? $actor['username'],
            (string)($eventData['source'] ?? 'system'),
            $eventData['latitude'] ?? null,
            $eventData['longitude'] ?? null,
            $eventData['gps_accuracy_meters'] ?? null,
            !empty($eventData['geofence_id']) ? (int)$eventData['geofence_id'] : null,
            $eventData['distance_meters'] ?? null,
            $idempKey,
            !empty($eventData['audit_log_id']) ? (int)$eventData['audit_log_id'] : null,
            $metaJson,
            gmdate('Y-m-d H:i:s'),
        ]);
        return (int)$pdo->lastInsertId();
    }
}

if (!function_exists('hrms_record_raw_punch')) {
    function hrms_record_raw_punch(PDO $pdo, array $punchData): int {
        $idempKey = isset($punchData['idempotency_key']) && trim((string)$punchData['idempotency_key']) !== ''
            ? substr(trim((string)$punchData['idempotency_key']), 0, 80)
            : null;
        $ip = $punchData['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? null);
        $ua = substr((string)($punchData['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255) ?: null;

        $pdo->prepare(
            "INSERT INTO hrms_attendance_punches (
                attendance_record_id, employee_id, attendance_date, punch_type, punch_source,
                punched_at, punched_at_utc, latitude, longitude, gps_accuracy_meters,
                matched_geofence_id, distance_meters, geofence_status,
                ip_address, user_agent, device_meta_json, is_accepted, rejection_reason, idempotency_key, created_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            !empty($punchData['attendance_record_id']) ? (int)$punchData['attendance_record_id'] : null,
            (int)$punchData['employee_id'],
            (string)$punchData['attendance_date'],
            (string)$punchData['punch_type'],
            (string)($punchData['punch_source'] ?? 'web_gps'),
            (string)$punchData['punched_at'],
            (string)($punchData['punched_at_utc'] ?? gmdate('Y-m-d H:i:s')),
            $punchData['latitude'] ?? null,
            $punchData['longitude'] ?? null,
            $punchData['gps_accuracy_meters'] ?? null,
            !empty($punchData['matched_geofence_id']) ? (int)$punchData['matched_geofence_id'] : null,
            $punchData['distance_meters'] ?? null,
            (string)($punchData['geofence_status'] ?? 'not_applicable'),
            $ip,
            $ua,
            $punchData['device_meta_json'] ?? null,
            !empty($punchData['is_accepted']) ? 1 : 0,
            $punchData['rejection_reason'] ?? null,
            $idempKey,
            gmdate('Y-m-d H:i:s'),
        ]);
        return (int)$pdo->lastInsertId();
    }
}

if (!function_exists('hrms_notify_repeated_gps_failures_if_needed')) {
    function hrms_notify_repeated_gps_failures_if_needed(PDO $pdo, array $profile, string $attendance_date, DateTimeImmutable $nowUtc): void {
        $empId = (int)$profile['employee_id'];
        $sinceUtc = gmdate('Y-m-d H:i:s', $nowUtc->getTimestamp() - 86400);
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM hrms_attendance_punches
             WHERE employee_id = ? AND is_accepted = 0 AND created_at >= ?
               AND geofence_status IN ('outside_blocked','not_applicable')"
        );
        $st->execute([$empId, $sinceUtc]);
        $fails = (int)$st->fetchColumn();
        if ($fails >= 3) {
            hrms_notify_authorized_admins(
                $pdo,
                ['can_manage_attendance', 'can_view_attendance'],
                'attendance',
                'repeated_gps_failure',
                'Repeated GPS / Geofence Verification Failures',
                ($profile['full_name'] ?? 'Staff') . ' (' . ($profile['emp_code'] ?? $empId) . ") has {$fails} failed GPS/geofence punch attempts in the last 24 hours on {$attendance_date}.",
                'employee',
                $empId,
                'hrms-attendance-register.php?attendance_date=' . rawurlencode($attendance_date),
                'gps_fail:' . $empId . ':' . $attendance_date
            );
        }
    }
}

if (!function_exists('hrms_process_check_in')) {
    function hrms_process_check_in(PDO $pdo, int $admin_id, array $payload = [], ?DateTimeImmutable $overrideNowUtc = null): array {
        if (!hrms_phase3_schema_ready($pdo)) {
            throw new RuntimeException('Attendance schema Migration #71 is not installed.', 503);
        }
        $nowUtc = hrms_now_utc($overrideNowUtc);
        $preTz = function_exists('hrms_resolve_admin_business_timezone') ? hrms_resolve_admin_business_timezone($pdo, $admin_id) : 'Asia/Kolkata';
        $localDateCheck = $nowUtc->setTimezone(hrms_safe_timezone($preTz))->format('Y-m-d');
        $profile = get_attendance_staff_profile($pdo, $admin_id, $localDateCheck);
        if (!$profile) {
            throw new RuntimeException('Your account is not active or not eligible for HRMS attendance.', 403);
        }
        $empId = (int)$profile['employee_id'];
        $policy = hrms_resolve_employee_policy($pdo, $empId, $profile);
        $bizTz = (string)($policy['business_timezone'] ?? $preTz);
        $actualLocalDate = $nowUtc->setTimezone(hrms_safe_timezone($bizTz))->format('Y-m-d');
        if ($actualLocalDate !== $localDateCheck) {
            $profile = get_attendance_staff_profile($pdo, $admin_id, $actualLocalDate);
            if (!$profile) {
                throw new RuntimeException('Staff attendance eligibility has expired or is inactive for today.', 403);
            }
        }

        // Run rate limit outside punch TX so rollback on invalid GPS/punch preserves abuse counters
        hrms_check_and_increment_rate_limit($pdo, 'adm:' . $admin_id, 'my-punch', 15, 60, $nowUtc);

        $idempKey = trim((string)($payload['idempotency_key'] ?? ''));
        $scopedKey = hrms_scoped_idempotency_key('CHECK_IN', $idempKey);
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Lock staff profile row FIRST inside TX before any SELECT opens a repeatable-read snapshot (prevents MariaDB 1020)
            $pLock = $pdo->prepare("SELECT id FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $pLock->execute([$empId]);

            // Idempotent replay check scoped strictly to CHECK_IN event type
            if ($scopedKey !== null) {
                $repSt = $pdo->prepare("SELECT * FROM hrms_attendance_events WHERE employee_id = ? AND event_type = 'CHECK_IN' AND (idempotency_key = ? OR idempotency_key = ?) LIMIT 1");
                $repSt->execute([$empId, $scopedKey, substr($idempKey, 0, 80)]);
                $repEv = $repSt->fetch(PDO::FETCH_ASSOC);
                if ($repEv) {
                    $recSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE id = ? LIMIT 1");
                    $recSt->execute([(int)$repEv['attendance_record_id']]);
                    $existingRec = hrms_sanitize_self_service_record($recSt->fetch(PDO::FETCH_ASSOC) ?: null);
                    if ($ownTx) {
                        $pdo->commit();
                    }
                    return [
                        'idempotent_replay' => true,
                        'record'            => $existingRec,
                        'event_id'          => (int)$repEv['id'],
                        'geofence_code'     => 'idempotent_replay',
                        'message'           => 'Check-in already recorded for this request.',
                    ];
                }
            }

            $ctx = hrms_resolve_attendance_context($pdo, $empId, $nowUtc, $bizTz);
            $attDate = $ctx['attendance_date'];
            $shift = $ctx['shift'];
            if (!$shift || empty($shift['id'])) {
                throw new RuntimeException('No active work shift found. Contact Attendance Administrator.', 422);
            }
            if (!get_attendance_staff_profile($pdo, $admin_id, $attDate)) {
                throw new RuntimeException('Staff attendance eligibility is not active for ' . $attDate . '.', 403);
            }
            $shiftId = (int)$shift['id'];

            // Lock existing record by (employee_id, attendance_date) or active un-auto-closed session
            $lockSql = "SELECT * FROM hrms_attendance_records
                        WHERE employee_id = ? AND (attendance_date = ? OR (check_in_at IS NOT NULL AND check_out_at IS NULL AND is_auto_checked_out = 0))
                        ORDER BY CASE WHEN attendance_date = ? THEN 0 ELSE 1 END, id DESC
                        LIMIT 1" . hrms_for_update_clause($pdo);
            $lockSt = $pdo->prepare($lockSql);
            $lockSt->execute([$empId, $attDate, $attDate]);
            $existing = $lockSt->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($existing) {
                if ((int)($existing['payroll_locked'] ?? 0) === 1 && (string)$existing['attendance_date'] === $attDate) {
                    throw new RuntimeException("Attendance for {$attDate} is payroll-locked and cannot be modified.", 409);
                }
                if ((string)($existing['attendance_status'] ?? '') === 'on_leave' && (string)$existing['attendance_date'] === $attDate) {
                    throw new RuntimeException("Cannot check in for {$attDate}: approved full-day leave is already recorded.", 409);
                }
                if (!empty($existing['check_in_at'])) {
                    if (!empty($existing['check_out_at'])) {
                        throw new RuntimeException("Attendance for {$attDate} is already completed (checked out). Submit a regularization request if a time correction is needed.", 409);
                    }
                    throw new RuntimeException("You are already checked in for {$existing['attendance_date']} at {$existing['check_in_at']}.", 409);
                }
            }
            $approvedLeaveToday = hrms_get_approved_leave_for_date($pdo, $empId, $attDate);
            if ($approvedLeaveToday !== null && !empty($approvedLeaveToday['is_full_day'])) {
                throw new RuntimeException("Cannot check in for {$attDate}: approved full-day leave ({$approvedLeaveToday['classification']}) is active.", 409);
            }

            // Server-side GPS + geofence + accuracy validation
            $geoRes = hrms_validate_gps_and_geofence($pdo, $empId, $profile, $policy, $attDate, $payload, $nowUtc);
            $nowUtcStr = $ctx['now_utc_str'];
            $nowLocalStr = $ctx['now_local_str'];

            if (!$geoRes['ok']) {
                hrms_record_raw_punch($pdo, [
                    'attendance_record_id' => $existing ? (int)$existing['id'] : null,
                    'employee_id'          => $empId,
                    'attendance_date'      => $attDate,
                    'punch_type'           => 'check_in',
                    'punch_source'         => 'web_gps',
                    'punched_at'           => $nowLocalStr,
                    'punched_at_utc'       => $nowUtcStr,
                    'latitude'             => $geoRes['latitude'],
                    'longitude'            => $geoRes['longitude'],
                    'gps_accuracy_meters'  => $geoRes['accuracy'],
                    'matched_geofence_id'  => $geoRes['geofence_id'],
                    'distance_meters'      => $geoRes['distance_meters'],
                    'geofence_status'      => $geoRes['geofence_status'],
                    'is_accepted'          => 0,
                    'rejection_reason'     => $geoRes['code'] . ': ' . $geoRes['message'],
                ]);
                hrms_notify_repeated_gps_failures_if_needed($pdo, $profile, $attDate, $nowUtc);
                if ($ownTx) {
                    $pdo->commit();
                }
                throw new InvalidArgumentException($geoRes['message'], 422);
            }

            $thr = hrms_effective_thresholds($policy, $shift);
            $holiday = hrms_is_holiday_for_employee($pdo, $profile, $attDate);
            $weeklyOff = hrms_is_weekly_off_for_employee($pdo, $profile, $attDate);
            if ($holiday !== null || $weeklyOff === 'full') {
                $lateMinutes = 0;
            } else {
                $lateMinutes = hrms_calculate_late_minutes(
                    $nowLocalStr,
                    (string)$shift['scheduled_start_at'],
                    $thr['late_grace_minutes'],
                    (string)($shift['shift_type'] ?? 'fixed'),
                    $bizTz
                );
            }
            $isLate = $lateMinutes > 0 ? 1 : 0;
            $attMode = (string)($profile['attendance_mode'] ?? 'geofence_gps');
            $source = ($attMode === 'web_only' || $attMode === 'office_exempt') ? 'web' : 'mobile_gps';
            $flagsJson = !empty($geoRes['anomaly_flags'])
                ? json_encode($geoRes['anomaly_flags'], JSON_UNESCAPED_UNICODE)
                : null;

            $checkInStatus = ($approvedLeaveToday !== null && empty($approvedLeaveToday['is_full_day'])) ? 'half_leave' : 'incomplete';

            if ($existing) {
                $recId = (int)$existing['id'];
                $pdo->prepare(
                    "UPDATE hrms_attendance_records SET
                        shift_id = ?,
                        shift_assignment_id = COALESCE(shift_assignment_id, ?),
                        business_timezone = ?,
                        scheduled_start_at = ?, scheduled_end_at = ?,
                        check_in_at = ?, check_in_at_utc = ?,
                        check_in_source = 'web_gps',
                        check_in_latitude = ?, check_in_longitude = ?, check_in_accuracy = ?, check_in_geofence_id = ?,
                        late_minutes = ?, is_late = ?,
                        attendance_status = ?,
                        geofence_in_status = ?,
                        anomaly_flags_json = ?,
                        updated_at = ?
                     WHERE id = ?"
                )->execute([
                    $shiftId,
                    $shift['shift_assignment_id'] ?? null,
                    $bizTz,
                    $shift['scheduled_start_at'],
                    $shift['scheduled_end_at'],
                    $nowLocalStr,
                    $nowUtcStr,
                    $geoRes['latitude'],
                    $geoRes['longitude'],
                    $geoRes['accuracy'],
                    $geoRes['geofence_id'],
                    $lateMinutes,
                    $isLate,
                    $checkInStatus,
                    $geoRes['record_geo_status'],
                    $flagsJson,
                    $nowLocalStr,
                    $recId,
                ]);
            } else {
                $pdo->prepare(
                    "INSERT INTO hrms_attendance_records (
                        employee_id, attendance_date, business_timezone, shift_id, shift_assignment_id,
                        scheduled_start_at, scheduled_end_at, check_in_at, check_in_at_utc,
                        check_in_source, check_in_latitude, check_in_longitude, check_in_accuracy, check_in_geofence_id,
                        worked_minutes, break_minutes, regular_minutes, approved_overtime_minutes,
                        late_minutes, early_exit_minutes, attendance_status,
                        is_late, is_early_exit, is_auto_checked_out, is_regularized,
                        geofence_in_status, geofence_out_status, anomaly_flags_json, created_at, updated_at
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'web_gps', ?, ?, ?, ?, 0, 0, 0, 0, ?, 0, ?, ?, 0, 0, 0, ?, 'not_applicable', ?, ?, ?)"
                )->execute([
                    $empId,
                    $attDate,
                    $bizTz,
                    $shiftId,
                    $shift['shift_assignment_id'] ?? null,
                    $shift['scheduled_start_at'],
                    $shift['scheduled_end_at'],
                    $nowLocalStr,
                    $nowUtcStr,
                    $geoRes['latitude'],
                    $geoRes['longitude'],
                    $geoRes['accuracy'],
                    $geoRes['geofence_id'],
                    $lateMinutes,
                    $checkInStatus,
                    $isLate,
                    $geoRes['record_geo_status'],
                    $flagsJson,
                    $nowLocalStr,
                    $nowLocalStr,
                ]);
                $recId = (int)$pdo->lastInsertId();
            }

            hrms_record_raw_punch($pdo, [
                'attendance_record_id' => $recId,
                'employee_id'          => $empId,
                'attendance_date'      => $attDate,
                'punch_type'           => 'check_in',
                'punch_source'         => 'web_gps',
                'punched_at'           => $nowLocalStr,
                'punched_at_utc'       => $nowUtcStr,
                'latitude'             => $geoRes['latitude'],
                'longitude'            => $geoRes['longitude'],
                'gps_accuracy_meters'  => $geoRes['accuracy'],
                'matched_geofence_id'  => $geoRes['geofence_id'],
                'distance_meters'      => $geoRes['distance_meters'],
                'geofence_status'      => $geoRes['geofence_status'],
                'is_accepted'          => 1,
                'idempotency_key'      => $scopedKey,
            ]);

            $auditId = function_exists('hrms_log_audit') ? hrms_log_audit($pdo, [
                'entity_type' => 'hrms_attendance_records',
                'entity_id'   => $recId,
                'employee_id' => $empId,
                'action_type' => 'attendance_check_in',
                'after'       => [
                    'attendance_date' => $attDate,
                    'check_in_at_utc' => $nowUtcStr,
                    'late_minutes'    => $lateMinutes,
                    'geofence_status' => $geoRes['record_geo_status'],
                ],
                'latitude'    => $geoRes['latitude'],
                'longitude'   => $geoRes['longitude'],
                'summary'     => ($profile['full_name'] ?? 'Staff') . " checked in for {$attDate}" . ($lateMinutes > 0 ? " ({$lateMinutes}m late)" : ''),
            ]) : null;

            $eventId = hrms_record_attendance_event($pdo, [
                'attendance_record_id' => $recId,
                'employee_id'          => $empId,
                'attendance_date'      => $attDate,
                'event_type'           => 'CHECK_IN',
                'event_at_utc'         => $nowUtcStr,
                'event_at_local'       => $nowLocalStr,
                'business_timezone'    => $bizTz,
                'actor_admin_id'       => $admin_id,
                'actor_username'       => (string)($_SESSION['admin_username'] ?? $profile['full_name'] ?? 'Staff'),
                'source'               => $source,
                'latitude'             => $geoRes['latitude'],
                'longitude'            => $geoRes['longitude'],
                'gps_accuracy_meters'  => $geoRes['accuracy'],
                'geofence_id'          => $geoRes['geofence_id'],
                'distance_meters'      => $geoRes['distance_meters'],
                'idempotency_key'      => $scopedKey,
                'audit_log_id'         => $auditId,
                'metadata'             => [
                    'late_minutes'    => $lateMinutes,
                    'geofence_code'   => $geoRes['code'],
                    'anomaly_flags'   => $geoRes['anomaly_flags'],
                ],
            ]);

            if (!empty($geoRes['anomaly_flags'])) {
                hrms_record_attendance_event($pdo, [
                    'attendance_record_id' => $recId,
                    'employee_id'          => $empId,
                    'attendance_date'      => $attDate,
                    'event_type'           => 'ANOMALY_FLAGGED',
                    'event_at_utc'         => $nowUtcStr,
                    'event_at_local'       => $nowLocalStr,
                    'business_timezone'    => $bizTz,
                    'source'               => 'system',
                    'metadata'             => ['flags' => $geoRes['anomaly_flags'], 'phase' => 'check_in'],
                ]);
                hrms_notify_authorized_admins(
                    $pdo,
                    ['can_manage_attendance', 'can_view_attendance'],
                    'attendance',
                    'attendance_anomaly',
                    'Attendance Anomaly Flagged',
                    ($profile['full_name'] ?? 'Staff') . " triggered attendance anomaly (" . implode(', ', $geoRes['anomaly_flags']) . ") on check-in for {$attDate}.",
                    'hrms_attendance_records',
                    $recId,
                    'hrms-attendance-register.php?attendance_date=' . rawurlencode($attDate),
                    'anom_in:' . $recId . ':' . implode('_', $geoRes['anomaly_flags'])
                );
            }

            // Staff check-in confirmation notification (zero raw GPS coordinates)
            hrms_notify_staff(
                $pdo,
                $empId,
                'attendance',
                'check_in_confirmed',
                'Check-In Recorded (' . $attDate . ')',
                'Checked in at ' . substr($nowLocalStr, 11, 5) . ($lateMinutes > 0 ? " (Late by {$lateMinutes} min)." : ' (On time).'),
                'hrms_attendance_records',
                $recId,
                'my-attendance.php',
                'checkin:' . $recId
            );

            $recSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE id = ? LIMIT 1");
            $recSt->execute([$recId]);
            $savedRec = $recSt->fetch(PDO::FETCH_ASSOC);

            if ($ownTx) {
                $pdo->commit();
            }

            return [
                'idempotent_replay' => false,
                'record'            => hrms_sanitize_self_service_record($savedRec),
                'event_id'          => $eventId,
                'geofence_code'     => $geoRes['code'],
                'late_minutes'      => $lateMinutes,
                'message'           => 'Checked in successfully at ' . substr($nowLocalStr, 11, 5)
                    . ($lateMinutes > 0 ? " (Late by {$lateMinutes} min)" : ''),
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_resolve_punch_closure_profile')) {
    /**
     * Resolve staff profile for post-checkin operations (check-out, break start/end),
     * falling back one calendar day for overnight shifts whose attendance_date was yesterday.
     */
    function hrms_resolve_punch_closure_profile(PDO $pdo, int $admin_id, DateTimeImmutable $nowUtc, string $preTz): ?array {
        $tzObj = hrms_safe_timezone($preTz);
        $localDt = $nowUtc->setTimezone($tzObj);
        $profile = get_attendance_staff_profile($pdo, $admin_id, $localDt->format('Y-m-d'));
        if ($profile) {
            return $profile;
        }
        return get_attendance_staff_profile($pdo, $admin_id, $localDt->modify('-1 day')->format('Y-m-d'));
    }
}

if (!function_exists('hrms_process_check_out')) {
    function hrms_process_check_out(PDO $pdo, int $admin_id, array $payload = [], ?DateTimeImmutable $overrideNowUtc = null): array {
        if (!hrms_phase3_schema_ready($pdo)) {
            throw new RuntimeException('Attendance schema Migration #71 is not installed.', 503);
        }
        $nowUtc = hrms_now_utc($overrideNowUtc);
        $preTz = function_exists('hrms_resolve_admin_business_timezone') ? hrms_resolve_admin_business_timezone($pdo, $admin_id) : 'Asia/Kolkata';
        $profile = hrms_resolve_punch_closure_profile($pdo, $admin_id, $nowUtc, $preTz);
        if (!$profile) {
            throw new RuntimeException('Your account is not active or not eligible for HRMS attendance.', 403);
        }
        $empId = (int)$profile['employee_id'];
        $policy = hrms_resolve_employee_policy($pdo, $empId, $profile);
        $bizTz = (string)($policy['business_timezone'] ?? $preTz);

        // Run rate limit outside punch TX so rollback on invalid GPS/punch preserves counters
        hrms_check_and_increment_rate_limit($pdo, 'adm:' . $admin_id, 'my-punch', 15, 60, $nowUtc);

        $idempKey = trim((string)($payload['idempotency_key'] ?? ''));
        $scopedKey = hrms_scoped_idempotency_key('CHECK_OUT', $idempKey);
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $pLock = $pdo->prepare("SELECT id FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $pLock->execute([$empId]);

            if ($scopedKey !== null) {
                $repSt = $pdo->prepare("SELECT * FROM hrms_attendance_events WHERE employee_id = ? AND event_type = 'CHECK_OUT' AND (idempotency_key = ? OR idempotency_key = ?) LIMIT 1");
                $repSt->execute([$empId, $scopedKey, substr($idempKey, 0, 80)]);
                $repEv = $repSt->fetch(PDO::FETCH_ASSOC);
                if ($repEv) {
                    $recSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE id = ? LIMIT 1");
                    $recSt->execute([(int)$repEv['attendance_record_id']]);
                    if ($ownTx) {
                        $pdo->commit();
                    }
                    return [
                        'idempotent_replay' => true,
                        'record'            => hrms_sanitize_self_service_record($recSt->fetch(PDO::FETCH_ASSOC) ?: null),
                        'event_id'          => (int)$repEv['id'],
                        'geofence_code'     => 'idempotent_replay',
                        'message'           => 'Check-out already recorded for this request.',
                    ];
                }
            }

            $ctx = hrms_resolve_attendance_context($pdo, $empId, $nowUtc, $bizTz);
            $attDate = $ctx['attendance_date'];
            $shift = $ctx['shift'];
            if (!get_attendance_staff_profile($pdo, $admin_id, $attDate)) {
                throw new RuntimeException('Staff attendance eligibility is not active for ' . $attDate . '.', 403);
            }

            // Lock open check-in record (never permit checkout without active check-in or on auto-closed row)
            $openLock = $pdo->prepare(
                "SELECT * FROM hrms_attendance_records WHERE employee_id = ? AND attendance_date = ? AND check_in_at IS NOT NULL ORDER BY id DESC LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $openLock->execute([$empId, $attDate]);
            $record = $openLock->fetch(PDO::FETCH_ASSOC) ?: null;

            if (!$record || empty($record['check_in_at'])) {
                throw new RuntimeException('No active check-in found. Please check in before checking out.', 409);
            }
            if ((int)($record['payroll_locked'] ?? 0) === 1) {
                throw new RuntimeException("Attendance for {$attDate} is payroll-locked and cannot be modified.", 409);
            }
            if (!empty($record['check_out_at'])) {
                throw new RuntimeException("You have already checked out for {$attDate} at {$record['check_out_at']}.", 409);
            }
            if ((int)($record['is_auto_checked_out'] ?? 0) === 1) {
                throw new RuntimeException("Attendance for {$attDate} was already closed by auto-checkout. Submit a regularization request if needed.", 409);
            }

            $recId = (int)$record['id'];
            $recTz = (string)($record['business_timezone'] ?? $bizTz);
            $nowUtcStr = $nowUtc->format('Y-m-d H:i:s');
            $nowLocalStr = $nowUtc->setTimezone(hrms_safe_timezone($recTz))->format('Y-m-d H:i:s');

            $checkInUtcStr = !empty($record['check_in_at_utc'])
                ? (string)$record['check_in_at_utc']
                : hrms_local_to_utc_str((string)$record['check_in_at'], $recTz);
            if ($nowUtcStr < $checkInUtcStr) {
                throw new InvalidArgumentException('Check-out time cannot be earlier than check-in time.', 422);
            }

            // Validate GPS / Geofence for Check-out
            $geoRes = hrms_validate_gps_and_geofence($pdo, $empId, $profile, $policy, $attDate, $payload, $nowUtc);
            if (!$geoRes['ok']) {
                hrms_record_raw_punch($pdo, [
                    'attendance_record_id' => $recId,
                    'employee_id'          => $empId,
                    'attendance_date'      => $attDate,
                    'punch_type'           => 'check_out',
                    'punch_source'         => 'web_gps',
                    'punched_at'           => $nowLocalStr,
                    'punched_at_utc'       => $nowUtcStr,
                    'latitude'             => $geoRes['latitude'],
                    'longitude'            => $geoRes['longitude'],
                    'gps_accuracy_meters'  => $geoRes['accuracy'],
                    'matched_geofence_id'  => $geoRes['geofence_id'],
                    'distance_meters'      => $geoRes['distance_meters'],
                    'geofence_status'      => $geoRes['geofence_status'],
                    'is_accepted'          => 0,
                    'rejection_reason'     => $geoRes['code'] . ': ' . $geoRes['message'],
                ]);
                hrms_notify_repeated_gps_failures_if_needed($pdo, $profile, $attDate, $nowUtc);
                if ($ownTx) {
                    $pdo->commit();
                }
                throw new InvalidArgumentException($geoRes['message'], 422);
            }

            $attMode = (string)($profile['attendance_mode'] ?? 'geofence_gps');
            $source = ($attMode === 'web_only' || $attMode === 'office_exempt') ? 'web' : 'mobile_gps';

            // Auto-close any open break cleanly at check-out and append BREAK_END event
            $openBrkSt = $pdo->prepare("SELECT * FROM hrms_attendance_breaks WHERE attendance_record_id = ? AND break_ended_utc IS NULL" . hrms_for_update_clause($pdo));
            $openBrkSt->execute([$recId]);
            foreach ($openBrkSt->fetchAll(PDO::FETCH_ASSOC) as $ob) {
                $bStartTs = strtotime((string)$ob['break_started_utc'] . ' UTC');
                $bEndTs = strtotime($nowUtcStr . ' UTC');
                $dur = ($bStartTs !== false && $bEndTs !== false && $bEndTs > $bStartTs)
                    ? (int)floor(($bEndTs - $bStartTs) / 60)
                    : 0;
                $pdo->prepare("UPDATE hrms_attendance_breaks SET break_ended_at = ?, break_ended_utc = ?, duration_minutes = ?, updated_at = ? WHERE id = ?")
                    ->execute([$nowLocalStr, $nowUtcStr, $dur, $nowLocalStr, (int)$ob['id']]);
                hrms_record_attendance_event($pdo, [
                    'attendance_record_id' => $recId,
                    'employee_id'          => $empId,
                    'attendance_date'      => $attDate,
                    'event_type'           => 'BREAK_END',
                    'event_at_utc'         => $nowUtcStr,
                    'event_at_local'       => $nowLocalStr,
                    'business_timezone'    => $recTz,
                    'actor_admin_id'       => $admin_id,
                    'actor_username'       => (string)($_SESSION['admin_username'] ?? $profile['full_name'] ?? 'Staff'),
                    'source'               => $source,
                    'metadata'             => ['break_id' => (int)$ob['id'], 'duration_minutes' => $dur, 'auto_closed_by' => 'check_out'],
                ]);
            }

            $thr = hrms_effective_thresholds($policy, $shift);
            $breakMinutes = hrms_calculate_break_minutes($pdo, $recId);
            $workedMinutes = hrms_calculate_worked_minutes($checkInUtcStr, $nowUtcStr, $breakMinutes, $thr['paid_breaks'], $thr['max_break_minutes']);
            $holiday = hrms_is_holiday_for_employee($pdo, $profile, $attDate);
            $weeklyOff = hrms_is_weekly_off_for_employee($pdo, $profile, $attDate);
            if ($holiday !== null) {
                $earlyExitMinutes = 0;
                $status = 'holiday';
            } elseif ($weeklyOff === 'full') {
                $earlyExitMinutes = 0;
                $status = 'weekly_off';
            } else {
                $earlyExitMinutes = hrms_calculate_early_exit_minutes(
                    $nowLocalStr,
                    (string)$record['scheduled_end_at'],
                    $thr['early_exit_grace_minutes'],
                    (string)($shift['shift_type'] ?? 'fixed'),
                    $recTz
                );
                $status = hrms_determine_attendance_status($checkInUtcStr, $nowUtcStr, $workedMinutes, $earlyExitMinutes, $policy, $shift);
            }
            $approvedLeaveOut = hrms_get_approved_leave_for_date($pdo, $empId, $attDate);
            if ($approvedLeaveOut !== null) {
                $status = !empty($approvedLeaveOut['is_full_day']) ? 'on_leave' : 'half_leave';
            }
            $isEarlyExit = $earlyExitMinutes > 0 ? 1 : 0;

            $existingFlags = !empty($record['anomaly_flags_json']) ? json_decode((string)$record['anomaly_flags_json'], true) : [];
            if (!is_array($existingFlags)) {
                $existingFlags = [];
            }
            $mergedFlags = array_values(array_unique(array_merge($existingFlags, $geoRes['anomaly_flags'])));
            $flagsJson = !empty($mergedFlags) ? json_encode($mergedFlags, JSON_UNESCAPED_UNICODE) : null;

            $pdo->prepare(
                "UPDATE hrms_attendance_records SET
                    check_out_at = ?, check_out_at_utc = ?,
                    check_out_source = 'web_gps',
                    check_out_latitude = ?, check_out_longitude = ?, check_out_accuracy = ?, check_out_geofence_id = ?,
                    worked_minutes = ?, break_minutes = ?, regular_minutes = ?,
                    early_exit_minutes = ?, is_early_exit = ?,
                    is_auto_checked_out = 0,
                    attendance_status = ?,
                    geofence_out_status = ?,
                    anomaly_flags_json = ?,
                    updated_at = ?
                 WHERE id = ?"
            )->execute([
                $nowLocalStr,
                $nowUtcStr,
                $geoRes['latitude'],
                $geoRes['longitude'],
                $geoRes['accuracy'],
                $geoRes['geofence_id'],
                $workedMinutes,
                $breakMinutes,
                $workedMinutes,
                $earlyExitMinutes,
                $isEarlyExit,
                $status,
                $geoRes['record_geo_status'],
                $flagsJson,
                $nowLocalStr,
                $recId,
            ]);

            hrms_record_raw_punch($pdo, [
                'attendance_record_id' => $recId,
                'employee_id'          => $empId,
                'attendance_date'      => $attDate,
                'punch_type'           => 'check_out',
                'punch_source'         => 'web_gps',
                'punched_at'           => $nowLocalStr,
                'punched_at_utc'       => $nowUtcStr,
                'latitude'             => $geoRes['latitude'],
                'longitude'            => $geoRes['longitude'],
                'gps_accuracy_meters'  => $geoRes['accuracy'],
                'matched_geofence_id'  => $geoRes['geofence_id'],
                'distance_meters'      => $geoRes['distance_meters'],
                'geofence_status'      => $geoRes['geofence_status'],
                'is_accepted'          => 1,
                'idempotency_key'      => $scopedKey,
            ]);

            $auditId = function_exists('hrms_log_audit') ? hrms_log_audit($pdo, [
                'entity_type' => 'hrms_attendance_records',
                'entity_id'   => $recId,
                'employee_id' => $empId,
                'action_type' => 'attendance_check_out',
                'before'      => ['attendance_status' => $record['attendance_status'], 'check_out_at' => $record['check_out_at']],
                'after'       => [
                    'attendance_date'    => $attDate,
                    'check_out_at_utc'   => $nowUtcStr,
                    'worked_minutes'     => $workedMinutes,
                    'break_minutes'      => $breakMinutes,
                    'early_exit_minutes' => $earlyExitMinutes,
                    'attendance_status'  => $status,
                ],
                'latitude'    => $geoRes['latitude'],
                'longitude'   => $geoRes['longitude'],
                'summary'     => ($profile['full_name'] ?? 'Staff') . " checked out for {$attDate} ({$workedMinutes}m worked, status: {$status})",
            ]) : null;

            $eventId = hrms_record_attendance_event($pdo, [
                'attendance_record_id' => $recId,
                'employee_id'          => $empId,
                'attendance_date'      => $attDate,
                'event_type'           => 'CHECK_OUT',
                'event_at_utc'         => $nowUtcStr,
                'event_at_local'       => $nowLocalStr,
                'business_timezone'    => (string)($record['business_timezone'] ?? $bizTz),
                'actor_admin_id'       => $admin_id,
                'actor_username'       => (string)($_SESSION['admin_username'] ?? $profile['full_name'] ?? 'Staff'),
                'source'               => $source,
                'latitude'             => $geoRes['latitude'],
                'longitude'            => $geoRes['longitude'],
                'gps_accuracy_meters'  => $geoRes['accuracy'],
                'geofence_id'          => $geoRes['geofence_id'],
                'distance_meters'      => $geoRes['distance_meters'],
                'idempotency_key'      => $scopedKey,
                'audit_log_id'         => $auditId,
                'metadata'             => [
                    'worked_minutes'     => $workedMinutes,
                    'break_minutes'      => $breakMinutes,
                    'early_exit_minutes' => $earlyExitMinutes,
                    'attendance_status'  => $status,
                    'geofence_code'      => $geoRes['code'],
                ],
            ]);

            if (!empty($geoRes['anomaly_flags'])) {
                hrms_record_attendance_event($pdo, [
                    'attendance_record_id' => $recId,
                    'employee_id'          => $empId,
                    'attendance_date'      => $attDate,
                    'event_type'           => 'ANOMALY_FLAGGED',
                    'event_at_utc'         => $nowUtcStr,
                    'event_at_local'       => $nowLocalStr,
                    'business_timezone'    => $recTz,
                    'source'               => 'system',
                    'metadata'             => ['flags' => $geoRes['anomaly_flags'], 'phase' => 'check_out'],
                ]);
                hrms_notify_authorized_admins(
                    $pdo,
                    ['can_manage_attendance', 'can_view_attendance'],
                    'attendance',
                    'attendance_anomaly',
                    'Attendance Anomaly Flagged',
                    ($profile['full_name'] ?? 'Staff') . " triggered attendance anomaly (" . implode(', ', $geoRes['anomaly_flags']) . ") on check-out for {$attDate}.",
                    'hrms_attendance_records',
                    $recId,
                    'hrms-attendance-register.php?attendance_date=' . rawurlencode($attDate),
                    'anom_out:' . $recId
                );
            }

            hrms_notify_staff(
                $pdo,
                $empId,
                'attendance',
                'check_out_confirmed',
                'Check-Out Recorded (' . $attDate . ')',
                'Checked out at ' . substr($nowLocalStr, 11, 5) . '. Worked: ' . floor($workedMinutes / 60) . 'h ' . ($workedMinutes % 60) . 'm (' . str_replace('_', ' ', $status) . ').',
                'hrms_attendance_records',
                $recId,
                'my-attendance.php',
                'checkout:' . $recId
            );

            $recSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE id = ? LIMIT 1");
            $recSt->execute([$recId]);
            $savedRec = $recSt->fetch(PDO::FETCH_ASSOC);

            if ($ownTx) {
                $pdo->commit();
            }

            return [
                'idempotent_replay'  => false,
                'record'             => hrms_sanitize_self_service_record($savedRec),
                'event_id'           => $eventId,
                'geofence_code'      => $geoRes['code'],
                'worked_minutes'     => $workedMinutes,
                'break_minutes'      => $breakMinutes,
                'early_exit_minutes' => $earlyExitMinutes,
                'attendance_status'  => $status,
                'message'            => 'Checked out successfully at ' . substr($nowLocalStr, 11, 5) . " (Worked {$workedMinutes}m).",
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_process_break_start')) {
    function hrms_process_break_start(PDO $pdo, int $admin_id, array $payload = [], ?DateTimeImmutable $overrideNowUtc = null): array {
        if (!hrms_phase3_schema_ready($pdo)) {
            throw new RuntimeException('Attendance schema Migration #71 is not installed.', 503);
        }
        $nowUtc = hrms_now_utc($overrideNowUtc);
        $preTz = function_exists('hrms_resolve_admin_business_timezone') ? hrms_resolve_admin_business_timezone($pdo, $admin_id) : 'Asia/Kolkata';
        $profile = hrms_resolve_punch_closure_profile($pdo, $admin_id, $nowUtc, $preTz);
        if (!$profile) {
            throw new RuntimeException('Staff account not eligible for attendance.', 403);
        }
        $empId = (int)$profile['employee_id'];
        $policy = hrms_resolve_employee_policy($pdo, $empId, $profile);
        if (empty($policy['break_tracking_enabled'])) {
            throw new RuntimeException('Break tracking is not enabled in your attendance policy.', 403);
        }

        hrms_check_and_increment_rate_limit($pdo, 'adm:' . $admin_id, 'my-punch', 15, 60, $nowUtc);

        $breakType = isset($payload['break_type']) && is_scalar($payload['break_type']) ? trim((string)$payload['break_type']) : 'short';
        if (!in_array($breakType, ['lunch', 'tea', 'short', 'official', 'other'], true)) {
            $breakType = 'short';
        }
        $rawRem = $payload['remarks'] ?? '';
        if (!is_scalar($rawRem)) {
            throw new InvalidArgumentException('Invalid non-scalar remarks.', 422);
        }
        $remarks = substr(trim((string)$rawRem), 0, 255) ?: null;
        $bizTz = (string)($policy['business_timezone'] ?? 'Asia/Kolkata');
        $rawIdemp = $payload['idempotency_key'] ?? '';
        if (!is_scalar($rawIdemp)) {
            throw new InvalidArgumentException('Invalid non-scalar idempotency_key.', 422);
        }
        $idempKey = trim((string)$rawIdemp);
        $scopedKey = hrms_scoped_idempotency_key('BREAK_START', $idempKey);

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $pLock = $pdo->prepare("SELECT id FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $pLock->execute([$empId]);

            if ($scopedKey !== null) {
                $repSt = $pdo->prepare("SELECT * FROM hrms_attendance_events WHERE employee_id = ? AND event_type = 'BREAK_START' AND (idempotency_key = ? OR idempotency_key = ?) LIMIT 1");
                $repSt->execute([$empId, $scopedKey, substr($idempKey, 0, 80)]);
                $repEv = $repSt->fetch(PDO::FETCH_ASSOC);
                if ($repEv) {
                    $meta = !empty($repEv['metadata_json']) ? json_decode((string)$repEv['metadata_json'], true) : [];
                    if ($ownTx) {
                        $pdo->commit();
                    }
                    return [
                        'idempotent_replay' => true,
                        'break_id'          => (int)($meta['break_id'] ?? 0),
                        'break_type'        => (string)($meta['break_type'] ?? $breakType),
                        'break_started_at'  => $repEv['event_at_local'],
                        'break_started_utc' => $repEv['event_at_utc'],
                        'message'           => 'Break start already recorded for this request.',
                    ];
                }
            }

            $openRecSt = $pdo->prepare(
                "SELECT * FROM hrms_attendance_records WHERE employee_id = ? AND check_in_at IS NOT NULL AND check_out_at IS NULL AND is_auto_checked_out = 0 ORDER BY id DESC LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $openRecSt->execute([$empId]);
            $rec = $openRecSt->fetch(PDO::FETCH_ASSOC);
            if ($rec && !hrms_is_open_record_within_active_window($rec, $nowUtc, $bizTz)) {
                $rec = null;
            }
            if (!$rec) {
                throw new RuntimeException('A break cannot start before checking in or after checking out.', 409);
            }
            if (!get_attendance_staff_profile($pdo, $admin_id, (string)$rec['attendance_date'])) {
                throw new RuntimeException('Staff attendance eligibility is not active for ' . $rec['attendance_date'] . '.', 403);
            }
            if ((int)($rec['payroll_locked'] ?? 0) === 1) {
                throw new RuntimeException('Attendance record is payroll-locked and cannot be modified.', 409);
            }
            $recId = (int)$rec['id'];

            $openBrkSt = $pdo->prepare("SELECT id FROM hrms_attendance_breaks WHERE attendance_record_id = ? AND break_ended_utc IS NULL LIMIT 1" . hrms_for_update_clause($pdo));
            $openBrkSt->execute([$recId]);
            if ($openBrkSt->fetchColumn()) {
                throw new RuntimeException('You already have an active break in progress. End the current break first.', 409);
            }

            $nowUtcStr = $nowUtc->format('Y-m-d H:i:s');
            $recTz = (string)($rec['business_timezone'] ?? $bizTz);
            $nowLocalStr = $nowUtc->setTimezone(hrms_safe_timezone($recTz))->format('Y-m-d H:i:s');

            $pdo->prepare(
                "INSERT INTO hrms_attendance_breaks (
                    attendance_record_id, employee_id, break_type,
                    break_started_at, break_started_utc, source, remarks, created_at
                 ) VALUES (?, ?, ?, ?, ?, 'self_service', ?, ?)"
            )->execute([$recId, $empId, $breakType, $nowLocalStr, $nowUtcStr, $remarks, $nowLocalStr]);
            $brkId = (int)$pdo->lastInsertId();

            hrms_record_attendance_event($pdo, [
                'attendance_record_id' => $recId,
                'employee_id'          => $empId,
                'attendance_date'      => (string)$rec['attendance_date'],
                'event_type'           => 'BREAK_START',
                'event_at_utc'         => $nowUtcStr,
                'event_at_local'       => $nowLocalStr,
                'business_timezone'    => $recTz,
                'actor_admin_id'       => $admin_id,
                'actor_username'       => (string)($_SESSION['admin_username'] ?? $profile['full_name'] ?? 'Staff'),
                'source'               => 'web',
                'idempotency_key'      => $scopedKey,
                'metadata'             => ['break_id' => $brkId, 'break_type' => $breakType],
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
            return [
                'idempotent_replay' => false,
                'break_id'          => $brkId,
                'break_type'        => $breakType,
                'break_started_at'  => $nowLocalStr,
                'break_started_utc' => $nowUtcStr,
                'message'           => 'Break started at ' . substr($nowLocalStr, 11, 5) . '.',
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_process_break_end')) {
    function hrms_process_break_end(PDO $pdo, int $admin_id, array $payload = [], ?DateTimeImmutable $overrideNowUtc = null): array {
        if (!hrms_phase3_schema_ready($pdo)) {
            throw new RuntimeException('Attendance schema Migration #71 is not installed.', 503);
        }
        $nowUtc = hrms_now_utc($overrideNowUtc);
        $preTz = function_exists('hrms_resolve_admin_business_timezone') ? hrms_resolve_admin_business_timezone($pdo, $admin_id) : 'Asia/Kolkata';
        $profile = hrms_resolve_punch_closure_profile($pdo, $admin_id, $nowUtc, $preTz);
        if (!$profile) {
            throw new RuntimeException('Staff account not eligible for attendance.', 403);
        }
        $empId = (int)$profile['employee_id'];
        $policy = hrms_resolve_employee_policy($pdo, $empId, $profile);
        if (empty($policy['break_tracking_enabled'])) {
            throw new RuntimeException('Break tracking is not enabled in your attendance policy.', 403);
        }

        hrms_check_and_increment_rate_limit($pdo, 'adm:' . $admin_id, 'my-punch', 15, 60, $nowUtc);
        $rawIdempEnd = $payload['idempotency_key'] ?? '';
        if (!is_scalar($rawIdempEnd)) {
            throw new InvalidArgumentException('Invalid non-scalar idempotency_key.', 422);
        }
        $idempKey = trim((string)$rawIdempEnd);
        $scopedKey = hrms_scoped_idempotency_key('BREAK_END', $idempKey);

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $pLock = $pdo->prepare("SELECT id FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $pLock->execute([$empId]);

            if ($scopedKey !== null) {
                $repSt = $pdo->prepare("SELECT * FROM hrms_attendance_events WHERE employee_id = ? AND event_type = 'BREAK_END' AND (idempotency_key = ? OR idempotency_key = ?) LIMIT 1");
                $repSt->execute([$empId, $scopedKey, substr($idempKey, 0, 80)]);
                $repEv = $repSt->fetch(PDO::FETCH_ASSOC);
                if ($repEv) {
                    $meta = !empty($repEv['metadata_json']) ? json_decode((string)$repEv['metadata_json'], true) : [];
                    if ($ownTx) {
                        $pdo->commit();
                    }
                    return [
                        'idempotent_replay'   => true,
                        'break_id'            => (int)($meta['break_id'] ?? 0),
                        'duration_minutes'    => (int)($meta['duration_minutes'] ?? 0),
                        'total_break_minutes' => (int)($meta['total_break_minutes'] ?? 0),
                        'break_ended_at'      => $repEv['event_at_local'],
                        'message'             => 'Break end already recorded for this request.',
                    ];
                }
            }

            $openRecSt = $pdo->prepare(
                "SELECT * FROM hrms_attendance_records WHERE employee_id = ? AND check_in_at IS NOT NULL AND check_out_at IS NULL AND is_auto_checked_out = 0 ORDER BY id DESC LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $openRecSt->execute([$empId]);
            $rec = $openRecSt->fetch(PDO::FETCH_ASSOC);
            if ($rec && !hrms_is_open_record_within_active_window($rec, $nowUtc, (string)($policy['business_timezone'] ?? 'Asia/Kolkata'))) {
                $rec = null;
            }
            if (!$rec) {
                throw new RuntimeException('No active checked-in attendance session found.', 409);
            }
            if (!get_attendance_staff_profile($pdo, $admin_id, (string)$rec['attendance_date'])) {
                throw new RuntimeException('Staff attendance eligibility is not active for ' . $rec['attendance_date'] . '.', 403);
            }
            if ((int)($rec['payroll_locked'] ?? 0) === 1) {
                throw new RuntimeException('Attendance record is payroll-locked and cannot be modified.', 409);
            }
            $recId = (int)$rec['id'];

            $openBrkSt = $pdo->prepare(
                "SELECT * FROM hrms_attendance_breaks WHERE attendance_record_id = ? AND break_ended_utc IS NULL ORDER BY id DESC LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $openBrkSt->execute([$recId]);
            $brk = $openBrkSt->fetch(PDO::FETCH_ASSOC);
            if (!$brk) {
                throw new RuntimeException('No active break in progress to end.', 409);
            }

            $nowUtcStr = $nowUtc->format('Y-m-d H:i:s');
            $recTz = (string)($rec['business_timezone'] ?? ($policy['business_timezone'] ?? 'Asia/Kolkata'));
            $nowLocalStr = $nowUtc->setTimezone(hrms_safe_timezone($recTz))->format('Y-m-d H:i:s');

            $startTs = strtotime((string)$brk['break_started_utc'] . ' UTC');
            $endTs = strtotime($nowUtcStr . ' UTC');
            if ($startTs === false || $endTs === false || $endTs < $startTs) {
                throw new InvalidArgumentException('Break end time cannot precede break start time.', 422);
            }
            $durMins = (int)floor(($endTs - $startTs) / 60);

            $pdo->prepare(
                "UPDATE hrms_attendance_breaks SET break_ended_at = ?, break_ended_utc = ?, duration_minutes = ?, updated_at = ? WHERE id = ?"
            )->execute([$nowLocalStr, $nowUtcStr, $durMins, $nowLocalStr, (int)$brk['id']]);

            $totalBrk = hrms_calculate_break_minutes($pdo, $recId);
            $pdo->prepare("UPDATE hrms_attendance_records SET break_minutes = ?, updated_at = ? WHERE id = ?")
                ->execute([$totalBrk, $nowLocalStr, $recId]);

            hrms_record_attendance_event($pdo, [
                'attendance_record_id' => $recId,
                'employee_id'          => $empId,
                'attendance_date'      => (string)$rec['attendance_date'],
                'event_type'           => 'BREAK_END',
                'event_at_utc'         => $nowUtcStr,
                'event_at_local'       => $nowLocalStr,
                'business_timezone'    => $recTz,
                'actor_admin_id'       => $admin_id,
                'actor_username'       => (string)($_SESSION['admin_username'] ?? $profile['full_name'] ?? 'Staff'),
                'source'               => 'web',
                'idempotency_key'      => $scopedKey,
                'metadata'             => ['break_id' => (int)$brk['id'], 'duration_minutes' => $durMins, 'total_break_minutes' => $totalBrk],
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
            return [
                'idempotent_replay'   => false,
                'break_id'            => (int)$brk['id'],
                'duration_minutes'    => $durMins,
                'total_break_minutes' => $totalBrk,
                'break_ended_at'      => $nowLocalStr,
                'message'             => "Break ended ({$durMins}m; total breaks today: {$totalBrk}m).",
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_get_staff_attendance_status')) {
    /**
     * Sanitized self-service dashboard payload (NEVER exposes office geofence coordinates to regular staff).
     */
    function hrms_get_staff_attendance_status(PDO $pdo, int $admin_id, ?DateTimeImmutable $overrideNowUtc = null): array {
        $nowUtc = hrms_now_utc($overrideNowUtc);
        $preTz = function_exists('hrms_resolve_admin_business_timezone') ? hrms_resolve_admin_business_timezone($pdo, $admin_id) : 'Asia/Kolkata';
        $profile = function_exists('hrms_get_overnight_closure_profile')
            ? hrms_get_overnight_closure_profile($pdo, $admin_id, $nowUtc)
            : get_attendance_staff_profile($pdo, $admin_id, $nowUtc->setTimezone(hrms_safe_timezone($preTz))->format('Y-m-d'));
        if (!$profile) {
            throw new RuntimeException('Not eligible for self-service attendance.', 403);
        }
        $empId = (int)$profile['employee_id'];
        $policy = hrms_resolve_employee_policy($pdo, $empId, $profile);
        $bizTz = (string)($policy['business_timezone'] ?? 'Asia/Kolkata');
        $ctx = hrms_resolve_attendance_context($pdo, $empId, $nowUtc, $bizTz);
        $attDate = $ctx['attendance_date'];
        $shift = $ctx['shift'];

        $recSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE employee_id = ? AND attendance_date = ? ORDER BY id DESC LIMIT 1");
        $recSt->execute([$empId, $attDate]);
        $record = $recSt->fetch(PDO::FETCH_ASSOC) ?: null;

        // Sanitize record for self-service so raw office reference coords stay private
        $safeRecord = null;
        $liveWorkedMinutes = 0;
        $openBreak = null;
        $breaks = [];
        if ($record) {
            $recId = (int)$record['id'];
            $recTz = (string)($record['business_timezone'] ?? $bizTz);
            if (!empty($policy['break_tracking_enabled']) && hrms_phase3_schema_ready($pdo)) {
                $bSt = $pdo->prepare("SELECT id, break_type, break_started_at, break_started_utc, break_ended_at, duration_minutes FROM hrms_attendance_breaks WHERE attendance_record_id = ? ORDER BY id ASC");
                $bSt->execute([$recId]);
                $breaks = $bSt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($breaks as $br) {
                    if (empty($br['break_ended_at'])) {
                        $openBreak = $br;
                    }
                }
            }
            if (!empty($record['check_out_at']) || (int)($record['is_auto_checked_out'] ?? 0) === 1) {
                $liveWorkedMinutes = (int)$record['worked_minutes'];
                $openBreak = null;
            } elseif (!empty($record['check_in_at'])) {
                $inUtc = !empty($record['check_in_at_utc'])
                    ? (string)$record['check_in_at_utc']
                    : hrms_local_to_utc_str((string)$record['check_in_at'], $recTz);
                $brkMins = (int)($record['break_minutes'] ?? 0);
                if ($openBreak && (!empty($openBreak['break_started_utc']) || !empty($openBreak['break_started_at']))) {
                    $bStartUtc = !empty($openBreak['break_started_utc'])
                        ? (string)$openBreak['break_started_utc']
                        : hrms_local_to_utc_str((string)$openBreak['break_started_at'], $recTz);
                    $bElapsed = max(0, (int)floor(($nowUtc->getTimestamp() - strtotime($bStartUtc . ' UTC')) / 60));
                    $brkMins += $bElapsed;
                }
                $liveWorkedMinutes = hrms_calculate_worked_minutes(
                    $inUtc,
                    $nowUtc->format('Y-m-d H:i:s'),
                    $brkMins,
                    !empty($policy['paid_breaks']),
                    (int)($policy['max_break_minutes'] ?? 0)
                );
            }

            $safeRecord = [
                'id'                  => $recId,
                'attendance_date'     => $record['attendance_date'],
                'scheduled_start_at'  => $record['scheduled_start_at'],
                'scheduled_end_at'    => $record['scheduled_end_at'],
                'check_in_at'         => $record['check_in_at'],
                'check_out_at'        => $record['check_out_at'],
                'worked_minutes'      => $liveWorkedMinutes,
                'break_minutes'       => (int)($record['break_minutes'] ?? 0),
                'late_minutes'        => (int)$record['late_minutes'],
                'early_exit_minutes'  => (int)$record['early_exit_minutes'],
                'attendance_status'   => $record['attendance_status'],
                'is_late'             => (int)$record['is_late'],
                'is_early_exit'       => (int)$record['is_early_exit'],
                'is_auto_checked_out' => (int)$record['is_auto_checked_out'],
                'is_regularized'      => (int)($record['is_regularized'] ?? 0),
                'geofence_in_status'  => $record['geofence_in_status'],
                'geofence_out_status' => $record['geofence_out_status'],
            ];
        }

        $geoCfg = hrms_resolve_applicable_geofence($pdo, $empId, $attDate, (string)($profile['attendance_mode'] ?? 'geofence_gps'));
        $holiday = hrms_is_holiday_for_employee($pdo, $profile, $attDate);
        $weeklyOff = hrms_is_weekly_off_for_employee($pdo, $profile, $attDate);
        $approvedLeave = hrms_get_approved_leave_for_date($pdo, $empId, $attDate);
        $isFullDayApprovedLeave = ($approvedLeave !== null && !empty($approvedLeave['is_full_day']));

        $state = 'not_checked_in';
        if ($safeRecord && !empty($safeRecord['check_out_at'])) {
            $state = 'checked_out';
        } elseif ($safeRecord && (int)($safeRecord['is_auto_checked_out'] ?? 0) === 1) {
            $state = 'auto_checked_out';
        } elseif ($safeRecord && !empty($safeRecord['check_in_at'])) {
            $state = 'checked_in';
        } elseif ($isFullDayApprovedLeave || ($safeRecord && ($safeRecord['attendance_status'] ?? '') === 'on_leave')) {
            $state = 'on_leave';
        }

        return [
            'can_check_in' => empty($profile['overnight_closure_only']) && ($state === 'not_checked_in') && !$isFullDayApprovedLeave,
            'employee' => [
                'id'              => $empId,
                'employee_code'   => $profile['emp_code'],
                'full_name'       => $profile['full_name'],
                'department'      => $profile['department'] ?? '',
                'designation'     => $profile['designation'] ?? '',
                'staff_category'  => $profile['staff_category'] ?? 'employee',
                'attendance_mode' => $profile['attendance_mode'] ?? 'geofence_gps',
            ],
            'attendance_date'   => $attDate,
            'business_timezone' => $bizTz,
            'server_time_local' => $ctx['now_local_str'],
            'server_time_utc'   => $ctx['now_utc_str'],
            'state'             => $state,
            'shift'             => $shift ? [
                'id'                 => (int)$shift['id'],
                'shift_code'         => $shift['shift_code'],
                'shift_name'         => $shift['shift_name'],
                'shift_type'         => $shift['shift_type'],
                'start_time'         => $shift['start_time'],
                'end_time'           => $shift['end_time'],
                'scheduled_start_at' => $shift['scheduled_start_at'],
                'scheduled_end_at'   => $shift['scheduled_end_at'],
                'is_overnight'       => (int)($shift['is_overnight'] ?? 0),
            ] : null,
            'calendar_context' => [
                'is_holiday'     => $holiday !== null,
                'holiday_name'   => $holiday ? $holiday['holiday_name'] : null,
                'weekly_off'     => $weeklyOff,
                'approved_leave' => $approvedLeave,
            ],
            'geofence_summary' => [
                'requires_gps'     => (bool)$geoCfg['required'],
                'location_name'    => $geoCfg['geofence'] ? (string)$geoCfg['geofence']['location_name'] : ($geoCfg['required'] ? 'GPS Verification' : 'Not Required'),
                'enforcement_mode' => $geoCfg['enforcement_mode'],
            ],
            'policy_ui' => [
                'break_tracking_enabled' => !empty($policy['break_tracking_enabled']),
                'paid_breaks'            => !empty($policy['paid_breaks']),
                'max_break_minutes'      => (int)($policy['max_break_minutes'] ?? 60),
                'gps_timeout_ms'         => (int)($policy['gps_timeout_ms'] ?? 15000),
                'gps_max_age_ms'         => (int)($policy['gps_max_age_ms'] ?? 30000),
                'gps_max_accuracy_meters'=> (int)($policy['gps_max_accuracy_meters'] ?? 150),
            ],
            'record'                       => $safeRecord,
            'breaks'                       => $breaks,
            'open_break'                   => $openBreak,
            'unread_notifications_count'   => hrms_count_unread_notifications($pdo, $admin_id),
        ];
    }
}

if (!function_exists('hrms_get_staff_attendance_history')) {
    function hrms_get_staff_attendance_history(PDO $pdo, int $employee_id, array $filters = [], int $page = 1, int $per_page = 20): array {
        $page = max(1, $page);
        $per_page = max(5, min(100, $per_page));
        $w = ['ar.employee_id = ?'];
        $p = [$employee_id];

        foreach (['from_date', 'to_date', 'month', 'status'] as $fk) {
            if (array_key_exists($fk, $filters) && $filters[$fk] !== null && !is_scalar($filters[$fk])) {
                throw new InvalidArgumentException("Invalid non-scalar {$fk} filter.", 422);
            }
        }
        $explicitFrom = (isset($filters['from_date']) && trim((string)$filters['from_date']) !== '')
            ? hrms_normalize_date((string)$filters['from_date'], false, 'From Date')
            : null;
        $explicitTo = (isset($filters['to_date']) && trim((string)$filters['to_date']) !== '')
            ? hrms_normalize_date((string)$filters['to_date'], false, 'To Date')
            : null;
        $from = $explicitFrom;
        $to = $explicitTo;
        $month = trim((string)($filters['month'] ?? ''));
        if ($month !== '') {
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
                throw new InvalidArgumentException('Invalid Month filter. Expected YYYY-MM.', 422);
            }
            if ($from === null) {
                $from = $month . '-01';
            }
            if ($to === null) {
                $to = date('Y-m-t', strtotime($month . '-01'));
            }
        }
        if ($from !== null && $to !== null && $to < $from) {
            throw new InvalidArgumentException('To Date cannot be earlier than From Date.', 422);
        }
        if ($from) {
            $w[] = 'ar.attendance_date >= ?';
            $p[] = $from;
        }
        if ($to) {
            $w[] = 'ar.attendance_date <= ?';
            $p[] = $to;
        }
        $status = trim((string)($filters['status'] ?? ''));
        if ($status === 'late') {
            $w[] = 'ar.is_late = 1';
        } elseif ($status === 'regularized') {
            $w[] = 'ar.is_regularized = 1';
        } elseif ($status !== '') {
            $w[] = 'ar.attendance_status = ?';
            $p[] = $status;
        }
        $whereSql = implode(' AND ', $w);

        $cntSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_attendance_records ar WHERE {$whereSql}");
        $cntSt->execute($p);
        $total = (int)$cntSt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $per_page));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $per_page;

        $sql = "SELECT ar.id, ar.attendance_date, ar.business_timezone, ar.shift_id,
                       ar.scheduled_start_at, ar.scheduled_end_at,
                       ar.check_in_at, ar.check_out_at, ar.check_in_source, ar.check_out_source,
                       ar.worked_minutes, ar.break_minutes, ar.late_minutes, ar.early_exit_minutes,
                       ar.attendance_status, ar.is_late, ar.is_early_exit, ar.is_auto_checked_out, ar.is_regularized,
                       ar.geofence_in_status, ar.geofence_out_status, ar.remarks,
                       s.shift_code, s.shift_name,
                       (SELECT COUNT(*) FROM hrms_regularization_requests rr WHERE rr.employee_id = ar.employee_id AND rr.attendance_date = ar.attendance_date AND rr.status = 'pending') AS has_pending_reg
                FROM hrms_attendance_records ar
                LEFT JOIN hrms_shifts s ON s.id = ar.shift_id
                WHERE {$whereSql}
                ORDER BY ar.attendance_date DESC, ar.id DESC
                LIMIT {$per_page} OFFSET {$offset}";
        $st = $pdo->prepare($sql);
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        // Summary over filtered range (SQL aggregate without loading thousands of rows)
        $sumSt = $pdo->prepare(
            "SELECT
                COUNT(*) AS total_days,
                COALESCE(SUM(CASE WHEN attendance_status = 'present' THEN 1 ELSE 0 END), 0) AS present_days,
                COALESCE(SUM(CASE WHEN attendance_status = 'half_day' THEN 1 ELSE 0 END), 0) AS half_days,
                COALESCE(SUM(CASE WHEN attendance_status = 'incomplete' THEN 1 ELSE 0 END), 0) AS incomplete_days,
                COALESCE(SUM(CASE WHEN attendance_status = 'absent' THEN 1 ELSE 0 END), 0) AS absent_days,
                COALESCE(SUM(CASE WHEN is_late = 1 THEN 1 ELSE 0 END), 0) AS late_days,
                COALESCE(SUM(worked_minutes), 0) AS total_worked_minutes
             FROM hrms_attendance_records ar
             WHERE {$whereSql}"
        );
        $sumSt->execute($p);
        $summary = $sumSt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $per_page,
            'total_pages' => $totalPages,
            'summary'     => $summary,
        ];
    }
}

if (!function_exists('hrms_admin_correct_attendance')) {
    /**
     * Controlled administrative correction (requires `can_manage_attendance`, mandatory reason, immutable event & audit log).
     */
    function hrms_admin_correct_attendance(PDO $pdo, int $attendance_record_id, array $input, ?DateTimeImmutable $overrideNowUtc = null): array {
        if (!can_hrms('can_manage_attendance', $pdo)) {
            throw new RuntimeException('Access denied. Requires Manage Attendance & Corrections permission.', 403);
        }
        if ($attendance_record_id < 0) {
            throw new InvalidArgumentException('Invalid attendance record ID.', 422);
        }
        foreach (['reason', 'attendance_date', 'check_in_at', 'check_out_at', 'attendance_status', 'remarks', 'break_minutes', 'employee_id'] as $ak) {
            if (array_key_exists($ak, $input) && $input[$ak] !== null && !is_scalar($input[$ak])) {
                throw new InvalidArgumentException("Invalid non-scalar {$ak}.", 422);
            }
        }
        $reason = trim((string)($input['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) < 5) {
            throw new InvalidArgumentException('A detailed reason (at least 5 characters) is mandatory for every administrative attendance correction.', 422);
        }

        $nowUtc = hrms_now_utc($overrideNowUtc);
        $actor = function_exists('hrms_current_actor') ? hrms_current_actor() : ['admin_id' => null, 'username' => 'Admin'];

        $hintEmpId = 0;
        if ($attendance_record_id > 0) {
            $hintSt = $pdo->prepare("SELECT employee_id FROM hrms_attendance_records WHERE id = ? LIMIT 1");
            $hintSt->execute([$attendance_record_id]);
            $hintEmpId = (int)$hintSt->fetchColumn();
            if ($hintEmpId <= 0) {
                throw new RuntimeException('Attendance record not found.', 404);
            }
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $before = null;
            if ($attendance_record_id > 0) {
                // Canonical Lock 1 -> Lock 2 order prevents MariaDB 1020 and AB-BA deadlocks
                $pLock = $pdo->prepare("SELECT id FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo));
                $pLock->execute([$hintEmpId]);

                $st = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE id = ? LIMIT 1" . hrms_for_update_clause($pdo));
                $st->execute([$attendance_record_id]);
                $before = $st->fetch(PDO::FETCH_ASSOC);
                if (!$before) {
                    throw new RuntimeException('Attendance record not found.', 404);
                }
                if ((int)$before['employee_id'] !== $hintEmpId) {
                    throw new RuntimeException('Attendance record ownership changed concurrently.', 409);
                }
                if ((int)($before['payroll_locked'] ?? 0) === 1) {
                    if (function_exists('hrms_log_audit')) {
                        hrms_log_audit($pdo, [
                            'entity_type' => 'hrms_attendance_records',
                            'entity_id'   => (int)$before['id'],
                            'employee_id' => (int)$before['employee_id'],
                            'action_type' => 'payroll_lock_blocked',
                            'before'      => ['attendance_date' => $before['attendance_date'], 'payroll_locked' => 1],
                            'reason'      => $reason,
                            'summary'     => "Blocked admin correction on payroll-locked record #{$before['id']}",
                        ]);
                    }
                    if ($ownTx) {
                        $pdo->commit();
                    }
                    throw new RuntimeException('Cannot modify a payroll-locked attendance record.', 409);
                }
                $empId = (int)$before['employee_id'];
                $attDate = (string)$before['attendance_date'];
                $policy = hrms_resolve_employee_policy($pdo, $empId);
                $bizTzPre = (string)($before['business_timezone'] ?? $policy['business_timezone'] ?? 'Asia/Kolkata');
                $shiftId = (int)$before['shift_id'];
                $shSt = $pdo->prepare("SELECT * FROM hrms_shifts WHERE id = ? LIMIT 1");
                $shSt->execute([$shiftId]);
                $shift = $shSt->fetch(PDO::FETCH_ASSOC) ?: hrms_resolve_applicable_shift($pdo, $empId, $attDate, $bizTzPre);
                if ($shift && !isset($shift['scheduled_start_at'])) {
                    $win = hrms_calculate_shift_window($shift, $attDate, $bizTzPre);
                    $shift['scheduled_start_at'] = $win['start_at'];
                    $shift['scheduled_end_at'] = $win['end_at'];
                }
            } else {
                $empId = (int)($input['employee_id'] ?? 0);
                $attDate = hrms_normalize_date($input['attendance_date'] ?? '', true, 'Attendance Date');
                if ($empId <= 0) {
                    throw new InvalidArgumentException('Valid employee is required.', 422);
                }
                $pLock = $pdo->prepare("SELECT id FROM hrms_staff_profiles WHERE employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo));
                $pLock->execute([$empId]);
                $policy = hrms_resolve_employee_policy($pdo, $empId);
                $bizTzPre = (string)($policy['business_timezone'] ?? 'Asia/Kolkata');
                $shift = hrms_resolve_applicable_shift($pdo, $empId, $attDate, $bizTzPre);
                if (!$shift) {
                    throw new RuntimeException('No active shift available for employee.', 422);
                }
                $shiftId = (int)$shift['id'];
                $dupSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE employee_id = ? AND attendance_date = ? LIMIT 1" . hrms_for_update_clause($pdo));
                $dupSt->execute([$empId, $attDate]);
                $before = $dupSt->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($before) {
                    if ((int)($before['payroll_locked'] ?? 0) === 1) {
                        if (function_exists('hrms_log_audit')) {
                            hrms_log_audit($pdo, [
                                'entity_type' => 'hrms_attendance_records',
                                'entity_id'   => (int)$before['id'],
                                'employee_id' => $empId,
                                'action_type' => 'payroll_lock_blocked',
                                'before'      => ['attendance_date' => $attDate, 'payroll_locked' => 1],
                                'reason'      => $reason,
                                'summary'     => "Blocked admin create/upsert correction on payroll-locked record #{$before['id']}",
                            ]);
                        }
                        if ($ownTx) {
                            $pdo->commit();
                        }
                        throw new RuntimeException('Cannot modify a payroll-locked attendance record.', 409);
                    }
                    $attendance_record_id = (int)$before['id'];
                    $shiftId = (int)($before['shift_id'] ?? $shiftId);
                }
            }

            $bizTz = (string)($before['business_timezone'] ?? $policy['business_timezone'] ?? 'Asia/Kolkata');
            $tzObj = hrms_safe_timezone($bizTz);

            $parseLocalDt = static function (?string $raw, string $baseDate) use ($tzObj): ?string {
                $v = trim((string)$raw);
                if ($v === '') {
                    return null;
                }
                $v = str_replace('T', ' ', $v);
                if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $v)) {
                    $v = $baseDate . ' ' . (strlen($v) === 5 ? ($v . ':00') : $v);
                } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v)) {
                    $v .= ':00';
                }
                $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $v, $tzObj);
                if (!$dt || $dt->format('Y-m-d H:i:s') !== $v) {
                    throw new InvalidArgumentException("Invalid datetime '{$raw}'. Expected YYYY-MM-DD HH:MM.", 422);
                }
                return $dt->format('Y-m-d H:i:s');
            };

            $checkInLocal = array_key_exists('check_in_at', $input)
                ? $parseLocalDt((string)$input['check_in_at'], $attDate)
                : ($before['check_in_at'] ?? null);
            $checkOutLocal = array_key_exists('check_out_at', $input)
                ? $parseLocalDt((string)$input['check_out_at'], $attDate)
                : ($before['check_out_at'] ?? null);

            $checkInUtc = $checkInLocal ? hrms_local_to_utc_str($checkInLocal, $bizTz) : null;
            $checkOutUtc = $checkOutLocal ? hrms_local_to_utc_str($checkOutLocal, $bizTz) : null;

            if ($checkOutUtc !== null && $checkInUtc === null) {
                throw new InvalidArgumentException('Cannot save Check-Out time without a Check-In time.', 422);
            }
            if ($checkInUtc !== null && $checkOutUtc !== null && strtotime($checkOutUtc . ' UTC') <= strtotime($checkInUtc . ' UTC')) {
                throw new InvalidArgumentException('Check-Out timestamp must be strictly after Check-In timestamp.', 422);
            }

            $breakMins = isset($input['break_minutes']) && $input['break_minutes'] !== ''
                ? max(0, (int)$input['break_minutes'])
                : ($attendance_record_id > 0 ? hrms_calculate_break_minutes($pdo, $attendance_record_id) : 0);

            $thr = hrms_effective_thresholds($policy, $shift);
            $workedMins = hrms_calculate_worked_minutes($checkInUtc, $checkOutUtc, $breakMins, $thr['paid_breaks'], $thr['max_break_minutes']);
            $schedStart = (string)($before['scheduled_start_at'] ?? $shift['scheduled_start_at']);
            $schedEnd = (string)($before['scheduled_end_at'] ?? $shift['scheduled_end_at']);
            $lateMins = hrms_calculate_late_minutes($checkInLocal, $schedStart, $thr['late_grace_minutes'], (string)($shift['shift_type'] ?? 'fixed'), $bizTz);
            $earlyMins = hrms_calculate_early_exit_minutes($checkOutLocal, $schedEnd, $thr['early_exit_grace_minutes'], (string)($shift['shift_type'] ?? 'fixed'), $bizTz);

            $allowedStatuses = ['present', 'half_day', 'absent', 'on_leave', 'half_leave', 'weekly_off', 'holiday', 'incomplete'];
            $explicitStatus = trim((string)($input['attendance_status'] ?? ''));
            if ($explicitStatus !== '') {
                if (!in_array($explicitStatus, $allowedStatuses, true)) {
                    throw new InvalidArgumentException('Invalid attendance status specified.', 422);
                }
                $status = $explicitStatus;
            } else {
                $status = hrms_determine_attendance_status($checkInUtc, $checkOutUtc, $workedMins, $earlyMins, $policy, $shift);
            }

            $nowUtcStr = $nowUtc->format('Y-m-d H:i:s');
            $nowLocalStr = $nowUtc->setTimezone($tzObj)->format('Y-m-d H:i:s');
            $remarks = trim((string)($input['remarks'] ?? $reason));

            // Close any lingering open breaks when admin correction sets check_out_at (Canonical Lock 4)
            if ($attendance_record_id > 0 && $checkOutUtc !== null) {
                $openBrkSt = $pdo->prepare("SELECT * FROM hrms_attendance_breaks WHERE attendance_record_id = ? AND break_ended_utc IS NULL" . hrms_for_update_clause($pdo));
                $openBrkSt->execute([$attendance_record_id]);
                $closedAnyOpenBreak = false;
                foreach ($openBrkSt->fetchAll(PDO::FETCH_ASSOC) as $ob) {
                    $closedAnyOpenBreak = true;
                    $clamped = hrms_clamp_break_end_timestamps($ob, (string)$checkOutLocal, $checkOutUtc, $bizTz);
                    $pdo->prepare("UPDATE hrms_attendance_breaks SET break_ended_at = ?, break_ended_utc = ?, duration_minutes = ?, source = 'admin_manual', updated_at = ? WHERE id = ?")
                        ->execute([$clamped['break_ended_at'], $clamped['break_ended_utc'], $clamped['duration_minutes'], $nowLocalStr, (int)$ob['id']]);
                    hrms_record_attendance_event($pdo, [
                        'attendance_record_id' => $attendance_record_id,
                        'employee_id'          => $empId,
                        'attendance_date'      => $attDate,
                        'event_type'           => 'BREAK_END',
                        'event_at_utc'         => $clamped['break_ended_utc'],
                        'event_at_local'       => $clamped['break_ended_at'],
                        'business_timezone'    => $bizTz,
                        'actor_admin_id'       => $actor['admin_id'],
                        'actor_username'       => $actor['username'],
                        'source'               => 'admin_manual',
                        'metadata'             => ['break_id' => (int)$ob['id'], 'duration_minutes' => $clamped['duration_minutes'], 'auto_closed_by' => 'admin_correction'],
                    ]);
                }
                if ($closedAnyOpenBreak && (!isset($input['break_minutes']) || $input['break_minutes'] === '')) {
                    $breakMins = hrms_calculate_break_minutes($pdo, $attendance_record_id);
                    $workedMins = hrms_calculate_worked_minutes($checkInUtc, $checkOutUtc, $breakMins, $thr['paid_breaks'], $thr['max_break_minutes']);
                    if ($explicitStatus === '') {
                        $status = hrms_determine_attendance_status($checkInUtc, $checkOutUtc, $workedMins, $earlyMins, $policy, $shift);
                    }
                }
            }

            if ($attendance_record_id > 0) {
                $recId = $attendance_record_id;
                $pdo->prepare(
                    "UPDATE hrms_attendance_records SET
                        check_in_at = ?, check_in_at_utc = ?,
                        check_out_at = ?, check_out_at_utc = ?,
                        check_in_source = CASE WHEN ? IS NOT NULL THEN 'admin_override' ELSE check_in_source END,
                        check_out_source = CASE WHEN ? IS NOT NULL THEN 'admin_override' ELSE check_out_source END,
                        is_auto_checked_out = CASE WHEN ? IS NOT NULL THEN 0 ELSE is_auto_checked_out END,
                        worked_minutes = ?, break_minutes = ?, regular_minutes = ?,
                        late_minutes = ?, early_exit_minutes = ?,
                        is_late = ?, is_early_exit = ?,
                        attendance_status = ?, remarks = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([
                    $checkInLocal, $checkInUtc,
                    $checkOutLocal, $checkOutUtc,
                    $checkInLocal,
                    $checkOutLocal,
                    $checkOutLocal,
                    $workedMins, $breakMins, $workedMins,
                    $lateMins, $earlyMins,
                    $lateMins > 0 ? 1 : 0, $earlyMins > 0 ? 1 : 0,
                    $status, $remarks, $nowLocalStr, $recId,
                ]);
            } else {
                $pdo->prepare(
                    "INSERT INTO hrms_attendance_records (
                        employee_id, attendance_date, business_timezone, shift_id, shift_assignment_id,
                        scheduled_start_at, scheduled_end_at,
                        check_in_at, check_in_at_utc, check_out_at, check_out_at_utc,
                        check_in_source, check_out_source,
                        worked_minutes, break_minutes, regular_minutes, approved_overtime_minutes,
                        late_minutes, early_exit_minutes, attendance_status,
                        is_late, is_early_exit, is_auto_checked_out, is_regularized,
                        geofence_in_status, geofence_out_status, remarks, created_at, updated_at
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, 0, 0, 'not_applicable', 'not_applicable', ?, ?, ?)"
                )->execute([
                    $empId, $attDate, $bizTz, $shiftId, $shift['shift_assignment_id'] ?? null,
                    $schedStart, $schedEnd,
                    $checkInLocal, $checkInUtc, $checkOutLocal, $checkOutUtc,
                    $checkInLocal ? 'admin_override' : null,
                    $checkOutLocal ? 'admin_override' : null,
                    $workedMins, $breakMins, $workedMins,
                    $lateMins, $earlyMins, $status,
                    $lateMins > 0 ? 1 : 0, $earlyMins > 0 ? 1 : 0,
                    $remarks, $nowLocalStr, $nowLocalStr,
                ]);
                $recId = (int)$pdo->lastInsertId();
            }

            $afterSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE id = ? LIMIT 1");
            $afterSt->execute([$recId]);
            $after = $afterSt->fetch(PDO::FETCH_ASSOC);

            $auditBefore = $before ? hrms_redact_sensitive_location_data($before, false) : null;
            $auditAfter = $after ? hrms_redact_sensitive_location_data($after, false) : null;

            $auditId = function_exists('hrms_log_audit') ? hrms_log_audit($pdo, [
                'entity_type' => 'hrms_attendance_records',
                'entity_id'   => $recId,
                'employee_id' => $empId,
                'action_type' => 'admin_attendance_correction',
                'before'      => $auditBefore,
                'after'       => $auditAfter,
                'reason'      => $reason,
                'summary'     => "Admin corrected attendance #{$recId} ({$attDate}) -> {$status}",
            ]) : null;

            hrms_record_attendance_event($pdo, [
                'attendance_record_id' => $recId,
                'employee_id'          => $empId,
                'attendance_date'      => $attDate,
                'event_type'           => 'ADMIN_CORRECTION',
                'event_at_utc'         => $nowUtcStr,
                'event_at_local'       => $nowLocalStr,
                'business_timezone'    => $bizTz,
                'actor_admin_id'       => $actor['admin_id'],
                'actor_username'       => $actor['username'],
                'source'               => 'admin_manual',
                'audit_log_id'         => $auditId,
                'metadata'             => [
                    'reason'        => $reason,
                    'before_in'     => $before['check_in_at'] ?? null,
                    'before_out'    => $before['check_out_at'] ?? null,
                    'before_status' => $before['attendance_status'] ?? null,
                    'after_in'      => $checkInLocal,
                    'after_out'     => $checkOutLocal,
                    'after_status'  => $status,
                ],
            ]);

            hrms_notify_staff(
                $pdo,
                $empId,
                'correction',
                'admin_attendance_correction',
                'Attendance Updated by Administrator (' . $attDate . ')',
                "Your attendance for {$attDate} was updated to " . strtoupper(str_replace('_', ' ', $status)) . ". Reason: {$reason}",
                'hrms_attendance_records',
                $recId,
                'my-attendance-history.php',
                'admcorr:' . $recId . ':' . ($auditId ?? time())
            );

            if ($ownTx) {
                $pdo->commit();
            }
            return $after ?: ['id' => $recId];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_get_admin_dashboard_summary')) {
    /**
     * Mutually exclusive eligible staff attendance partition for a date + separate pending regularization count.
     */
    function hrms_get_admin_dashboard_summary(PDO $pdo, string $date, string $department = ''): array {
        $date = hrms_normalize_date($date, true, 'Date');
        $w = [
            "p.attendance_eligible = 1",
            "e.status IN ('active','probation','contract','notice_period','on_leave')",
            "a.status = 'active'",
            "(p.eligibility_start_date IS NULL OR p.eligibility_start_date <= ?)",
            "(p.eligibility_end_date IS NULL OR p.eligibility_end_date >= ?)",
            "(e.application_for != 'intern' OR e.internship_ends_on IS NULL OR e.internship_ends_on >= ?)",
        ];
        $params = [$date, $date, $date];
        if ($department !== '') {
            $w[] = 'e.department = ?';
            $params[] = $department;
        }
        $sql = "SELECT e.id AS emp_id, e.department, e.application_for, p.*
                FROM hrms_staff_profiles p
                INNER JOIN employees e ON e.id = p.employee_id
                INNER JOIN admins a ON a.id = e.admin_id
                WHERE " . implode(' AND ', $w) . "
                ORDER BY e.id ASC";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $eligible = $st->fetchAll(PDO::FETCH_ASSOC);

        $recMap = [];
        $approvedLeaveEmpMap = [];
        $activeHolidays = [];
        $weeklyOffRulesByPattern = [];
        $defaultWeeklyPatternId = null;

        if (!empty($eligible)) {
            $recSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE attendance_date = ? ORDER BY id DESC");
            $recSt->execute([$date]);
            foreach ($recSt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $eid = (int)$r['employee_id'];
                if (!isset($recMap[$eid])) {
                    $recMap[$eid] = $r;
                }
            }

            // Preload active APPROVED leave days only (pending/returned are strictly excluded)
            $lvSt = $pdo->prepare(
                "SELECT d.employee_id, SUM(d.day_weight) AS total_w
                 FROM hrms_leave_request_days d
                 INNER JOIN hrms_leave_requests r ON r.id = d.leave_request_id
                 WHERE d.leave_date = ? AND d.is_active = 1 AND r.status = 'approved'
                 GROUP BY d.employee_id"
            );
            $lvSt->execute([$date]);
            foreach ($lvSt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                $approvedLeaveEmpMap[(int)$lr['employee_id']] = (float)$lr['total_w'];
            }

            $hSt = $pdo->prepare("SELECT * FROM hrms_holidays WHERE holiday_date = ? AND status = 'active' ORDER BY id ASC");
            $hSt->execute([$date]);
            $activeHolidays = $hSt->fetchAll(PDO::FETCH_ASSOC);

            $wpDef = $pdo->query("SELECT id FROM hrms_weekly_off_patterns WHERE is_default = 1 AND status = 'active' ORDER BY id ASC LIMIT 1");
            $defaultWeeklyPatternId = ($wpDef && ($tmpId = $wpDef->fetchColumn())) ? (int)$tmpId : null;

            $wrSt = $pdo->query(
                "SELECT r.*
                 FROM hrms_weekly_off_rules r
                 INNER JOIN hrms_weekly_off_patterns wp ON wp.id = r.pattern_id
                 WHERE wp.status = 'active'"
            );
            if ($wrSt) {
                foreach ($wrSt->fetchAll(PDO::FETCH_ASSOC) as $wr) {
                    $weeklyOffRulesByPattern[(int)$wr['pattern_id']][] = $wr;
                }
            }
        }

        $counts = [
            'total_eligible_staff'    => count($eligible),
            'present_on_time'         => 0,
            'late_today'              => 0,
            'half_day_on_time'        => 0,
            'absent_today'            => 0,
            'incomplete_attendance'   => 0,
            'weekly_off'              => 0,
            'on_holiday'              => 0,
            'on_leave'                => 0,
            'present_total'           => 0,
            'pending_regularizations' => 0,
            'pending_leaves'          => 0,
        ];

        foreach ($eligible as $staff) {
            $eid = (int)$staff['emp_id'];
            $rec = $recMap[$eid] ?? null;

            if ($rec) {
                $stCode = (string)$rec['attendance_status'];
                $isLate = (int)$rec['is_late'] === 1;
                if ($stCode === 'incomplete') {
                    $counts['incomplete_attendance']++;
                } elseif ($stCode === 'holiday') {
                    $counts['on_holiday']++;
                } elseif ($stCode === 'weekly_off') {
                    $counts['weekly_off']++;
                } elseif ($stCode === 'on_leave') {
                    $counts['on_leave']++;
                } elseif ($stCode === 'half_leave') {
                    if (!empty($rec['check_in_at'])) {
                        $counts['half_day_on_time']++;
                        $counts['present_total']++;
                    } else {
                        $counts['on_leave']++;
                    }
                } elseif ($stCode === 'absent') {
                    $counts['absent_today']++;
                } elseif ($isLate) {
                    $counts['late_today']++;
                    $counts['present_total']++;
                } elseif ($stCode === 'half_day') {
                    $counts['half_day_on_time']++;
                    $counts['present_total']++;
                } else {
                    $counts['present_on_time']++;
                    $counts['present_total']++;
                }
            } else {
                // Preloaded Holiday -> Weekly Off -> Absent check (zero N+1 queries)
                $dept = trim((string)($staff['department'] ?? ''));
                $cat = trim((string)($staff['staff_category'] ?? hrms_map_employee_category((string)($staff['application_for'] ?? 'employee'))));
                $isHol = false;
                foreach ($activeHolidays as $h) {
                    $depts = !empty($h['applicable_departments_json']) ? json_decode((string)$h['applicable_departments_json'], true) : [];
                    $cats = !empty($h['applicable_categories_json']) ? json_decode((string)$h['applicable_categories_json'], true) : [];
                    if (is_array($depts) && !empty($depts) && ($dept === '' || !in_array($dept, $depts, true))) {
                        continue;
                    }
                    if (is_array($cats) && !empty($cats) && !in_array($cat, $cats, true)) {
                        continue;
                    }
                    $isHol = true;
                    break;
                }
                if ($isHol) {
                    $counts['on_holiday']++;
                    continue;
                }

                $patId = !empty($staff['weekly_off_pattern_id']) ? (int)$staff['weekly_off_pattern_id'] : null;
                if ($patId !== null) {
                    $effFrom = $staff['weekly_off_effective_from'] ?? null;
                    $effTo = $staff['weekly_off_effective_to'] ?? null;
                    if (($effFrom && $date < $effFrom) || ($effTo && $date > $effTo) || !isset($weeklyOffRulesByPattern[$patId])) {
                        $patId = null;
                    }
                }
                if ($patId === null) {
                    $patId = $defaultWeeklyPatternId;
                }
                $wkRules = $patId ? ($weeklyOffRulesByPattern[$patId] ?? []) : [];
                if (!empty($wkRules) && hrms_is_weekly_off_date($wkRules, $date) === 'full') {
                    $counts['weekly_off']++;
                } elseif (isset($approvedLeaveEmpMap[$eid]) && $approvedLeaveEmpMap[$eid] > 0) {
                    $counts['on_leave']++;
                } else {
                    $counts['absent_today']++;
                }
            }
        }

        if ($department !== '') {
            $pendingSt = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM hrms_regularization_requests rr
                 INNER JOIN employees e ON e.id = rr.employee_id
                 WHERE rr.status = 'pending' AND e.department = ?"
            );
            $pendingSt->execute([$department]);
            $counts['pending_regularizations'] = (int)$pendingSt->fetchColumn();

            $pendingLvSt = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM hrms_leave_requests lr
                 INNER JOIN employees e ON e.id = lr.employee_id
                 WHERE lr.status = 'pending' AND e.department = ?"
            );
            $pendingLvSt->execute([$department]);
            $counts['pending_leaves'] = (int)$pendingLvSt->fetchColumn();
        } else {
            $pendingSt = $pdo->query("SELECT COUNT(*) FROM hrms_regularization_requests WHERE status = 'pending'");
            $counts['pending_regularizations'] = $pendingSt ? (int)$pendingSt->fetchColumn() : 0;

            $pendingLvSt = $pdo->query("SELECT COUNT(*) FROM hrms_leave_requests WHERE status = 'pending'");
            $counts['pending_leaves'] = $pendingLvSt ? (int)$pendingLvSt->fetchColumn() : 0;
        }

        return $counts;
    }
}

if (!function_exists('hrms_list_admin_attendance_register')) {
    function hrms_list_admin_attendance_register(PDO $pdo, array $filters = [], int $page = 1, int $per_page = 25): array {
        $page = max(1, $page);
        $per_page = max(5, min(100, $per_page));
        $w = ['1=1'];
        $p = [];

        $attDate = !empty($filters['attendance_date']) ? hrms_normalize_date((string)$filters['attendance_date'], false, 'Attendance Date') : null;
        $fromDate = !empty($filters['from_date']) ? hrms_normalize_date((string)$filters['from_date'], false, 'From Date') : null;
        $toDate = !empty($filters['to_date']) ? hrms_normalize_date((string)$filters['to_date'], false, 'To Date') : null;

        if ($attDate) {
            $w[] = 'ar.attendance_date = ?';
            $p[] = $attDate;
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
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $w[] = '(e.employee_id LIKE ? OR e.full_name LIKE ? OR e.department LIKE ? OR e.designation LIKE ?)';
            array_push($p, $like, $like, $like, $like);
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
        $status = trim((string)($filters['status'] ?? ''));
        if ($status === 'late') {
            $w[] = 'ar.is_late = 1';
        } elseif ($status === 'regularized') {
            $w[] = 'ar.is_regularized = 1';
        } elseif ($status !== '') {
            $w[] = 'ar.attendance_status = ?';
            $p[] = $status;
        }
        $source = trim((string)($filters['source'] ?? ''));
        if ($source !== '') {
            $w[] = 'ar.check_in_source = ?';
            $p[] = $source;
        }

        $whereSql = implode(' AND ', $w);
        $cntSt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM hrms_attendance_records ar
             INNER JOIN employees e ON e.id = ar.employee_id
             WHERE {$whereSql}"
        );
        $cntSt->execute($p);
        $total = (int)$cntSt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $per_page));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $per_page;

        $sql = "SELECT ar.id, ar.employee_id, ar.attendance_date, ar.business_timezone, ar.shift_id,
                       ar.scheduled_start_at, ar.scheduled_end_at,
                       ar.check_in_at, ar.check_out_at, ar.check_in_source, ar.check_out_source,
                       ar.worked_minutes, ar.break_minutes, ar.late_minutes, ar.early_exit_minutes,
                       ar.attendance_status, ar.is_late, ar.is_early_exit, ar.is_auto_checked_out, ar.is_regularized,
                       ar.geofence_in_status, ar.geofence_out_status, ar.anomaly_flags_json, ar.payroll_locked, ar.remarks,
                       e.employee_id AS emp_code, e.full_name, e.department, e.designation, e.application_for,
                       s.shift_code, s.shift_name, s.shift_type,
                       gin.location_name AS check_in_geofence_name,
                       gout.location_name AS check_out_geofence_name
                FROM hrms_attendance_records ar
                INNER JOIN employees e ON e.id = ar.employee_id
                LEFT JOIN hrms_shifts s ON s.id = ar.shift_id
                LEFT JOIN hrms_geofences gin ON gin.id = ar.check_in_geofence_id
                LEFT JOIN hrms_geofences gout ON gout.id = ar.check_out_geofence_id
                WHERE {$whereSql}
                ORDER BY ar.attendance_date DESC, ar.check_in_at DESC, ar.id DESC
                LIMIT {$per_page} OFFSET {$offset}";
        $st = $pdo->prepare($sql);
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        // Batch-enrich register rows with approved Paid vs LWP classification (zero N+1)
        if (!empty($rows)) {
            $empDatePairs = [];
            $empIds = [];
            $dates = [];
            foreach ($rows as $row) {
                $empIds[(int)$row['employee_id']] = true;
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
                 WHERE d.is_active = 1
                   AND r.status = 'approved'
                   AND d.employee_id IN ({$phE})
                   AND d.leave_date IN ({$phD})
                 GROUP BY d.employee_id, d.leave_date, r.leave_type"
            );
            $lvSt->execute(array_merge($empList, $dateList));
            foreach ($lvSt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                $k = ((int)$lr['employee_id']) . '|' . (string)$lr['leave_date'];
                if (!isset($empDatePairs[$k])) {
                    $empDatePairs[$k] = ['paid_days' => 0.0, 'lwp_days' => 0.0, 'types' => []];
                }
                $empDatePairs[$k]['paid_days'] += (float)$lr['paid_w'];
                $empDatePairs[$k]['lwp_days'] += (float)$lr['lwp_w'];
                $empDatePairs[$k]['types'][(string)$lr['leave_type']] = true;
            }
            foreach ($rows as &$row) {
                $k = ((int)$row['employee_id']) . '|' . (string)$row['attendance_date'];
                if (isset($empDatePairs[$k])) {
                    $info = $empDatePairs[$k];
                    $tStr = implode('+', array_keys($info['types']));
                    $row['approved_leave_paid_days'] = number_format($info['paid_days'], 2, '.', '');
                    $row['approved_leave_lwp_days']  = number_format($info['lwp_days'], 2, '.', '');
                    $row['approved_leave_type']      = $tStr;
                } else {
                    $row['approved_leave_paid_days'] = '0.00';
                    $row['approved_leave_lwp_days']  = '0.00';
                    $row['approved_leave_type']      = '';
                }
            }
            unset($row);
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

if (!function_exists('hrms_get_attendance_record_details')) {
    /**
     * Load attendance record + breaks + events + raw punches.
     * Raw GPS coordinates/accuracy/distance are strictly redacted unless `$include_detailed_location === true`.
     */
    function hrms_get_attendance_record_details(PDO $pdo, int $record_id, bool $include_detailed_location = false): ?array {
        if ($record_id <= 0) {
            return null;
        }
        $st = $pdo->prepare(
            "SELECT ar.*, e.employee_id AS emp_code, e.full_name, e.department, e.designation,
                    s.shift_code, s.shift_name, s.shift_type,
                    gin.location_name AS check_in_geofence_name,
                    gout.location_name AS check_out_geofence_name
             FROM hrms_attendance_records ar
             INNER JOIN employees e ON e.id = ar.employee_id
             LEFT JOIN hrms_shifts s ON s.id = ar.shift_id
             LEFT JOIN hrms_geofences gin ON gin.id = ar.check_in_geofence_id
             LEFT JOIN hrms_geofences gout ON gout.id = ar.check_out_geofence_id
             WHERE ar.id = ? LIMIT 1"
        );
        $st->execute([$record_id]);
        $rec = $st->fetch(PDO::FETCH_ASSOC);
        if (!$rec) {
            return null;
        }

        if (!$include_detailed_location) {
            $rec = hrms_redact_sensitive_location_data($rec, false);
        }

        $breaks = [];
        $events = [];
        if (hrms_phase3_schema_ready($pdo)) {
            $bSt = $pdo->prepare("SELECT * FROM hrms_attendance_breaks WHERE attendance_record_id = ? ORDER BY id ASC");
            $bSt->execute([$record_id]);
            $breaks = $bSt->fetchAll(PDO::FETCH_ASSOC);

            $eSt = $pdo->prepare(
                "SELECT ev.*, g.location_name AS geofence_name
                 FROM hrms_attendance_events ev
                 LEFT JOIN hrms_geofences g ON g.id = ev.geofence_id
                 WHERE ev.attendance_record_id = ?
                 ORDER BY ev.event_at_utc ASC, ev.id ASC"
            );
            $eSt->execute([$record_id]);
            $events = $eSt->fetchAll(PDO::FETCH_ASSOC);
            if (!$include_detailed_location) {
                $events = hrms_redact_sensitive_location_data($events, false);
            }
        }

        $pSt = $pdo->prepare(
            "SELECT p.*, g.location_name AS geofence_name
             FROM hrms_attendance_punches p
             LEFT JOIN hrms_geofences g ON g.id = p.matched_geofence_id
             WHERE p.attendance_record_id = ?
             ORDER BY p.id ASC"
        );
        $pSt->execute([$record_id]);
        $punches = $pSt->fetchAll(PDO::FETCH_ASSOC);
        if (!$include_detailed_location) {
            $punches = hrms_redact_sensitive_location_data($punches, false);
        }

        return [
            'location_redacted' => !$include_detailed_location,
            'record'            => $rec,
            'breaks'            => $breaks,
            'events'            => $events,
            'punches'           => $punches,
        ];
    }
}

if (!function_exists('hrms_run_auto_checkout_batch')) {
    /**
     * CLI-cron engine: process open incomplete records past `scheduled_end_utc + auto_checkout_delay_minutes`.
     * Idempotent: never re-processes completed or already auto-checked-out rows, never overwrites genuine checkouts.
     */
    function hrms_run_auto_checkout_batch(PDO $pdo, ?DateTimeImmutable $overrideNowUtc = null, bool $dryRun = false): array {
        if (!hrms_phase3_schema_ready($pdo)) {
            throw new RuntimeException('Attendance schema Migration #71 is not installed.');
        }
        $nowUtc = hrms_now_utc($overrideNowUtc);
        $nowUtcStr = $nowUtc->format('Y-m-d H:i:s');

        $candidates = $pdo->query(
            "SELECT ar.*, s.shift_code, s.shift_name, s.shift_type, s.auto_checkout_delay_minutes,
                    s.min_half_day_minutes, s.min_full_day_minutes, s.late_grace_minutes, s.early_checkout_grace_minutes,
                    e.employee_id AS emp_code, e.admin_id AS emp_admin_id, e.full_name, e.status AS emp_status, e.application_for, e.internship_ends_on, e.department,
                    p.id AS staff_profile_id, p.policy_id, p.attendance_eligible, p.eligibility_start_date, p.eligibility_end_date,
                    p.staff_category, p.weekly_off_pattern_id, p.weekly_off_effective_from, p.weekly_off_effective_to,
                    a.id AS linked_admin_id, a.status AS admin_status
             FROM hrms_attendance_records ar
             INNER JOIN hrms_shifts s ON s.id = ar.shift_id
             INNER JOIN employees e ON e.id = ar.employee_id
             LEFT JOIN hrms_staff_profiles p ON p.employee_id = ar.employee_id
             LEFT JOIN admins a ON a.id = e.admin_id
             WHERE ar.check_in_at IS NOT NULL
               AND ar.check_out_at IS NULL
               AND ar.is_auto_checked_out = 0
               AND ar.payroll_locked = 0
             ORDER BY ar.attendance_date ASC, ar.id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $summary = [
            'evaluated'    => count($candidates),
            'processed'    => 0,
            'skipped_wait' => 0,
            'dry_run'      => $dryRun,
            'errors'       => 0,
            'details'      => [],
        ];

        $policyCache = [];
        $activeEmpStatuses = ['active', 'probation', 'contract', 'notice_period', 'on_leave'];

        foreach ($candidates as $row) {
            $recId = (int)$row['id'];
            $empId = (int)$row['employee_id'];
            $attDate = (string)$row['attendance_date'];
            $bizTz = (string)($row['business_timezone'] ?? 'Asia/Kolkata');
            $tzObj = hrms_safe_timezone($bizTz);

            try {
                $pidKey = !empty($row['policy_id']) ? (int)$row['policy_id'] : 0;
                if (!isset($policyCache[$pidKey])) {
                    $policyCache[$pidKey] = hrms_resolve_employee_policy($pdo, $empId, ['policy_id' => $pidKey > 0 ? $pidKey : null]);
                }
                $policy = $policyCache[$pidKey];
                $thr = hrms_effective_thresholds($policy, $row);
                $delayMins = $thr['auto_checkout_delay_minutes'];

                $schedEndLocal = (string)$row['scheduled_end_at'];
                $schedEndUtc = hrms_local_to_utc_str($schedEndLocal, $bizTz);
                $schedEndTs = strtotime($schedEndUtc . ' UTC');
                if ($schedEndTs === false) {
                    $summary['errors']++;
                    continue;
                }
                $triggerTs = $schedEndTs + ($delayMins * 60);

                if ($nowUtc->getTimestamp() < $triggerTs) {
                    $summary['skipped_wait']++;
                    continue;
                }

                // Check active eligibility (terminated/separated/unlinked/deactivated staff must never be credited 'present')
                $isIneligible = !in_array((string)($row['emp_status'] ?? ''), $activeEmpStatuses, true)
                    || empty($row['staff_profile_id'])
                    || (int)($row['attendance_eligible'] ?? 0) !== 1
                    || empty($row['emp_admin_id'])
                    || empty($row['linked_admin_id'])
                    || (string)($row['admin_status'] ?? '') !== 'active'
                    || (!empty($row['eligibility_start_date']) && $attDate < (string)$row['eligibility_start_date'])
                    || (!empty($row['eligibility_end_date']) && $attDate > (string)$row['eligibility_end_date'])
                    || (($row['application_for'] ?? '') === 'intern' && !empty($row['internship_ends_on']) && $attDate > (string)$row['internship_ends_on']);

                $regPolicy = (string)($policy['regular_auto_checkout_policy'] ?? 'cap_shift_end');
                if ($dryRun) {
                    $summary['processed']++;
                    $summary['details'][] = [
                        'record_id'   => $recId,
                        'employee_id' => $empId,
                        'action'      => $isIneligible ? 'ineligible_flagged' : $regPolicy,
                        'dry_run'     => true,
                    ];
                    continue;
                }

                $pdo->beginTransaction();
                $lockSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE id = ? LIMIT 1" . hrms_for_update_clause($pdo));
                $lockSt->execute([$recId]);
                $locked = $lockSt->fetch(PDO::FETCH_ASSOC);
                if (!$locked || !empty($locked['check_out_at']) || (int)$locked['is_auto_checked_out'] === 1 || (int)$locked['payroll_locked'] === 1) {
                    $pdo->rollBack();
                    continue;
                }

                $checkInUtcStr = !empty($locked['check_in_at_utc'])
                    ? (string)$locked['check_in_at_utc']
                    : hrms_local_to_utc_str((string)$locked['check_in_at'], $bizTz);
                $checkInTs = strtotime($checkInUtcStr . ' UTC');
                if ($checkInTs === false) {
                    $pdo->rollBack();
                    $summary['errors']++;
                    continue;
                }

                $nowLocalStr = $nowUtc->setTimezone($tzObj)->format('Y-m-d H:i:s');

                if ($isIneligible || $regPolicy === 'flag_only') {
                    // Preserve NULL check_out_at and incomplete status; do not close breaks under flag_only
                    $newStatus = 'incomplete';
                    $saveOutLocal = null;
                    $saveOutUtc = null;
                    $saveOutSource = null;
                    $breakMins = hrms_calculate_break_minutes($pdo, $recId);
                    $workedMins = 0;
                    $earlyMins = 0;
                    $effectiveMode = $isIneligible ? 'ineligible_flagged' : $regPolicy;
                } else {
                    // Cap shift end for cap_shift_end, mark_half_day, and mark_incomplete (never inflate with cron run delay)
                    $outTs = max($checkInTs, $schedEndTs);
                    $outUtcStr = gmdate('Y-m-d H:i:s', $outTs);
                    $outLocalStr = hrms_utc_to_local_str($outUtcStr, $bizTz);

                    // Close any lingering open breaks at effective auto-checkout timestamp (clamped >= break_started) + log BREAK_END events
                    $openBrkSt = $pdo->prepare("SELECT * FROM hrms_attendance_breaks WHERE attendance_record_id = ? AND break_ended_utc IS NULL" . hrms_for_update_clause($pdo));
                    $openBrkSt->execute([$recId]);
                    foreach ($openBrkSt->fetchAll(PDO::FETCH_ASSOC) as $ob) {
                        $clamped = hrms_clamp_break_end_timestamps($ob, $outLocalStr, $outUtcStr, $bizTz);
                        $pdo->prepare("UPDATE hrms_attendance_breaks SET break_ended_at = ?, break_ended_utc = ?, duration_minutes = ?, source = 'auto_checkout', updated_at = ? WHERE id = ?")
                            ->execute([$clamped['break_ended_at'], $clamped['break_ended_utc'], $clamped['duration_minutes'], $nowLocalStr, (int)$ob['id']]);
                        hrms_record_attendance_event($pdo, [
                            'attendance_record_id' => $recId,
                            'employee_id'          => $empId,
                            'attendance_date'      => $attDate,
                            'event_type'           => 'BREAK_END',
                            'event_at_utc'         => $clamped['break_ended_utc'],
                            'event_at_local'       => $clamped['break_ended_at'],
                            'business_timezone'    => $bizTz,
                            'actor_admin_id'       => null,
                            'actor_username'       => 'CRON_AUTO_CHECKOUT',
                            'source'               => 'auto_cron',
                            'metadata'             => ['break_id' => (int)$ob['id'], 'duration_minutes' => $clamped['duration_minutes'], 'auto_closed_by' => 'auto_checkout'],
                        ]);
                    }

                    $breakMins = hrms_calculate_break_minutes($pdo, $recId);
                    $workedMins = hrms_calculate_worked_minutes($checkInUtcStr, $outUtcStr, $breakMins, $thr['paid_breaks'], $thr['max_break_minutes']);
                    $holiday = hrms_is_holiday_for_employee($pdo, $row, $attDate);
                    $weeklyOff = hrms_is_weekly_off_for_employee($pdo, $row, $attDate);

                    $saveOutLocal = $outLocalStr;
                    $saveOutUtc = $outUtcStr;
                    $saveOutSource = 'auto_checkout_regular';
                    $effectiveMode = $regPolicy;

                    if ($holiday !== null) {
                        $earlyMins = 0;
                        $newStatus = 'holiday';
                    } elseif ($weeklyOff === 'full') {
                        $earlyMins = 0;
                        $newStatus = 'weekly_off';
                    } else {
                        $earlyMins = hrms_calculate_early_exit_minutes($outLocalStr, $schedEndLocal, $thr['early_exit_grace_minutes'], (string)($row['shift_type'] ?? 'fixed'), $bizTz);
                        if ($regPolicy === 'cap_shift_end') {
                            if ($checkInTs >= $schedEndTs) {
                                $newStatus = 'incomplete';
                            } else {
                                $newStatus = hrms_determine_attendance_status($checkInUtcStr, $outUtcStr, $workedMins, $earlyMins, $policy, $row);
                            }
                        } elseif ($regPolicy === 'mark_half_day') {
                            $newStatus = 'half_day';
                        } else {
                            $newStatus = 'incomplete';
                        }
                    }
                }

                if (!$isIneligible) {
                    $approvedLeaveAuto = hrms_get_approved_leave_for_date($pdo, $empId, $attDate);
                    if ($approvedLeaveAuto !== null) {
                        $newStatus = !empty($approvedLeaveAuto['is_full_day']) ? 'on_leave' : 'half_leave';
                    }
                }

                $autoNote = $isIneligible
                    ? "Auto-checkout skipped full-day credit: staff no longer active/eligible on {$attDate}."
                    : "Auto-checkout processed by cron (policy: {$regPolicy}).";
                $combinedRemarks = !empty($locked['remarks']) ? ($locked['remarks'] . ' | ' . $autoNote) : $autoNote;

                $pdo->prepare(
                    "UPDATE hrms_attendance_records SET
                        check_out_at = ?, check_out_at_utc = ?, check_out_source = ?,
                        worked_minutes = ?, break_minutes = ?, regular_minutes = ?,
                        early_exit_minutes = ?, is_early_exit = ?,
                        is_auto_checked_out = 1,
                        attendance_status = ?, remarks = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([
                    $saveOutLocal, $saveOutUtc, $saveOutSource,
                    $workedMins, $breakMins, $workedMins,
                    $earlyMins, $earlyMins > 0 ? 1 : 0,
                    $newStatus, $combinedRemarks, $nowLocalStr, $recId,
                ]);

                if ($saveOutLocal !== null) {
                    hrms_record_raw_punch($pdo, [
                        'attendance_record_id' => $recId,
                        'employee_id'          => $empId,
                        'attendance_date'      => $attDate,
                        'punch_type'           => 'auto_checkout_regular',
                        'punch_source'         => 'cron_auto',
                        'punched_at'           => $saveOutLocal,
                        'punched_at_utc'       => $saveOutUtc,
                        'geofence_status'      => 'not_applicable',
                        'is_accepted'          => 1,
                        'idempotency_key'      => 'autoco:' . $recId,
                    ]);
                }

                $auditId = function_exists('hrms_log_audit') ? hrms_log_audit($pdo, [
                    'entity_type'    => 'hrms_attendance_records',
                    'entity_id'      => $recId,
                    'employee_id'    => $empId,
                    'actor_admin_id' => null,
                    'actor_username' => 'CRON_AUTO_CHECKOUT',
                    'actor_role'     => 'system',
                    'action_type'    => 'attendance_auto_checkout',
                    'before'         => ['attendance_status' => $locked['attendance_status'], 'is_auto_checked_out' => 0],
                    'after'          => ['attendance_status' => $newStatus, 'check_out_at_utc' => $saveOutUtc, 'worked_minutes' => $workedMins, 'is_auto_checked_out' => 1],
                    'reason'         => $autoNote,
                    'summary'        => ($row['full_name'] ?? 'Staff') . " auto-checked-out for {$attDate} ({$effectiveMode} -> {$newStatus})",
                ]) : null;

                hrms_record_attendance_event($pdo, [
                    'attendance_record_id' => $recId,
                    'employee_id'          => $empId,
                    'attendance_date'      => $attDate,
                    'event_type'           => 'AUTO_CHECKOUT',
                    'event_at_utc'         => $nowUtcStr,
                    'event_at_local'       => $nowLocalStr,
                    'business_timezone'    => $bizTz,
                    'actor_admin_id'       => null,
                    'actor_username'       => 'CRON_AUTO_CHECKOUT',
                    'source'               => 'auto_cron',
                    'idempotency_key'      => 'autoco_ev:' . $recId,
                    'audit_log_id'         => $auditId,
                    'metadata'             => [
                        'policy_mode'       => $regPolicy,
                        'effective_out_utc' => $saveOutUtc,
                        'worked_minutes'    => $workedMins,
                        'resulting_status'  => $newStatus,
                    ],
                ]);

                if (!empty($policy['notification_config']['notify_on_auto_checkout'])) {
                    hrms_notify_staff(
                        $pdo,
                        $empId,
                        $newStatus === 'incomplete' ? 'attendance' : 'attendance',
                        $newStatus === 'incomplete' ? 'attendance_incomplete' : 'auto_checkout_triggered',
                        ($newStatus === 'incomplete' ? 'Attendance Marked Incomplete' : 'Auto-Checkout Triggered') . " ({$attDate})",
                        "Shift for {$attDate} was processed by auto-checkout ({$regPolicy}). Status: " . strtoupper(str_replace('_', ' ', $newStatus)) . '. Submit regularization if needed.',
                        'hrms_attendance_records',
                        $recId,
                        'my-regularization.php',
                        'autoco_staff:' . $recId
                    );
                }

                // Notify authorized admins on incomplete/half-day exceptions
                if (in_array($newStatus, ['incomplete', 'half_day'], true)) {
                    hrms_notify_authorized_admins(
                        $pdo,
                        ['can_manage_attendance', 'can_regularize_attendance'],
                        'attendance',
                        'auto_checkout_exception',
                        'Auto-Checkout Exception (' . $attDate . ')',
                        ($row['full_name'] ?? 'Staff') . ' (' . ($row['emp_code'] ?? $empId) . ") missed manual checkout on {$attDate}; marked as " . str_replace('_', ' ', $newStatus) . '.',
                        'hrms_attendance_records',
                        $recId,
                        'hrms-attendance-register.php?attendance_date=' . rawurlencode($attDate),
                        'autoco_adm:' . $recId
                    );
                }

                $pdo->commit();
                $summary['processed']++;
                $summary['details'][] = ['record_id' => $recId, 'employee_id' => $empId, 'status' => $newStatus];
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $summary['errors']++;
                error_log("hrms_auto_checkout error rec#{$recId}: " . $e->getMessage());
            }
        }

        return $summary;
    }
}
