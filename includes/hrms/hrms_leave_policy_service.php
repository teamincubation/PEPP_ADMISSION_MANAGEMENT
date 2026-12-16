<?php
/**
 * PEPP ERP — HRMS Leave Policy Settings & Anniversary Cycle Service
 *
 * Enforces joining-date anniversary leave cycles (e.g., 2026-08-15 to 2027-08-14)
 * across L, CL, and SL categories. Does NOT mutate or generate leave balances in Phase 2.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (!function_exists('hrms_leave_type_catalog')) {
    function hrms_leave_type_catalog(): array {
        return [
            'L'  => 'Earned / Annual Leave (L)',
            'CL' => 'Casual Leave (CL)',
            'SL' => 'Sick Leave (SL)',
        ];
    }
}

if (!function_exists('hrms_compute_anniversary_cycle')) {
    /**
     * Compute the exact 12-month anniversary leave cycle covering $reference_date,
     * anchored strictly on $joining_date (never Jan-Dec or Apr-Mar).
     */
    function hrms_compute_anniversary_cycle(string $joining_date, ?string $reference_date = null): array {
        $tz = new DateTimeZone('Asia/Kolkata');
        $joinStr = hrms_normalize_date($joining_date, true, 'Joining Date');
        $refStr = hrms_normalize_date($reference_date ?? date('Y-m-d'), true, 'Reference Date');

        $joinDt = DateTimeImmutable::createFromFormat('!Y-m-d', $joinStr, $tz);
        $refDt = DateTimeImmutable::createFromFormat('!Y-m-d', $refStr, $tz);

        $joinMonth = (int)$joinDt->format('m');
        $joinDay = (int)$joinDt->format('d');
        $refYear = (int)$refDt->format('Y');
        $joinYear = (int)$joinDt->format('Y');

        $buildAnniversary = function (int $year) use ($joinMonth, $joinDay, $tz): DateTimeImmutable {
            $daysInMonth = (int)DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-01', $year, $joinMonth), $tz)->format('t');
            $day = min($joinDay, $daysInMonth);
            return DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-%02d', $year, $joinMonth, $day), $tz);
        };

        if ($refDt < $joinDt) {
            $cycleStart = $joinDt;
            $cycleYear = $joinYear;
        } else {
            $candidate = $buildAnniversary($refYear);
            if ($candidate > $refDt) {
                $cycleYear = $refYear - 1;
                $cycleStart = $buildAnniversary($cycleYear);
            } else {
                $cycleYear = $refYear;
                $cycleStart = $candidate;
            }
        }

        $nextAnniv = $buildAnniversary($cycleYear + 1);
        $cycleEnd = $nextAnniv->modify('-1 day');

        return [
            'joining_date'     => $joinStr,
            'reference_date'   => $refStr,
            'cycle_start_date' => $cycleStart->format('Y-m-d'),
            'cycle_end_date'   => $cycleEnd->format('Y-m-d'),
        ];
    }
}

if (!function_exists('hrms_list_leave_policies')) {
    function hrms_list_leave_policies(PDO $pdo): array {
        $policies = $pdo->query(
            "SELECT lp.*,
                (SELECT COUNT(*) FROM hrms_staff_profiles sp WHERE sp.leave_policy_id = lp.id) AS assigned_staff_count
             FROM hrms_leave_policies lp
             ORDER BY lp.is_default DESC, CASE WHEN lp.status='active' THEN 0 ELSE 1 END, lp.policy_name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $rules = $pdo->query(
            "SELECT * FROM hrms_leave_policy_rules
             ORDER BY leave_policy_id ASC, CASE leave_type WHEN 'L' THEN 1 WHEN 'CL' THEN 2 ELSE 3 END ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        // Note: SQLite does not have FIELD(), so fallback to PHP sort safely:
        $byPolicy = [];
        foreach ($rules as $r) {
            $byPolicy[(int)$r['leave_policy_id']][$r['leave_type']] = $r;
        }
        foreach ($policies as &$pol) {
            $pol['rules'] = $byPolicy[(int)$pol['id']] ?? [];
        }
        unset($pol);
        return $policies;
    }
}

if (!function_exists('hrms_save_leave_policy')) {
    function hrms_save_leave_policy(PDO $pdo, array $input): array {
        $id = !empty($input['id']) ? (int)$input['id'] : 0;
        $code = strtoupper(trim((string)($input['policy_code'] ?? '')));
        $name = trim((string)($input['policy_name'] ?? ''));
        $desc = trim((string)($input['description'] ?? ''));
        $isDefault = !empty($input['is_default']) ? 1 : 0;
        $rawStatus = trim((string)($input['status'] ?? 'active'));
        $status = in_array($rawStatus, ['active', 'inactive'], true) ? $rawStatus : 'active';

        // Strict policy rule: only joining-date anniversary cycle is allowed
        $cycleBasis = trim((string)($input['cycle_basis'] ?? 'joining_anniversary'));
        if ($cycleBasis !== 'joining_anniversary') {
            throw new InvalidArgumentException('Leave cycle basis must be joining_anniversary (common calendar/financial years are disallowed).');
        }
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,39}$/', $code)) {
            throw new InvalidArgumentException('Leave Policy Code must be 2-40 uppercase letters, digits, hyphens, or underscores.');
        }
        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('Leave Policy Name is required (max 150 characters).');
        }
        if ($isDefault === 1 && $status !== 'active') {
            throw new InvalidArgumentException('Default leave policy must be active.');
        }

        $dup = $pdo->prepare("SELECT id FROM hrms_leave_policies WHERE policy_code = ? AND id != ? LIMIT 1");
        $dup->execute([$code, $id]);
        if ($dup->fetchColumn()) {
            throw new InvalidArgumentException("Leave Policy Code '{$code}' already exists.");
        }

        $types = array_keys(hrms_leave_type_catalog());
        $rawRules = (array)($input['rules'] ?? []);
        $cleanRules = [];

        foreach ($types as $lt) {
            $r = (array)($rawRules[$lt] ?? []);
            $ent = round((float)($r['annual_entitlement'] ?? 0), 2);
            $accMethod = trim((string)($r['accrual_method'] ?? 'annual_upfront'));
            $monthlyDays = round((float)($r['monthly_accrual_days'] ?? 0), 2);
            $allowCf = !empty($r['allow_carry_forward']) ? 1 : 0;
            $maxCf = round((float)($r['max_carry_forward'] ?? 0), 2);
            $maxCap = round((float)($r['max_balance_cap'] ?? 0), 2);
            $allowHalf = !empty($r['allow_half_day']) ? 1 : 0;
            $allowEnc = !empty($r['allow_encashment']) ? 1 : 0;
            $maxEnc = round((float)($r['max_encashment_days'] ?? 0), 2);
            $minNotice = (int)($r['min_notice_days'] ?? 0);
            $reqDoc = !empty($r['require_document']) ? 1 : 0;
            $docAfter = (int)($r['document_required_after_days'] ?? 0);
            $rawRuleStatus = trim((string)($r['status'] ?? 'active'));
            $rStatus = in_array($rawRuleStatus, ['active', 'inactive'], true) ? $rawRuleStatus : 'active';

            if (!in_array($accMethod, ['annual_upfront', 'monthly_accrual'], true)) {
                throw new InvalidArgumentException("Invalid accrual method for {$lt}.");
            }
            if ($ent < 0 || $ent > 365 || $monthlyDays < 0 || $monthlyDays > 31) {
                throw new InvalidArgumentException("Invalid entitlement or monthly accrual days for {$lt}.");
            }
            if ($accMethod === 'monthly_accrual' && $ent > 0 && $monthlyDays <= 0) {
                $monthlyDays = round($ent / 12, 2);
            }
            if ($allowCf === 0) {
                $maxCf = 0.00;
            } elseif ($maxCf < 0 || $maxCf > 365) {
                throw new InvalidArgumentException("Invalid carry-forward cap for {$lt}.");
            }
            if ($maxCap < 0 || $maxCap > 365) {
                throw new InvalidArgumentException("Invalid max balance cap for {$lt}.");
            }
            if ($maxCap > 0 && $allowCf === 1 && $maxCf > $maxCap) {
                throw new InvalidArgumentException("{$lt}: Max carry-forward ({$maxCf}) cannot exceed Max Balance Cap ({$maxCap}).");
            }
            if ($allowEnc === 0) {
                $maxEnc = 0.00;
            } elseif ($maxEnc < 0 || $maxEnc > 365) {
                throw new InvalidArgumentException("Invalid encashment limit for {$lt}.");
            }
            if ($minNotice < 0 || $minNotice > 180 || $docAfter < 0 || $docAfter > 60) {
                throw new InvalidArgumentException("Invalid notice days or document threshold for {$lt}.");
            }

            $cleanRules[$lt] = [
                'leave_type'                   => $lt,
                'annual_entitlement'           => $ent,
                'accrual_method'               => $accMethod,
                'monthly_accrual_days'         => $monthlyDays,
                'allow_carry_forward'          => $allowCf,
                'max_carry_forward'            => $maxCf,
                'max_balance_cap'              => $maxCap,
                'allow_half_day'               => $allowHalf,
                'allow_encashment'             => $allowEnc,
                'max_encashment_days'          => $maxEnc,
                'min_notice_days'              => $minNotice,
                'require_document'             => $reqDoc,
                'document_required_after_days' => $docAfter,
                'status'                       => $rStatus,
            ];
        }

        $before = null;
        if ($id > 0) {
            $oldSt = $pdo->prepare("SELECT * FROM hrms_leave_policies WHERE id = ? LIMIT 1");
            $oldSt->execute([$id]);
            $before = $oldSt->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new RuntimeException('Leave policy not found.');
            }
            $oldR = $pdo->prepare("SELECT * FROM hrms_leave_policy_rules WHERE leave_policy_id = ?");
            $oldR->execute([$id]);
            $before['rules'] = $oldR->fetchAll(PDO::FETCH_ASSOC);
        }

        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if ($id > 0 && (int)($before['is_default'] ?? 0) === 1 && ($isDefault === 0 || $status !== 'active')) {
                $otherDefSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_leave_policies WHERE is_default = 1 AND status = 'active' AND id != ?" . hrms_for_update_clause($pdo));
                $otherDefSt->execute([$id]);
                if ((int)$otherDefSt->fetchColumn() === 0) {
                    throw new InvalidArgumentException('Cannot remove or deactivate the sole active default leave policy. Mark another active leave policy as default first.');
                }
            }
            if ($isDefault === 1) {
                $pdo->exec("UPDATE hrms_leave_policies SET is_default = 0");
            }

            if ($id > 0) {
                $pdo->prepare(
                    "UPDATE hrms_leave_policies SET
                        policy_code = ?, policy_name = ?, description = ?, cycle_basis = 'joining_anniversary',
                        is_default = ?, status = ?, updated_by_admin_id = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([$code, $name, $desc ?: null, $isDefault, $status, $actor['admin_id'], $now, $id]);
                $savedId = $id;
            } else {
                $pdo->prepare(
                    "INSERT INTO hrms_leave_policies (
                        policy_code, policy_name, description, cycle_basis, is_default, status,
                        created_by_admin_id, updated_by_admin_id, created_at, updated_at
                     ) VALUES (?, ?, ?, 'joining_anniversary', ?, ?, ?, ?, ?, ?)"
                )->execute([$code, $name, $desc ?: null, $isDefault, $status, $actor['admin_id'], $actor['admin_id'], $now, $now]);
                $savedId = (int)$pdo->lastInsertId();
            }

            $pdo->prepare("DELETE FROM hrms_leave_policy_rules WHERE leave_policy_id = ?")->execute([$savedId]);
            $insR = $pdo->prepare(
                "INSERT INTO hrms_leave_policy_rules (
                    leave_policy_id, leave_type, annual_entitlement, accrual_method, monthly_accrual_days,
                    allow_carry_forward, max_carry_forward, max_balance_cap, allow_half_day,
                    allow_encashment, max_encashment_days, min_notice_days, require_document, document_required_after_days, status
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($cleanRules as $cr) {
                $insR->execute([
                    $savedId,
                    $cr['leave_type'],
                    $cr['annual_entitlement'],
                    $cr['accrual_method'],
                    $cr['monthly_accrual_days'],
                    $cr['allow_carry_forward'],
                    $cr['max_carry_forward'],
                    $cr['max_balance_cap'],
                    $cr['allow_half_day'],
                    $cr['allow_encashment'],
                    $cr['max_encashment_days'],
                    $cr['min_notice_days'],
                    $cr['require_document'],
                    $cr['document_required_after_days'],
                    $cr['status'],
                ]);
            }

            $after = [
                'id'          => $savedId,
                'policy_code' => $code,
                'policy_name' => $name,
                'cycle_basis' => 'joining_anniversary',
                'is_default'  => $isDefault,
                'status'      => $status,
                'rules'       => $cleanRules,
            ];

            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_leave_policies',
                'entity_id'   => $savedId,
                'action_type' => $id > 0 ? 'leave_policy_updated' : 'leave_policy_created',
                'before'      => $before,
                'after'       => $after,
                'summary'     => ($id > 0 ? 'Updated' : 'Created') . " leave policy {$code} ({$name})",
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
