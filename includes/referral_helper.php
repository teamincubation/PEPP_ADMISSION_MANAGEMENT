<?php
/**
 * PEPP Learning - coupon & referral helper.
 * Shared by register.php (apply a code at registration), marketing.php (admin
 * management) and the approval/onboarding hooks (credit referral earnings).
 *
 * A "code" entered at registration may be either:
 *   • a referral code  (referees.referral_code) → discount for the user AND a
 *     pending earning for the referee alumnus, or
 *   • a discount coupon (coupons.code)          → discount only.
 */

function pepp_tables_exist($pdo, $tables) {
    foreach ((array)$tables as $t) {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = ?");
                $stmt->execute([$t]);
                if (!$stmt->fetchColumn()) return false;
            } else {
                if (!$pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetchColumn()) return false;
            }
        }
        catch (Exception $e) { return false; }
    }
    return true;
}

// Self-healing database check for coupons table new columns
if (isset($pdo) && pepp_tables_exist($pdo, ['coupons'])) {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM coupons LIKE 'restrict_alumni'");
        if (!$stmt->fetch()) {
            $pdo->exec("ALTER TABLE coupons ADD COLUMN restrict_alumni TINYINT(1) NOT NULL DEFAULT 0");
        }
        $stmt = $pdo->query("SHOW COLUMNS FROM coupons LIKE 'restrict_non_alumni'");
        if (!$stmt->fetch()) {
            $pdo->exec("ALTER TABLE coupons ADD COLUMN restrict_non_alumni TINYINT(1) NOT NULL DEFAULT 0");
        }
        $stmt = $pdo->query("SHOW COLUMNS FROM coupons LIKE 'assigned_emails'");
        if (!$stmt->fetch()) {
            $pdo->exec("ALTER TABLE coupons ADD COLUMN assigned_emails TEXT DEFAULT NULL");
        }
        $stmt = $pdo->query("SHOW COLUMNS FROM coupons LIKE 'visibility'");
        if (!$stmt->fetch()) {
            $pdo->exec("ALTER TABLE coupons ADD COLUMN visibility VARCHAR(20) NOT NULL DEFAULT 'public'");
        }
    } catch (Exception $e) {
        error_log("Coupons schema update failed: " . $e->getMessage());
    }
}

require_once __DIR__ . '/fee_service.php';

/** Net catalogue fee for a course in a given academic year (deterministic via fee_service). */
function course_fee($pdo, $course_name, $year = '', $course_id = null) {
    try {
        $row = pepp_resolve_course($pdo, $course_id !== null ? (int)$course_id : null, (string)$course_name, (string)$year);
        return $row ? (float)$row['total_fee'] : 0.0;
    } catch (Throwable $e) {
        return 0.0;
    }
}

/**
 * Validate a code (referral or coupon) for a course/year/fee.
 * Supports normalized coupon_course_scopes by course_id (survives course renames!)
 * with legacy scope_course fallback, and exact integer-paise discount computation.
 */
function validate_code($pdo, $code, $course_name, $year, $fee, $email = '', $whatsapp = '', $course_id = null) {
    $code = strtoupper(trim($code));
    $res = ['ok' => false, 'kind' => null, 'discount' => 0.0, 'message' => '', 'referral_code' => null,
            'coupon_code' => null, 'program_id' => null, 'referee_id' => null];
    if ($code === '') { $res['message'] = 'Enter a code.'; return $res; }

    // 1) Referral code?
    if (pepp_tables_exist($pdo, ['referees', 'referral_programs'])) {
        try {
            $stmt = $pdo->prepare("SELECT r.*, p.user_discount, p.academic_year, p.status AS prog_status, p.start_date, p.end_date, p.once_per_user, p.id AS prog_id
                FROM referees r JOIN referral_programs p ON p.id = r.program_id
                WHERE UPPER(r.referral_code) = ? LIMIT 1");
            $stmt->execute([$code]);
            $ref = $stmt->fetch();
            if ($ref) {
                if ($ref['prog_status'] !== 'active') { $res['message'] = 'This referral program is no longer active.'; return $res; }
                if ($ref['academic_year'] !== $year && $year !== '') { $res['message'] = 'This referral code is for the ' . $ref['academic_year'] . ' batch.'; return $res; }
                $today = date('Y-m-d');
                if ($ref['start_date'] && $today < $ref['start_date']) { $res['message'] = 'This referral code is not active yet.'; return $res; }
                if ($ref['end_date'] && $today > $ref['end_date']) { $res['message'] = 'This referral code has expired.'; return $res; }
                if ($ref['once_per_user'] && $email !== '') {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_code = ? AND (email = ? OR whatsapp = ?)");
                    $stmt->execute([$code, $email, $whatsapp]);
                    if ((int)$stmt->fetchColumn() > 0) { $res['message'] = 'You have already used this referral code.'; return $res; }
                }
                $feePaise = pepp_rupees_to_paise($fee);
                $discPaise = min(pepp_rupees_to_paise($ref['user_discount']), $feePaise);
                $disc = pepp_paise_to_rupees($discPaise);
                $res = ['ok' => true, 'kind' => 'referral', 'discount' => $disc,
                        'message' => 'Referral code applied - you save ' . pepp_format_paise_inr($discPaise) . '.',
                        'referral_code' => $ref['referral_code'], 'coupon_code' => null,
                        'program_id' => (int)$ref['prog_id'], 'referee_id' => (int)$ref['id']];
                return $res;
            }
        } catch (Exception $e) { error_log('validate referral: ' . $e->getMessage()); }
    }

    // 2) Discount coupon?
    if (pepp_tables_exist($pdo, ['coupons'])) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM coupons WHERE UPPER(code) = ? LIMIT 1");
            $stmt->execute([$code]);
            $c = $stmt->fetch();
            if ($c) {
                if ($c['status'] !== 'active') { $res['message'] = 'This coupon is inactive.'; return $res; }
                $today = date('Y-m-d');
                if ($c['start_date'] && $today < $c['start_date']) { $res['message'] = 'This coupon is not active yet.'; return $res; }
                if ($c['end_date'] && $today > $c['end_date']) { $res['message'] = 'This coupon has expired.'; return $res; }
                if ($c['scope_year'] && $year !== '' && $c['scope_year'] !== $year) { $res['message'] = 'This coupon is for the ' . $c['scope_year'] . ' batch.'; return $res; }
                // Course scope check: prefer normalized coupon_course_scopes by course_id (survives renames)
                $scopeCheckedById = false;
                if (pepp_fee_table_exists($pdo, 'coupon_course_scopes')) {
                    $stScopes = $pdo->prepare("SELECT course_id FROM coupon_course_scopes WHERE coupon_id = ?");
                    $stScopes->execute([(int)$c['id']]);
                    $scopedCourseIds = array_map('intval', $stScopes->fetchAll(PDO::FETCH_COLUMN));
                    if (!empty($scopedCourseIds)) {
                        $scopeCheckedById = true;
                        $resolvedCid = $course_id !== null ? (int)$course_id : 0;
                        if ($resolvedCid <= 0 && $course_name !== '') {
                            $cRowMatch = pepp_resolve_course($pdo, null, (string)$course_name, (string)$year);
                            $resolvedCid = $cRowMatch ? (int)$cRowMatch['id'] : 0;
                        }
                        if ($resolvedCid <= 0 || !in_array($resolvedCid, $scopedCourseIds, true)) {
                            $res['message'] = 'This coupon is for a different course.';
                            return $res;
                        }
                    }
                }
                if (!$scopeCheckedById && $c['scope_course'] && $course_name !== '') {
                    $courses_array = array_map('trim', explode(',', $c['scope_course']));
                    if (!in_array($course_name, $courses_array, true)) {
                        $res['message'] = 'This coupon is for a different course.';
                        return $res;
                    }
                }
                if ($c['usage_limit'] !== null && (int)$c['used_count'] >= (int)$c['usage_limit']) { $res['message'] = 'This coupon has reached its usage limit.'; return $res; }
                if ($c['per_user_once'] && $email !== '') {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_code = ? AND (email = ? OR whatsapp = ?)");
                    $stmt->execute([$c['code'], $email, $whatsapp]);
                    if ((int)$stmt->fetchColumn() > 0) { $res['message'] = 'You have already used this coupon.'; return $res; }
                }
                
                // Restrict for Alumni check
                if (isset($c['restrict_alumni']) && $c['restrict_alumni'] == 1) {
                    $is_alumnus = false;
                    if ($email !== '' || $whatsapp !== '') {
                        $chk = $pdo->prepare("SELECT COUNT(*) FROM alumni WHERE (email = ? AND email <> '') OR (secondary_email = ? AND secondary_email <> '') OR (mobile = ? AND mobile <> '') OR (secondary_mobile = ? AND secondary_mobile <> '')");
                        $chk->execute([$email, $email, $whatsapp, $whatsapp]);
                        $is_alumnus = ((int)$chk->fetchColumn() > 0);
                    }
                    if (!$is_alumnus) {
                        $res['message'] = 'This coupon is restricted to Alumni students only.';
                        return $res;
                    }
                }
                
                // Restrict for other than Alumni check
                if (isset($c['restrict_non_alumni']) && $c['restrict_non_alumni'] == 1) {
                    $is_alumnus = false;
                    if ($email !== '' || $whatsapp !== '') {
                        $chk = $pdo->prepare("SELECT COUNT(*) FROM alumni WHERE (email = ? AND email <> '') OR (secondary_email = ? AND secondary_email <> '') OR (mobile = ? AND mobile <> '') OR (secondary_mobile = ? AND secondary_mobile <> '')");
                        $chk->execute([$email, $email, $whatsapp, $whatsapp]);
                        $is_alumnus = ((int)$chk->fetchColumn() > 0);
                    }
                    if ($is_alumnus) {
                        $res['message'] = 'This coupon is restricted to non-alumni students only.';
                        return $res;
                    }
                }
                
                // Assign to email id/s check
                if (!empty($c['assigned_emails'])) {
                    $allowed_emails = preg_split('/[\s,]+/', strtolower(trim($c['assigned_emails'])));
                    if (!in_array(strtolower(trim($email)), $allowed_emails)) {
                        $res['message'] = 'This coupon is restricted to specific email IDs.';
                        return $res;
                    }
                }

                $feePaise = pepp_rupees_to_paise($fee);
                if ($c['discount_type'] === 'percent') {
                    $pctVal = (float)$c['discount_value'];
                    $discPaise = (int)round(($feePaise * $pctVal) / 100.0);
                    if ($c['max_discount'] !== null && $c['max_discount'] !== '') {
                        $discPaise = min($discPaise, pepp_rupees_to_paise($c['max_discount']));
                    }
                } else {
                    $discPaise = pepp_rupees_to_paise($c['discount_value']);
                }
                $discPaise = max(0, min($discPaise, $feePaise));
                $disc = pepp_paise_to_rupees($discPaise);
                $res = ['ok' => true, 'kind' => 'coupon', 'discount' => $disc,
                        'message' => 'Coupon applied - you save ' . pepp_format_paise_inr($discPaise) . '.',
                        'referral_code' => null, 'coupon_code' => $c['code'],
                        'program_id' => null, 'referee_id' => null];
                return $res;
            }
        } catch (Exception $e) { error_log('validate coupon: ' . $e->getMessage()); }
    }

    $res['message'] = 'Invalid or unknown code.';
    return $res;
}

/** Record a redemption + create a pending referral earning (called at registration). */
function record_code_use($pdo, $info, $user_id, $student_name, $email, $whatsapp, $fee) {
    try {
        $code = $info['kind'] === 'referral' ? $info['referral_code'] : $info['coupon_code'];
        if (!$code) return;
        $pdo->prepare("INSERT INTO coupon_redemptions (coupon_code, user_id, email, whatsapp, discount_applied, redeemed_at) VALUES (?,?,?,?,?,NOW())")
            ->execute([$code, $user_id, $email ?: null, $whatsapp ?: null, $info['discount']]);

        if ($info['kind'] === 'coupon') {
            $pdo->prepare("UPDATE coupons SET used_count = used_count + 1 WHERE code = ?")->execute([$code]);
        } elseif ($info['kind'] === 'referral' && $info['referee_id']) {
            // Earning amount comes from the program (alumni_earning)
            $stmt = $pdo->prepare("SELECT alumni_earning, partial_credit FROM referral_programs WHERE id = ?");
            $stmt->execute([$info['program_id']]);
            $prog = $stmt->fetch();
            $earn = $prog ? (float)$prog['alumni_earning'] : 0.0;
            $pdo->prepare("INSERT INTO referral_earnings (referee_id, program_id, user_id, student_name, full_amount, credited_amount, status, created_at) VALUES (?,?,?,?,?,0,'pending',NOW())")
                ->execute([$info['referee_id'], $info['program_id'], $user_id, $student_name, $earn]);
            if (file_exists(__DIR__ . '/peppian_notify.php')) {
                require_once __DIR__ . '/peppian_notify.php';
                try { notify_referral_joined($pdo, $info['referee_id'], $student_name); marketing_flag($pdo, 'referral', 'Referral used by ' . $student_name); } catch (Exception $e) {}
            }
        }
    } catch (Exception $e) { error_log('record_code_use: ' . $e->getMessage()); }
}

/**
 * Credit referral earnings for a student once their registration is approved
 * AND onboarding is completed. Honors the partial-credit setting:
 *   • partial OFF → full amount becomes 'credited' immediately.
 *   • partial ON  → 50% on approval+onboarding ('half'), remaining 50% when
 *     all dues are cleared (onboarding completed + no pending installments).
 * Safe to call repeatedly (idempotent on status transitions).
 */
function credit_referral_for_user($pdo, $user_id) {
    if (!pepp_tables_exist($pdo, ['referral_earnings', 'referral_programs'])) return;
    try {
        $stmt = $pdo->prepare("SELECT * FROM referral_earnings WHERE user_id = ? AND status IN ('pending','half')");
        $stmt->execute([$user_id]);
        $earnings = $stmt->fetchAll();
        if (!$earnings) return;

        // Student state (user_id is the varchar registration id, e.g. PEPP...)
        $stmt = $pdo->prepare("SELECT status, onboarding_status, payment_plan, pepp_course, name FROM users WHERE user_id = ? LIMIT 1");
        $stmt->execute([$user_id]);
        $u = $stmt->fetch();
        if (!$u) return;
        $approved = ($u['status'] ?? '') === 'approved';
        $onboarded = ($u['onboarding_status'] ?? '') === 'completed';
        if (!$approved || !$onboarded) return;

        // Dues cleared? (no pending/!paid installments)
        $dues_cleared = true;
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM instalment_details WHERE user_id = ? AND status NOT IN ('approved','paid')");
            $stmt->execute([$user_id]);
            $dues_cleared = ((int)$stmt->fetchColumn() === 0);
        } catch (Exception $e) { $dues_cleared = true; }

        foreach ($earnings as $e) {
            $prog = $pdo->prepare("SELECT partial_credit FROM referral_programs WHERE id = ?");
            $prog->execute([$e['program_id']]);
            $partial = (bool)$prog->fetchColumn();
            $full = (float)$e['full_amount'];

            $notifyAmt = 0; $notifyRef = (int)$e['referee_id'];
            if (!$partial) {
                $pdo->prepare("UPDATE referral_earnings SET credited_amount = ?, status = 'credited', updated_at = NOW() WHERE id = ?")
                    ->execute([$full, $e['id']]);
                $notifyAmt = $full;
            } else {
                if ($dues_cleared) {
                    $already = (float)$e['credited_amount'];
                    $pdo->prepare("UPDATE referral_earnings SET credited_amount = ?, status = 'credited', updated_at = NOW() WHERE id = ?")
                        ->execute([$full, $e['id']]);
                    $notifyAmt = $full - $already;
                } else {
                    $half = round($full / 2, 2);
                    if ($e['status'] !== 'half') {
                        $pdo->prepare("UPDATE referral_earnings SET credited_amount = ?, status = 'half', updated_at = NOW() WHERE id = ?")
                            ->execute([$half, $e['id']]);
                        $notifyAmt = $half;
                    }
                }
            }
            if ($notifyAmt > 0) {
                if (file_exists(__DIR__ . '/peppian_notify.php')) {
                    require_once __DIR__ . '/peppian_notify.php';
                    try { notify_referral_credited($pdo, $notifyRef, $notifyAmt, $e['student_name'] ?? ''); marketing_flag($pdo, 'referral', 'Earning credited'); } catch (Exception $ex) {}
                }

                try {
                    $pepStmt = $pdo->prepare("
                        SELECT p.id AS peppian_id, p.full_name, p.whatsapp
                        FROM referees r
                        JOIN peppians p ON p.id = r.peppian_id
                        WHERE r.id = ? LIMIT 1
                    ");
                    $pepStmt->execute([$notifyRef]);
                    $peppian = $pepStmt->fetch();

                    if ($peppian && !empty($peppian['whatsapp'])) {
                        require_once __DIR__ . '/communication/CommunicationEngine.php';
                        $commEngine = CommunicationEngine::getInstance($pdo);
                        $wa_recipient = CommunicationEngine::normalizePhone($peppian['whatsapp']);

                        if (!empty($wa_recipient)) {
                            // Get referred student course from users if not in $u
                            $stCourse = $u['pepp_course'] ?? '';
                            if ($stCourse === '') {
                                $cStmt = $pdo->prepare("SELECT pepp_course FROM users WHERE user_id = ? LIMIT 1");
                                $cStmt->execute([$e['user_id']]);
                                $stCourse = (string)($cStmt->fetchColumn() ?: '');
                            }

                            // Current wallet balance after earning credit
                            $w = referee_wallet($pdo, $notifyRef);
                            $walletBal = (float)($w['balance'] ?? 0.0);

                            $fmtAmt = ($notifyAmt == floor($notifyAmt)) ? number_format($notifyAmt) : number_format($notifyAmt, 2);
                            $fmtBal = ($walletBal == floor($walletBal)) ? number_format($walletBal) : number_format($walletBal, 2);

                            $context = [
                                'alumni_name'             => $peppian['full_name'],
                                'referred_student_name'   => $e['student_name'] ?? ($u['name'] ?? ''),
                                'referred_student_course' => $stCourse,
                                'referral_earning_amount' => $fmtAmt,
                                'referral_wallet_balance' => $fmtBal,
                                'peppian_id'              => $peppian['peppian_id'],
                                'referee_id'              => $notifyRef,
                                'student_uid'             => 'ref_earning_' . $e['id'],
                                'earning_id'              => $e['id'],
                                'user_id'                 => $e['user_id']
                            ];

                            $commEngine->sendEventNotification('referral_earning_credited', $wa_recipient, $context, 'system_referral');
                        } else {
                            error_log("Referral earning credited WhatsApp notification skipped: invalid phone for peppian_id=" . $peppian['peppian_id']);
                        }
                    }
                } catch (Exception $wEx) {
                    error_log("Referral earning credited WhatsApp notification failed: " . $wEx->getMessage());
                }
            }
        }
    } catch (Exception $e) { error_log('credit_referral_for_user: ' . $e->getMessage()); }
}

/** Wallet summary for a referee: earned (credited), paid out, balance, pending. */
function referee_wallet($pdo, $referee_id) {
    $w = ['credited' => 0.0, 'paid' => 0.0, 'balance' => 0.0, 'pending' => 0.0, 'joined' => 0];
    try {
        $stmt = $pdo->prepare("SELECT status, full_amount, credited_amount FROM referral_earnings WHERE referee_id = ?");
        $stmt->execute([$referee_id]);
        foreach ($stmt->fetchAll() as $e) {
            $w['joined']++;
            $w['credited'] += (float)$e['credited_amount'];
            if (in_array($e['status'], ['pending', 'half'], true)) {
                $w['pending'] += (float)$e['full_amount'] - (float)$e['credited_amount'];
            }
        }
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM referral_payouts WHERE referee_id = ?");
        $stmt->execute([$referee_id]);
        $w['paid'] = (float)$stmt->fetchColumn();
        $w['balance'] = max(0, $w['credited'] - $w['paid']);
    } catch (Exception $e) { error_log('referee_wallet: ' . $e->getMessage()); }
    return $w;
}

/** Clean up coupon redemptions and referral earnings when a student registration is deleted or rejected. */
function cleanup_referral_and_coupon_for_user($pdo, $user_id) {
    if (!pepp_tables_exist($pdo, ['coupon_redemptions', 'referral_earnings'])) return;
    try {
        // 1) Find redemption record
        $stmt = $pdo->prepare("SELECT coupon_code FROM coupon_redemptions WHERE user_id = ?");
        $stmt->execute([$user_id]);
        $redemptions = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        foreach ($redemptions as $code) {
            // Decrement used_count in coupons if it exists
            if (pepp_tables_exist($pdo, ['coupons'])) {
                $pdo->prepare("UPDATE coupons SET used_count = GREATEST(0, used_count - 1) WHERE code = ?")->execute([$code]);
            }
        }
        
        // 2) Delete redemption and earnings records
        $pdo->prepare("DELETE FROM coupon_redemptions WHERE user_id = ?")->execute([$user_id]);
        $pdo->prepare("DELETE FROM referral_earnings WHERE user_id = ?")->execute([$user_id]);
        
    } catch (Exception $e) {
        error_log('cleanup_referral_and_coupon_for_user: ' . $e->getMessage());
    }
}

/** Reset referral earnings to pending when a student's approval is reverted. */
function reset_referral_earning_for_user($pdo, $user_id) {
    if (!pepp_tables_exist($pdo, ['referral_earnings'])) return;
    try {
        $pdo->prepare("UPDATE referral_earnings SET status = 'pending', credited_amount = 0.00, updated_at = NOW() WHERE user_id = ?")
            ->execute([$user_id]);
    } catch (Exception $e) {
        error_log('reset_referral_earning_for_user: ' . $e->getMessage());
    }
}
