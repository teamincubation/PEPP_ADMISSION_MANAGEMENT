<?php
/**
 * PEPP ERP — HRMS Wave 2A Leave Balance, Anniversary Cycle & Ledger Engine
 *
 * Uses exact integer centi-day arithmetic (1.00 day = 100 units) to eliminate floating-point drift.
 * Enforces canonical locking order: hrms_staff_profiles -> hrms_leave_cycles -> hrms_leave_balances.
 * Reuses the 7 Migration #70 leave tables + hrms_staff_profiles.leave_policy_id & leave_cycle_anchor_date.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

require_once __DIR__ . '/hrms_auth.php';
require_once __DIR__ . '/hrms_leave_policy_service.php';
require_once __DIR__ . '/hrms_notification_service.php';

if (!function_exists('hrms_leave_to_units')) {
    function hrms_leave_to_units($days): int {
        return (int)round(((float)$days) * 100);
    }
}

if (!function_exists('hrms_leave_units_to_decimal')) {
    function hrms_leave_units_to_decimal(int $units): string {
        return number_format($units / 100, 2, '.', '');
    }
}

if (!function_exists('hrms_leave_units_to_float')) {
    function hrms_leave_units_to_float(int $units): float {
        return round($units / 100, 2);
    }
}

if (!function_exists('hrms_leave_paid_types')) {
    function hrms_leave_paid_types(): array {
        return ['L', 'CL', 'SL'];
    }
}

if (!function_exists('hrms_leave_all_types')) {
    function hrms_leave_all_types(): array {
        return [
            'L'   => 'Earned / Annual Leave (L)',
            'CL'  => 'Casual Leave (CL)',
            'SL'  => 'Sick Leave (SL)',
            'LWP' => 'Leave Without Pay (LWP)',
        ];
    }
}

if (!function_exists('hrms_leave_business_today')) {
    function hrms_leave_business_today(PDO $pdo, int $employee_id, ?DateTimeImmutable $overrideNowUtc = null): string {
        $tzName = 'Asia/Kolkata';
        if (function_exists('hrms_resolve_employee_policy')) {
            try {
                $pol = hrms_resolve_employee_policy($pdo, $employee_id);
                if (!empty($pol['business_timezone'])) {
                    $tzName = (string)$pol['business_timezone'];
                }
            } catch (Throwable $e) {
                $tzName = 'Asia/Kolkata';
            }
        }
        try {
            $tz = new DateTimeZone($tzName);
        } catch (Throwable $e) {
            $tz = new DateTimeZone('Asia/Kolkata');
        }
        $nowUtc = $overrideNowUtc
            ? $overrideNowUtc->setTimezone(new DateTimeZone('UTC'))
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        return $nowUtc->setTimezone($tz)->format('Y-m-d');
    }
}

if (!function_exists('hrms_load_employee_leave_profile')) {
    /**
     * Load authoritative employee + hrms_staff_profiles row for leave workflows.
     */
    function hrms_load_employee_leave_profile(PDO $pdo, int $employee_id, bool $forUpdate = false): ?array {
        if ($employee_id <= 0) {
            return null;
        }
        $sql = "SELECT
                    p.*,
                    e.id AS emp_pk_id,
                    e.employee_id AS emp_code,
                    e.admin_id,
                    e.full_name,
                    e.email,
                    e.department,
                    e.designation,
                    e.application_for,
                    e.joining_date,
                    e.internship_ends_on,
                    e.status AS employee_status
                FROM hrms_staff_profiles p
                INNER JOIN employees e ON e.id = p.employee_id
                WHERE p.employee_id = ?
                LIMIT 1" . ($forUpdate ? hrms_for_update_clause($pdo) : '');
        $st = $pdo->prepare($sql);
        $st->execute([$employee_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('hrms_resolve_employee_leave_policy')) {
    /**
     * Resolve employee's assigned leave policy strictly via `hrms_staff_profiles.leave_policy_id`,
     * falling back to the active default row in `hrms_leave_policies`.
     */
    function hrms_resolve_employee_leave_policy(PDO $pdo, array $profile): array {
        $policy = null;
        $assignedId = !empty($profile['leave_policy_id']) ? (int)$profile['leave_policy_id'] : 0;
        if ($assignedId > 0) {
            $st = $pdo->prepare("SELECT * FROM hrms_leave_policies WHERE id = ? AND status = 'active' LIMIT 1");
            $st->execute([$assignedId]);
            $policy = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$policy) {
            $stDef = $pdo->query("SELECT * FROM hrms_leave_policies WHERE is_default = 1 AND status = 'active' ORDER BY id ASC LIMIT 1");
            $policy = $stDef ? ($stDef->fetch(PDO::FETCH_ASSOC) ?: null) : null;
        }
        if (!$policy) {
            throw new RuntimeException('No active leave policy is assigned or configured as default. Contact Attendance Administrator.', 422);
        }

        $rSt = $pdo->prepare("SELECT * FROM hrms_leave_policy_rules WHERE leave_policy_id = ?");
        $rSt->execute([(int)$policy['id']]);
        $rules = [];
        foreach ($rSt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $lt = (string)$r['leave_type'];
            $rules[$lt] = $r;
        }
        $policy['rules'] = $rules;
        return $policy;
    }
}

if (!function_exists('hrms_resolve_employee_leave_anchor_date')) {
    /**
     * Authoritative anniversary cycle anchor: hrms_staff_profiles.leave_cycle_anchor_date,
     * falling back to employees.joining_date. Fails closed if neither is configured.
     */
    function hrms_resolve_employee_leave_anchor_date(array $profile): string {
        $rawAnchor = trim((string)($profile['leave_cycle_anchor_date'] ?? ''));
        if ($rawAnchor !== '' && $rawAnchor !== '0000-00-00') {
            return hrms_normalize_date($rawAnchor, true, 'Leave Cycle Anchor Date');
        }
        $rawJoin = trim((string)($profile['joining_date'] ?? ''));
        if ($rawJoin !== '' && $rawJoin !== '0000-00-00') {
            return hrms_normalize_date($rawJoin, true, 'Joining Date');
        }
        throw new RuntimeException('Joining date or leave cycle anchor date is not configured for this staff profile. Contact Attendance Administrator.', 422);
    }
}

if (!function_exists('hrms_count_completed_anniversary_months')) {
    /**
     * Count completed monthly milestones (0..12) within an anniversary cycle [cycleStart..cycleEnd] as of $asOfDate.
     * Clamps day-of-month for short months (e.g., Jan 31 -> Feb 28/29).
     */
    function hrms_count_completed_anniversary_months(string $cycleStart, string $cycleEnd, string $asOfDate): int {
        if ($asOfDate < $cycleStart) {
            return 0;
        }
        if ($asOfDate >= $cycleEnd) {
            return 12;
        }
        $tz = new DateTimeZone('Asia/Kolkata');
        $startDt = DateTimeImmutable::createFromFormat('!Y-m-d', $cycleStart, $tz);
        if (!$startDt) {
            return 0;
        }
        $startYear = (int)$startDt->format('Y');
        $startMonth = (int)$startDt->format('m');
        $startDay = (int)$startDt->format('d');

        $completed = 0;
        for ($m = 1; $m <= 12; $m++) {
            $totalMonths = ($startYear * 12) + ($startMonth - 1) + $m;
            $y = (int)floor($totalMonths / 12);
            $mo = ($totalMonths % 12) + 1;
            $daysInMo = (int)DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-01', $y, $mo), $tz)->format('t');
            $d = min($startDay, $daysInMo);
            $milestone = ($m === 12) ? $cycleEnd : sprintf('%04d-%02d-%02d', $y, $mo, $d);
            if ($milestone <= $asOfDate) {
                $completed = $m;
            } else {
                break;
            }
        }
        return $completed;
    }
}

if (!function_exists('hrms_leave_compute_available_units')) {
    /**
     * Single source of truth for balance calculation in exact centi-day units:
     * available = opening + carry_forward_in + accrued + adjusted - used_paid - encashed - pending_reserved
     */
    function hrms_leave_compute_available_units(array $balRow): int {
        return hrms_leave_to_units($balRow['opening_balance'] ?? 0)
             + hrms_leave_to_units($balRow['carry_forward_in'] ?? 0)
             + hrms_leave_to_units($balRow['accrued'] ?? 0)
             + hrms_leave_to_units($balRow['adjusted'] ?? 0)
             - hrms_leave_to_units($balRow['used_paid'] ?? 0)
             - hrms_leave_to_units($balRow['encashed'] ?? 0)
             - hrms_leave_to_units($balRow['pending_reserved'] ?? 0);
    }
}

if (!function_exists('hrms_leave_insert_ledger_entry')) {
    function hrms_leave_insert_ledger_entry(PDO $pdo, array $entry): int {
        $now = date('Y-m-d H:i:s');
        $st = $pdo->prepare(
            "INSERT INTO hrms_leave_ledger (
                cycle_id, employee_id, leave_type, entry_type,
                days_delta, balance_after, reference_type, reference_id,
                remarks, actor_admin_id, created_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $st->execute([
            (int)$entry['cycle_id'],
            (int)$entry['employee_id'],
            (string)$entry['leave_type'],
            (string)$entry['entry_type'],
            hrms_leave_units_to_decimal((int)$entry['days_delta_units']),
            hrms_leave_units_to_decimal((int)$entry['balance_after_units']),
            isset($entry['reference_type']) ? substr((string)$entry['reference_type'], 0, 50) : null,
            isset($entry['reference_id']) && $entry['reference_id'] !== null ? (int)$entry['reference_id'] : null,
            isset($entry['remarks']) ? trim((string)$entry['remarks']) : null,
            isset($entry['actor_admin_id']) && $entry['actor_admin_id'] !== null ? (int)$entry['actor_admin_id'] : null,
            $now,
        ]);
        return (int)$pdo->lastInsertId();
    }
}

if (!function_exists('hrms_ensure_leave_cycle_for_date')) {
    /**
     * Idempotently ensure the employee's joining-anniversary leave cycle and L/CL/SL balance rows
     * exist for `$reference_date`, applying configured opening entitlement, carry-forward from the
     * immediately preceding cycle, and any due monthly accruals up to `$todayLocal` without duplicates.
     *
     * Respects canonical lock order (Lock 1: hrms_staff_profiles -> Lock 2: hrms_leave_cycles -> hrms_leave_balances).
     */
    function hrms_ensure_leave_cycle_for_date(
        PDO $pdo,
        int $employee_id,
        string $reference_date,
        ?DateTimeImmutable $overrideNowUtc = null
    ): array {
        $refDate = hrms_normalize_date($reference_date, true, 'Reference Date');
        $todayLocal = hrms_leave_business_today($pdo, $employee_id, $overrideNowUtc);

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles
            $profile = hrms_load_employee_leave_profile($pdo, $employee_id, true);
            if (!$profile) {
                throw new RuntimeException('Staff HRMS profile not found.', 404);
            }
            $policy = hrms_resolve_employee_leave_policy($pdo, $profile);
            $anchorDate = hrms_resolve_employee_leave_anchor_date($profile);
            $anniv = hrms_compute_anniversary_cycle($anchorDate, $refDate);
            $cycleStart = $anniv['cycle_start_date'];
            $cycleEnd = $anniv['cycle_end_date'];

            // Canonical Lock 2a: hrms_leave_cycles
            $cSt = $pdo->prepare(
                "SELECT * FROM hrms_leave_cycles
                 WHERE employee_id = ? AND cycle_start_date = ?
                 LIMIT 1" . hrms_for_update_clause($pdo)
            );
            $cSt->execute([$employee_id, $cycleStart]);
            $cycle = $cSt->fetch(PDO::FETCH_ASSOC) ?: null;

            $now = date('Y-m-d H:i:s');
            $actor = hrms_current_actor();
            $actorAdminId = $actor['admin_id'] ?? null;

            if (!$cycle) {
                $insC = $pdo->prepare(
                    "INSERT INTO hrms_leave_cycles (
                        employee_id, leave_policy_id, cycle_start_date, cycle_end_date, status, created_at, updated_at
                     ) VALUES (?, ?, ?, ?, 'active', ?, ?)"
                );
                $insC->execute([$employee_id, (int)$policy['id'], $cycleStart, $cycleEnd, $now, $now]);
                $cycleId = (int)$pdo->lastInsertId();
                $cSt->execute([$employee_id, $cycleStart]);
                $cycle = $cSt->fetch(PDO::FETCH_ASSOC);
            } else {
                $cycleId = (int)$cycle['id'];
            }

            // Look up immediately preceding cycle (if any) for carry-forward on newly created balance rows
            $prevCycleEnd = DateTimeImmutable::createFromFormat('!Y-m-d', $cycleStart, new DateTimeZone('Asia/Kolkata'))
                ->modify('-1 day')->format('Y-m-d');
            $prevBalMap = [];
            $prevCSt = $pdo->prepare(
                "SELECT id FROM hrms_leave_cycles
                 WHERE employee_id = ? AND cycle_end_date = ?
                 LIMIT 1"
            );
            $prevCSt->execute([$employee_id, $prevCycleEnd]);
            $prevCycleId = (int)$prevCSt->fetchColumn();
            if ($prevCycleId > 0) {
                $pbSt = $pdo->prepare("SELECT * FROM hrms_leave_balances WHERE cycle_id = ? ORDER BY leave_type ASC");
                $pbSt->execute([$prevCycleId]);
                foreach ($pbSt->fetchAll(PDO::FETCH_ASSOC) as $pb) {
                    $prevBalMap[(string)$pb['leave_type']] = $pb;
                }
            }

            // Ensure all 3 paid leave balance rows exist (locked in alphabetical leave_type order: CL, L, SL)
            $orderedTypes = ['CL', 'L', 'SL'];
            $balances = [];

            foreach ($orderedTypes as $lt) {
                $rule = $policy['rules'][$lt] ?? null;
                $ruleActive = is_array($rule) && (($rule['status'] ?? 'active') === 'active');
                $entUnits = $ruleActive ? max(0, hrms_leave_to_units($rule['annual_entitlement'] ?? 0)) : 0;
                $accMethod = $ruleActive ? (string)($rule['accrual_method'] ?? 'annual_upfront') : 'annual_upfront';
                $monthlyUnits = $ruleActive ? max(0, hrms_leave_to_units($rule['monthly_accrual_days'] ?? 0)) : 0;
                if ($accMethod === 'monthly_accrual' && $entUnits > 0 && $monthlyUnits <= 0) {
                    $monthlyUnits = (int)round($entUnits / 12);
                }
                $allowCf = $ruleActive && !empty($rule['allow_carry_forward']);
                $maxCfUnits = $allowCf ? max(0, hrms_leave_to_units($rule['max_carry_forward'] ?? 0)) : 0;
                $maxCapUnits = $ruleActive ? max(0, hrms_leave_to_units($rule['max_balance_cap'] ?? 0)) : 0;

                // Lock existing balance row if present
                $bSt = $pdo->prepare(
                    "SELECT * FROM hrms_leave_balances
                     WHERE cycle_id = ? AND leave_type = ?
                     LIMIT 1" . hrms_for_update_clause($pdo)
                );
                $bSt->execute([$cycleId, $lt]);
                $bal = $bSt->fetch(PDO::FETCH_ASSOC) ?: null;

                if (!$bal) {
                    // Carry forward from immediately preceding cycle ONLY where configured
                    $cfUnits = 0;
                    if ($allowCf && $maxCfUnits > 0 && isset($prevBalMap[$lt])) {
                        $prevNetUnused = max(0, hrms_leave_compute_available_units($prevBalMap[$lt]));
                        $cfUnits = min($prevNetUnused, $maxCfUnits);
                        if ($maxCapUnits > 0) {
                            $cfUnits = min($cfUnits, $maxCapUnits);
                        }
                    }

                    // Opening balance for annual_upfront
                    $openingUnits = 0;
                    if ($ruleActive && $accMethod === 'annual_upfront' && $entUnits > 0) {
                        $openingUnits = $entUnits;
                        if ($maxCapUnits > 0) {
                            $openingUnits = max(0, min($openingUnits, $maxCapUnits - $cfUnits));
                        }
                    }

                    // Monthly accrual earned up to todayLocal
                    $accruedUnits = 0;
                    if ($ruleActive && $accMethod === 'monthly_accrual' && $entUnits > 0 && $monthlyUnits > 0) {
                        $completedMonths = hrms_count_completed_anniversary_months($cycleStart, $cycleEnd, $todayLocal);
                        $targetAccrued = min($entUnits, $completedMonths * $monthlyUnits);
                        if ($maxCapUnits > 0) {
                            $targetAccrued = max(0, min($targetAccrued, $maxCapUnits - $cfUnits - $openingUnits));
                        }
                        $accruedUnits = $targetAccrued;
                    }

                    $availUnits = $openingUnits + $cfUnits + $accruedUnits;
                    $pdo->prepare(
                        "INSERT INTO hrms_leave_balances (
                            cycle_id, employee_id, leave_type,
                            opening_balance, carry_forward_in, accrued, adjusted,
                            used_paid, encashed, pending_reserved, available_balance, updated_at
                         ) VALUES (?, ?, ?, ?, ?, ?, 0.00, 0.00, 0.00, 0.00, ?, ?)"
                    )->execute([
                        $cycleId,
                        $employee_id,
                        $lt,
                        hrms_leave_units_to_decimal($openingUnits),
                        hrms_leave_units_to_decimal($cfUnits),
                        hrms_leave_units_to_decimal($accruedUnits),
                        hrms_leave_units_to_decimal($availUnits),
                        $now,
                    ]);

                    $runningAfter = 0;
                    if ($cfUnits > 0) {
                        $runningAfter += $cfUnits;
                        hrms_leave_insert_ledger_entry($pdo, [
                            'cycle_id'            => $cycleId,
                            'employee_id'         => $employee_id,
                            'leave_type'          => $lt,
                            'entry_type'          => 'carry_forward',
                            'days_delta_units'    => $cfUnits,
                            'balance_after_units' => $runningAfter,
                            'reference_type'      => 'cycle_carry_forward',
                            'reference_id'        => $prevCycleId > 0 ? $prevCycleId : $cycleId,
                            'remarks'             => "Carry-forward from prior cycle ({$prevCycleEnd}) under policy {$policy['policy_code']}",
                            'actor_admin_id'      => $actorAdminId,
                        ]);
                    }
                    if ($openingUnits > 0) {
                        $runningAfter += $openingUnits;
                        hrms_leave_insert_ledger_entry($pdo, [
                            'cycle_id'            => $cycleId,
                            'employee_id'         => $employee_id,
                            'leave_type'          => $lt,
                            'entry_type'          => 'opening',
                            'days_delta_units'    => $openingUnits,
                            'balance_after_units' => $runningAfter,
                            'reference_type'      => 'cycle_init',
                            'reference_id'        => $cycleId,
                            'remarks'             => "Annual upfront opening entitlement ({$cycleStart} to {$cycleEnd}, policy {$policy['policy_code']})",
                            'actor_admin_id'      => $actorAdminId,
                        ]);
                    }
                    if ($accruedUnits > 0) {
                        $runningAfter += $accruedUnits;
                        $completedMonths = hrms_count_completed_anniversary_months($cycleStart, $cycleEnd, $todayLocal);
                        hrms_leave_insert_ledger_entry($pdo, [
                            'cycle_id'            => $cycleId,
                            'employee_id'         => $employee_id,
                            'leave_type'          => $lt,
                            'entry_type'          => 'accrual',
                            'days_delta_units'    => $accruedUnits,
                            'balance_after_units' => $runningAfter,
                            'reference_type'      => 'monthly_accrual',
                            'reference_id'        => $cycleId,
                            'remarks'             => "Monthly accrual credited ({$completedMonths} completed month(s) in cycle {$cycleStart}..{$cycleEnd})",
                            'actor_admin_id'      => $actorAdminId,
                        ]);
                    }

                    $bSt->execute([$cycleId, $lt]);
                    $bal = $bSt->fetch(PDO::FETCH_ASSOC);
                } elseif ($ruleActive && $accMethod === 'monthly_accrual' && $entUnits > 0 && $monthlyUnits > 0 && (($cycle['status'] ?? 'active') === 'active')) {
                    // Idempotent incremental monthly accrual catch-up as new anniversary months complete
                    $completedMonths = hrms_count_completed_anniversary_months($cycleStart, $cycleEnd, $todayLocal);
                    $curAccrued = hrms_leave_to_units($bal['accrued']);
                    $curAvail = hrms_leave_compute_available_units($bal);
                    $targetAccrued = min($entUnits, $completedMonths * $monthlyUnits);
                    if ($targetAccrued > $curAccrued) {
                        $delta = $targetAccrued - $curAccrued;
                        if ($maxCapUnits > 0) {
                            $headroom = max(0, $maxCapUnits - ($curAvail + hrms_leave_to_units($bal['pending_reserved'])));
                            $delta = min($delta, $headroom);
                        }
                        if ($delta > 0) {
                            $newAccrued = $curAccrued + $delta;
                            $bal['accrued'] = hrms_leave_units_to_decimal($newAccrued);
                            $newAvail = hrms_leave_compute_available_units($bal);
                            $pdo->prepare(
                                "UPDATE hrms_leave_balances
                                 SET accrued = ?, available_balance = ?, updated_at = ?
                                 WHERE id = ?"
                            )->execute([
                                hrms_leave_units_to_decimal($newAccrued),
                                hrms_leave_units_to_decimal($newAvail),
                                $now,
                                (int)$bal['id'],
                            ]);
                            hrms_leave_insert_ledger_entry($pdo, [
                                'cycle_id'            => $cycleId,
                                'employee_id'         => $employee_id,
                                'leave_type'          => $lt,
                                'entry_type'          => 'accrual',
                                'days_delta_units'    => $delta,
                                'balance_after_units' => $newAvail,
                                'reference_type'      => 'monthly_accrual',
                                'reference_id'        => $cycleId,
                                'remarks'             => "Monthly accrual catch-up ({$completedMonths} completed month(s) in cycle {$cycleStart}..{$cycleEnd})",
                                'actor_admin_id'      => $actorAdminId,
                            ]);
                            $bSt->execute([$cycleId, $lt]);
                            $bal = $bSt->fetch(PDO::FETCH_ASSOC);
                        }
                    }
                }

                $balances[$lt] = $bal;
            }

            if ($ownTx) {
                $pdo->commit();
            }

            return [
                'cycle'       => $cycle,
                'policy'      => $policy,
                'anchor_date' => $anchorDate,
                'balances'    => [
                    'L'  => $balances['L'],
                    'CL' => $balances['CL'],
                    'SL' => $balances['SL'],
                ],
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_leave_balance_lock_row')) {
    /**
     * Lock a single hrms_leave_balances row FOR UPDATE inside an active transaction.
     */
    function hrms_leave_balance_lock_row(PDO $pdo, int $cycle_id, string $leave_type): array {
        if (!in_array($leave_type, hrms_leave_paid_types(), true)) {
            throw new InvalidArgumentException("Invalid paid leave type '{$leave_type}'.", 422);
        }
        $st = $pdo->prepare(
            "SELECT * FROM hrms_leave_balances
             WHERE cycle_id = ? AND leave_type = ?
             LIMIT 1" . hrms_for_update_clause($pdo)
        );
        $st->execute([$cycle_id, $leave_type]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException("Leave balance record not initialized for cycle #{$cycle_id} ({$leave_type}).", 409);
        }
        return $row;
    }
}

if (!function_exists('hrms_leave_balance_reserve')) {
    /**
     * Atomically reserve paid days in `pending_reserved` on request submission.
     * Caller MUST hold active transaction and Canonical Lock 1 (hrms_staff_profiles).
     */
    function hrms_leave_balance_reserve(PDO $pdo, int $cycle_id, string $leave_type, int $paid_units): array {
        if ($paid_units <= 0 || $leave_type === 'LWP') {
            return ['reserved_units' => 0];
        }
        $bal = hrms_leave_balance_lock_row($pdo, $cycle_id, $leave_type);
        $availBefore = hrms_leave_compute_available_units($bal);
        if ($paid_units > $availBefore) {
            throw new RuntimeException(
                "Insufficient {$leave_type} balance to reserve " . hrms_leave_units_to_decimal($paid_units)
                . " day(s); only " . hrms_leave_units_to_decimal(max(0, $availBefore)) . " day(s) available.",
                409
            );
        }
        $newPending = hrms_leave_to_units($bal['pending_reserved']) + $paid_units;
        $bal['pending_reserved'] = hrms_leave_units_to_decimal($newPending);
        $availAfter = hrms_leave_compute_available_units($bal);
        if ($availAfter < 0) {
            throw new RuntimeException("Reservation would create a negative {$leave_type} balance.", 409);
        }
        $pdo->prepare(
            "UPDATE hrms_leave_balances
             SET pending_reserved = ?, available_balance = ?, updated_at = ?
             WHERE id = ?"
        )->execute([
            hrms_leave_units_to_decimal($newPending),
            hrms_leave_units_to_decimal($availAfter),
            date('Y-m-d H:i:s'),
            (int)$bal['id'],
        ]);
        return [
            'balance_id'       => (int)$bal['id'],
            'reserved_units'   => $paid_units,
            'pending_reserved' => hrms_leave_units_to_decimal($newPending),
            'available_after'  => hrms_leave_units_to_decimal($availAfter),
        ];
    }
}

if (!function_exists('hrms_leave_balance_release_reservation')) {
    /**
     * Atomically release held `pending_reserved` on valid cancellation or rejection.
     * Guards against duplicate release (throws 409 if pending_reserved < paid_units).
     */
    function hrms_leave_balance_release_reservation(PDO $pdo, int $cycle_id, string $leave_type, int $paid_units): array {
        if ($paid_units <= 0 || $leave_type === 'LWP') {
            return ['released_units' => 0];
        }
        $bal = hrms_leave_balance_lock_row($pdo, $cycle_id, $leave_type);
        $curPending = hrms_leave_to_units($bal['pending_reserved']);
        if ($curPending < $paid_units) {
            throw new RuntimeException(
                "Cannot release " . hrms_leave_units_to_decimal($paid_units)
                . " day(s) from {$leave_type} pending_reserved (" . hrms_leave_units_to_decimal($curPending) . " held). Possible duplicate release blocked.",
                409
            );
        }
        $newPending = $curPending - $paid_units;
        $bal['pending_reserved'] = hrms_leave_units_to_decimal($newPending);
        $availAfter = hrms_leave_compute_available_units($bal);
        $pdo->prepare(
            "UPDATE hrms_leave_balances
             SET pending_reserved = ?, available_balance = ?, updated_at = ?
             WHERE id = ?"
        )->execute([
            hrms_leave_units_to_decimal($newPending),
            hrms_leave_units_to_decimal($availAfter),
            date('Y-m-d H:i:s'),
            (int)$bal['id'],
        ]);
        return [
            'balance_id'       => (int)$bal['id'],
            'released_units'   => $paid_units,
            'pending_reserved' => hrms_leave_units_to_decimal($newPending),
            'available_after'  => hrms_leave_units_to_decimal($availAfter),
        ];
    }
}

if (!function_exists('hrms_leave_balance_reconcile_reservation')) {
    /**
     * OD-W2A-1: Atomically reconcile reservation delta when an employee edits & resubmits a `returned` request.
     * Supports same leave type, different leave type, or switching to/from LWP with deterministic lock order.
     */
    function hrms_leave_balance_reconcile_reservation(
        PDO $pdo,
        int $old_cycle_id,
        string $old_leave_type,
        int $old_paid_units,
        int $new_cycle_id,
        string $new_leave_type,
        int $new_paid_units
    ): void {
        $sameBucket = ($old_cycle_id === $new_cycle_id) && ($old_leave_type === $new_leave_type);
        if ($sameBucket) {
            if ($old_leave_type === 'LWP' || ($old_paid_units === 0 && $new_paid_units === 0)) {
                return;
            }
            $delta = $new_paid_units - $old_paid_units;
            if ($delta === 0) {
                return;
            }
            if ($delta > 0) {
                hrms_leave_balance_reserve($pdo, $new_cycle_id, $new_leave_type, $delta);
            } else {
                hrms_leave_balance_release_reservation($pdo, $old_cycle_id, $old_leave_type, -$delta);
            }
            return;
        }

        // Different cycle or leave type: lock in deterministic (cycle_id ASC, leave_type ASC) order first
        $targets = [];
        if ($old_paid_units > 0 && in_array($old_leave_type, hrms_leave_paid_types(), true)) {
            $targets[] = [$old_cycle_id, $old_leave_type];
        }
        if ($new_paid_units > 0 && in_array($new_leave_type, hrms_leave_paid_types(), true)) {
            $targets[] = [$new_cycle_id, $new_leave_type];
        }
        usort($targets, static function (array $a, array $b): int {
            return ($a[0] !== $b[0]) ? ($a[0] <=> $b[0]) : strcmp($a[1], $b[1]);
        });
        foreach ($targets as $t) {
            hrms_leave_balance_lock_row($pdo, $t[0], $t[1]);
        }

        if ($old_paid_units > 0 && in_array($old_leave_type, hrms_leave_paid_types(), true)) {
            hrms_leave_balance_release_reservation($pdo, $old_cycle_id, $old_leave_type, $old_paid_units);
        }
        if ($new_paid_units > 0 && in_array($new_leave_type, hrms_leave_paid_types(), true)) {
            hrms_leave_balance_reserve($pdo, $new_cycle_id, $new_leave_type, $new_paid_units);
        }
    }
}

if (!function_exists('hrms_leave_balance_consume_reservation')) {
    /**
     * Atomically convert `pending_reserved` -> `used_paid` on request approval and write immutable ledger rows.
     * Guards against duplicate consumption and records separate LWP ledger row when lwp_units > 0.
     */
    function hrms_leave_balance_consume_reservation(
        PDO $pdo,
        int $cycle_id,
        int $employee_id,
        string $leave_type,
        int $paid_units,
        int $lwp_units,
        int $request_id,
        ?int $actor_admin_id,
        string $remarks
    ): array {
        $result = ['paid_ledger_id' => null, 'lwp_ledger_id' => null, 'available_after' => null];
        $now = date('Y-m-d H:i:s');

        if ($paid_units > 0 && in_array($leave_type, hrms_leave_paid_types(), true)) {
            $bal = hrms_leave_balance_lock_row($pdo, $cycle_id, $leave_type);
            $curPending = hrms_leave_to_units($bal['pending_reserved']);
            if ($curPending < $paid_units) {
                throw new RuntimeException(
                    "Cannot consume " . hrms_leave_units_to_decimal($paid_units)
                    . " day(s) of {$leave_type}: only " . hrms_leave_units_to_decimal($curPending)
                    . " day(s) reserved. Duplicate consumption blocked.",
                    409
                );
            }
            $newPending = $curPending - $paid_units;
            $newUsed = hrms_leave_to_units($bal['used_paid']) + $paid_units;
            $bal['pending_reserved'] = hrms_leave_units_to_decimal($newPending);
            $bal['used_paid'] = hrms_leave_units_to_decimal($newUsed);
            $availAfter = hrms_leave_compute_available_units($bal);
            if ($availAfter < 0) {
                throw new RuntimeException("Approval would result in negative {$leave_type} balance.", 409);
            }

            $pdo->prepare(
                "UPDATE hrms_leave_balances
                 SET pending_reserved = ?, used_paid = ?, available_balance = ?, updated_at = ?
                 WHERE id = ?"
            )->execute([
                hrms_leave_units_to_decimal($newPending),
                hrms_leave_units_to_decimal($newUsed),
                hrms_leave_units_to_decimal($availAfter),
                $now,
                (int)$bal['id'],
            ]);

            $result['paid_ledger_id'] = hrms_leave_insert_ledger_entry($pdo, [
                'cycle_id'            => $cycle_id,
                'employee_id'         => $employee_id,
                'leave_type'          => $leave_type,
                'entry_type'          => 'leave_debit',
                'days_delta_units'    => -$paid_units,
                'balance_after_units' => $availAfter,
                'reference_type'      => 'leave_request',
                'reference_id'        => $request_id,
                'remarks'             => $remarks,
                'actor_admin_id'      => $actor_admin_id,
            ]);
            $result['available_after'] = hrms_leave_units_to_decimal($availAfter);
        }

        if ($lwp_units > 0) {
            $result['lwp_ledger_id'] = hrms_leave_insert_ledger_entry($pdo, [
                'cycle_id'            => $cycle_id,
                'employee_id'         => $employee_id,
                'leave_type'          => 'LWP',
                'entry_type'          => 'leave_debit',
                'days_delta_units'    => -$lwp_units,
                'balance_after_units' => 0,
                'reference_type'      => 'leave_request',
                'reference_id'        => $request_id,
                'remarks'             => "Approved LWP component (" . hrms_leave_units_to_decimal($lwp_units) . " day(s)) for Leave Request #{$request_id}",
                'actor_admin_id'      => $actor_admin_id,
            ]);
        }

        return $result;
    }
}

if (!function_exists('hrms_leave_balance_reverse_consumption')) {
    /**
     * Atomically reverse `used_paid` on authorized revocation of an approved leave and write immutable ledger rows.
     */
    function hrms_leave_balance_reverse_consumption(
        PDO $pdo,
        int $cycle_id,
        int $employee_id,
        string $leave_type,
        int $paid_units,
        int $lwp_units,
        int $request_id,
        ?int $actor_admin_id,
        string $reason
    ): array {
        $result = ['paid_ledger_id' => null, 'lwp_ledger_id' => null, 'available_after' => null];
        $now = date('Y-m-d H:i:s');

        if ($paid_units > 0 && in_array($leave_type, hrms_leave_paid_types(), true)) {
            $bal = hrms_leave_balance_lock_row($pdo, $cycle_id, $leave_type);
            $curUsed = hrms_leave_to_units($bal['used_paid']);
            if ($curUsed < $paid_units) {
                throw new RuntimeException(
                    "Cannot reverse " . hrms_leave_units_to_decimal($paid_units)
                    . " day(s) of {$leave_type}: only " . hrms_leave_units_to_decimal($curUsed)
                    . " day(s) recorded as used. Duplicate reversal blocked.",
                    409
                );
            }
            $newUsed = $curUsed - $paid_units;
            $bal['used_paid'] = hrms_leave_units_to_decimal($newUsed);
            $availAfter = hrms_leave_compute_available_units($bal);

            $pdo->prepare(
                "UPDATE hrms_leave_balances
                 SET used_paid = ?, available_balance = ?, updated_at = ?
                 WHERE id = ?"
            )->execute([
                hrms_leave_units_to_decimal($newUsed),
                hrms_leave_units_to_decimal($availAfter),
                $now,
                (int)$bal['id'],
            ]);

            $result['paid_ledger_id'] = hrms_leave_insert_ledger_entry($pdo, [
                'cycle_id'            => $cycle_id,
                'employee_id'         => $employee_id,
                'leave_type'          => $leave_type,
                'entry_type'          => 'leave_reversal',
                'days_delta_units'    => $paid_units,
                'balance_after_units' => $availAfter,
                'reference_type'      => 'leave_request_revoke',
                'reference_id'        => $request_id,
                'remarks'             => "Revoked Leave Request #{$request_id}: {$reason}",
                'actor_admin_id'      => $actor_admin_id,
            ]);
            $result['available_after'] = hrms_leave_units_to_decimal($availAfter);
        }

        if ($lwp_units > 0) {
            $result['lwp_ledger_id'] = hrms_leave_insert_ledger_entry($pdo, [
                'cycle_id'            => $cycle_id,
                'employee_id'         => $employee_id,
                'leave_type'          => 'LWP',
                'entry_type'          => 'leave_reversal',
                'days_delta_units'    => $lwp_units,
                'balance_after_units' => 0,
                'reference_type'      => 'leave_request_revoke',
                'reference_id'        => $request_id,
                'remarks'             => "Revoked LWP component (" . hrms_leave_units_to_decimal($lwp_units) . " day(s)) for Leave Request #{$request_id}: {$reason}",
                'actor_admin_id'      => $actor_admin_id,
            ]);
        }

        return $result;
    }
}

if (!function_exists('hrms_admin_adjust_leave_balance')) {
    /**
     * Audited manual leave balance adjustment (`adjustment_credit` / `adjustment_debit`).
     * Strictly gated by `can_manage_attendance_settings` AND enforces OD-W2A-4 anti-self-adjustment guard.
     */
    function hrms_admin_adjust_leave_balance(
        PDO $pdo,
        int $employee_id,
        string $leave_type,
        string $direction,
        $daysRaw,
        string $reason,
        ?string $reference_date = null,
        ?DateTimeImmutable $overrideNowUtc = null
    ): array {
        if (!can_hrms('can_manage_attendance_settings', $pdo)) {
            throw new RuntimeException('Access denied. Requires Manage Attendance Settings permission for manual balance adjustments.', 403);
        }
        if (!function_exists('hrms_wave2a_schema_ready') || !hrms_wave2a_schema_ready($pdo)) {
            throw new RuntimeException('Leave Management schema Migration #72 is not installed.', 503);
        }

        $lt = strtoupper(trim($leave_type));
        if (!in_array($lt, hrms_leave_paid_types(), true)) {
            throw new InvalidArgumentException('Manual adjustments are only valid for paid leave types (L, CL, SL).', 422);
        }
        $dir = strtolower(trim($direction));
        if (!in_array($dir, ['credit', 'debit'], true)) {
            throw new InvalidArgumentException('Adjustment direction must be credit or debit.', 422);
        }
        if (!is_scalar($daysRaw) || !is_numeric(trim((string)$daysRaw))) {
            throw new InvalidArgumentException('Adjustment days must be a valid positive number.', 422);
        }
        $daysVal = round((float)$daysRaw, 2);
        $deltaUnits = hrms_leave_to_units($daysVal);
        if ($deltaUnits <= 0 || $deltaUnits > 36500) {
            throw new InvalidArgumentException('Adjustment days must be greater than 0 and at most 365.00.', 422);
        }
        if ($deltaUnits % 50 !== 0) {
            throw new InvalidArgumentException('Adjustment days must be in 0.50-day increments (e.g., 0.50, 1.00, 1.50).', 422);
        }
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5 || mb_strlen($cleanReason) > 500) {
            throw new InvalidArgumentException('A clear adjustment reason (5 to 500 characters) is mandatory.', 422);
        }

        $actor = hrms_current_actor();
        $actorAdminId = (int)($actor['admin_id'] ?? 0);
        if ($actorAdminId <= 0) {
            throw new RuntimeException('Authenticated administrator identity is required.', 403);
        }

        $refDate = ($reference_date !== null && trim($reference_date) !== '')
            ? hrms_normalize_date($reference_date, true, 'Reference Date')
            : hrms_leave_business_today($pdo, $employee_id, $overrideNowUtc);

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles
            $profile = hrms_load_employee_leave_profile($pdo, $employee_id, true);
            if (!$profile) {
                throw new RuntimeException('Target employee HRMS profile not found.', 404);
            }

            // OD-W2A-4: Prevent self-adjustment bypass for EVERY account, including Super Admin
            if (!empty($profile['admin_id']) && (int)$profile['admin_id'] === $actorAdminId) {
                throw new RuntimeException(
                    'Self-adjustment of your own leave balance is strictly prohibited for all accounts, including Super Admin.',
                    403
                );
            }

            $ensured = hrms_ensure_leave_cycle_for_date($pdo, $employee_id, $refDate, $overrideNowUtc);
            $cycleId = (int)$ensured['cycle']['id'];
            $bal = hrms_leave_balance_lock_row($pdo, $cycleId, $lt);

            $signedDelta = ($dir === 'credit') ? $deltaUnits : -$deltaUnits;
            $curAdjusted = hrms_leave_to_units($bal['adjusted']);
            $newAdjusted = $curAdjusted + $signedDelta;
            $beforeSnap = [
                'cycle_id'          => $cycleId,
                'leave_type'        => $lt,
                'adjusted'          => (string)$bal['adjusted'],
                'pending_reserved'  => (string)$bal['pending_reserved'],
                'used_paid'         => (string)$bal['used_paid'],
                'available_balance' => (string)$bal['available_balance'],
            ];

            $bal['adjusted'] = hrms_leave_units_to_decimal($newAdjusted);
            $availAfter = hrms_leave_compute_available_units($bal);
            if ($availAfter < 0) {
                throw new InvalidArgumentException(
                    "Debit of " . hrms_leave_units_to_decimal($deltaUnits)
                    . " day(s) would reduce available {$lt} balance below 0.00 (currently "
                    . hrms_leave_units_to_decimal(hrms_leave_to_units($beforeSnap['available_balance'])) . " available).",
                    422
                );
            }

            $now = date('Y-m-d H:i:s');
            $pdo->prepare(
                "UPDATE hrms_leave_balances
                 SET adjusted = ?, available_balance = ?, updated_at = ?
                 WHERE id = ?"
            )->execute([
                hrms_leave_units_to_decimal($newAdjusted),
                hrms_leave_units_to_decimal($availAfter),
                $now,
                (int)$bal['id'],
            ]);

            $entryType = ($dir === 'credit') ? 'adjustment_credit' : 'adjustment_debit';
            $ledgerId = hrms_leave_insert_ledger_entry($pdo, [
                'cycle_id'            => $cycleId,
                'employee_id'         => $employee_id,
                'leave_type'          => $lt,
                'entry_type'          => $entryType,
                'days_delta_units'    => $signedDelta,
                'balance_after_units' => $availAfter,
                'reference_type'      => 'manual_adjustment',
                'reference_id'        => (int)$bal['id'],
                'remarks'             => $cleanReason,
                'actor_admin_id'      => $actorAdminId,
            ]);

            $afterSnap = [
                'cycle_id'          => $cycleId,
                'leave_type'        => $lt,
                'direction'         => $dir,
                'delta_days'        => hrms_leave_units_to_decimal($signedDelta),
                'adjusted'          => hrms_leave_units_to_decimal($newAdjusted),
                'available_balance' => hrms_leave_units_to_decimal($availAfter),
                'ledger_id'         => $ledgerId,
            ];

            if (function_exists('hrms_log_audit')) {
                hrms_log_audit($pdo, [
                    'entity_type' => 'hrms_leave_balances',
                    'entity_id'   => (int)$bal['id'],
                    'employee_id' => $employee_id,
                    'action_type' => 'leave_balance_adjusted',
                    'before'      => $beforeSnap,
                    'after'       => $afterSnap,
                    'reason'      => $cleanReason,
                    'summary'     => "Manual leave {$dir} (" . hrms_leave_units_to_decimal($deltaUnits) . "d {$lt}) for {$profile['full_name']} ({$profile['emp_code']})",
                ]);
            }

            hrms_notify_staff(
                $pdo,
                $employee_id,
                'leave',
                'leave_balance_adjusted',
                "Leave Balance Adjusted ({$lt})",
                "Your {$lt} balance was adjusted by " . ($dir === 'credit' ? '+' : '-') . hrms_leave_units_to_decimal($deltaUnits)
                . " day(s). New available balance: " . hrms_leave_units_to_decimal($availAfter) . " day(s). Reason: {$cleanReason}",
                'hrms_leave_balances',
                (int)$bal['id'],
                'my-leaves.php',
                'leave_adj:' . $ledgerId
            );

            if ($ownTx) {
                $pdo->commit();
            }

            return $afterSnap;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_get_employee_leave_summary')) {
    /**
     * Build complete employee leave summary for active anniversary cycle, including explicit
     * OD-W2A-1 breakdown of `pending_reserved_pending` vs `pending_reserved_returned`.
     */
    function hrms_get_employee_leave_summary(
        PDO $pdo,
        int $employee_id,
        ?string $reference_date = null,
        ?DateTimeImmutable $overrideNowUtc = null
    ): array {
        $refDate = ($reference_date !== null && trim($reference_date) !== '')
            ? hrms_normalize_date($reference_date, true, 'Reference Date')
            : hrms_leave_business_today($pdo, $employee_id, $overrideNowUtc);

        $ensured = hrms_ensure_leave_cycle_for_date($pdo, $employee_id, $refDate, $overrideNowUtc);
        $cycle = $ensured['cycle'];
        $cycleId = (int)$cycle['id'];
        $policy = $ensured['policy'];

        // Breakdown of held reservations by status (`pending` vs `returned`) per leave type (OD-W2A-1)
        $resSt = $pdo->prepare(
            "SELECT leave_type, status, COALESCE(SUM(paid_days), 0) AS held_paid
             FROM hrms_leave_requests
             WHERE employee_id = ? AND cycle_id = ? AND status IN ('pending','returned')
             GROUP BY leave_type, status"
        );
        $resSt->execute([$employee_id, $cycleId]);
        $heldSplit = [];
        foreach ($resSt->fetchAll(PDO::FETCH_ASSOC) as $hr) {
            $heldSplit[(string)$hr['leave_type']][(string)$hr['status']] = hrms_leave_to_units($hr['held_paid']);
        }

        // Approved & pending/returned LWP totals in current cycle
        $lwpSt = $pdo->prepare(
            "SELECT status, COALESCE(SUM(lwp_days), 0) AS total_lwp
             FROM hrms_leave_requests
             WHERE employee_id = ? AND cycle_id = ? AND lwp_days > 0 AND status IN ('pending','returned','approved')
             GROUP BY status"
        );
        $lwpSt->execute([$employee_id, $cycleId]);
        $lwpTotals = ['approved' => 0, 'pending' => 0, 'returned' => 0];
        foreach ($lwpSt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
            $lwpTotals[(string)$lr['status']] = hrms_leave_to_units($lr['total_lwp']);
        }

        $cards = [];
        foreach (hrms_leave_paid_types() as $lt) {
            $b = $ensured['balances'][$lt];
            $rule = $policy['rules'][$lt] ?? [];
            $pendOnly = $heldSplit[$lt]['pending'] ?? 0;
            $retOnly = $heldSplit[$lt]['returned'] ?? 0;
            $availUnits = hrms_leave_compute_available_units($b);

            $cards[$lt] = [
                'leave_type'                => $lt,
                'label'                     => hrms_leave_type_catalog()[$lt] ?? $lt,
                'rule_active'               => !empty($rule) && (($rule['status'] ?? 'active') === 'active'),
                'opening_balance'           => hrms_leave_units_to_decimal(hrms_leave_to_units($b['opening_balance'])),
                'carry_forward_in'          => hrms_leave_units_to_decimal(hrms_leave_to_units($b['carry_forward_in'])),
                'accrued'                   => hrms_leave_units_to_decimal(hrms_leave_to_units($b['accrued'])),
                'adjusted'                  => hrms_leave_units_to_decimal(hrms_leave_to_units($b['adjusted'])),
                'used_paid'                 => hrms_leave_units_to_decimal(hrms_leave_to_units($b['used_paid'])),
                'encashed'                  => hrms_leave_units_to_decimal(hrms_leave_to_units($b['encashed'])),
                'pending_reserved'          => hrms_leave_units_to_decimal(hrms_leave_to_units($b['pending_reserved'])),
                'pending_reserved_pending'  => hrms_leave_units_to_decimal($pendOnly),
                'pending_reserved_returned' => hrms_leave_units_to_decimal($retOnly),
                'available_balance'         => hrms_leave_units_to_decimal($availUnits),
                'policy_rule'               => [
                    'annual_entitlement'           => isset($rule['annual_entitlement']) ? number_format((float)$rule['annual_entitlement'], 2, '.', '') : '0.00',
                    'accrual_method'               => (string)($rule['accrual_method'] ?? 'annual_upfront'),
                    'monthly_accrual_days'         => isset($rule['monthly_accrual_days']) ? number_format((float)$rule['monthly_accrual_days'], 2, '.', '') : '0.00',
                    'allow_carry_forward'          => !empty($rule['allow_carry_forward']) ? 1 : 0,
                    'max_carry_forward'            => isset($rule['max_carry_forward']) ? number_format((float)$rule['max_carry_forward'], 2, '.', '') : '0.00',
                    'max_balance_cap'              => isset($rule['max_balance_cap']) ? number_format((float)$rule['max_balance_cap'], 2, '.', '') : '0.00',
                    'allow_half_day'               => !empty($rule['allow_half_day']) ? 1 : 0,
                    'min_notice_days'              => (int)($rule['min_notice_days'] ?? 0),
                    'require_document'             => !empty($rule['require_document']) ? 1 : 0,
                    'document_required_after_days' => (int)($rule['document_required_after_days'] ?? 0),
                    'status'                       => (string)($rule['status'] ?? 'inactive'),
                ],
            ];
        }

        return [
            'employee_id' => $employee_id,
            'cycle'       => [
                'id'               => $cycleId,
                'cycle_start_date' => $cycle['cycle_start_date'],
                'cycle_end_date'   => $cycle['cycle_end_date'],
                'status'           => $cycle['status'],
                'anchor_date'      => $ensured['anchor_date'],
            ],
            'policy'      => [
                'id'          => (int)$policy['id'],
                'policy_code' => $policy['policy_code'],
                'policy_name' => $policy['policy_name'],
                'cycle_basis' => $policy['cycle_basis'],
            ],
            'balances'    => $cards,
            'lwp_summary' => [
                'approved_days' => hrms_leave_units_to_decimal($lwpTotals['approved']),
                'pending_days'  => hrms_leave_units_to_decimal($lwpTotals['pending']),
                'returned_days' => hrms_leave_units_to_decimal($lwpTotals['returned']),
            ],
        ];
    }
}

if (!function_exists('hrms_list_employee_leave_ledger')) {
    function hrms_list_employee_leave_ledger(
        PDO $pdo,
        int $employee_id,
        array $filters = [],
        int $page = 1,
        int $per_page = 30
    ): array {
        $page = max(1, $page);
        $per_page = max(5, min(100, $per_page));
        $w = ['ll.employee_id = ?'];
        $p = [$employee_id];

        if (!empty($filters['cycle_id'])) {
            $w[] = 'll.cycle_id = ?';
            $p[] = (int)$filters['cycle_id'];
        }
        $lt = strtoupper(trim((string)($filters['leave_type'] ?? '')));
        if (in_array($lt, ['L', 'CL', 'SL', 'LWP'], true)) {
            $w[] = 'll.leave_type = ?';
            $p[] = $lt;
        }
        $whereSql = implode(' AND ', $w);

        $cntSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_leave_ledger ll WHERE {$whereSql}");
        $cntSt->execute($p);
        $total = (int)$cntSt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $per_page));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $per_page;

        $st = $pdo->prepare(
            "SELECT ll.*, lc.cycle_start_date, lc.cycle_end_date, COALESCE(a.username, 'SYSTEM') AS actor_username
             FROM hrms_leave_ledger ll
             INNER JOIN hrms_leave_cycles lc ON lc.id = ll.cycle_id
             LEFT JOIN admins a ON a.id = ll.actor_admin_id
             WHERE {$whereSql}
             ORDER BY ll.id DESC
             LIMIT {$per_page} OFFSET {$offset}"
        );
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
