<?php
/**
 * PEPP ERP — HRMS Attendance Policies Service
 *
 * Manages configurable attendance, late arrival, early checkout, half-day, absence/LOP,
 * overtime, auto-checkout, regularization, payroll basis, and notification rules.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (!function_exists('hrms_default_notification_config')) {
    function hrms_default_notification_config(): array {
        return [
            'notify_on_leave_apply'      => true,
            'notify_on_leave_decision'   => true,
            'notify_on_overtime_apply'   => true,
            'notify_on_overtime_decision'=> true,
            'notify_on_regularization'   => true,
            'notify_on_auto_checkout'    => true,
            'notify_on_payroll_publish'  => true,
            'notify_on_salary_paid'      => true,
        ];
    }
}

if (!function_exists('hrms_get_active_expense_types')) {
    function hrms_get_active_expense_types(PDO $pdo): array {
        try {
            if (function_exists('pepp_table_exists') && !pepp_table_exists($pdo, 'expense_types')) {
                return ['Salary', 'HR & Payroll Expenses'];
            }
            $st = $pdo->query("SELECT name FROM expense_types WHERE status = 'active' ORDER BY name ASC");
            $list = $st ? $st->fetchAll(PDO::FETCH_COLUMN) : [];
            if (!in_array('Salary', $list, true)) {
                array_unshift($list, 'Salary');
            }
            return $list;
        } catch (Throwable $e) {
            return ['Salary', 'HR & Payroll Expenses'];
        }
    }
}

if (!function_exists('hrms_list_policies')) {
    function hrms_list_policies(PDO $pdo): array {
        $rows = $pdo->query(
            "SELECT p.*,
                (SELECT COUNT(*) FROM hrms_staff_profiles sp WHERE sp.policy_id = p.id) AS assigned_staff_count
             FROM hrms_policies p
             ORDER BY p.is_default DESC, CASE WHEN p.status='active' THEN 0 ELSE 1 END, p.policy_name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $defaults = hrms_default_notification_config();
        foreach ($rows as &$r) {
            $decoded = !empty($r['notification_config_json'])
                ? json_decode((string)$r['notification_config_json'], true)
                : [];
            $r['notification_config'] = array_merge($defaults, is_array($decoded) ? $decoded : []);
        }
        unset($r);
        return $rows;
    }
}

if (!function_exists('hrms_save_policy')) {
    function hrms_save_policy(PDO $pdo, array $input): array {
        $id = !empty($input['id']) ? (int)$input['id'] : 0;
        $name = trim((string)($input['policy_name'] ?? ''));
        $desc = trim((string)($input['description'] ?? ''));
        $isDefault = !empty($input['is_default']) ? 1 : 0;
        $rawStatus = trim((string)($input['status'] ?? 'active'));
        $status = in_array($rawStatus, ['active', 'inactive'], true) ? $rawStatus : 'active';

        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('Policy Name is required (max 150 characters).');
        }
        if ($isDefault === 1 && $status !== 'active') {
            throw new InvalidArgumentException('Default attendance policy must be active.');
        }

        $dup = $pdo->prepare("SELECT id FROM hrms_policies WHERE LOWER(TRIM(policy_name)) = LOWER(TRIM(?)) AND id != ? LIMIT 1");
        $dup->execute([$name, $id]);
        if ($dup->fetchColumn()) {
            throw new InvalidArgumentException("Attendance policy \"{$name}\" already exists.");
        }

        // 1. Late Arrival
        $lateGrace = (int)($input['late_grace_minutes'] ?? 15);
        $lateAllowed = (int)($input['late_allowed_per_month'] ?? 3);
        $repeatedLate = (int)($input['repeated_late_threshold'] ?? 3);
        $lateConv = trim((string)($input['late_conversion_mode'] ?? 'half_day'));
        $lateDedType = trim((string)($input['late_deduction_type'] ?? 'none'));
        $lateDedVal = round((float)($input['late_deduction_value'] ?? 0), 2);
        $lateMaxDed = round((float)($input['late_max_monthly_deduction'] ?? 0), 2);

        if ($lateGrace < 0 || $lateGrace > 240 || $lateAllowed < 0 || $lateAllowed > 31 || $repeatedLate < 1 || $repeatedLate > 31) {
            throw new InvalidArgumentException('Invalid late arrival grace or threshold bounds.');
        }
        if (!in_array($lateConv, ['none', 'half_day', 'deduction'], true)) {
            throw new InvalidArgumentException('Invalid late conversion mode.');
        }
        if (!in_array($lateDedType, ['none', 'fixed', 'per_minute', 'day_fraction'], true)) {
            throw new InvalidArgumentException('Invalid late deduction type.');
        }
        if ($lateDedVal < 0 || $lateMaxDed < 0) {
            throw new InvalidArgumentException('Deduction amounts cannot be negative.');
        }
        if ($lateMaxDed > 0 && $lateDedVal > $lateMaxDed && $lateDedType === 'fixed') {
            throw new InvalidArgumentException('Fixed late deduction value cannot exceed maximum monthly deduction cap.');
        }

        // 2. Early Checkout & Half/Full Day Thresholds
        $earlyGrace = (int)($input['early_exit_grace_minutes'] ?? 10);
        $earlyMinWork = (int)($input['early_exit_min_work_minutes'] ?? 240);
        $earlyHalfThreshold = (int)($input['early_exit_half_day_threshold_minutes'] ?? 240);
        $earlyDedType = trim((string)($input['early_exit_deduction_type'] ?? 'none'));
        $earlyDedVal = round((float)($input['early_exit_deduction_value'] ?? 0), 2);
        $halfDayMin = (int)($input['half_day_min_minutes'] ?? 240);
        $fullDayMin = (int)($input['full_day_min_minutes'] ?? 420);
        $halfDayRatio = round((float)($input['half_day_deduction_ratio'] ?? 0.50), 2);

        if ($earlyGrace < 0 || $earlyGrace > 240 || $earlyMinWork < 0 || $earlyHalfThreshold < 0 || $earlyDedVal < 0) {
            throw new InvalidArgumentException('Invalid early checkout rule values.');
        }
        if (!in_array($earlyDedType, ['none', 'fixed', 'per_minute', 'day_fraction'], true)) {
            throw new InvalidArgumentException('Invalid early checkout deduction type.');
        }
        if ($halfDayMin < 30 || $halfDayMin > $fullDayMin || $fullDayMin > 960) {
            throw new InvalidArgumentException('Half-day minimum minutes must be between 30 and Full-day minimum minutes.');
        }
        if ($halfDayRatio < 0 || $halfDayRatio > 1.0) {
            throw new InvalidArgumentException('Half-day deduction ratio must be between 0.00 and 1.00.');
        }

        // 3. Absence & LOP
        $autoAbsent = !empty($input['auto_absent_enabled']) ? 1 : 0;
        $absentLopRatio = round((float)($input['absent_lop_ratio'] ?? 1.00), 2);
        $exclHolidays = !empty($input['exclude_holidays_from_lop']) ? 1 : 0;
        $exclWeeklyOff = !empty($input['exclude_weekly_offs_from_lop']) ? 1 : 0;
        if ($absentLopRatio < 0 || $absentLopRatio > 2.0) {
            throw new InvalidArgumentException('Absent LOP ratio must be between 0.00 and 2.00.');
        }

        // 4. Overtime
        $otEnabled = !empty($input['overtime_enabled']) ? 1 : 0;
        $otMin = (int)($input['overtime_min_minutes'] ?? 30);
        $otMaxDaily = (int)($input['overtime_max_daily_minutes'] ?? 240);
        $otMaxMonthly = (int)($input['overtime_max_monthly_minutes'] ?? 2400);
        $otMult = round((float)($input['overtime_rate_multiplier'] ?? 1.50), 2);
        $otAutoGrace = (int)($input['overtime_auto_checkout_grace_minutes'] ?? 15);

        if ($otMin < 0 || $otMaxDaily < $otMin || $otMaxMonthly < $otMaxDaily) {
            throw new InvalidArgumentException('Overtime minimum/daily/monthly limits are inconsistent.');
        }
        if ($otMult < 1.0 || $otMult > 5.0 || $otAutoGrace < 0 || $otAutoGrace > 180) {
            throw new InvalidArgumentException('Overtime multiplier (1.0-5.0) or grace period (0-180 min) out of range.');
        }

        // 5. Auto-checkout & Regularization
        $autoDelay = (int)($input['auto_checkout_delay_minutes'] ?? 60);
        $regAutoPolicy = trim((string)($input['regular_auto_checkout_policy'] ?? 'cap_shift_end'));
        $otAutoPolicy = trim((string)($input['overtime_auto_checkout_policy'] ?? 'cap_approved_end'));
        $regWindow = (int)($input['regularization_window_days'] ?? 7);
        $regReqApp = array_key_exists('regularization_require_approval', $input)
            ? (!empty($input['regularization_require_approval']) ? 1 : 0)
            : (!empty($input['_form_submit']) ? 0 : 1);
        $regReqEvid = !empty($input['regularization_require_evidence']) ? 1 : 0;

        if ($autoDelay < 0 || $autoDelay > 720 || $regWindow < 0 || $regWindow > 90) {
            throw new InvalidArgumentException('Auto-checkout delay (0-720 min) or regularization window (0-90 days) out of range.');
        }
        if (!in_array($regAutoPolicy, ['flag_only', 'cap_shift_end', 'mark_half_day', 'mark_incomplete'], true)) {
            throw new InvalidArgumentException('Invalid regular auto-checkout policy.');
        }
        if (!in_array($otAutoPolicy, ['cap_approved_end', 'flag_only'], true)) {
            throw new InvalidArgumentException('Invalid overtime auto-checkout policy.');
        }

        // 6. Payroll Calculation Basis, Expense Type & Notification Config
        $payrollBasis = trim((string)($input['payroll_calc_basis'] ?? 'calendar_days'));
        if (!in_array($payrollBasis, ['calendar_days', 'working_days', 'fixed_30'], true)) {
            throw new InvalidArgumentException('Invalid payroll calculation basis.');
        }
        $expType = trim((string)($input['default_expense_type'] ?? 'Salary'));
        if ($expType === '' || mb_strlen($expType) > 150) {
            $expType = 'Salary';
        }
        $allowedExp = hrms_get_active_expense_types($pdo);
        if (!in_array($expType, $allowedExp, true)) {
            throw new InvalidArgumentException("Selected expense category \"{$expType}\" is not an active expense type.");
        }

        $notifCfg = [];
        foreach (array_keys(hrms_default_notification_config()) as $nk) {
            $notifCfg[$nk] = !empty($input['notif'][$nk]);
        }
        $notifJson = json_encode($notifCfg, JSON_UNESCAPED_UNICODE);

        // Optional Phase 3 Policy Extensions (persist only when full Migration #71 schema is installed)
        $hasPhase3Cols = function_exists('hrms_phase3_schema_ready') && hrms_phase3_schema_ready($pdo);
        $bizTz = trim((string)($input['business_timezone'] ?? 'Asia/Kolkata'));
        if ($bizTz === '') {
            $bizTz = 'Asia/Kolkata';
        }
        if (!in_array($bizTz, timezone_identifiers_list(), true)) {
            throw new InvalidArgumentException('Invalid Business Timezone identifier.');
        }
        $breakEnabled = !empty($input['break_tracking_enabled']) ? 1 : 0;
        $paidBreaks = !empty($input['paid_breaks']) ? 1 : 0;
        $maxBreakMinsRaw = $input['max_break_minutes'] ?? 60;
        if (!is_numeric($maxBreakMinsRaw) || (int)$maxBreakMinsRaw < 0 || (int)$maxBreakMinsRaw > 480) {
            throw new InvalidArgumentException('Max Break Minutes must be between 0 and 480.');
        }
        $maxBreakMins = (int)$maxBreakMinsRaw;
        $allowSelfReg = !empty($input['allow_self_regularization_approval']) ? 1 : 0;
        $gpsTimeoutRaw = $input['gps_timeout_ms'] ?? 15000;
        $gpsMaxAgeRaw = $input['gps_max_age_ms'] ?? 30000;
        $gpsMaxAccRaw = $input['gps_max_accuracy_meters'] ?? 150;
        if (!is_numeric($gpsTimeoutRaw) || (int)$gpsTimeoutRaw < 3000 || (int)$gpsTimeoutRaw > 60000) {
            throw new InvalidArgumentException('GPS Timeout must be between 3000ms and 60000ms.');
        }
        if (!is_numeric($gpsMaxAgeRaw) || (int)$gpsMaxAgeRaw < 0 || (int)$gpsMaxAgeRaw > 120000) {
            throw new InvalidArgumentException('GPS Max Age must be between 0ms and 120000ms.');
        }
        if (!is_numeric($gpsMaxAccRaw) || (int)$gpsMaxAccRaw < 10 || (int)$gpsMaxAccRaw > 5000) {
            throw new InvalidArgumentException('GPS Max Accuracy threshold must be between 10m and 5000m.');
        }
        $gpsTimeoutMs = (int)$gpsTimeoutRaw;
        $gpsMaxAgeMs = (int)$gpsMaxAgeRaw;
        $gpsMaxAcc = (int)$gpsMaxAccRaw;

        $before = null;
        if ($id > 0) {
            $oldSt = $pdo->prepare("SELECT * FROM hrms_policies WHERE id = ? LIMIT 1");
            $oldSt->execute([$id]);
            $before = $oldSt->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new RuntimeException('Attendance policy not found.');
            }
        }

        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if ($id > 0 && (int)($before['is_default'] ?? 0) === 1 && ($isDefault === 0 || $status !== 'active')) {
                $otherDefSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_policies WHERE is_default = 1 AND status = 'active' AND id != ?" . hrms_for_update_clause($pdo));
                $otherDefSt->execute([$id]);
                if ((int)$otherDefSt->fetchColumn() === 0) {
                    throw new InvalidArgumentException('Cannot remove or deactivate the sole active default attendance policy. Mark another active policy as default first.');
                }
            }
            if ($isDefault === 1) {
                $pdo->exec("UPDATE hrms_policies SET is_default = 0");
            }

            $params = [
                $name, $desc ?: null, $isDefault,
                $lateGrace, $lateAllowed, $repeatedLate, $lateConv, $lateDedType, $lateDedVal, $lateMaxDed,
                $earlyGrace, $earlyMinWork, $earlyHalfThreshold, $earlyDedType, $earlyDedVal,
                $halfDayMin, $fullDayMin, $halfDayRatio,
                $autoAbsent, $absentLopRatio, $exclHolidays, $exclWeeklyOff,
                $otEnabled, $otMin, $otMaxDaily, $otMaxMonthly, $otMult, $otAutoGrace,
                $autoDelay, $regAutoPolicy, $otAutoPolicy, $regWindow, $regReqApp, $regReqEvid,
                $payrollBasis, $expType, $notifJson, $status,
            ];

            if ($id > 0) {
                $extraSetSql = $hasPhase3Cols
                    ? ", business_timezone = ?, break_tracking_enabled = ?, paid_breaks = ?, max_break_minutes = ?, allow_self_regularization_approval = ?, gps_timeout_ms = ?, gps_max_age_ms = ?, gps_max_accuracy_meters = ?"
                    : "";
                $extraParams = $hasPhase3Cols
                    ? [$bizTz, $breakEnabled, $paidBreaks, $maxBreakMins, $allowSelfReg, $gpsTimeoutMs, $gpsMaxAgeMs, $gpsMaxAcc]
                    : [];
                $sql = "UPDATE hrms_policies SET
                    policy_name = ?, description = ?, is_default = ?,
                    late_grace_minutes = ?, late_allowed_per_month = ?, repeated_late_threshold = ?,
                    late_conversion_mode = ?, late_deduction_type = ?, late_deduction_value = ?, late_max_monthly_deduction = ?,
                    early_exit_grace_minutes = ?, early_exit_min_work_minutes = ?, early_exit_half_day_threshold_minutes = ?,
                    early_exit_deduction_type = ?, early_exit_deduction_value = ?,
                    half_day_min_minutes = ?, full_day_min_minutes = ?, half_day_deduction_ratio = ?,
                    auto_absent_enabled = ?, absent_lop_ratio = ?, exclude_holidays_from_lop = ?, exclude_weekly_offs_from_lop = ?,
                    overtime_enabled = ?, overtime_min_minutes = ?, overtime_max_daily_minutes = ?, overtime_max_monthly_minutes = ?,
                    overtime_rate_multiplier = ?, overtime_auto_checkout_grace_minutes = ?,
                    auto_checkout_delay_minutes = ?, regular_auto_checkout_policy = ?, overtime_auto_checkout_policy = ?,
                    regularization_window_days = ?, regularization_require_approval = ?, regularization_require_evidence = ?,
                    payroll_calc_basis = ?, default_expense_type = ?, notification_config_json = ?, status = ?{$extraSetSql},
                    updated_by_admin_id = ?, updated_at = ?
                 WHERE id = ?";
                $pdo->prepare($sql)->execute(array_merge($params, $extraParams, [$actor['admin_id'], $now, $id]));
                $savedId = $id;
            } else {
                $extraColsSql = $hasPhase3Cols
                    ? ", business_timezone, break_tracking_enabled, paid_breaks, max_break_minutes, allow_self_regularization_approval, gps_timeout_ms, gps_max_age_ms, gps_max_accuracy_meters"
                    : "";
                $extraParams = $hasPhase3Cols
                    ? [$bizTz, $breakEnabled, $paidBreaks, $maxBreakMins, $allowSelfReg, $gpsTimeoutMs, $gpsMaxAgeMs, $gpsMaxAcc]
                    : [];
                $sql = "INSERT INTO hrms_policies (
                    policy_name, description, is_default,
                    late_grace_minutes, late_allowed_per_month, repeated_late_threshold,
                    late_conversion_mode, late_deduction_type, late_deduction_value, late_max_monthly_deduction,
                    early_exit_grace_minutes, early_exit_min_work_minutes, early_exit_half_day_threshold_minutes,
                    early_exit_deduction_type, early_exit_deduction_value,
                    half_day_min_minutes, full_day_min_minutes, half_day_deduction_ratio,
                    auto_absent_enabled, absent_lop_ratio, exclude_holidays_from_lop, exclude_weekly_offs_from_lop,
                    overtime_enabled, overtime_min_minutes, overtime_max_daily_minutes, overtime_max_monthly_minutes,
                    overtime_rate_multiplier, overtime_auto_checkout_grace_minutes,
                    auto_checkout_delay_minutes, regular_auto_checkout_policy, overtime_auto_checkout_policy,
                    regularization_window_days, regularization_require_approval, regularization_require_evidence,
                    payroll_calc_basis, default_expense_type, notification_config_json, status{$extraColsSql},
                    created_by_admin_id, updated_by_admin_id, created_at, updated_at
                ) VALUES (" . implode(',', array_fill(0, count($params) + count($extraParams) + 4, '?')) . ")";
                $pdo->prepare($sql)->execute(array_merge($params, $extraParams, [$actor['admin_id'], $actor['admin_id'], $now, $now]));
                $savedId = (int)$pdo->lastInsertId();
            }

            $stNew = $pdo->prepare("SELECT * FROM hrms_policies WHERE id = ? LIMIT 1");
            $stNew->execute([$savedId]);
            $after = $stNew->fetch(PDO::FETCH_ASSOC);

            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_policies',
                'entity_id'   => $savedId,
                'action_type' => $id > 0 ? 'attendance_policy_updated' : 'attendance_policy_created',
                'before'      => $before,
                'after'       => $after,
                'summary'     => ($id > 0 ? 'Updated' : 'Created') . " attendance policy \"{$name}\"",
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
            return $after ?: ['id' => $savedId];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
