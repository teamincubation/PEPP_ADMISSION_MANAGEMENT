<?php
/**
 * PEPP ERP — HRMS Attendance Regularization Approvals (Phase 3)
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_any_permission(['can_regularize_attendance', 'can_manage_attendance'], 'Regularization Approvals');

$page_title  = 'Regularization Approvals';
$page_sub    = 'Review employee attendance regularization requests with full original-timestamp audit';
$active_page = 'hrms-regularization';

require_once 'includes/hrms/hrms_ui_helpers.php';
if (!hrms_phase3_schema_ready($pdo)) {
    hrms_render_phase3_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_regularization_service.php';

$inlineError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        hrms_require_post_csrf();
        $act = hrms_scalar_str($_POST['action'] ?? '');
        $rawRemarks = $_POST['reviewer_remarks'] ?? '';
        if (!is_scalar($rawRemarks)) {
            throw new InvalidArgumentException('Invalid reviewer remarks format.', 422);
        }
        $remarks = trim((string)$rawRemarks);
        if ($act === 'approve_regularization') {
            $reqId = hrms_strict_positive_int($_POST['id'] ?? 0, 'regularization request ID');
            hrms_review_regularization_request($pdo, $reqId, 'approve', $remarks);
            hrms_set_flash('reg_app', 'ok', "Regularization request #{$reqId} approved and attendance updated.");
            hrms_redirect('hrms-regularization-approvals.php?' . http_build_query($_GET));
        } elseif ($act === 'reject_regularization') {
            $reqId = hrms_strict_positive_int($_POST['id'] ?? 0, 'regularization request ID');
            hrms_review_regularization_request($pdo, $reqId, 'reject', $remarks);
            hrms_set_flash('reg_app', 'ok', "Regularization request #{$reqId} rejected cleanly (history preserved).");
            hrms_redirect('hrms-regularization-approvals.php?' . http_build_query($_GET));
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    }
}

$filters = [
    'status'       => hrms_scalar_str($_GET['status'] ?? 'pending', 'pending'),
    'request_type' => hrms_scalar_str($_GET['request_type'] ?? ''),
    'from_date'    => hrms_scalar_str($_GET['from_date'] ?? ''),
    'to_date'      => hrms_scalar_str($_GET['to_date'] ?? ''),
    'q'            => hrms_scalar_str($_GET['q'] ?? ''),
];
if ($filters['status'] === 'all') {
    $filters['status'] = '';
}
$rawPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
try {
    $data = hrms_list_regularization_requests($pdo, $filters, $page, 20);
} catch (InvalidArgumentException $e) {
    $inlineError = $e->getMessage();
    $data = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 20, 'total_pages' => 1];
}
$reqTypes = hrms_regularization_request_types();

include 'includes/admin_nav.php';
hrms_render_flash_banner('reg_app', $inlineError);
?>

<form method="GET" class="filter-bar" style="margin-bottom:14px;">
    <div class="field"><label>Status</label>
        <select name="status">
            <?php $curSt = hrms_scalar_str($_GET['status'] ?? 'pending', 'pending'); ?>
            <?php foreach (['pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected','cancelled'=>'Cancelled','all'=>'All'] as $sk=>$sl): ?>
                <option value="<?php echo hrms_e($sk); ?>" <?php echo $curSt===$sk?'selected':''; ?>><?php echo hrms_e($sl); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label>Type</label>
        <select name="request_type">
            <option value="">All Types</option>
            <?php foreach ($reqTypes as $rk=>$rl): ?>
                <option value="<?php echo hrms_e($rk); ?>" <?php echo $filters['request_type']===$rk?'selected':''; ?>><?php echo hrms_e($rl); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label>From Date</label><input type="date" name="from_date" value="<?php echo hrms_e($filters['from_date']); ?>"></div>
    <div class="field"><label>To Date</label><input type="date" name="to_date" value="<?php echo hrms_e($filters['to_date']); ?>"></div>
    <div class="field"><label>Search</label><input type="text" name="q" value="<?php echo hrms_e($filters['q']); ?>" placeholder="Employee, ID, Reason"></div>
    <div style="display:flex;gap:8px;align-items:flex-end;">
        <button type="submit" data-allow-always="1" class="btn btn-sm btn-primary">Filter</button>
        <a href="hrms-regularization-approvals.php" data-allow-always="1" class="btn btn-sm btn-outline">Reset</a>
    </div>
</form>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-clipboard-check"></i></span>
        <h2>Regularization Queue (<?php echo (int)$data['total']; ?>)</h2>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Employee</th>
                    <th>Date &amp; Type</th>
                    <th>Original Timestamps</th>
                    <th>Requested Timestamps</th>
                    <th>Reason &amp; Evidence</th>
                    <th>Status</th>
                    <th style="text-align:right;">Review Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($data['rows'])): ?>
                <tr><td colspan="8" style="text-align:center;padding:24px;color:var(--muted-foreground);">No regularization requests match the current filter.</td></tr>
            <?php else: foreach ($data['rows'] as $row):
                $badgeCls = ['pending'=>'amber','approved'=>'green','rejected'=>'red','cancelled'=>'gray'][$row['status']] ?? 'gray';
            ?>
                <tr>
                    <td>#<?php echo (int)$row['id']; ?></td>
                    <td>
                        <strong><?php echo hrms_e($row['full_name']); ?></strong>
                        <div style="font-size:.74rem;color:var(--muted-foreground);"><?php echo hrms_e($row['emp_code']); ?> &middot; <?php echo hrms_e($row['department'] ?: '—'); ?></div>
                    </td>
                    <td style="font-size:.78rem;">
                        <strong><?php echo hrms_e($row['attendance_date']); ?></strong><br>
                        <span class="badge blue"><?php echo hrms_e($reqTypes[$row['request_type']] ?? $row['request_type']); ?></span>
                    </td>
                    <td style="font-size:.78rem;">
                        In: <?php echo !empty($row['original_check_in_at']) ? hrms_e(substr($row['original_check_in_at'], 11, 5)) : (!empty($row['record_check_in_at']) ? hrms_e(substr($row['record_check_in_at'], 11, 5)) : '—'); ?><br>
                        Out: <?php echo !empty($row['original_check_out_at']) ? hrms_e(substr($row['original_check_out_at'], 11, 5)) : (!empty($row['record_check_out_at']) ? hrms_e(substr($row['record_check_out_at'], 11, 5)) : '—'); ?>
                    </td>
                    <td style="font-size:.78rem;">
                        In: <strong><?php echo !empty($row['requested_check_in']) ? hrms_e(substr($row['requested_check_in'], 11, 5)) : '—'; ?></strong><br>
                        Out: <strong><?php echo !empty($row['requested_check_out']) ? hrms_e(substr($row['requested_check_out'], 11, 5)) : '—'; ?></strong>
                    </td>
                    <td style="font-size:.78rem;max-width:240px;">
                        <?php echo hrms_e($row['reason']); ?>
                        <?php if (!empty($row['evidence_path'])): ?><div style="font-size:.72rem;color:var(--muted-foreground);">Ref: <?php echo hrms_e($row['evidence_path']); ?></div><?php endif; ?>
                    </td>
                    <td>
                        <span class="badge <?php echo $badgeCls; ?>"><?php echo hrms_e(ucfirst($row['status'])); ?></span>
                        <?php if (!empty($row['reviewer_username'])): ?>
                            <div style="font-size:.72rem;color:var(--muted-foreground);">By <?php echo hrms_e($row['reviewer_username']); ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:right;white-space:nowrap;">
                        <?php if ($row['status'] === 'pending'): ?>
                            <button type="button" class="btn btn-sm btn-primary hrms-review-btn" data-payload="<?php echo hrms_json_attr(['id'=>(int)$row['id'],'emp'=>$row['full_name'],'date'=>$row['attendance_date'],'decision'=>'approve_regularization']); ?>">Approve</button>
                            <button type="button" class="btn btn-sm btn-outline hrms-review-btn" data-payload="<?php echo hrms_json_attr(['id'=>(int)$row['id'],'emp'=>$row['full_name'],'date'=>$row['attendance_date'],'decision'=>'reject_regularization']); ?>">Reject</button>
                        <?php else: ?>
                            <span style="font-size:.75rem;color:var(--muted-foreground);"><?php echo hrms_e($row['reviewer_remarks'] ?: 'Reviewed'); ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($data['total_pages'] > 1): ?>
        <div class="panel-body" style="display:flex;justify-content:center;gap:6px;flex-wrap:wrap;">
            <?php for ($i = 1; $i <= $data['total_pages']; $i++):
                $pQs = http_build_query([
                    'status'       => trim((string)($_GET['status'] ?? 'pending')),
                    'request_type' => $filters['request_type'],
                    'from_date'    => $filters['from_date'],
                    'to_date'      => $filters['to_date'],
                    'q'            => $filters['q'],
                    'page'         => $i,
                ]);
            ?>
                <a href="?<?php echo hrms_e($pQs); ?>" data-allow-always="1" class="btn btn-sm <?php echo $i === $data['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $i; ?></a>
            <?php endfor; ?>
        </div>
    <?php endif; ?>
</div>

<div class="modal-backdrop" id="reg-review-modal">
    <div class="modal" style="max-width:500px;">
        <div class="modal-head">
            <h3 id="rev-title">Review Regularization Request</h3>
            <button type="button" class="modal-close" onclick="closeModal('reg-review-modal')">&times;</button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" id="rev-action" value="approve_regularization">
            <input type="hidden" name="id" id="rev-id" value="0">
            <div class="modal-body">
                <p id="rev-desc" style="font-size:.86rem;margin-top:0;"></p>
                <div class="field">
                    <label>Reviewer Remarks <span id="rev-req-mark" class="req" style="display:none;">*</span></label>
                    <input type="text" name="reviewer_remarks" id="rev-remarks" maxlength="500" placeholder="Enter approval note or mandatory rejection reason">
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('reg-review-modal')">Cancel</button>
                <button type="submit" id="rev-submit-btn" class="btn btn-primary">Confirm Decision</button>
            </div>
        </form>
    </div>
</div>

<?php ob_start(); ?>
<script>
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.hrms-review-btn');
    if (!btn) return;
    try {
        const p = JSON.parse(btn.getAttribute('data-payload') || '{}');
        const isApprove = p.decision === 'approve_regularization';
        document.getElementById('rev-action').value = p.decision;
        document.getElementById('rev-id').value = p.id;
        document.getElementById('rev-title').textContent = (isApprove ? 'Approve' : 'Reject') + ' Regularization #' + p.id;
        document.getElementById('rev-desc').textContent = (isApprove ? 'Approve' : 'Reject') + ' request for ' + p.emp + ' on ' + p.date + '?';
        const rm = document.getElementById('rev-remarks');
        rm.required = !isApprove;
        rm.value = '';
        document.getElementById('rev-req-mark').style.display = isApprove ? 'none' : 'inline';
        openModal('reg-review-modal');
    } catch (err) {}
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
