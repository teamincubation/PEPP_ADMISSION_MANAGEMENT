<?php
/**
 * PEPP ERP — HRMS Attendance Regularization Workflow Service (Phase 3)
 *
 * Reuses `hrms_regularization_requests`. Staff never mutate attendance directly.
 * Preserves original timestamps and rejected history; creates immutable events,
 * audit logs, and dual staff/admin notifications.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

require_once __DIR__ . '/hrms_attendance_service.php';

if (!function_exists('hrms_regularization_request_types')) {
    function hrms_regularization_request_types(): array {
        return [
            'missed_checkin'        => 'Missed Check-In Correction',
            'missed_checkout'       => 'Missed Check-Out Correction',
            'wrong_time'            => 'Incorrect Check-In / Check-Out Time',
            'geofence_exception'    => 'Geofence / Off-Site Exception',
            'auto_checkout_dispute' => 'Auto-Checkout Time Dispute',
        ];
    }
}

if (!function_exists('hrms_submit_regularization_request')) {
    function hrms_submit_regularization_request(PDO $pdo, int $admin_id, array $input, ?DateTimeImmutable $overrideNowUtc = null): array {
        if (!hrms_phase3_schema_ready($pdo)) {
            throw new RuntimeException('Attendance schema Migration #71 is not installed.', 503);
        }
        foreach (['attendance_date', 'request_type', 'reason', 'requested_check_in', 'requested_check_out', 'evidence_reference', 'evidence_path'] as $sKey) {
            if (array_key_exists($sKey, $input) && $input[$sKey] !== null && !is_scalar($input[$sKey])) {
                throw new InvalidArgumentException("Invalid non-scalar input for {$sKey}.", 422);
            }
        }
        $nowUtc = hrms_now_utc($overrideNowUtc);
        $preTz = function_exists('hrms_resolve_admin_business_timezone') ? hrms_resolve_admin_business_timezone($pdo, $admin_id) : 'Asia/Kolkata';
        $todayCheck = $nowUtc->setTimezone(hrms_safe_timezone($preTz))->format('Y-m-d');
        $profilePre = get_attendance_staff_profile($pdo, $admin_id, $todayCheck);
        if (!$profilePre) {
            throw new RuntimeException('Only active attendance-eligible staff can submit regularization requests.', 403);
        }
        $empId = (int)$profilePre['employee_id'];

        // Rate-limit outside punch/regularization transaction so invalid attempts consume quota
        hrms_check_and_increment_rate_limit($pdo, 'adm:' . $admin_id, 'regularization', 10, 60, $nowUtc);

        $attDate = hrms_normalize_date((string)($input['attendance_date'] ?? ''), true, 'Attendance Date');
        $reqType = trim((string)($input['request_type'] ?? ''));
        if (!array_key_exists($reqType, hrms_regularization_request_types())) {
            throw new InvalidArgumentException('Invalid regularization request type.', 422);
        }
        $reason = trim((string)($input['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) < 5 || mb_strlen($reason) > 2000) {
            throw new InvalidArgumentException('Please enter a clear reason (5 to 2000 characters).', 422);
        }
        $evidenceRaw = trim((string)($input['evidence_reference'] ?? ($input['evidence_path'] ?? '')));
        $evidence = $evidenceRaw !== '' ? substr($evidenceRaw, 0, 255) : null;

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles BEFORE any snapshot read / Lock 2 / Lock 3 (prevents MariaDB 1020 & AB-BA deadlocks)
            $pLock = $pdo->prepare(
                "SELECT sp.*, e.admin_id AS emp_admin_id, e.full_name, e.employee_id AS emp_code, e.status AS emp_status, e.department, e.application_for
                 FROM hrms_staff_profiles sp
                 INNER JOIN employees e ON e.id = sp.employee_id
                 WHERE sp.employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $pLock->execute([$empId]);
            $lockedSp = $pLock->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$lockedSp) {
                throw new RuntimeException('Only active attendance-eligible staff can submit regularization requests.', 403);
            }

            $policy = hrms_resolve_employee_policy($pdo, $empId, $lockedSp);
            $bizTz = (string)($policy['business_timezone'] ?? $preTz);
            $tzObj = hrms_safe_timezone($bizTz);
            $nowLocalDate = $nowUtc->setTimezone($tzObj)->format('Y-m-d');
            $profile = get_attendance_staff_profile($pdo, $admin_id, $nowLocalDate);
            if (!$profile) {
                throw new RuntimeException('Only active attendance-eligible staff can submit regularization requests.', 403);
            }

            if ($attDate > $nowLocalDate) {
                throw new InvalidArgumentException('Regularization cannot be requested for a future date.', 422);
            }

            // Enforce configurable regularization window (days)
            $winDays = max(0, (int)($policy['regularization_window_days'] ?? 7));
            if ($winDays > 0) {
                $minDate = $nowUtc->setTimezone($tzObj)->modify('-' . $winDays . ' days')->format('Y-m-d');
                if ($attDate < $minDate) {
                    throw new InvalidArgumentException("Regularization requests are only permitted within the last {$winDays} days (since {$minDate}).", 422);
                }
            }

            if (!empty($policy['regularization_require_evidence']) && ($evidence === null || $evidence === '')) {
                throw new InvalidArgumentException('Supporting evidence / reference note is required by your attendance policy.', 422);
            }

            $shift = hrms_resolve_applicable_shift($pdo, $empId, $attDate, $bizTz);
            $isOvernight = $shift && !empty($shift['is_overnight']);

            $parseRegTime = static function (?string $raw, string $baseDate, bool $allowNextDay = false) use ($tzObj): ?string {
                $v = trim((string)$raw);
                if ($v === '') {
                    return null;
                }
                $v = str_replace('T', ' ', $v);
                if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $v)) {
                    $full = $baseDate . ' ' . (strlen($v) === 5 ? ($v . ':00') : $v);
                    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $full, $tzObj);
                    if (!$dt || $dt->format('Y-m-d H:i:s') !== $full) {
                        throw new InvalidArgumentException("Invalid time value '{$raw}'.", 422);
                    }
                    return $dt->format('Y-m-d H:i:s');
                }
                if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v)) {
                    $v .= ':00';
                }
                $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $v, $tzObj);
                if (!$dt || $dt->format('Y-m-d H:i:s') !== $v) {
                    throw new InvalidArgumentException("Invalid datetime '{$raw}'.", 422);
                }
                $dtDate = $dt->format('Y-m-d');
                $baseDt = DateTimeImmutable::createFromFormat('Y-m-d', $baseDate, $tzObj);
                $nextDate = $baseDt ? $baseDt->modify('+1 day')->format('Y-m-d') : date('Y-m-d', strtotime($baseDate . ' +1 day'));
                if ($dtDate !== $baseDate && !($allowNextDay && $dtDate === $nextDate)) {
                    throw new InvalidArgumentException("Requested timestamp must belong to shift date {$baseDate}" . ($allowNextDay ? " (or {$nextDate} for overnight shift)." : '.'), 422);
                }
                return $dt->format('Y-m-d H:i:s');
            };

            $reqInLocal = $parseRegTime((string)($input['requested_check_in'] ?? ''), $attDate, $isOvernight);
            $reqOutLocal = $parseRegTime((string)($input['requested_check_out'] ?? ''), $attDate, $isOvernight);

            $padTime = static function (?string $t): string {
                $s = trim((string)$t);
                if ($s === '') {
                    return '00:00:00';
                }
                if (preg_match('/^\d{2}:\d{2}$/', $s)) {
                    return $s . ':00';
                }
                return substr($s, 0, 8);
            };

            if ($reqInLocal !== null && $isOvernight && preg_match('/^\d{2}:\d{2}/', trim((string)($input['requested_check_in'] ?? '')))) {
                $shStart = $attDate . ' ' . $padTime((string)$shift['start_time']);
                $shEndSame = $attDate . ' ' . $padTime((string)$shift['end_time']);
                if ($reqInLocal < $shStart && $reqInLocal <= $shEndSame) {
                    $tmpDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $reqInLocal, $tzObj);
                    if ($tmpDt) {
                        $reqInLocal = $tmpDt->modify('+1 day')->format('Y-m-d H:i:s');
                    }
                }
            }

            if ($reqOutLocal !== null && $isOvernight && preg_match('/^\d{2}:\d{2}/', trim((string)($input['requested_check_out'] ?? '')))) {
                $cmpIn = $reqInLocal ?: ($attDate . ' ' . $padTime((string)$shift['start_time']));
                if ($reqOutLocal <= $cmpIn) {
                    $tmpDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $reqOutLocal, $tzObj);
                    if ($tmpDt) {
                        $reqOutLocal = $tmpDt->modify('+1 day')->format('Y-m-d H:i:s');
                    }
                }
            }

            if ($reqInLocal === null && $reqOutLocal === null) {
                throw new InvalidArgumentException('Provide at least a Requested Check-In time or Requested Check-Out time.', 422);
            }
            if ($reqType === 'missed_checkin' && $reqInLocal === null) {
                throw new InvalidArgumentException('Missed Check-In requests require a Requested Check-In time.', 422);
            }
            if (in_array($reqType, ['missed_checkout', 'auto_checkout_dispute'], true) && $reqOutLocal === null) {
                throw new InvalidArgumentException('Requested Check-Out time is required for ' . $reqType . ' requests.', 422);
            }

            $nowUtcStr = $nowUtc->format('Y-m-d H:i:s');
            $reqInUtcPre = $reqInLocal ? hrms_local_to_utc_str($reqInLocal, $bizTz) : null;
            $reqOutUtcPre = $reqOutLocal ? hrms_local_to_utc_str($reqOutLocal, $bizTz) : null;
            if (($reqInUtcPre !== null && $reqInUtcPre > $nowUtcStr) || ($reqOutUtcPre !== null && $reqOutUtcPre > $nowUtcStr)) {
                throw new InvalidArgumentException('Requested check-in/check-out timestamp cannot be in the future.', 422);
            }

            // Canonical Lock 2: hrms_attendance_records
            $recSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE employee_id = ? AND attendance_date = ? ORDER BY id DESC LIMIT 1" . hrms_for_update_clause($pdo));
            $recSt->execute([$empId, $attDate]);
            $rec = $recSt->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($rec && (int)($rec['payroll_locked'] ?? 0) === 1) {
                if (function_exists('hrms_log_audit')) {
                    hrms_log_audit($pdo, [
                        'entity_type' => 'hrms_attendance_records',
                        'entity_id'   => (int)$rec['id'],
                        'employee_id' => $empId,
                        'action_type' => 'payroll_lock_blocked',
                        'before'      => ['attendance_date' => $attDate, 'payroll_locked' => 1],
                        'reason'      => $reason,
                        'summary'     => "Blocked regularization submit on payroll-locked record #{$rec['id']}",
                    ]);
                }
                if ($ownTx) {
                    $pdo->commit();
                }
                throw new RuntimeException('Attendance record for this date is payroll-locked and cannot be regularized.', 409);
            }

            // Validate order of final effective timestamps
            $effInLocal = $reqInLocal ?? ($rec['check_in_at'] ?? null);
            $effOutLocal = $reqOutLocal ?? ($rec['check_out_at'] ?? null);
            if ($effOutLocal !== null && $effInLocal === null) {
                throw new InvalidArgumentException('A Check-In time must exist or be requested when requesting a Check-Out time.', 422);
            }
            $effInUtc = $effInLocal ? hrms_local_to_utc_str($effInLocal, $bizTz) : null;
            $effOutUtc = $effOutLocal ? hrms_local_to_utc_str($effOutLocal, $bizTz) : null;
            if ($effInUtc !== null && $effOutUtc !== null && strtotime($effOutUtc . ' UTC') <= strtotime($effInUtc . ' UTC')) {
                throw new InvalidArgumentException('Requested Check-Out time must be strictly after Check-In time.', 422);
            }

            // Prevent duplicate pending request for same employee + date (regardless of request_type)
            $dupSt = $pdo->prepare(
                "SELECT id FROM hrms_regularization_requests
                 WHERE employee_id = ? AND attendance_date = ? AND status = 'pending' LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $dupSt->execute([$empId, $attDate]);
            if ($dupSt->fetchColumn()) {
                throw new RuntimeException("You already have a pending regularization request for {$attDate}.", 409);
            }

            $reqInUtc = $reqInUtcPre;
            $reqOutUtc = $reqOutUtcPre;
            $nowLocalStr = $nowUtc->setTimezone($tzObj)->format('Y-m-d H:i:s');

            $pdo->prepare(
                "INSERT INTO hrms_regularization_requests (
                    employee_id, attendance_record_id, attendance_date, request_type,
                    requested_check_in, requested_check_in_utc,
                    requested_check_out, requested_check_out_utc,
                    original_check_in_at, original_check_out_at,
                    reason, evidence_path, status, created_at, updated_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)"
            )->execute([
                $empId,
                $rec ? (int)$rec['id'] : null,
                $attDate,
                $reqType,
                $reqInLocal,
                $reqInUtc,
                $reqOutLocal,
                $reqOutUtc,
                $rec ? $rec['check_in_at'] : null,
                $rec ? $rec['check_out_at'] : null,
                $reason,
                $evidence,
                $nowLocalStr,
                $nowLocalStr,
            ]);
            $reqId = (int)$pdo->lastInsertId();

            $auditId = function_exists('hrms_log_audit') ? hrms_log_audit($pdo, [
                'entity_type' => 'hrms_regularization_requests',
                'entity_id'   => $reqId,
                'employee_id' => $empId,
                'action_type' => 'regularization_submitted',
                'after'       => [
                    'attendance_date'     => $attDate,
                    'request_type'        => $reqType,
                    'requested_check_in'  => $reqInLocal,
                    'requested_check_out' => $reqOutLocal,
                ],
                'reason'      => $reason,
                'summary'     => ($profile['full_name'] ?? 'Staff') . " submitted {$reqType} regularization for {$attDate}",
            ]) : null;

            hrms_record_attendance_event($pdo, [
                'attendance_record_id' => $rec ? (int)$rec['id'] : null,
                'employee_id'          => $empId,
                'attendance_date'      => $attDate,
                'event_type'           => 'REGULARIZATION_SUBMITTED',
                'event_at_utc'         => $nowUtcStr,
                'event_at_local'       => $nowLocalStr,
                'business_timezone'    => $bizTz,
                'actor_admin_id'       => $admin_id,
                'actor_username'       => (string)($_SESSION['admin_username'] ?? $profile['full_name'] ?? 'Staff'),
                'source'               => 'regularization',
                'audit_log_id'         => $auditId,
                'metadata'             => [
                    'request_id'          => $reqId,
                    'request_type'        => $reqType,
                    'requested_check_in'  => $reqInLocal,
                    'requested_check_out' => $reqOutLocal,
                ],
            ]);

            // Notify staff + authorized reviewers
            hrms_notify_staff(
                $pdo,
                $empId,
                'regularization',
                'regularization_submitted',
                'Regularization Request Submitted (' . $attDate . ')',
                "Your {$reqType} regularization request #{$reqId} for {$attDate} has been submitted for approval.",
                'hrms_regularization_requests',
                $reqId,
                'my-regularization.php',
                'reg_sub_staff:' . $reqId
            );

            hrms_notify_authorized_admins(
                $pdo,
                ['can_regularize_attendance', 'can_manage_attendance'],
                'regularization',
                'regularization_pending_review',
                'Pending Regularization Request #' . $reqId,
                ($profile['full_name'] ?? 'Staff') . ' (' . ($profile['emp_code'] ?? $empId) . ") requested {$reqType} regularization for {$attDate}.",
                'hrms_regularization_requests',
                $reqId,
                'hrms-regularization-approvals.php',
                'reg_sub_adm:' . $reqId,
                $admin_id
            );

            if (empty($policy['regularization_require_approval'])) {
                hrms_review_regularization_request($pdo, $reqId, 'approve', 'Auto-approved per policy setting', $nowUtc, true);
            }

            $outSt = $pdo->prepare("SELECT * FROM hrms_regularization_requests WHERE id = ? LIMIT 1");
            $outSt->execute([$reqId]);
            $saved = $outSt->fetch(PDO::FETCH_ASSOC);

            if ($ownTx) {
                $pdo->commit();
            }
            return $saved ?: ['id' => $reqId];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_cancel_regularization_request')) {
    function hrms_cancel_regularization_request(PDO $pdo, int $request_id, int $admin_id, ?DateTimeImmutable $overrideNowUtc = null): array {
        if (!hrms_phase3_schema_ready($pdo)) {
            throw new RuntimeException('Attendance schema Migration #71 is not installed.', 503);
        }
        $nowUtc = hrms_now_utc($overrideNowUtc);
        $preTz = function_exists('hrms_resolve_admin_business_timezone') ? hrms_resolve_admin_business_timezone($pdo, $admin_id) : 'Asia/Kolkata';
        $profilePre = get_attendance_staff_profile($pdo, $admin_id, $nowUtc->setTimezone(hrms_safe_timezone($preTz))->format('Y-m-d'));
        if (!$profilePre) {
            throw new RuntimeException('Access denied.', 403);
        }
        $empId = (int)$profilePre['employee_id'];

        hrms_check_and_increment_rate_limit($pdo, 'adm:' . $admin_id, 'regularization', 10, 60, $nowUtc);

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles BEFORE Lock 3: hrms_regularization_requests
            $pLock = $pdo->prepare(
                "SELECT sp.* FROM hrms_staff_profiles sp
                 INNER JOIN employees e ON e.id = sp.employee_id
                 WHERE sp.employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $pLock->execute([$empId]);
            $lockedSp = $pLock->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$lockedSp) {
                throw new RuntimeException('Access denied.', 403);
            }
            $policy = hrms_resolve_employee_policy($pdo, $empId, $lockedSp);
            $bizTz = (string)($policy['business_timezone'] ?? $preTz);
            $tzObj = hrms_safe_timezone($bizTz);
            $profile = get_attendance_staff_profile($pdo, $admin_id, $nowUtc->setTimezone($tzObj)->format('Y-m-d'));
            if (!$profile) {
                throw new RuntimeException('Access denied.', 403);
            }

            // Canonical Lock 3: hrms_regularization_requests
            $st = $pdo->prepare("SELECT * FROM hrms_regularization_requests WHERE id = ? AND employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $st->execute([$request_id, $empId]);
            $req = $st->fetch(PDO::FETCH_ASSOC);
            if (!$req) {
                throw new RuntimeException('Regularization request not found.', 404);
            }
            if (($req['status'] ?? '') !== 'pending') {
                throw new RuntimeException('Only pending regularization requests can be cancelled.', 409);
            }

            $nowUtcStr = $nowUtc->format('Y-m-d H:i:s');
            $nowLocal = $nowUtc->setTimezone($tzObj)->format('Y-m-d H:i:s');
            $pdo->prepare("UPDATE hrms_regularization_requests SET status = 'cancelled', updated_at = ? WHERE id = ?")
                ->execute([$nowLocal, $request_id]);

            $auditId = function_exists('hrms_log_audit') ? hrms_log_audit($pdo, [
                'entity_type' => 'hrms_regularization_requests',
                'entity_id'   => $request_id,
                'employee_id' => $empId,
                'action_type' => 'regularization_cancelled',
                'before'      => ['status' => 'pending'],
                'after'       => ['status' => 'cancelled'],
                'summary'     => "Staff cancelled regularization request #{$request_id}",
            ]) : null;

            hrms_record_attendance_event($pdo, [
                'attendance_record_id' => !empty($req['attendance_record_id']) ? (int)$req['attendance_record_id'] : null,
                'employee_id'          => $empId,
                'attendance_date'      => (string)$req['attendance_date'],
                'event_type'           => 'REGULARIZATION_CANCELLED',
                'event_at_utc'         => $nowUtcStr,
                'event_at_local'       => $nowLocal,
                'business_timezone'    => $bizTz,
                'actor_admin_id'       => $admin_id,
                'actor_username'       => (string)($_SESSION['admin_username'] ?? $profile['full_name'] ?? 'Staff'),
                'source'               => 'regularization',
                'audit_log_id'         => $auditId,
                'metadata'             => ['request_id' => $request_id],
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
            $req['status'] = 'cancelled';
            $req['updated_at'] = $nowLocal;
            return $req;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_review_regularization_request')) {
    function hrms_review_regularization_request(
        PDO $pdo,
        int $request_id,
        string $decision,
        string $reviewer_remarks = '',
        ?DateTimeImmutable $overrideNowUtc = null,
        bool $systemAutoApprove = false
    ): array {
        if (!hrms_phase3_schema_ready($pdo)) {
            throw new RuntimeException('Attendance schema Migration #71 is not installed.', 503);
        }
        if (!$systemAutoApprove && !can_hrms_any(['can_regularize_attendance', 'can_manage_attendance'], $pdo)) {
            throw new RuntimeException('Access denied. Requires Approve Regularization permission.', 403);
        }
        $dec = strtolower(trim($decision));
        if (!in_array($dec, ['approve', 'approved', 'reject', 'rejected'], true)) {
            throw new InvalidArgumentException('Decision must be approve or reject.', 422);
        }
        $isApprove = in_array($dec, ['approve', 'approved'], true);
        $remarks = trim($reviewer_remarks);
        if (!$isApprove && $remarks === '') {
            throw new InvalidArgumentException('Reviewer remarks are required when rejecting a regularization request.', 422);
        }

        $nowUtc = hrms_now_utc($overrideNowUtc);
        $actor = function_exists('hrms_current_actor') ? hrms_current_actor() : ['admin_id' => null, 'username' => 'Admin', 'role' => 'admin'];
        $reviewerAdminId = (int)($actor['admin_id'] ?? 0);

        // Lightweight non-locking hint to acquire canonical lock order 1 -> 2 -> 3 without AB-BA deadlock or Error 1020
        $hintSt = $pdo->prepare("SELECT employee_id, attendance_record_id, attendance_date FROM hrms_regularization_requests WHERE id = ? LIMIT 1");
        $hintSt->execute([$request_id]);
        $hint = $hintSt->fetch(PDO::FETCH_ASSOC);
        if (!$hint) {
            throw new RuntimeException('Regularization request not found.', 404);
        }
        $hintEmpId = (int)$hint['employee_id'];
        $hintRecId = !empty($hint['attendance_record_id']) ? (int)$hint['attendance_record_id'] : 0;
        $hintAttDate = (string)$hint['attendance_date'];

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles
            $pLock = $pdo->prepare(
                "SELECT sp.*, e.admin_id AS emp_admin_id, e.full_name, e.employee_id AS emp_code, e.status AS emp_status, e.department, e.application_for
                 FROM hrms_staff_profiles sp
                 INNER JOIN employees e ON e.id = sp.employee_id
                 WHERE sp.employee_id = ? LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $pLock->execute([$hintEmpId]);
            $lockedSp = $pLock->fetch(PDO::FETCH_ASSOC) ?: null;

            // Canonical Lock 2: hrms_attendance_records
            $rec = null;
            if ($hintRecId > 0) {
                $rSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE id = ? LIMIT 1" . hrms_for_update_clause($pdo));
                $rSt->execute([$hintRecId]);
                $rec = $rSt->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if (!$rec && $hintAttDate !== '') {
                $rSt = $pdo->prepare("SELECT * FROM hrms_attendance_records WHERE employee_id = ? AND attendance_date = ? ORDER BY id DESC LIMIT 1" . hrms_for_update_clause($pdo));
                $rSt->execute([$hintEmpId, $hintAttDate]);
                $rec = $rSt->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            // Canonical Lock 3: hrms_regularization_requests
            $st = $pdo->prepare(
                "SELECT rr.*, e.admin_id AS emp_admin_id, e.full_name, e.employee_id AS emp_code, e.status AS emp_status, e.department, e.application_for
                 FROM hrms_regularization_requests rr
                 INNER JOIN employees e ON e.id = rr.employee_id
                 WHERE rr.id = ? LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $st->execute([$request_id]);
            $req = $st->fetch(PDO::FETCH_ASSOC);
            if (!$req) {
                throw new RuntimeException('Regularization request not found.', 404);
            }
            if (($req['status'] ?? '') !== 'pending') {
                throw new RuntimeException("This request has already been {$req['status']}.", 409);
            }

            $empId = (int)$req['employee_id'];
            $attDate = (string)$req['attendance_date'];
            if ($empId !== $hintEmpId || $attDate !== $hintAttDate) {
                throw new RuntimeException('Regularization request target changed concurrently. Please retry.', 409);
            }
            // Revalidate policy after locks 1 -> 2 -> 3 are held (prevents stale snapshot / Error 1020)
            $policy = hrms_resolve_employee_policy($pdo, $empId, $lockedSp);
            $bizTz = (string)($policy['business_timezone'] ?? 'Asia/Kolkata');
            $tzObj = hrms_safe_timezone($bizTz);

            // Prevent unauthorized self-approval unless policy allows AND actor is super_admin (or system policy auto-approval)
            $isSelf = $reviewerAdminId > 0 && (int)($req['emp_admin_id'] ?? 0) === $reviewerAdminId;
            if (!$systemAutoApprove && $isApprove && $isSelf) {
                $allowSelf = !empty($policy['allow_self_regularization_approval']) && ($actor['role'] === 'super_admin');
                if (!$allowSelf) {
                    throw new RuntimeException('Self-approval of attendance regularization is prohibited by policy.', 403);
                }
            }

            $nowUtcStr = $nowUtc->format('Y-m-d H:i:s');
            $nowLocalStr = $nowUtc->setTimezone($tzObj)->format('Y-m-d H:i:s');

            if (!$isApprove) {
                $pdo->prepare(
                    "UPDATE hrms_regularization_requests
                     SET status = 'rejected', reviewed_by_admin_id = ?, reviewed_at = ?, reviewer_remarks = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([$reviewerAdminId ?: null, $nowLocalStr, $remarks, $nowLocalStr, $request_id]);

                $auditId = function_exists('hrms_log_audit') ? hrms_log_audit($pdo, [
                    'entity_type' => 'hrms_regularization_requests',
                    'entity_id'   => $request_id,
                    'employee_id' => $empId,
                    'action_type' => 'regularization_rejected',
                    'before'      => ['status' => 'pending'],
                    'after'       => ['status' => 'rejected', 'reviewer_remarks' => $remarks],
                    'reason'      => $remarks,
                    'summary'     => "Rejected regularization #{$request_id} for {$req['full_name']} ({$attDate})",
                ]) : null;

                hrms_record_attendance_event($pdo, [
                    'attendance_record_id' => !empty($req['attendance_record_id']) ? (int)$req['attendance_record_id'] : null,
                    'employee_id'          => $empId,
                    'attendance_date'      => $attDate,
                    'event_type'           => 'REGULARIZATION_REJECTED',
                    'event_at_utc'         => $nowUtcStr,
                    'event_at_local'       => $nowLocalStr,
                    'business_timezone'    => $bizTz,
                    'actor_admin_id'       => $reviewerAdminId ?: null,
                    'actor_username'       => $actor['username'],
                    'source'               => 'regularization',
                    'audit_log_id'         => $auditId,
                    'metadata'             => ['request_id' => $request_id, 'reviewer_remarks' => $remarks],
                ]);

                hrms_notify_staff(
                    $pdo,
                    $empId,
                    'regularization',
                    'regularization_rejected',
                    'Regularization Rejected (' . $attDate . ')',
                    "Your regularization request #{$request_id} for {$attDate} was rejected. Remarks: {$remarks}",
                    'hrms_regularization_requests',
                    $request_id,
                    'my-regularization.php',
                    'reg_rej:' . $request_id
                );

                if ($ownTx) {
                    $pdo->commit();
                }
                return ['id' => $request_id, 'status' => 'rejected', 'reviewer_remarks' => $remarks];
            }

            // Approve: revalidate shift & locked attendance record state inside transaction after locks 1 -> 2 -> 3
            $shift = hrms_resolve_applicable_shift($pdo, $empId, $attDate, $bizTz);
            if (!$shift) {
                throw new RuntimeException('No active shift available to validate regularization timestamps.', 422);
            }
            $shiftId = (int)$shift['id'];

            if (!empty($req['attendance_record_id']) && !$rec) {
                throw new RuntimeException('The attendance record referenced by this regularization request was removed after submission. Reject this request and review manually.', 409);
            }
            if ($rec && (int)($rec['payroll_locked'] ?? 0) === 1) {
                if (function_exists('hrms_log_audit')) {
                    hrms_log_audit($pdo, [
                        'entity_type' => 'hrms_regularization_requests',
                        'entity_id'   => $request_id,
                        'employee_id' => $empId,
                        'action_type' => 'payroll_lock_blocked',
                        'before'      => ['attendance_date' => $attDate, 'payroll_locked' => 1],
                        'reason'      => $remarks,
                        'summary'     => "Blocked regularization approval #{$request_id} on payroll-locked record",
                    ]);
                }
                if ($ownTx) {
                    $pdo->commit();
                }
                throw new RuntimeException('Associated attendance record is payroll-locked.', 409);
            }

            // Stale-record snapshot guard: block approval if attendance record was created, removed, changed to leave, or manually edited after submission
            if (empty($req['attendance_record_id']) && $rec !== null) {
                throw new RuntimeException('An attendance record now exists for this date after the regularization request was submitted. Reject this request or review the current record.', 409);
            }
            if ($rec && in_array((string)($rec['attendance_status'] ?? ''), ['on_leave', 'half_leave'], true)) {
                throw new RuntimeException('Attendance record is marked as leave and cannot be overwritten by regularization approval.', 409);
            }
            if ($rec && (!empty($req['attendance_record_id']) || $req['original_check_in_at'] !== null || $req['original_check_out_at'] !== null
                || !empty($rec['check_in_at']) || !empty($rec['check_out_at']))) {
                if ((string)($rec['check_in_at'] ?? '') !== (string)($req['original_check_in_at'] ?? '')
                    || (string)($rec['check_out_at'] ?? '') !== (string)($req['original_check_out_at'] ?? '')) {
                    throw new RuntimeException('Attendance record changed after this regularization request was submitted. Reject this request or ask staff to resubmit.', 409);
                }
            }
            if ($rec && !empty($req['created_at'])) {
                $subEvId = 0;
                $subEvUtc = null;
                $subSt = $pdo->prepare(
                    "SELECT id, event_at_utc, metadata_json FROM hrms_attendance_events
                     WHERE employee_id = ? AND attendance_date = ? AND event_type = 'REGULARIZATION_SUBMITTED'
                     ORDER BY id DESC LIMIT 10"
                );
                $subSt->execute([$empId, $attDate]);
                foreach ($subSt->fetchAll(PDO::FETCH_ASSOC) as $se) {
                    $sMeta = !empty($se['metadata_json']) ? json_decode((string)$se['metadata_json'], true) : null;
                    if (is_array($sMeta) && (int)($sMeta['request_id'] ?? 0) === $request_id) {
                        $subEvId = (int)$se['id'];
                        $subEvUtc = (string)$se['event_at_utc'];
                        break;
                    }
                }
                $submittedUtc = $subEvUtc ?: hrms_local_to_utc_str((string)$req['created_at'], $bizTz);
                if ($subEvId > 0) {
                    $admCorrSt = $pdo->prepare(
                        "SELECT id FROM hrms_attendance_events
                         WHERE attendance_record_id = ? AND event_type = 'ADMIN_CORRECTION'
                           AND (event_at_utc > ? OR (event_at_utc = ? AND id > ?))
                         LIMIT 1"
                    );
                    $admCorrSt->execute([(int)$rec['id'], $submittedUtc, $submittedUtc, $subEvId]);
                } else {
                    $admCorrSt = $pdo->prepare(
                        "SELECT id FROM hrms_attendance_events
                         WHERE attendance_record_id = ? AND event_type = 'ADMIN_CORRECTION' AND event_at_utc > ?
                         LIMIT 1"
                    );
                    $admCorrSt->execute([(int)$rec['id'], $submittedUtc]);
                }
                if ($admCorrSt->fetchColumn()) {
                    throw new RuntimeException('An administrator updated this attendance record after the regularization request was submitted.', 409);
                }
            }

            $origIn = $req['original_check_in_at'] ?? ($rec ? $rec['check_in_at'] : null);
            $origOut = $req['original_check_out_at'] ?? ($rec ? $rec['check_out_at'] : null);

            $newInLocal = !empty($req['requested_check_in']) ? (string)$req['requested_check_in'] : $origIn;
            $newOutLocal = !empty($req['requested_check_out']) ? (string)$req['requested_check_out'] : $origOut;

            if ($newInLocal === null && $newOutLocal === null) {
                throw new InvalidArgumentException('Cannot approve a regularization without valid timestamps.', 422);
            }
            if ($newOutLocal !== null && $newInLocal === null) {
                throw new InvalidArgumentException('Check-In timestamp is required alongside Check-Out.', 422);
            }

            $newInUtc = $newInLocal ? hrms_local_to_utc_str($newInLocal, $bizTz) : null;
            $newOutUtc = $newOutLocal ? hrms_local_to_utc_str($newOutLocal, $bizTz) : null;
            if ($newInUtc !== null && $newOutUtc !== null && strtotime($newOutUtc . ' UTC') <= strtotime($newInUtc . ' UTC')) {
                throw new InvalidArgumentException('Requested Check-Out timestamp must be strictly after Check-In timestamp.', 422);
            }

            $thr = hrms_effective_thresholds($policy, $shift);
            $recId = $rec ? (int)$rec['id'] : 0;

            // Auto-close any open breaks when checkout timestamp is approved (Canonical Lock 4: hrms_attendance_breaks)
            if ($recId > 0 && $newOutUtc !== null) {
                $openBrkSt = $pdo->prepare("SELECT * FROM hrms_attendance_breaks WHERE attendance_record_id = ? AND break_ended_utc IS NULL" . hrms_for_update_clause($pdo));
                $openBrkSt->execute([$recId]);
                foreach ($openBrkSt->fetchAll(PDO::FETCH_ASSOC) as $ob) {
                    $clamped = hrms_clamp_break_end_timestamps($ob, $newOutLocal, $newOutUtc, $bizTz);
                    $pdo->prepare("UPDATE hrms_attendance_breaks SET break_ended_at = ?, break_ended_utc = ?, duration_minutes = ?, source = 'regularization', updated_at = ? WHERE id = ?")
                        ->execute([$clamped['break_ended_at'], $clamped['break_ended_utc'], $clamped['duration_minutes'], $nowLocalStr, (int)$ob['id']]);
                    hrms_record_attendance_event($pdo, [
                        'attendance_record_id' => $recId,
                        'employee_id'          => $empId,
                        'attendance_date'      => $attDate,
                        'event_type'           => 'BREAK_END',
                        'event_at_utc'         => $clamped['break_ended_utc'],
                        'event_at_local'       => $clamped['break_ended_at'],
                        'business_timezone'    => $bizTz,
                        'actor_admin_id'       => $reviewerAdminId ?: null,
                        'actor_username'       => $actor['username'],
                        'source'               => 'regularization',
                        'metadata'             => ['break_id' => (int)$ob['id'], 'duration_minutes' => $clamped['duration_minutes'], 'auto_closed_by' => 'regularization_approval'],
                    ]);
                }
            }

            $breakMins = $recId > 0 ? hrms_calculate_break_minutes($pdo, $recId) : 0;
            $workedMins = hrms_calculate_worked_minutes($newInUtc, $newOutUtc, $breakMins, $thr['paid_breaks'], $thr['max_break_minutes']);
            $schedStart = (string)($rec['scheduled_start_at'] ?? $shift['scheduled_start_at']);
            $schedEnd = (string)($rec['scheduled_end_at'] ?? $shift['scheduled_end_at']);
            $effProfile = $lockedSp ?: [
                'employee_id'     => $empId,
                'department'      => $req['department'] ?? '',
                'application_for' => $req['application_for'] ?? 'employee',
            ];
            $lateMins = hrms_calculate_late_minutes($newInLocal, $schedStart, $thr['late_grace_minutes'], (string)($shift['shift_type'] ?? 'fixed'), $bizTz);
            $holiday = function_exists('hrms_is_holiday_for_employee') ? hrms_is_holiday_for_employee($pdo, $effProfile, $attDate) : null;
            $weeklyOff = function_exists('hrms_is_weekly_off_for_employee') ? hrms_is_weekly_off_for_employee($pdo, $effProfile, $attDate) : null;
            if ($holiday !== null && $newInUtc !== null && $newOutUtc !== null) {
                $lateMins = 0;
                $earlyMins = 0;
                $newStatus = 'holiday';
            } elseif ($weeklyOff === 'full' && $newInUtc !== null && $newOutUtc !== null) {
                $lateMins = 0;
                $earlyMins = 0;
                $newStatus = 'weekly_off';
            } else {
                if ($holiday !== null || $weeklyOff === 'full') {
                    $lateMins = 0;
                }
                $earlyMins = hrms_calculate_early_exit_minutes($newOutLocal, $schedEnd, $thr['early_exit_grace_minutes'], (string)($shift['shift_type'] ?? 'fixed'), $bizTz);
                $newStatus = hrms_determine_attendance_status($newInUtc, $newOutUtc, $workedMins, $earlyMins, $policy, $shift);
            }

            if ($recId > 0) {
                $pdo->prepare(
                    "UPDATE hrms_attendance_records SET
                        check_in_at = ?, check_in_at_utc = ?,
                        check_out_at = ?, check_out_at_utc = ?,
                        check_in_source = CASE WHEN ? IS NOT NULL THEN 'regularization' ELSE check_in_source END,
                        check_out_source = CASE WHEN ? IS NOT NULL THEN 'regularization' ELSE check_out_source END,
                        worked_minutes = ?, break_minutes = ?, regular_minutes = ?,
                        late_minutes = ?, early_exit_minutes = ?,
                        is_late = ?, is_early_exit = ?,
                        is_auto_checked_out = CASE WHEN ? IS NOT NULL THEN 0 ELSE is_auto_checked_out END,
                        is_regularized = 1,
                        attendance_status = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([
                    $newInLocal, $newInUtc,
                    $newOutLocal, $newOutUtc,
                    $req['requested_check_in'], $req['requested_check_out'],
                    $workedMins, $breakMins, $workedMins,
                    $lateMins, $earlyMins,
                    $lateMins > 0 ? 1 : 0, $earlyMins > 0 ? 1 : 0,
                    $req['requested_check_out'],
                    $newStatus, $nowLocalStr, $recId,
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
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'regularization', ?, ?, 0, ?, 0, ?, ?, ?, ?, ?, 0, 1, 'exempt', 'exempt', ?, ?, ?)"
                )->execute([
                    $empId, $attDate, $bizTz, $shiftId, $shift['shift_assignment_id'] ?? null,
                    $schedStart, $schedEnd,
                    $newInLocal, $newInUtc, $newOutLocal, $newOutUtc,
                    $newOutLocal ? 'regularization' : null,
                    $workedMins, $workedMins,
                    $lateMins, $earlyMins, $newStatus,
                    $lateMins > 0 ? 1 : 0, $earlyMins > 0 ? 1 : 0,
                    'Created from approved regularization #' . $request_id,
                    $nowLocalStr, $nowLocalStr,
                ]);
                $recId = (int)$pdo->lastInsertId();
            }

            $pdo->prepare(
                "UPDATE hrms_regularization_requests
                 SET status = 'approved', attendance_record_id = ?,
                     original_check_in_at = COALESCE(original_check_in_at, ?),
                     original_check_out_at = COALESCE(original_check_out_at, ?),
                     reviewed_by_admin_id = ?, reviewed_at = ?, reviewer_remarks = ?, updated_at = ?
                 WHERE id = ?"
            )->execute([$recId, $origIn, $origOut, $systemAutoApprove ? null : ($reviewerAdminId ?: null), $nowLocalStr, $remarks ?: 'Approved', $nowLocalStr, $request_id]);

            $auditId = function_exists('hrms_log_audit') ? hrms_log_audit($pdo, [
                'entity_type' => 'hrms_regularization_requests',
                'entity_id'   => $request_id,
                'employee_id' => $empId,
                'action_type' => 'regularization_approved',
                'before'      => ['status' => 'pending', 'check_in_at' => $origIn, 'check_out_at' => $origOut],
                'after'       => ['status' => 'approved', 'check_in_at' => $newInLocal, 'check_out_at' => $newOutLocal, 'attendance_status' => $newStatus],
                'reason'      => $remarks ?: 'Approved',
                'summary'     => "Approved regularization #{$request_id} for {$req['full_name']} ({$attDate} -> {$newStatus})",
            ]) : null;

            hrms_record_attendance_event($pdo, [
                'attendance_record_id' => $recId,
                'employee_id'          => $empId,
                'attendance_date'      => $attDate,
                'event_type'           => 'REGULARIZATION_APPROVED',
                'event_at_utc'         => $nowUtcStr,
                'event_at_local'       => $nowLocalStr,
                'business_timezone'    => $bizTz,
                'actor_admin_id'       => $reviewerAdminId ?: null,
                'actor_username'       => $actor['username'],
                'source'               => 'regularization',
                'audit_log_id'         => $auditId,
                'metadata'             => [
                    'request_id'         => $request_id,
                    'original_check_in'  => $origIn,
                    'original_check_out' => $origOut,
                    'approved_check_in'  => $newInLocal,
                    'approved_check_out' => $newOutLocal,
                    'worked_minutes'     => $workedMins,
                    'attendance_status'  => $newStatus,
                    'reviewer_remarks'   => $remarks,
                ],
            ]);

            hrms_notify_staff(
                $pdo,
                $empId,
                'regularization',
                'regularization_approved',
                'Regularization Approved (' . $attDate . ')',
                "Your regularization request #{$request_id} for {$attDate} was approved. Updated status: " . strtoupper(str_replace('_', ' ', $newStatus)) . '.',
                'hrms_regularization_requests',
                $request_id,
                'my-attendance-history.php',
                'reg_app:' . $request_id
            );

            if ($ownTx) {
                $pdo->commit();
            }
            return [
                'id'                => $request_id,
                'status'            => 'approved',
                'attendance_record_id' => $recId,
                'attendance_status' => $newStatus,
                'worked_minutes'    => $workedMins,
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_list_regularization_requests')) {
    function hrms_list_regularization_requests(PDO $pdo, array $filters = [], int $page = 1, int $per_page = 20): array {
        $page = max(1, $page);
        $per_page = max(5, min(100, $per_page));
        $w = ['1=1'];
        $p = [];

        if (!empty($filters['employee_id'])) {
            $w[] = 'rr.employee_id = ?';
            $p[] = (int)$filters['employee_id'];
        }
        $status = trim((string)($filters['status'] ?? ''));
        if (in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
            $w[] = 'rr.status = ?';
            $p[] = $status;
        }
        $reqType = trim((string)($filters['request_type'] ?? ''));
        if ($reqType !== '') {
            $w[] = 'rr.request_type = ?';
            $p[] = $reqType;
        }
        if (!empty($filters['from_date'])) {
            $w[] = 'rr.attendance_date >= ?';
            $p[] = hrms_normalize_date((string)$filters['from_date'], false, 'From Date');
        }
        if (!empty($filters['to_date'])) {
            $w[] = 'rr.attendance_date <= ?';
            $p[] = hrms_normalize_date((string)$filters['to_date'], false, 'To Date');
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $w[] = '(e.employee_id LIKE ? OR e.full_name LIKE ? OR e.department LIKE ? OR rr.reason LIKE ?)';
            array_push($p, $like, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $w);
        $cntSt = $pdo->prepare(
            "SELECT COUNT(*) FROM hrms_regularization_requests rr INNER JOIN employees e ON e.id = rr.employee_id WHERE {$whereSql}"
        );
        $cntSt->execute($p);
        $total = (int)$cntSt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $per_page));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $per_page;

        $sql = "SELECT rr.*, e.employee_id AS emp_code, e.full_name, e.department, e.designation,
                       ar.check_in_at AS record_check_in_at, ar.check_out_at AS record_check_out_at, ar.attendance_status AS record_status,
                       rev.username AS reviewer_username
                FROM hrms_regularization_requests rr
                INNER JOIN employees e ON e.id = rr.employee_id
                LEFT JOIN hrms_attendance_records ar ON ar.id = rr.attendance_record_id
                LEFT JOIN admins rev ON rev.id = rr.reviewed_by_admin_id
                WHERE {$whereSql}
                ORDER BY CASE WHEN rr.status = 'pending' THEN 0 ELSE 1 END, rr.created_at DESC, rr.id DESC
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
