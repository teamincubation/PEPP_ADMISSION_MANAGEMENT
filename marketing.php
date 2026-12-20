<?php
require_once 'includes/auth.php';
require_permission('marketing');
require_once 'includes/referral_helper.php';
require_once 'includes/fee_service.php';
require_once 'includes/peppian_notify.php';
require_once 'includes/file_helper.php';

// AJAX: Fetch joinees for a referee
if (isset($_GET['get_joinees'])) {
    header('Content-Type: application/json');
    $referee_id = (int)$_GET['get_joinees'];
    $joinees = [];
    try {
        $hasSnapCols = pepp_fee_column_exists($pdo, 'users', 'course_fee_snapshot');
        $extraCols = $hasSnapCols ? ', u.course_id, u.course_fee_snapshot, u.fee_review_required' : '';
        $stmt = $pdo->prepare("
            SELECT
                re.student_name,
                u.user_id,
                u.pepp_course,
                u.pepp_academic_year,
                u.status,
                u.payment_plan,
                COALESCE(u.paid_amount, 0) AS paid_amount,
                u.total_fee,
                COALESCE(u.discount_amount, 0) AS discount_amount,
                COALESCE(u.coupon_discount, 0) AS coupon_discount,
                COALESCE(inst.paid_sum, 0) AS inst_paid{$extraCols}
            FROM referral_earnings re
            LEFT JOIN users u ON u.user_id = re.user_id
            LEFT JOIN (
                SELECT user_id, SUM(COALESCE(paid_amount, amount)) AS paid_sum
                FROM instalment_details
                WHERE status IN ('approved', 'paid')
                GROUP BY user_id
            ) inst ON inst.user_id = u.user_id
            WHERE re.referee_id = ?
        ");
        $stmt->execute([$referee_id]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $paidPaise = pepp_rupees_to_paise($row['paid_amount'] ?? 0) + pepp_rupees_to_paise($row['inst_paid'] ?? 0);
            $fin = pepp_resolve_student_financials($pdo, $row, []);
            $netPaise = $fin['net_payable_paise'] !== null ? $fin['net_payable_paise'] : 0;
            $duePaise = max(0, $netPaise - $paidPaise);

            $joinees[] = [
                'student_name' => $row['student_name'] ?: 'N/A',
                'course' => $row['pepp_course'] ?: 'N/A',
                'payment_plan' => ucfirst($row['payment_plan'] ?: 'N/A'),
                'paid_amount' => pepp_paise_to_rupees($paidPaise),
                'due_amount' => pepp_paise_to_rupees($duePaise),
            ];
        }
    } catch (Exception $e) {
        error_log($e->getMessage());
    }
    echo json_encode($joinees);
    exit();
}

/* Marketing (CRM) - two sections:
   1. Alumni Referral Earning Program: configure per active academic year,
      view referees + wallets, record manual payouts with proof, analytics.
   2. Discount Coupons: full coupon management for registration.
*/

$success_message = ''; $error_message = '';
$tab = $_GET['tab'] ?? 'referral';
require_once 'includes/peppian_notify.php';
try { marketing_mark_seen($pdo, $tab === 'coupons' ? 'coupon' : 'referral'); } catch (Exception $e) {}

$DEFAULT_TERMS = "1. The referral code is valid only for the academic year for which it was issued.\n"
    . "2. Referral earnings are credited only after the referred student's admission is approved and onboarding is completed.\n"
    . "3. If the referred student opts for an instalment plan, 50% of the referral earning is credited on onboarding and the remaining 50% once all dues are cleared (when partial crediting is enabled).\n"
    . "4. A referred student may use a referral code only once.\n"
    . "5. PEPP Learning reserves the right to modify or discontinue the referral program at any time.\n"
    . "6. Referral earnings will be paid to the bank/UPI details provided by the referee. PEPP Learning is not responsible for incorrect payout details.\n"
    . "7. Any misuse or fraudulent activity will result in disqualification from the program.";

$DEFAULT_HOW_TO_EARN = "1. Share your unique referral link or coupon card with prospective learners who want to join PEPP.\n"
    . "2. Ensure they apply your referral code during their registration on PEPP.\n"
    . "3. Once their registration is approved by the admin and onboarding checklist is completed, your referral earning is credited to your wallet.\n"
    . "4. Request a payout from your wallet balance to receive the money directly into your bank account or UPI ID.";

function marketing_ready($pdo) { return pepp_tables_exist($pdo, ['referral_programs', 'coupons']); }
if (!marketing_ready($pdo)) {
    $active_page = 'marketing'; $page_title = 'Marketing'; $page_sub = '';
    include 'includes/admin_nav.php';
    echo '<div class="alert alert-warn"><i class="fas fa-triangle-exclamation"></i><span>The Marketing module is not installed yet. Run <strong>database-update-8.sql</strong> once in phpMyAdmin, then reload.</span></div>';
    include 'includes/admin_footer.php';
    exit();
}

/* ── Uploads dir for payout proofs ── */
$UP_DIR = __DIR__ . '/../uploads/payouts';
if (!is_dir($UP_DIR)) @mkdir($UP_DIR, 0755, true);

// Self-healing database check for how_to_earn column
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM referral_programs LIKE 'how_to_earn'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE referral_programs ADD COLUMN how_to_earn TEXT DEFAULT NULL");
    }
} catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $error_message = 'Security token mismatch. Please retry.';
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'save_program') {
                $year = trim($_POST['academic_year'] ?? '');
                if ($year === '') { $error_message = 'Select an academic year.'; }
                else {
                    $data = [
                        (float)($_POST['user_discount'] ?? 0), (float)($_POST['alumni_earning'] ?? 0),
                        isset($_POST['once_per_user']) ? 1 : 0, isset($_POST['partial_credit']) ? 1 : 0,
                        trim($_POST['terms'] ?? '') ?: $GLOBALS['DEFAULT_TERMS'],
                        trim($_POST['how_to_earn'] ?? '') ?: $GLOBALS['DEFAULT_HOW_TO_EARN'],
                        trim($_POST['id_prefix'] ?? 'PEPPREF') ?: 'PEPPREF', (int)($_POST['id_start'] ?? 1001),
                        $_POST['start_date'] ?: null, $_POST['end_date'] ?: null,
                        in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active',
                    ];
                    // Upsert by academic_year
                    $stmt = $pdo->prepare("SELECT id FROM referral_programs WHERE academic_year = ?");
                    $stmt->execute([$year]);
                    $pid = $stmt->fetchColumn();
                    $newStatus = $data[10]; // Now index 10 since how_to_earn shifted the indices

                    // Only ONE program may be active at a time. If this save would make a
                    // program active while a DIFFERENT year's program is already active,
                    // block it and tell the admin to deactivate the other one first.
                    $blocked = false;
                    if ($newStatus === 'active') {
                        $chk = $pdo->prepare("SELECT academic_year FROM referral_programs WHERE status='active' AND academic_year <> ? LIMIT 1");
                        $chk->execute([$year]);
                        $otherActive = $chk->fetchColumn();
                        if ($otherActive) {
                            $blocked = true;
                            $error_message = 'The ' . htmlspecialchars($otherActive) . ' referral program is currently active. Deactivate it first before activating another.';
                        }
                    }

                    if (!$blocked) {
                        // NOTE: changing user_discount / alumni_earning here affects only
                        // FUTURE referrals. Already-recorded earnings and the discounts
                        // users already received are frozen in referral_earnings /
                        // coupon_redemptions and are never rewritten.
                        if ($pid) {
                            $pdo->prepare("UPDATE referral_programs SET user_discount=?, alumni_earning=?, once_per_user=?, partial_credit=?, terms=?, how_to_earn=?, id_prefix=?, id_start=?, start_date=?, end_date=?, status=? WHERE id=?")
                                ->execute(array_merge($data, [$pid]));
                        } else {
                            $pdo->prepare("INSERT INTO referral_programs (academic_year, user_discount, alumni_earning, once_per_user, partial_credit, terms, how_to_earn, id_prefix, id_start, start_date, end_date, status, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
                                ->execute(array_merge([$year], $data, [$admin_username]));
                        }
                        log_admin_activity($pdo, $admin_username, 'referral_program_saved', "Referral program for {$year} saved ({$newStatus})");
                        $success_message = 'Referral program saved. Amount changes apply to future referrals only - existing earnings stay unchanged.';
                    }
                }
            } elseif ($action === 'pay_referee') {
                $rid = (int)($_POST['referee_id'] ?? 0);
                $amt = (float)($_POST['amount'] ?? 0);
                if ($rid && $amt > 0) {
                    $proof = handle_file_upload_with_replace('proof', 'payouts', null, ['jpg','jpeg','png','pdf','webp']);
                    $pdo->prepare("INSERT INTO referral_payouts (referee_id, amount, paid_date, payment_account_id, proof_path, remarks, created_by, created_at) VALUES (?,?,?,?,?,?,?,NOW())")
                        ->execute([$rid, $amt, $_POST['paid_date'] ?: date('Y-m-d'), ((int)($_POST['payment_account_id'] ?? 0)) ?: null, $proof, trim($_POST['remarks'] ?? '') ?: null, $admin_username]);
                    $new_payout_id = (int)$pdo->lastInsertId();
                    // Mark fully-credited earnings as paid (best-effort: oldest first up to amount)
                    $pdo->prepare("UPDATE referral_earnings SET status = 'paid', updated_at = NOW() WHERE referee_id = ? AND status = 'credited'")->execute([$rid]);
                    log_admin_activity($pdo, $admin_username, 'referral_payout', "Paid Rs. " . number_format($amt, 2) . " to referee #{$rid}");
                    try { notify_referral_paid($pdo, $rid, $amt); } catch (Exception $e) {}

                    try {
                        $pepStmt = $pdo->prepare("
                            SELECT p.id AS peppian_id, p.full_name, p.whatsapp
                            FROM referees r
                            JOIN peppians p ON p.id = r.peppian_id
                            WHERE r.id = ? LIMIT 1
                        ");
                        $pepStmt->execute([$rid]);
                        $peppian = $pepStmt->fetch();

                        if ($peppian && !empty($peppian['whatsapp'])) {
                            require_once __DIR__ . '/includes/communication/CommunicationEngine.php';
                            $commEngine = CommunicationEngine::getInstance($pdo);
                            $wa_recipient = CommunicationEngine::normalizePhone($peppian['whatsapp']);

                            if (!empty($wa_recipient)) {
                                // Remaining wallet balance after payout deduction
                                $w = referee_wallet($pdo, $rid);
                                $remBal = (float)($w['balance'] ?? 0.0);

                                $fmtAmt = ($amt == floor($amt)) ? number_format($amt) : number_format($amt, 2);
                                $fmtBal = ($remBal == floor($remBal)) ? number_format($remBal) : number_format($remBal, 2);

                                $context = [
                                    'alumni_name'                => $peppian['full_name'],
                                    'referral_payout_amount'     => $fmtAmt,
                                    'referral_remaining_balance' => $fmtBal,
                                    'peppian_id'                 => $peppian['peppian_id'],
                                    'referee_id'                 => $rid,
                                    'student_uid'                => 'ref_payout_' . $new_payout_id,
                                    'payout_id'                  => $new_payout_id
                                ];

                                $commEngine->sendEventNotification('referral_payout_sent', $wa_recipient, $context, $admin_username);
                            } else {
                                error_log("Referral payout sent WhatsApp notification skipped: invalid phone for peppian_id=" . $peppian['peppian_id']);
                            }
                        }
                    } catch (Exception $wEx) {
                        error_log("Referral payout sent WhatsApp notification failed: " . $wEx->getMessage());
                    }
                    $success_message = 'Payout recorded.';
                } else { $error_message = 'A referee and positive amount are required.'; }
            } elseif ($action === 'save_coupon') {
                $code = strtoupper(trim($_POST['code'] ?? ''));
                if ($code === '') { $error_message = 'Coupon code is required.'; }
                else {
                    $restrict_alumni = isset($_POST['restrict_alumni']) ? 1 : 0;
                    $restrict_non_alumni = isset($_POST['restrict_non_alumni']) ? 1 : 0;
                    $assigned_emails = trim($_POST['assigned_emails'] ?? '') ?: null;
                    $visibility = in_array($_POST['visibility'] ?? '', ['public', 'private'], true) ? $_POST['visibility'] : 'public';

                    $scope_courses = $_POST['scope_course'] ?? [];
                    if (is_array($scope_courses)) {
                        $scope_courses = array_filter(array_map('trim', $scope_courses), function($val) {
                            return $val !== '';
                        });
                        $scope_course_str = !empty($scope_courses) ? implode(',', $scope_courses) : null;
                    } else {
                        $scope_course_str = trim($scope_courses) ?: null;
                    }

                    $data = [
                        $code, trim($_POST['description'] ?? '') ?: null,
                        in_array($_POST['discount_type'] ?? '', ['flat', 'percent'], true) ? $_POST['discount_type'] : 'flat',
                        (float)($_POST['discount_value'] ?? 0),
                        ($_POST['max_discount'] !== '' ? (float)$_POST['max_discount'] : null),
                        trim($_POST['scope_year'] ?? '') ?: null, $scope_course_str,
                        ($_POST['usage_limit'] !== '' ? (int)$_POST['usage_limit'] : null),
                        isset($_POST['per_user_once']) ? 1 : 0,
                        $_POST['start_date'] ?: null, $_POST['end_date'] ?: null,
                        in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active',
                        $restrict_alumni, $restrict_non_alumni, $assigned_emails, $visibility
                    ];
                    $cid = (int)($_POST['coupon_id'] ?? 0);
                    $savedCouponId = 0;
                    if ($cid) {
                        $pdo->prepare("UPDATE coupons SET code=?, description=?, discount_type=?, discount_value=?, max_discount=?, scope_year=?, scope_course=?, usage_limit=?, per_user_once=?, start_date=?, end_date=?, status=?, restrict_alumni=?, restrict_non_alumni=?, assigned_emails=?, visibility=? WHERE id=?")
                            ->execute(array_merge($data, [$cid]));
                        $savedCouponId = $cid;
                        $success_message = 'Coupon updated.';
                    } else {
                        try {
                            $pdo->prepare("INSERT INTO coupons (code, description, discount_type, discount_value, max_discount, scope_year, scope_course, usage_limit, per_user_once, start_date, end_date, status, restrict_alumni, restrict_non_alumni, assigned_emails, visibility, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
                                ->execute(array_merge($data, [$admin_username]));
                            $savedCouponId = (int)$pdo->lastInsertId();
                            $success_message = 'Coupon created.';
                        } catch (Exception $e) { $error_message = 'That coupon code already exists.'; }
                    }
                    // Sync normalized coupon_course_scopes by course_id so course renames never break coupon scoping
                    if ($savedCouponId > 0 && pepp_fee_table_exists($pdo, 'coupon_course_scopes')) {
                        try {
                            $pdo->prepare("DELETE FROM coupon_course_scopes WHERE coupon_id = ?")->execute([$savedCouponId]);
                            if (!empty($scope_course_str)) {
                                $scopeNames = array_filter(array_map('trim', explode(',', $scope_course_str)));
                                $scopeYr = $data[5]; // scope_year
                                $insScope = $pdo->prepare("INSERT IGNORE INTO coupon_course_scopes (coupon_id, course_id) VALUES (?, ?)");
                                foreach ($scopeNames as $sn) {
                                    if ($scopeYr) {
                                        $cMatch = $pdo->prepare("SELECT id FROM pepp_courses WHERE course_name = ? AND (academic_year = ? OR academic_year = 'All years')");
                                        $cMatch->execute([$sn, $scopeYr]);
                                    } else {
                                        $cMatch = $pdo->prepare("SELECT id FROM pepp_courses WHERE course_name = ?");
                                        $cMatch->execute([$sn]);
                                    }
                                    foreach ($cMatch->fetchAll(PDO::FETCH_COLUMN) as $matchedCid) {
                                        $insScope->execute([$savedCouponId, (int)$matchedCid]);
                                    }
                                }
                            }
                        } catch (Throwable $scEx) {
                            error_log('coupon_course_scopes sync: ' . $scEx->getMessage());
                        }
                    }
                    log_admin_activity($pdo, $admin_username, 'coupon_saved', "Coupon {$code} saved");
                    try { marketing_flag($pdo, 'coupon', 'Coupon ' . $code . ' saved'); } catch (Exception $e) {}
                }
            } elseif ($action === 'toggle_coupon') {
                $pdo->prepare("UPDATE coupons SET status = IF(status='active','inactive','active') WHERE id = ?")->execute([(int)($_POST['coupon_id'] ?? 0)]);
                $success_message = 'Coupon updated.';
            } elseif ($action === 'delete_coupon') {
                if (can_delete()) { $pdo->prepare("DELETE FROM coupons WHERE id = ?")->execute([(int)($_POST['coupon_id'] ?? 0)]); $success_message = 'Coupon deleted.'; }
                else { $error_message = 'Only the Super Admin can delete a coupon.'; }
            }
        } catch (Exception $e) {
            error_log('Marketing: ' . $e->getMessage());
            $error_message = 'Database error while saving.';
        }
    }
}

/* ── Export referral analytics ── */
if (isset($_GET['export']) && $_GET['export'] === 'referral') {
    $rows = [];
    try {
        $stmt = $pdo->query("SELECT r.referral_code, p2.full_name, p2.email, rp.academic_year,
                                    COUNT(re.id) AS joined,
                                    COALESCE(SUM(re.credited_amount),0) AS credited,
                                    COALESCE((SELECT SUM(amount) FROM referral_payouts WHERE referee_id=r.id),0) AS paid
                             FROM referees r
                             JOIN peppians p2 ON p2.id = r.peppian_id
                             JOIN referral_programs rp ON rp.id = r.program_id
                             LEFT JOIN referral_earnings re ON re.referee_id = r.id
                             GROUP BY r.id ORDER BY joined DESC");
        $rows = $stmt->fetchAll();
    } catch (Exception $e) {}
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="referral-analytics-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w'); fputs($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Referral Code', 'Alumnus', 'Email', 'Academic Year', 'Users Joined', 'Credited', 'Paid', 'Balance']);
    foreach ($rows as $r) fputcsv($out, [$r['referral_code'], $r['full_name'], $r['email'], $r['academic_year'], $r['joined'], $r['credited'], $r['paid'], max(0, $r['credited'] - $r['paid'])]);
    fclose($out); exit();
}

/* ── Data ── */
$active_years = []; $all_years = []; $payment_accounts = []; $courses = [];
try {
    $active_years = $pdo->query("SELECT year FROM academic_years WHERE status='active' ORDER BY start_date DESC")->fetchAll(PDO::FETCH_COLUMN);
    $all_years = $pdo->query("SELECT year FROM academic_years ORDER BY start_date DESC")->fetchAll(PDO::FETCH_COLUMN);
    $payment_accounts = $pdo->query("SELECT * FROM payment_accounts WHERE status='active' ORDER BY account_name")->fetchAll();
    $courses = $pdo->query("SELECT DISTINCT course_name FROM pepp_courses ORDER BY course_name")->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {}

// Programs (one per year)
$programs = [];
try { $programs = $pdo->query("SELECT * FROM referral_programs ORDER BY status='active' DESC, academic_year DESC")->fetchAll(); } catch (Exception $e) {}

// Referees with wallets
$referees = [];
try {
    $has_alumni_wa_col = false;
    try {
        $check_stmt = $pdo->query("DESCRIBE alumni");
        if ($check_stmt) {
            $alumni_cols = $check_stmt->fetchAll(PDO::FETCH_COLUMN);
            $alumni_cols = array_map('strtolower', $alumni_cols);
            $has_alumni_wa_col = in_array('whatsapp_number', $alumni_cols);
        }
    } catch (Exception $e) {}

    $alumni_wa_select = $has_alumni_wa_col ? "a.whatsapp_number AS alumni_whatsapp," : "'' AS alumni_whatsapp,";

    $search_referee = trim($_GET['search_referee'] ?? '');
    $sort_joined = $_GET['sort_joined'] ?? '';

    $where_clause = "";
    $params = [];
    if ($search_referee !== '') {
        $where_clause = " WHERE (p.full_name LIKE ? OR p.email LIKE ? OR r.referral_code LIKE ?) ";
        $params = ["%$search_referee%", "%$search_referee%", "%$search_referee%"];
    }

    $order_by = "ORDER BY r.id DESC";
    if ($sort_joined === 'asc') {
        $order_by = "ORDER BY joinees_count ASC, r.id DESC";
    } elseif ($sort_joined === 'desc') {
        $order_by = "ORDER BY joinees_count DESC, r.id DESC";
    }

    $stmt = $pdo->prepare("SELECT r.*, p.full_name, p.email, p.whatsapp, p.linked_alumni_id,
                                $alumni_wa_select a.mobile AS alumni_mobile, a.secondary_mobile AS alumni_sec_mobile,
                                rp.academic_year, rp.alumni_earning,
                                (SELECT COUNT(*) FROM referral_earnings re WHERE re.referee_id = r.id) AS joinees_count
                         FROM referees r 
                         JOIN peppians p ON p.id = r.peppian_id 
                         JOIN referral_programs rp ON rp.id = r.program_id
                         LEFT JOIN alumni a ON a.id = p.linked_alumni_id
                         $where_clause
                         $order_by");
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $r) { $r['wallet'] = referee_wallet($pdo, $r['id']); $referees[] = $r; }
} catch (Exception $e) { error_log('referees: ' . $e->getMessage()); }

// Analytics
$an = ['joined' => 0, 'credited' => 0.0, 'paid' => 0.0, 'user_benefit' => 0.0, 'pending' => 0.0];
try {
    $an['joined']   = (int)$pdo->query("SELECT COUNT(*) FROM referral_earnings")->fetchColumn();
    $an['credited'] = (float)$pdo->query("SELECT COALESCE(SUM(credited_amount),0) FROM referral_earnings")->fetchColumn();
    $an['paid']     = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM referral_payouts")->fetchColumn();
    $an['pending']  = (float)$pdo->query("SELECT COALESCE(SUM(full_amount - credited_amount),0) FROM referral_earnings WHERE status IN ('pending','half')")->fetchColumn();
    $an['user_benefit'] = (float)$pdo->query("SELECT COALESCE(SUM(coupon_discount),0) FROM users WHERE referral_code IS NOT NULL AND referral_code <> ''")->fetchColumn();
} catch (Exception $e) {}

// Coupons & Redemptions
$coupons = [];
$coupon_stats = ['total_coupons' => 0, 'active_coupons' => 0, 'total_redemptions' => 0, 'total_discount_given' => 0.0];
$coupon_redemptions_list = [];
$search_coupon_usage = trim($_GET['search_coupon_usage'] ?? '');

try { 
    $coupons = $pdo->query("SELECT * FROM coupons ORDER BY status='active' DESC, id DESC")->fetchAll(); 
    $coupon_stats['total_coupons'] = count($coupons);
    foreach ($coupons as $c) {
        if (($c['status'] ?? '') === 'active') {
            $coupon_stats['active_coupons']++;
        }
    }
    $coupon_stats['total_redemptions'] = (int)$pdo->query("SELECT COUNT(*) FROM coupon_redemptions")->fetchColumn();
    $coupon_stats['total_discount_given'] = (float)$pdo->query("SELECT COALESCE(SUM(discount_applied), 0) FROM coupon_redemptions")->fetchColumn();
    
    // Fetch redemptions with user details
    $redemption_sql = "
        SELECT cr.*, u.name AS student_name, u.phone AS student_phone, u.pepp_course, u.pepp_academic_year, u.status AS student_status
        FROM coupon_redemptions cr
        LEFT JOIN users u ON (cr.user_id IS NOT NULL AND u.user_id = cr.user_id) OR (cr.user_id IS NULL AND u.email = cr.email)
    ";
    $redemption_params = [];
    if ($search_coupon_usage !== '') {
        $redemption_sql .= " WHERE (cr.coupon_code LIKE ? OR cr.user_id LIKE ? OR cr.email LIKE ? OR u.name LIKE ?) ";
        $like_term = "%$search_coupon_usage%";
        $redemption_params = [$like_term, $like_term, $like_term, $like_term];
    }
    $redemption_sql .= " ORDER BY cr.redeemed_at DESC LIMIT 100";
    $redemption_stmt = $pdo->prepare($redemption_sql);
    $redemption_stmt->execute($redemption_params);
    $coupon_redemptions_list = $redemption_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log('coupons_data: ' . $e->getMessage());
}

$active_page = 'marketing';
$page_title  = 'Marketing';
$page_sub    = 'Referral earning program & discount coupons';
include 'includes/admin_nav.php';
?>

<?php if ($success_message): ?><div class="alert alert-success"><i class="fas fa-circle-check"></i><span><?php echo e($success_message); ?></span></div><?php endif; ?>
<?php if ($error_message):   ?><div class="alert alert-error"><i class="fas fa-triangle-exclamation"></i><span><?php echo e($error_message); ?></span></div><?php endif; ?>

<div class="tabs" style="margin-bottom:18px;">
    <a class="tab <?php echo $tab === 'referral' ? 'active' : ''; ?>" href="?tab=referral"><i class="fas fa-gift"></i> Referral Program</a>
    <a class="tab <?php echo $tab === 'coupons' ? 'active' : ''; ?>" href="?tab=coupons"><i class="fas fa-ticket"></i> Discount Coupons</a>
</div>

<?php if ($tab === 'referral'): ?>
<!-- ════ REFERRAL PROGRAM ════ -->
<div class="stats-grid">
    <div class="stat-card"><div class="stat-top"><span class="stat-label">Users Joined</span><span class="stat-icon violet"><i class="fas fa-users"></i></span></div><div class="stat-value"><?php echo $an['joined']; ?></div><div class="stat-hint">Via referral codes</div></div>
    <div class="stat-card"><div class="stat-top"><span class="stat-label">Alumni Credited</span><span class="stat-icon green"><i class="fas fa-indian-rupee-sign"></i></span></div><div class="stat-value">₹<?php echo number_format($an['credited'], 0); ?></div><div class="stat-hint">Earnings credited</div></div>
    <div class="stat-card"><div class="stat-top"><span class="stat-label">Paid Out</span><span class="stat-icon green"><i class="fas fa-money-bill-wave"></i></span></div><div class="stat-value">₹<?php echo number_format($an['paid'], 0); ?></div><div class="stat-hint">To referees</div></div>
    <div class="stat-card"><div class="stat-top"><span class="stat-label">User Benefits</span><span class="stat-icon amber"><i class="fas fa-tags"></i></span></div><div class="stat-value">₹<?php echo number_format($an['user_benefit'], 0); ?></div><div class="stat-hint">Discounts given</div></div>
</div>

<div class="panel">
    <div class="panel-head" style="cursor:pointer;" onclick="toggleCollapse('ref-earning-body', 'ref-earning-arrow')">
        <span class="head-icon"><i class="fas fa-gift"></i></span>
        <h2>Alumni Referral Earning Program</h2>
        <div style="margin-left:auto; display:flex; align-items:center; gap:10px;">
            <a href="?tab=referral&export=referral" class="btn btn-sm btn-soft-green" onclick="event.stopPropagation()"><i class="fas fa-file-excel"></i> Export Analytics</a>
            <i class="fas fa-chevron-down" id="ref-earning-arrow" style="transition: transform 0.2s;"></i>
        </div>
    </div>
    <div class="panel-body" id="ref-earning-body" style="display:none;">
        <?php
            $__activeProg = null;
            foreach ($programs as $__p) { if ($__p['status'] === 'active') { $__activeProg = $__p; break; } }
            if ($__activeProg): ?>
            <div class="alert alert-info" style="margin-bottom:14px;"><i class="fas fa-circle-info"></i><span>The <strong><?php echo e($__activeProg['academic_year']); ?></strong> program is currently <strong>active</strong>. To start a different year's program, set this one to <em>Inactive</em> first. Editing amounts here changes only future referrals - existing earnings stay frozen.</span></div>
            <?php endif; ?>
            <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="save_program">
            <div class="form-grid">
                <div class="field"><label>PEPP Academic Year (Active) <span class="req">*</span></label>
                    <select name="academic_year" id="prog-year" onchange="loadProgram()" required>
                        <option value="">Select…</option>
                        <?php foreach ($active_years as $y): ?><option value="<?php echo e($y); ?>"><?php echo e($y); ?></option><?php endforeach; ?>
                    </select>
                    <?php if (empty($active_years)): ?><div class="help" style="color:#ef4444;">No active academic year - set one in Settings.</div><?php endif; ?>
                </div>
                <div class="field"><label>Referral Discount (₹ for the user)</label><input type="number" step="0.01" min="0" name="user_discount" id="prog-discount" value="0"></div>
                <div class="field"><label>Alumni Earning per Referral (₹)</label><input type="number" step="0.01" min="0" name="alumni_earning" id="prog-earning" value="0"></div>
                <div class="field"><label>Referral ID Prefix</label><input type="text" name="id_prefix" id="prog-prefix" value="PEPPREF"></div>
                <div class="field"><label>ID Start Sequence</label><input type="number" min="1" name="id_start" id="prog-idstart" value="1001"></div>
                <div class="field"><label>Start Date</label><input type="date" name="start_date" id="prog-start"></div>
                <div class="field"><label>End Date (referral expiry)</label><input type="date" name="end_date" id="prog-end"></div>
                <div class="field"><label>Status</label><select name="status" id="prog-status"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
            </div>
            <div style="display:flex; gap:24px; flex-wrap:wrap; margin:12px 0;">
                <label class="switch-row"><input type="checkbox" name="once_per_user" id="prog-once" checked> A user can use a referral code only <strong>once</strong></label>
                <label class="switch-row"><input type="checkbox" name="partial_credit" id="prog-partial"> <strong>Partial credit</strong> (50% on join + onboarding, 50% on dues cleared)</label>
            </div>
            <div class="field full"><label>Referee Terms &amp; Conditions <button type="button" class="btn btn-sm btn-outline" onclick="openModal('terms-modal')" style="margin-left:8px;">Edit</button></label>
                <textarea name="terms" id="prog-terms" rows="3" placeholder="Terms shown to referees"><?php echo e($DEFAULT_TERMS); ?></textarea>
            </div>
            <div class="field full"><label>How to Earn Instructions (Shown to PEPPians step-by-step)</label>
                <textarea name="how_to_earn" id="prog-how-to-earn" rows="4" placeholder="Instructions, one per line (e.g. 1. Share your link...)"><?php echo e($DEFAULT_HOW_TO_EARN); ?></textarea>
            </div>
            <div class="alert alert-info" style="margin-top:8px;"><i class="fas fa-circle-info"></i><span>Activating a program automatically lets <strong>past alumni</strong> (PEPPians not in this active year) apply for it in their portal and share their referral link for this batch.</span></div>
            <div style="display:flex; justify-content:flex-end;"><button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Program</button></div>
        </form>
    </div>
</div>

<?php if (!empty($programs)): ?>
<div class="panel">
    <div class="panel-head" style="cursor:pointer;" onclick="toggleCollapse('programs-body', 'programs-arrow')">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-layer-group"></i></span>
        <h2>Programs</h2>
        <i class="fas fa-chevron-down" id="programs-arrow" style="margin-left:auto; transition: transform 0.2s;"></i>
    </div>
    <div class="panel-body flush table-wrap" id="programs-body" style="display:none;">
        <table class="data-table"><thead><tr><th>Year</th><th>User Discount</th><th>Alumni Earning</th><th>Window</th><th>Rules</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($programs as $p): ?>
            <tr>
                <td class="cell-main"><?php echo e($p['academic_year']); ?></td>
                <td>₹<?php echo number_format((float)$p['user_discount'], 0); ?></td>
                <td>₹<?php echo number_format((float)$p['alumni_earning'], 0); ?></td>
                <td class="cell-sub"><?php echo $p['start_date'] ? date('d M Y', strtotime($p['start_date'])) : '-'; ?> → <?php echo $p['end_date'] ? date('d M Y', strtotime($p['end_date'])) : '-'; ?></td>
                <td class="cell-sub"><?php echo $p['once_per_user'] ? 'Once/user' : 'Multi'; ?><?php echo $p['partial_credit'] ? ' · Partial' : ''; ?></td>
                <td><span class="badge <?php echo $p['status'] === 'active' ? 'green' : 'gray'; ?>"><?php echo ucfirst($p['status']); ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
    </div>
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--green-soft);color:var(--green-ink);"><i class="fas fa-wallet"></i></span><h2>Referees &amp; Earning Wallets (<?php echo count($referees); ?>)</h2></div>
    
    <!-- Referee Search Form -->
    <div class="panel-body" style="border-bottom: 1px solid var(--border); padding: 14px 20px;">
        <form method="GET" class="filter-bar" style="display:flex; gap:10px; align-items:end; margin:0; flex-wrap:wrap;">
            <input type="hidden" name="tab" value="referral">
            <?php if ($sort_joined): ?><input type="hidden" name="sort_joined" value="<?php echo e($sort_joined); ?>"><?php endif; ?>
            <div class="field" style="margin:0; flex:1; min-width:240px;">
                <label style="font-weight:600; font-size:0.75rem; color:var(--text-muted); margin-bottom:4px; display:block;">Search Referee</label>
                <input type="text" name="search_referee" value="<?php echo e($search_referee); ?>" placeholder="Alumnus name, email, or referral code" style="width:100%; padding:8px 12px; border-radius:6px; border:1px solid var(--border); font-size:0.85rem;">
            </div>
            <div style="display:flex; gap:8px;">
                <button type="submit" class="btn btn-primary" style="height:38px;"><i class="fas fa-search"></i> Search</button>
                <?php if ($search_referee !== '' || $sort_joined !== ''): ?>
                    <a href="?tab=referral" class="btn btn-outline" style="height:38px; display:inline-flex; align-items:center; justify-content:center; text-decoration:none;">Reset</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <div class="panel-body flush table-wrap">
        <?php if (empty($referees)): ?>
            <div class="empty-state"><i class="fas fa-wallet"></i><p>No referees have joined yet. Alumni apply from their portal once a program is active.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Alumnus</th>
                    <th>Referral Code</th>
                    <th>Year</th>
                    <th>
                        Joined
                        <div style="display:inline-flex; flex-direction:column; vertical-align:middle; margin-left:4px; font-size:9px; line-height:1;">
                            <a href="?tab=referral&sort_joined=asc&search_referee=<?php echo urlencode($search_referee); ?>" style="color: <?php echo $sort_joined === 'asc' ? 'var(--accent)' : '#94a3b8'; ?>;"><i class="fas fa-chevron-up"></i></a>
                            <a href="?tab=referral&sort_joined=desc&search_referee=<?php echo urlencode($search_referee); ?>" style="color: <?php echo $sort_joined === 'desc' ? 'var(--accent)' : '#94a3b8'; ?>;"><i class="fas fa-chevron-down"></i></a>
                        </div>
                    </th>
                    <th>Credited</th>
                    <th>Pending</th>
                    <th>Paid</th>
                    <th>Balance</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($referees as $r): $w = $r['wallet']; ?>
                <tr>
                    <td>
                        <div class="cell-main"><?php echo e($r['full_name']); ?></div>
                        <div class="cell-sub">
                            <?php echo e($r['email']); ?>
                            <?php if ($r['payout_method']): ?>
                                <br>
                                <?php echo e($r['payout_method']); ?>: 
                                <span class="copyable-upi" style="font-weight:600; color:var(--text);"><?php echo e($r['payout_details']); ?></span>
                                <button type="button" class="btn-copy-upi" onclick="copyToClipboard('<?php echo e($r['payout_details']); ?>', this)" style="background:none; border:none; color:var(--accent); cursor:pointer; padding:0 4px; font-size:0.75rem; vertical-align:middle;" title="Copy details">
                                    <i class="far fa-copy"></i>
                                </button>
                            <?php endif; ?>
                        </div>
                        <?php
                        $ref_phone = '';
                        if (!empty($r['whatsapp'])) {
                            $ref_phone = $r['whatsapp'];
                        } elseif (!empty($r['alumni_whatsapp'])) {
                            $ref_phone = $r['alumni_whatsapp'];
                        } elseif (!empty($r['alumni_mobile'])) {
                            $ref_phone = $r['alumni_mobile'];
                        } elseif (!empty($r['alumni_sec_mobile'])) {
                            $ref_phone = $r['alumni_sec_mobile'];
                        }
                        $ref_phone = trim($ref_phone);
                        if ($ref_phone !== ''):
                            $clean_digits = preg_replace('/\D/', '', $ref_phone);
                            if (strpos($clean_digits, '0') === 0 && strlen($clean_digits) === 11) {
                                $clean_digits = substr($clean_digits, 1);
                            }
                            $wa_num = (strlen($clean_digits) === 10) ? '91' . $clean_digits : $clean_digits;
                            $restricted_alumni = is_credential_restricted('alumni');
                            $restricted_students = is_credential_restricted('students');
                            $is_restricted = ($restricted_alumni || $restricted_students);
                        ?>
                            <div style="margin-top: 6px; display: flex; gap: 6px;">
                                <?php if ($is_restricted && !can_admin_whatsapp_chat()): ?>
                                    <a class="btn btn-sm btn-whatsapp" href="javascript:void(0)" onclick="alert('Access to WhatsApp chat is restricted.')" style="text-decoration: none; opacity:0.6; cursor:not-allowed;" title="WhatsApp chat denied"><i class="fab fa-whatsapp"></i> Chat</a>
                                <?php else: ?>
                                    <a class="btn btn-sm btn-whatsapp" href="https://wa.me/<?php echo e($wa_num); ?>" target="_blank" title="WhatsApp: <?php echo e($ref_phone); ?>" style="text-decoration: none;"><i class="fab fa-whatsapp"></i> Chat</a>
                                <?php endif; ?>
                                <a class="btn btn-sm btn-outline" href="tel:<?php echo e($clean_digits); ?>" title="Call: <?php echo e($ref_phone); ?>" style="text-decoration: none;"><i class="fas fa-phone"></i> Call</a>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="badge violet"><?php echo e($r['referral_code']); ?></span>
                        <div style="font-size:0.7rem; color:var(--text-muted); margin-top:4px; white-space:nowrap;">
                            <?php echo date('d M Y, h:i A', strtotime($r['created_at'])); ?>
                        </div>
                    </td>
                    <td class="cell-sub"><?php echo e($r['academic_year']); ?></td>
                    <td><?php echo (int)$w['joined']; ?></td>
                    <td>₹<?php echo number_format($w['credited'], 0); ?></td>
                    <td><?php echo $w['pending'] > 0 ? '<span class="badge amber">₹' . number_format($w['pending'], 0) . '</span>' : '-'; ?></td>
                    <td>₹<?php echo number_format($w['paid'], 0); ?></td>
                    <td><?php echo $w['balance'] > 0 ? '<span class="badge green">₹' . number_format($w['balance'], 0) . '</span>' : '<span class="cell-sub">Clear</span>'; ?></td>
                    <td style="text-align:right; white-space:nowrap;">
                        <button class="btn btn-sm btn-soft-blue" onclick="viewJoinees(<?php echo (int)$r['id']; ?>, '<?php echo e($r['full_name']); ?>')" title="View Joinees"><i class="fas fa-users"></i></button>
                        <button class="btn btn-sm btn-primary" onclick='openPay(<?php echo json_encode(["id"=>(int)$r["id"],"name"=>$r["full_name"],"balance"=>round($w["balance"],2)], JSON_HEX_APOS|JSON_HEX_QUOT); ?>)'><i class="fas fa-money-bill"></i></button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- Terms editor modal -->
<div class="modal-backdrop" id="terms-modal">
    <div class="modal" style="max-width:640px;">
        <div class="modal-head"><h3><i class="fas fa-file-contract" style="color:var(--accent);"></i> Referee Terms &amp; Conditions</h3><button class="modal-close" onclick="closeModal('terms-modal')"><i class="fas fa-xmark"></i></button></div>
        <div class="modal-body"><textarea id="terms-editor" rows="14" style="width:100%;font-family:inherit;font-size:.85rem;line-height:1.6;"><?php echo e($DEFAULT_TERMS); ?></textarea></div>
        <div class="modal-foot"><button type="button" class="btn btn-outline" onclick="closeModal('terms-modal')">Cancel</button><button type="button" class="btn btn-primary" onclick="document.getElementById('prog-terms').value=document.getElementById('terms-editor').value;closeModal('terms-modal');">Use these terms</button></div>
    </div>
</div>

<!-- Pay referee modal -->
<div class="modal-backdrop" id="pay-modal">
    <div class="modal" style="max-width:520px;">
        <div class="modal-head"><h3><i class="fas fa-money-bill-wave" style="color:var(--accent);"></i> Pay Referee</h3><button class="modal-close" onclick="closeModal('pay-modal')"><i class="fas fa-xmark"></i></button></div>
        <form method="POST" enctype="multipart/form-data">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="pay_referee">
            <input type="hidden" name="referee_id" id="pay-id">
            <div class="modal-body">
                <div class="alert alert-info"><i class="fas fa-user"></i><span id="pay-name"></span></div>
                <div class="form-grid">
                    <div class="field"><label>Amount (₹) <span class="req">*</span></label><input type="number" step="0.01" min="0" name="amount" id="pay-amount" required></div>
                    <div class="field"><label>Credit Date</label><input type="date" name="paid_date" value="<?php echo date('Y-m-d'); ?>"></div>
                    <div class="field"><label>Payment Account</label><select name="payment_account_id"><option value="">-</option><?php foreach ($payment_accounts as $a): ?><option value="<?php echo (int)$a['id']; ?>"><?php echo e($a['account_name']); ?></option><?php endforeach; ?></select></div>
                    <div class="field"><label>Remarks</label><input type="text" name="remarks" placeholder="Optional"></div>
                    <div class="field full"><label>Payment Proof (screenshot/invoice)</label><input type="file" name="proof" accept="image/*,.pdf"></div>
                </div>
            </div>
            <div class="modal-foot"><button type="button" class="btn btn-outline" onclick="closeModal('pay-modal')">Cancel</button><button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Record Payout</button></div>
        </form>
    </div>
</div>

<!-- View joinees modal -->
<div class="modal-backdrop" id="joinees-modal">
    <div class="modal" style="max-width:760px; width:90%;">
        <div class="modal-head">
            <h3><i class="fas fa-users" style="color:var(--accent);"></i> Referred Learners</h3>
            <button class="modal-close" onclick="closeModal('joinees-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <div class="modal-body" style="max-height: 400px; overflow-y: auto;">
            <div class="alert alert-info" style="margin-bottom:12px;"><i class="fas fa-user-graduate"></i> Alumnus: <strong id="joinees-alumnus-name"></strong></div>
            <div class="table-wrap">
                <table class="data-table" id="joinees-table">
                    <thead>
                        <tr>
                            <th>Learner Name</th>
                            <th>Selected Course</th>
                            <th>Payment Plan</th>
                            <th>Paid Amount</th>
                            <th>Due Amount</th>
                        </tr>
                    </thead>
                    <tbody id="joinees-table-body">
                        <!-- Loaded via AJAX -->
                    </tbody>
                </table>
            </div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn btn-outline" onclick="closeModal('joinees-modal')">Close</button>
        </div>
    </div>
</div>

<?php
$prog_json = [];
foreach ($programs as $p) $prog_json[$p['academic_year']] = $p;
$extra_scripts = "<script>
function toggleCollapse(bodyId, arrowId) {
    var body = document.getElementById(bodyId);
    var arrow = document.getElementById(arrowId);
    if (body.style.display === 'none') {
        body.style.display = 'block';
        arrow.style.transform = 'rotate(180deg)';
    } else {
        body.style.display = 'none';
        arrow.style.transform = 'rotate(0deg)';
    }
}
var PROGRAMS = " . json_encode($prog_json, JSON_HEX_APOS | JSON_HEX_QUOT) . ";
var DEFAULT_HOW_TO_EARN = " . json_encode($DEFAULT_HOW_TO_EARN, JSON_HEX_APOS | JSON_HEX_QUOT) . ";
function loadProgram() {
    var y = document.getElementById('prog-year').value;
    var p = PROGRAMS[y];
    if (!p) return;
    document.getElementById('prog-discount').value = p.user_discount;
    document.getElementById('prog-earning').value = p.alumni_earning;
    document.getElementById('prog-prefix').value = p.id_prefix;
    document.getElementById('prog-idstart').value = p.id_start;
    document.getElementById('prog-start').value = p.start_date || '';
    document.getElementById('prog-end').value = p.end_date || '';
    document.getElementById('prog-status').value = p.status;
    document.getElementById('prog-once').checked = (p.once_per_user == 1);
    document.getElementById('prog-partial').checked = (p.partial_credit == 1);
    if (p.terms) { document.getElementById('prog-terms').value = p.terms; document.getElementById('terms-editor').value = p.terms; }
    document.getElementById('prog-how-to-earn').value = p.how_to_earn || DEFAULT_HOW_TO_EARN;
}
function openPay(r) {
    document.getElementById('pay-id').value = r.id;
    document.getElementById('pay-name').textContent = r.name + ' - balance ₹' + Number(r.balance).toLocaleString('en-IN');
    document.getElementById('pay-amount').value = r.balance > 0 ? r.balance : '';
    openModal('pay-modal');
}
function viewJoinees(refereeId, name) {
    document.getElementById('joinees-alumnus-name').textContent = name;
    const tbody = document.getElementById('joinees-table-body');
    tbody.innerHTML = \"<tr><td colspan='5' style='text-align:center; padding:20px;'><i class='fas fa-spinner fa-spin'></i> Loading...</td></tr>\";
    openModal('joinees-modal');
    
    fetch('marketing.php?get_joinees=' + refereeId)
        .then(r => r.json())
        .then(data => {
            tbody.innerHTML = '';
            if (data && data.length > 0) {
                data.forEach(j => {
                    const tr = document.createElement('tr');
                    tr.innerHTML = \"<td><div class='cell-main'>\" + escapeHtml(j.student_name) + \"</div></td>\" +
                                   \"<td>\" + escapeHtml(j.course) + \"</td>\" +
                                   \"<td><span class='badge \" + (j.payment_plan.toLowerCase() === 'installment' ? 'amber' : 'green') + \"'>\" + escapeHtml(j.payment_plan) + \"</span></td>\" +
                                   \"<td>₹\" + Number(j.paid_amount).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + \"</td>\" +
                                   \"<td>₹\" + Number(j.due_amount).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + \"</td>\";
                    tbody.appendChild(tr);
                });
            } else {
                tbody.innerHTML = \"<tr><td colspan='5' style='text-align:center; padding:20px; color:#666;'>No learners have joined using this referral code yet.</td></tr>\";
            }
        })
        .catch(err => {
            console.error(err);
            tbody.innerHTML = \"<tr><td colspan='5' style='text-align:center; padding:20px; color:red;'><i class='fas fa-triangle-exclamation'></i> Error loading joinees.</td></tr>\";
        });
}
function escapeHtml(text) {
    if (!text) return '';
    return text.toString()
        .replace(/&/g, \"&amp;\")
        .replace(/</g, \"&lt;\")
        .replace(/>/g, \"&gt;\")
        .replace(/\"/g, \"&quot;\")
        .replace(/'/g, \"&#039;\");
}
function copyToClipboard(text, btn) {
    navigator.clipboard.writeText(text).then(function() {
        var icon = btn.querySelector(\"i\");
        if (icon) {
            icon.className = \"fas fa-check\";
            icon.style.color = \"#10b981\";
            setTimeout(function() {
                icon.className = \"far fa-copy\";
                icon.style.color = \"\";
            }, 2000);
        }
    }).catch(function(err) {
        console.error(\"Failed to copy: \", err);
    });
}
</script>";
include 'includes/admin_footer.php';
?>

<?php else: /* ════ COUPONS ════ */ ?>

<!-- ════ COUPONS STATS CARDS ════ -->
<div class="stats-grid" style="margin-bottom: 20px;">
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Total Coupons</span><span class="stat-icon violet"><i class="fas fa-ticket"></i></span></div>
        <div class="stat-value"><?php echo $coupon_stats['total_coupons']; ?></div>
        <div class="stat-hint"><?php echo $coupon_stats['active_coupons']; ?> Active Campaigns</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Active Coupons</span><span class="stat-icon green"><i class="fas fa-circle-check"></i></span></div>
        <div class="stat-value"><?php echo $coupon_stats['active_coupons']; ?></div>
        <div class="stat-hint">Ready for checkout</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Total Redemptions</span><span class="stat-icon blue"><i class="fas fa-tags"></i></span></div>
        <div class="stat-value"><?php echo number_format($coupon_stats['total_redemptions']); ?></div>
        <div class="stat-hint">Times coupons used</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Discounts Given</span><span class="stat-icon amber"><i class="fas fa-indian-rupee-sign"></i></span></div>
        <div class="stat-value">₹<?php echo number_format($coupon_stats['total_discount_given'], 0); ?></div>
        <div class="stat-hint">Total student savings</div>
    </div>
</div>

<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-ticket"></i></span><h2>Discount Coupons</h2>
        <div class="head-right"><button class="btn btn-sm btn-primary" onclick="openCoupon()"><i class="fas fa-plus"></i> New Coupon</button></div>
    </div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($coupons)): ?>
            <div class="empty-state"><i class="fas fa-ticket"></i><p>No coupons yet. Create one to offer discounts at registration.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>Code</th><th>Discount</th><th>Scope</th><th>Usage</th><th>Window</th><th>Status</th><th style="text-align:right;">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($coupons as $c): ?>
                <tr>
                    <td><div class="cell-main"><?php echo e($c['code']); ?></div><?php if ($c['description']): ?><div class="cell-sub"><?php echo e($c['description']); ?></div><?php endif; ?></td>
                    <td class="cell-main"><?php echo $c['discount_type'] === 'percent' ? (rtrim(rtrim(number_format((float)$c['discount_value'],2),'0'),'.') . '%') : ('₹' . number_format((float)$c['discount_value'], 0)); ?><?php echo $c['max_discount'] !== null ? '<div class="cell-sub">max ₹' . number_format((float)$c['max_discount'],0) . '</div>' : ''; ?></td>
                    <td class="cell-sub"><?php echo e($c['scope_year'] ?: 'Any year'); ?><?php echo $c['scope_course'] ? '<br>' . e($c['scope_course']) : ''; ?></td>
                    <td class="cell-sub"><?php echo (int)$c['used_count']; ?><?php echo $c['usage_limit'] !== null ? ' / ' . (int)$c['usage_limit'] : ''; ?><?php echo $c['per_user_once'] ? '<br>once/user' : ''; ?></td>
                    <td class="cell-sub"><?php echo $c['start_date'] ? date('d M', strtotime($c['start_date'])) : '-'; ?> → <?php echo $c['end_date'] ? date('d M Y', strtotime($c['end_date'])) : '-'; ?></td>
                    <td><span class="badge <?php echo $c['status'] === 'active' ? 'green' : 'gray'; ?>"><?php echo ucfirst($c['status']); ?></span></td>
                    <td style="text-align:right; white-space:nowrap;">
                        <button class="btn btn-sm btn-outline" onclick='editCoupon(<?php echo json_encode([
                            "id"=>(int)$c["id"],"code"=>$c["code"],"description"=>(string)$c["description"],"discount_type"=>$c["discount_type"],
                            "discount_value"=>$c["discount_value"],"max_discount"=>$c["max_discount"],"scope_year"=>(string)$c["scope_year"],
                            "scope_course"=>(string)$c["scope_course"],"usage_limit"=>$c["usage_limit"],"per_user_once"=>(int)$c["per_user_once"],
                            "start_date"=>(string)$c["start_date"],"end_date"=>(string)$c["end_date"],"status"=>$c["status"],
                            "restrict_alumni"=>(int)($c["restrict_alumni"] ?? 0),"restrict_non_alumni"=>(int)($c["restrict_non_alumni"] ?? 0),
                            "assigned_emails"=>(string)($c["assigned_emails"] ?? ""),"visibility"=>(string)($c["visibility"] ?? "public")
                        ], JSON_HEX_APOS|JSON_HEX_QUOT); ?>)'><i class="fas fa-pen"></i></button>
                        <form method="POST" style="display:inline;"><?php echo csrf_field(); ?><input type="hidden" name="action" value="toggle_coupon"><input type="hidden" name="coupon_id" value="<?php echo (int)$c['id']; ?>"><button class="btn btn-sm btn-soft-amber"><i class="fas fa-power-off"></i></button></form>
                        <?php if (can_delete()): ?>
                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this coupon?');"><?php echo csrf_field(); ?><input type="hidden" name="action" value="delete_coupon"><input type="hidden" name="coupon_id" value="<?php echo (int)$c['id']; ?>"><button class="btn btn-sm btn-soft-red"><i class="fas fa-trash"></i></button></form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- ════ COUPON USAGE & REDEMPTION HISTORY REPORT ════ -->
<div class="panel" style="margin-top: 24px;">
    <div class="panel-head" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
        <div style="display:flex; align-items:center; gap:10px;">
            <span class="head-icon" style="background:rgba(59,130,246,0.1); color:#3b82f6;"><i class="fas fa-clock-rotate-left"></i></span>
            <h2>Coupon Usage &amp; Redemption History (<?php echo count($coupon_redemptions_list); ?>)</h2>
        </div>
    </div>
    
    <div style="padding:0.8rem 1.2rem; background:var(--card-sub, #f8fafc); border-bottom:1px solid var(--border);">
        <form method="GET" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
            <input type="hidden" name="tab" value="coupons">
            <div style="position:relative; flex-grow:1; max-width:400px;">
                <input type="text" name="search_coupon_usage" value="<?php echo e($search_coupon_usage); ?>" placeholder="Search by coupon code, student name, email, or ID..." style="width:100%; padding:8px 12px 8px 34px; border-radius:8px; border:1px solid var(--border); font-size:0.85rem; background:var(--card);">
                <i class="fas fa-search" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-muted); font-size:0.8rem;"></i>
            </div>
            <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-filter"></i> Filter</button>
            <?php if ($search_coupon_usage !== ''): ?>
                <a href="?tab=coupons" class="btn btn-sm btn-outline" style="text-decoration:none;"><i class="fas fa-xmark"></i> Clear</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="panel-body flush table-wrap">
        <?php if (empty($coupon_redemptions_list)): ?>
            <div class="empty-state" style="padding: 2.5rem; text-align: center;">
                <i class="fas fa-ticket-simple" style="font-size:2.5rem; color:var(--text-muted); margin-bottom:10px;"></i>
                <p style="margin:0; font-weight:600; color:var(--text-muted);">No coupon redemptions recorded yet.</p>
                <span style="font-size:0.75rem; color:var(--text-muted);">When students apply coupon codes during enrollment, their usage reports will appear here.</span>
            </div>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Student / Learner</th>
                    <th>Coupon Applied</th>
                    <th>Discount Savings</th>
                    <th>Program / Course</th>
                    <th>Redeemed Date &amp; Time</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($coupon_redemptions_list as $cr): ?>
                <tr>
                    <td>
                        <div class="cell-main" style="font-weight:700;"><?php echo e($cr['student_name'] ?: ($cr['user_id'] ?: 'Guest Student')); ?></div>
                        <div class="cell-sub" style="font-size:0.75rem; color:var(--text-muted);">
                            <?php echo e($cr['email']); ?>
                            <?php if ($cr['user_id']): ?>
                                &bull; <strong style="color:var(--text-main);"><?php echo e($cr['user_id']); ?></strong>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <span class="badge violet" style="font-size:0.75rem; font-weight:700; letter-spacing:0.5px;">
                            <i class="fas fa-ticket" style="margin-right:4px;"></i><?php echo e($cr['coupon_code']); ?>
                        </span>
                    </td>
                    <td>
                        <strong style="color:#10b981; font-size:0.9rem;">₹<?php echo number_format($cr['discount_applied'], 2); ?></strong>
                    </td>
                    <td class="cell-sub">
                        <?php if (!empty($cr['pepp_course'])): ?>
                            <strong style="color:var(--text-main);"><?php echo e($cr['pepp_course']); ?></strong>
                            <?php if (!empty($cr['pepp_academic_year'])): ?>
                                <br><span style="font-size:0.7rem; color:var(--text-muted);">Year: <?php echo e($cr['pepp_academic_year']); ?></span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span style="color:var(--text-muted);">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="font-size:0.8rem; font-weight:600; color:var(--text-main);">
                            <?php echo date('d M Y', strtotime($cr['redeemed_at'])); ?>
                        </div>
                        <div style="font-size:0.7rem; color:var(--text-muted);">
                            <?php echo date('h:i A', strtotime($cr['redeemed_at'])); ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<div class="modal-backdrop" id="coupon-modal">
    <div class="modal" style="max-width:640px;">
        <div class="modal-head"><h3 id="coupon-title"><i class="fas fa-ticket" style="color:var(--accent);"></i> New Coupon</h3><button class="modal-close" onclick="closeModal('coupon-modal')"><i class="fas fa-xmark"></i></button></div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="save_coupon">
            <input type="hidden" name="coupon_id" id="c-id">
            <div class="modal-body">
                <div class="form-grid">
                    <div class="field"><label>Coupon Code <span class="req">*</span></label><input type="text" name="code" id="c-code" required style="text-transform:uppercase;"></div>
                    <div class="field"><label>Description</label><input type="text" name="description" id="c-desc" placeholder="Internal label"></div>
                    <div class="field"><label>Discount Type</label><select name="discount_type" id="c-type"><option value="flat">Flat (₹)</option><option value="percent">Percent (%)</option></select></div>
                    <div class="field"><label>Discount Value</label><input type="number" step="0.01" min="0" name="discount_value" id="c-value"></div>
                    <div class="field"><label>Max Discount (₹, for %)</label><input type="number" step="0.01" min="0" name="max_discount" id="c-max" placeholder="Optional"></div>
                    <div class="field"><label>Scope: Academic Year</label><select name="scope_year" id="c-year"><option value="">Any</option><?php foreach ($all_years as $y): ?><option value="<?php echo e($y); ?>"><?php echo e($y); ?></option><?php endforeach; ?></select></div>
                    <div class="field"><label>Scope: Course</label><select name="scope_course[]" id="c-course" multiple style="height: 100px; padding: 6px;"><option value="">Any</option><?php foreach ($courses as $c): ?><option value="<?php echo e($c); ?>"><?php echo e($c); ?></option><?php endforeach; ?></select><p style="font-size: 0.72rem; color: var(--text-muted); margin-top: 2px;">Hold Ctrl/Cmd to select multiple courses.</p></div>
                    <div class="field"><label>Usage Limit (total)</label><input type="number" min="0" name="usage_limit" id="c-limit" placeholder="Unlimited"></div>
                    <div class="field"><label>Start Date</label><input type="date" name="start_date" id="c-start"></div>
                    <div class="field"><label>End Date</label><input type="date" name="end_date" id="c-end"></div>
                    <div class="field"><label>Status</label><select name="status" id="c-status"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
                    <div class="field"><label>Coupon Visibility</label><select name="visibility" id="c-visibility"><option value="public">Public</option><option value="private">Private</option></select></div>
                    <div class="field full"><label>Assign to Email ID/s (comma/tab separated)</label><textarea name="assigned_emails" id="c-assigned-emails" rows="2" placeholder="e.g. user1@gmail.com, user2@gmail.com"></textarea></div>
                </div>
                <div style="display:flex; flex-direction:column; gap:8px; margin-top:12px; margin-bottom:12px;">
                    <label class="switch-row" style="font-weight: normal; margin:0;"><input type="checkbox" name="restrict_alumni" id="c-restrict-alumni"> Restrict for Alumni students</label>
                    <label class="switch-row" style="font-weight: normal; margin:0;"><input type="checkbox" name="restrict_non_alumni" id="c-restrict-non-alumni"> Restrict for other than alumni</label>
                    <label class="switch-row" style="font-weight: normal; margin:0;"><input type="checkbox" name="per_user_once" id="c-once" checked> Each user can use this coupon only once</label>
                </div>
            </div>
            <div class="modal-foot"><button type="button" class="btn btn-outline" onclick="closeModal('coupon-modal')">Cancel</button><button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Coupon</button></div>
        </form>
    </div>
</div>

<?php
$extra_scripts = "<script>
function setMultiSelectValues(selectId, commaString) {
    var selectEl = document.getElementById(selectId);
    if (!selectEl) return;
    for (var i = 0; i < selectEl.options.length; i++) {
        selectEl.options[i].selected = false;
    }
    if (!commaString) return;
    var values = commaString.split(',').map(function(s) { return s.trim(); });
    for (var i = 0; i < selectEl.options.length; i++) {
        if (values.indexOf(selectEl.options[i].value) !== -1) {
            selectEl.options[i].selected = true;
        }
    }
}
function openCoupon() {
    document.getElementById('coupon-title').innerHTML = '<i class=\\\"fas fa-ticket\\\" style=\\\"color:var(--accent)\\\"></i> New Coupon';
    document.getElementById('c-id').value=''; document.getElementById('c-code').value='';
    document.getElementById('c-desc').value=''; document.getElementById('c-type').value='flat';
    document.getElementById('c-value').value=''; document.getElementById('c-max').value='';
    document.getElementById('c-year').value='';
    setMultiSelectValues('c-course', '');
    document.getElementById('c-limit').value=''; document.getElementById('c-start').value='';
    document.getElementById('c-end').value=''; document.getElementById('c-status').value='active';
    document.getElementById('c-once').checked=true;
    document.getElementById('c-restrict-alumni').checked=false;
    document.getElementById('c-restrict-non-alumni').checked=false;
    document.getElementById('c-assigned-emails').value='';
    document.getElementById('c-visibility').value='public';
    openModal('coupon-modal');
}
function editCoupon(c) {
    document.getElementById('coupon-title').innerHTML = '<i class=\\\"fas fa-pen\\\" style=\\\"color:var(--accent)\\\"></i> Edit Coupon';
    document.getElementById('c-id').value=c.id; document.getElementById('c-code').value=c.code;
    document.getElementById('c-desc').value=c.description||''; document.getElementById('c-type').value=c.discount_type;
    document.getElementById('c-value').value=c.discount_value; document.getElementById('c-max').value=c.max_discount||'';
    document.getElementById('c-year').value=c.scope_year||'';
    setMultiSelectValues('c-course', c.scope_course || '');
    document.getElementById('c-limit').value=(c.usage_limit==null?'':c.usage_limit); document.getElementById('c-start').value=c.start_date||'';
    document.getElementById('c-end').value=c.end_date||''; document.getElementById('c-status').value=c.status;
    document.getElementById('c-once').checked=(c.per_user_once==1);
    document.getElementById('c-restrict-alumni').checked=(c.restrict_alumni==1);
    document.getElementById('c-restrict-non-alumni').checked=(c.restrict_non_alumni==1);
    document.getElementById('c-assigned-emails').value=c.assigned_emails||'';
    document.getElementById('c-visibility').value=c.visibility||'public';
    openModal('coupon-modal');
}
</script>";
include 'includes/admin_footer.php';
?>
<?php endif; ?>
