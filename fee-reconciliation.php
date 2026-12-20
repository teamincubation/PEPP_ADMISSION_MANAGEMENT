<?php
require_once 'includes/auth.php';
require_once 'config/database.php';
require_once 'includes/fee_service.php';

/*
 * PEPP Learning ERP — Read-Only Financial & Historical Fee Reconciliation View (OD-CF-5).
 * Strictly READ-ONLY: zero database writes, zero automatic ledger mutations.
 * Accessible ONLY to Super Admin or explicitly authorized financial administrators
 * without restricted financial credential visibility.
 */
$authorized = is_super_admin()
    || can_access('fee-reconciliation')
    || (function_exists('can_admin_manage_course_fees') && can_admin_manage_course_fees());

if (!$authorized || is_credential_restricted('financials')) {
    http_response_code(403);
    $active_page = 'fee-reconciliation';
    $page_title  = 'Fee Reconciliation';
    $page_sub    = '';
    include 'includes/admin_nav.php';
    echo '<div class="alert alert-error"><i class="fas fa-lock"></i><span>Access Denied: Financial reconciliation requires Super Admin or delegated financial authorization with unrestricted financial visibility.</span></div>';
    include 'includes/admin_footer.php';
    exit();
}

$tab = $_GET['tab'] ?? 'review';
if (!in_array($tab, ['review', 'overpaid', 'variances', 'reconstructed', 'audit'], true)) {
    $tab = 'review';
}

$hasSnapCol    = pepp_fee_column_exists($pdo, 'users', 'course_fee_snapshot');
$hasRevTbl     = pepp_fee_table_exists($pdo, 'student_fee_revisions');
$hasPriceTbl   = pepp_fee_table_exists($pdo, 'pepp_course_price_history');

$reviewRows        = [];
$overpaidRows      = [];
$varianceRows      = [];
$reconstructedRows = [];
$studentRevs       = [];
$priceHistRows     = [];
$load_error        = '';

try {
    $snapSelect = $hasSnapCol
        ? 'u.course_id, u.course_fee_snapshot, u.course_fee_locked_at, u.course_fee_source, u.fee_review_required, u.fee_review_reason,'
        : 'NULL AS course_id, NULL AS course_fee_snapshot, NULL AS course_fee_locked_at, NULL AS course_fee_source, 0 AS fee_review_required, NULL AS fee_review_reason,';

    $allUsers = $pdo->query("
        SELECT u.id, u.user_id, u.name, u.pepp_course, u.pepp_academic_year, u.status, u.student_status,
               u.payment_plan, u.total_fee, u.discount_amount, u.coupon_discount, u.paid_amount,
               {$snapSelect}
               COALESCE(inst.paid_sum, 0) AS inst_paid_sum,
               COALESCE(inst.pending_sum, 0) AS inst_pending_sum,
               COALESCE(inst.pending_cnt, 0) AS inst_pending_cnt
          FROM users u
          LEFT JOIN (
              SELECT user_id,
                     SUM(CASE WHEN status IN ('approved','paid') THEN COALESCE(paid_amount, amount) ELSE 0 END) AS paid_sum,
                     SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END) AS pending_sum,
                     SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_cnt
                FROM instalment_details
               GROUP BY user_id
          ) inst ON inst.user_id = u.user_id
         ORDER BY u.id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($allUsers as $u) {
        $regPaise      = pepp_rupees_to_paise($u['paid_amount'] ?? 0);
        $instPaidPaise = pepp_rupees_to_paise($u['inst_paid_sum'] ?? 0);
        $pendSumPaise  = pepp_rupees_to_paise($u['inst_pending_sum'] ?? 0);
        $collectedP    = $regPaise + $instPaidPaise;
        $isApproved    = ((string)$u['status'] === 'approved');
        $isDropout     = ((string)($u['student_status'] ?? '') === 'dropout');
        $netPaise      = $isApproved ? pepp_rupees_to_paise($u['total_fee'] ?? 0) : null;
        $snapNull      = ($u['course_fee_snapshot'] === null || $u['course_fee_snapshot'] === '');
        $revReq        = ((int)($u['fee_review_required'] ?? 0) === 1);

        $u['_collected']   = pepp_paise_to_rupees($collectedP);
        $u['_pending_sum'] = pepp_paise_to_rupees($pendSumPaise);
        $u['_net']         = $netPaise !== null ? pepp_paise_to_rupees($netPaise) : null;

        // 1. Unresolved / Fee Review Queue
        if ($hasSnapCol && ($revReq || $snapNull)) {
            $reviewRows[] = $u;
        }

        // 2. Reconstructed historical snapshots
        if ($hasSnapCol && (string)($u['course_fee_source'] ?? '') === 'backfill_reconstructed') {
            $reconstructedRows[] = $u;
        }

        // 3. Overpaid / Credit accounts (collected > net payable)
        if ($isApproved && $netPaise !== null && $collectedP > $netPaise) {
            $u['_overpaid'] = pepp_paise_to_rupees($collectedP - $netPaise);
            $overpaidRows[] = $u;
        }

        // 4. Schedule Variances (excluding dropouts and already-overpaid)
        if ($isApproved && !$isDropout && $netPaise !== null) {
            $varianceP = ($collectedP + $pendSumPaise) - $netPaise;
            if ($varianceP !== 0) {
                $u['_variance_paise'] = $varianceP;
                $u['_variance']       = pepp_paise_to_rupees($varianceP);
                if (abs($varianceP) === 100) {
                    $u['_variance_kind'] = 'Legacy ±₹1 Rounding';
                } elseif ((string)($u['payment_plan'] ?? '') === 'One Time' && $pendSumPaise === 0 && $collectedP < $netPaise) {
                    $u['_variance_kind'] = 'One-Time Unscheduled Balance';
                } elseif ($collectedP > $netPaise) {
                    $u['_variance_kind'] = 'Overpaid / Credit Account';
                } else {
                    $u['_variance_kind'] = 'Schedule Mismatch';
                }
                $varianceRows[] = $u;
            }
        }
    }

    if ($hasRevTbl) {
        $studentRevs = $pdo->query("
            SELECT r.*, u.name AS student_name
              FROM student_fee_revisions r
              LEFT JOIN users u ON u.user_id = r.user_id
             ORDER BY r.created_at DESC, r.id DESC
             LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    if ($hasPriceTbl) {
        $priceHistRows = $pdo->query("
            SELECT *
              FROM pepp_course_price_history
             ORDER BY effective_at DESC, id DESC
             LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('Fee reconciliation load: ' . $e->getMessage());
    $load_error = 'Could not load reconciliation dataset.';
}

$active_page = 'fee-reconciliation';
$page_title  = 'Financial & Fee Reconciliation';
$page_sub    = 'Read-only historical fee review queue, overpayment visibility, schedule variances & audit trails';
include 'includes/admin_nav.php';
?>

<?php if ($load_error): ?>
    <div class="alert alert-error"><i class="fas fa-triangle-exclamation"></i><span><?php echo e($load_error); ?></span></div>
<?php endif; ?>

<div class="alert alert-info">
    <i class="fas fa-eye"></i>
    <span>
        <strong>Strictly Read-Only Reconciliation Dashboard (OD-CF-5):</strong>
        Existing historical records (including legacy ±₹1 rounding schedules, overpaid GST accounts, and One-Time balances) are preserved untouched and never silently mutated. Open any student record below to perform an explicitly authorized Super Admin reconciliation or adjustment.
    </span>
</div>

<?php if (!$hasSnapCol): ?>
<div class="alert alert-warn">
    <i class="fas fa-database"></i>
    <span>Migration #74 has not yet been applied to this database. Historical snapshot queues and audit tables will populate once Migration #74 and its backfill run.</span>
</div>
<?php endif; ?>

<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Fee Review Queue</span><span class="stat-icon amber"><i class="fas fa-triangle-exclamation"></i></span></div>
        <div class="stat-value"><?php echo count($reviewRows); ?></div>
        <div class="stat-hint">Unresolved or flagged snapshots</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Overpaid / Credits</span><span class="stat-icon blue"><i class="fas fa-arrow-trend-up"></i></span></div>
        <div class="stat-value"><?php echo count($overpaidRows); ?></div>
        <div class="stat-hint">Collected &gt; net payable</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Schedule Variances</span><span class="stat-icon violet"><i class="fas fa-scale-balanced"></i></span></div>
        <div class="stat-value"><?php echo count($varianceRows); ?></div>
        <div class="stat-hint">Legacy rounding &amp; gaps</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Reconstructed</span><span class="stat-icon green"><i class="fas fa-shield-halved"></i></span></div>
        <div class="stat-value"><?php echo count($reconstructedRows); ?></div>
        <div class="stat-hint">Verified backfill snapshots</div>
    </div>
</div>

<!-- ── TABS ── -->
<div class="tabs" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px;">
    <a href="?tab=review" class="btn btn-sm <?php echo $tab === 'review' ? 'btn-primary' : 'btn-outline'; ?>">
        <i class="fas fa-triangle-exclamation"></i> Review Queue (<?php echo count($reviewRows); ?>)
    </a>
    <a href="?tab=overpaid" class="btn btn-sm <?php echo $tab === 'overpaid' ? 'btn-primary' : 'btn-outline'; ?>">
        <i class="fas fa-indian-rupee-sign"></i> Overpaid / Credit (<?php echo count($overpaidRows); ?>)
    </a>
    <a href="?tab=variances" class="btn btn-sm <?php echo $tab === 'variances' ? 'btn-primary' : 'btn-outline'; ?>">
        <i class="fas fa-scale-balanced"></i> Schedule Variances (<?php echo count($varianceRows); ?>)
    </a>
    <a href="?tab=reconstructed" class="btn btn-sm <?php echo $tab === 'reconstructed' ? 'btn-primary' : 'btn-outline'; ?>">
        <i class="fas fa-clock-rotate-left"></i> Reconstructed (<?php echo count($reconstructedRows); ?>)
    </a>
    <a href="?tab=audit" class="btn btn-sm <?php echo $tab === 'audit' ? 'btn-primary' : 'btn-outline'; ?>">
        <i class="fas fa-list-check"></i> Audit Trails (<?php echo count($studentRevs) + count($priceHistRows); ?>)
    </a>
</div>

<?php if ($tab === 'review'): ?>
<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--amber-soft);color:var(--amber-ink);"><i class="fas fa-triangle-exclamation"></i></span><h2>Historical Fee Review Queue</h2></div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($reviewRows)): ?>
            <div class="empty-state"><i class="fas fa-circle-check"></i><p>No student records currently flagged for historical fee review.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>Student</th><th>Course &amp; Year</th><th>Status</th><th>Locked Gross</th><th>Net Payable</th><th>Collected</th><th>Review Reason</th><th style="text-align:right;">Open</th></tr></thead>
            <tbody>
            <?php foreach ($reviewRows as $r): ?>
                <tr>
                    <td><div class="cell-main"><?php echo e($r['name']); ?></div><div class="cell-sub"><?php echo e($r['user_id']); ?> (#<?php echo (int)$r['id']; ?>)</div></td>
                    <td><div class="cell-main" style="font-size:.82rem;"><?php echo e($r['pepp_course']); ?></div><div class="cell-sub"><?php echo e($r['pepp_academic_year']); ?></div></td>
                    <td><span class="badge <?php echo $r['status'] === 'approved' ? 'green' : 'amber'; ?>"><?php echo ucfirst($r['status']); ?></span></td>
                    <td><?php echo $r['course_fee_snapshot'] !== null ? format_financial($r['course_fee_snapshot'], 2) : '<span class="badge red">NULL</span>'; ?></td>
                    <td><?php echo $r['_net'] !== null ? format_financial($r['_net'], 2) : '—'; ?></td>
                    <td><?php echo format_financial($r['_collected'], 2); ?></td>
                    <td class="cell-sub" style="max-width:260px;"><?php echo e($r['fee_review_reason'] ?: 'Snapshot missing'); ?></td>
                    <td style="text-align:right; white-space:nowrap;">
                        <?php if ($r['status'] === 'pending'): ?>
                            <a class="btn btn-sm btn-outline" href="student-approval.php"><i class="fas fa-user-check"></i> Approvals</a>
                        <?php else: ?>
                            <a class="btn btn-sm btn-outline" href="student-details.php?user_id=<?php echo urlencode($r['user_id']); ?>"><i class="fas fa-user"></i> Profile</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'overpaid'): ?>
<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-indian-rupee-sign"></i></span><h2>Overpaid / Account Credit Records</h2></div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($overpaidRows)): ?>
            <div class="empty-state"><i class="fas fa-circle-check"></i><p>No overpaid accounts detected.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>Student</th><th>Course</th><th>Net Payable</th><th>Collected</th><th>Excess / Credit</th><th style="text-align:right;">Open</th></tr></thead>
            <tbody>
            <?php foreach ($overpaidRows as $r): ?>
                <tr>
                    <td><div class="cell-main"><?php echo e($r['name']); ?></div><div class="cell-sub"><?php echo e($r['user_id']); ?></div></td>
                    <td><div class="cell-main" style="font-size:.82rem;"><?php echo e($r['pepp_course']); ?></div><div class="cell-sub"><?php echo e($r['pepp_academic_year']); ?></div></td>
                    <td><?php echo format_financial($r['_net'], 2); ?></td>
                    <td><?php echo format_financial($r['_collected'], 2); ?></td>
                    <td><span class="badge blue">+<?php echo format_financial($r['_overpaid'], 2); ?></span></td>
                    <td style="text-align:right;"><a class="btn btn-sm btn-outline" href="student-details.php?user_id=<?php echo urlencode($r['user_id']); ?>"><i class="fas fa-user"></i> Profile</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'variances'): ?>
<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--violet-soft);color:var(--violet-ink);"><i class="fas fa-scale-balanced"></i></span><h2>Installment &amp; Balance Variances (Legacy Preserved)</h2></div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($varianceRows)): ?>
            <div class="empty-state"><i class="fas fa-circle-check"></i><p>All approved active schedules balance cleanly.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>Student</th><th>Plan</th><th>Net Payable</th><th>Collected</th><th>Unpaid Sched.</th><th>Variance</th><th>Category</th><th style="text-align:right;">Open</th></tr></thead>
            <tbody>
            <?php foreach ($varianceRows as $r): ?>
                <tr>
                    <td><div class="cell-main"><?php echo e($r['name']); ?></div><div class="cell-sub"><?php echo e($r['user_id']); ?></div></td>
                    <td class="cell-sub"><?php echo e($r['payment_plan'] ?: 'One Time'); ?></td>
                    <td><?php echo format_financial($r['_net'], 2); ?></td>
                    <td><?php echo format_financial($r['_collected'], 2); ?></td>
                    <td><?php echo format_financial($r['_pending_sum'], 2); ?></td>
                    <td><span class="badge <?php echo abs((int)$r['_variance_paise']) === 100 ? 'gray' : 'amber'; ?>"><?php echo ($r['_variance'] > 0 ? '+' : '') . format_financial($r['_variance'], 2); ?></span></td>
                    <td><span class="badge violet" style="font-size:.68rem;"><?php echo e($r['_variance_kind']); ?></span></td>
                    <td style="text-align:right;"><a class="btn btn-sm btn-outline" href="student-details.php?user_id=<?php echo urlencode($r['user_id']); ?>"><i class="fas fa-user"></i> Profile</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'reconstructed'): ?>
<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--green-soft);color:var(--green-ink);"><i class="fas fa-shield-halved"></i></span><h2>Reconstructed Historical Snapshots (Backfill)</h2></div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($reconstructedRows)): ?>
            <div class="empty-state"><i class="fas fa-clock-rotate-left"></i><p>No reconstructed snapshots present.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>Student</th><th>Course</th><th>Locked Snapshot</th><th>Net Payable</th><th>Collected</th><th>Review Flag</th><th style="text-align:right;">Open</th></tr></thead>
            <tbody>
            <?php foreach ($reconstructedRows as $r): ?>
                <tr>
                    <td><div class="cell-main"><?php echo e($r['name']); ?></div><div class="cell-sub"><?php echo e($r['user_id']); ?></div></td>
                    <td class="cell-sub"><?php echo e($r['pepp_course']); ?> (<?php echo e($r['pepp_academic_year']); ?>)</td>
                    <td class="cell-main"><?php echo format_financial($r['course_fee_snapshot'], 2); ?></td>
                    <td><?php echo $r['_net'] !== null ? format_financial($r['_net'], 2) : '—'; ?></td>
                    <td><?php echo format_financial($r['_collected'], 2); ?></td>
                    <td><span class="badge <?php echo (int)$r['fee_review_required'] === 1 ? 'amber' : 'green'; ?>"><?php echo (int)$r['fee_review_required'] === 1 ? 'Review Kept' : 'Verified'; ?></span></td>
                    <td style="text-align:right;"><a class="btn btn-sm btn-outline" href="student-details.php?user_id=<?php echo urlencode($r['user_id']); ?>"><i class="fas fa-user"></i> Profile</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'audit'): ?>
<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--amber-soft);color:var(--amber-ink);"><i class="fas fa-user-pen"></i></span><h2>Recent Student Fee Revisions (<?php echo count($studentRevs); ?>)</h2></div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($studentRevs)): ?>
            <div class="empty-state"><i class="fas fa-list-check"></i><p>No student fee revisions logged yet.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>When</th><th>Student</th><th>Type</th><th>Gross Change</th><th>Net Change</th><th>By &amp; Reason</th></tr></thead>
            <tbody>
            <?php foreach ($studentRevs as $sr): ?>
                <tr>
                    <td class="cell-sub" style="white-space:nowrap;"><?php echo date('d M Y, h:i A', strtotime($sr['created_at'])); ?></td>
                    <td><a href="student-details.php?user_id=<?php echo urlencode($sr['user_id']); ?>"><strong><?php echo e($sr['student_name'] ?: $sr['user_id']); ?></strong></a><div class="cell-sub"><?php echo e($sr['user_id']); ?></div></td>
                    <td><span class="badge violet"><?php echo e(ucwords(str_replace('_', ' ', (string)$sr['revision_type']))); ?></span></td>
                    <td class="cell-sub"><?php echo $sr['old_course_fee_snapshot'] !== null ? format_financial($sr['old_course_fee_snapshot'], 2) : 'NULL'; ?> &rarr; <strong><?php echo $sr['new_course_fee_snapshot'] !== null ? format_financial($sr['new_course_fee_snapshot'], 2) : 'NULL'; ?></strong></td>
                    <td class="cell-sub"><?php echo $sr['old_total_fee'] !== null ? format_financial($sr['old_total_fee'], 2) : '—'; ?> &rarr; <strong><?php echo $sr['new_total_fee'] !== null ? format_financial($sr['new_total_fee'], 2) : '—'; ?></strong></td>
                    <td class="cell-sub"><strong><?php echo e($sr['authorized_by_username']); ?></strong>: <?php echo e($sr['reason']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-clock-rotate-left"></i></span><h2>Recent Catalogue Price History (<?php echo count($priceHistRows); ?>)</h2></div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($priceHistRows)): ?>
            <div class="empty-state"><i class="fas fa-clock-rotate-left"></i><p>No catalogue price history rows logged yet.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>Effective At</th><th>Course</th><th>Change</th><th>Type</th><th>Protected</th><th>By &amp; Reason</th></tr></thead>
            <tbody>
            <?php foreach ($priceHistRows as $ph): ?>
                <tr>
                    <td class="cell-sub" style="white-space:nowrap;"><?php echo date('d M Y, h:i A', strtotime($ph['effective_at'])); ?></td>
                    <td><div class="cell-main"><?php echo e($ph['course_name']); ?></div><div class="cell-sub"><?php echo e($ph['academic_year']); ?></div></td>
                    <td><?php echo $ph['previous_fee'] !== null ? format_financial($ph['previous_fee'], 2) : '<em>Initial</em>'; ?> &rarr; <strong><?php echo format_financial($ph['new_fee'], 2); ?></strong></td>
                    <td><span class="badge <?php echo $ph['change_type'] === 'increase' ? 'amber' : ($ph['change_type'] === 'decrease' ? 'blue' : 'gray'); ?>"><?php echo e($ph['change_type']); ?></span></td>
                    <td class="cell-sub"><?php echo (int)$ph['protected_students_count']; ?></td>
                    <td class="cell-sub"><strong><?php echo e($ph['changed_by_username']); ?></strong>: <?php echo e($ph['reason']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php include 'includes/admin_footer.php'; ?>
