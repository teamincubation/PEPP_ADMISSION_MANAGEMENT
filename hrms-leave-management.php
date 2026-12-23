<?php
/**
 * PEPP ERP — HRMS Wave 2A Admin Leave Management, Approvals, Balances & CSV Export
 *
 * Strictly gated by granular HRMS permissions (never bypassed by ERP 'ALL'):
 *  - View queue & balances: `can_approve_leave` OR `can_view_attendance`
 *  - Approve / Return / Reject / Revoke: `can_approve_leave` (strictly NO self-action, incl. Super Admin)
 *  - Manual balance adjustment: `can_manage_attendance_settings` (strictly NO self-adjustment)
 *  - CSV export: `can_export_attendance` (POST + CSRF, formula-safe)
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_any_permission(['can_approve_leave', 'can_view_attendance'], 'Leave Management');

$page_title  = 'Leave Management';
$page_sub    = 'Review leave applications, inspect employee balances & ledger, and manage audited adjustments';
$active_page = 'hrms-leaves';

require_once 'includes/hrms/hrms_ui_helpers.php';
if (!hrms_wave2a_schema_ready($pdo)) {
    include 'includes/admin_nav.php';
    echo '<div class="alert alert-warn" style="margin-top:8px;">'
       . '<i class="fas fa-database"></i>'
       . '<div><strong>Leave Management Schema (Migration #72) Not Installed Yet</strong><br>'
       . 'Please review and run <code>database-update-72-hrms-leave-workflow.sql</code> manually before opening <strong>Leave Management</strong>.'
       . '</div></div>';
    include 'includes/admin_footer.php';
    exit();
}

require_once 'includes/hrms/hrms_leave_service.php';
require_once 'includes/hrms/hrms_staff_service.php';

$canApprove = can_hrms('can_approve_leave', $pdo);
$canAdjust  = can_hrms('can_manage_attendance_settings', $pdo);
$canExport  = can_hrms('can_export_attendance', $pdo);
$currentAdminId = (int)($_SESSION['admin_id'] ?? 0);
$inlineError = '';

// Block unsafe GET CSV export cleanly
if ($_SERVER['REQUEST_METHOD'] === 'GET' && strtolower(hrms_scalar_str($_GET['action'] ?? '')) === 'export_leaves_csv') {
    http_response_code(405);
    $inlineError = 'CSV export requires a CSRF-protected POST submission. Use the Export CSV button below.';
}

// Handle POST actions (Approve, Return, Reject, Revoke, Balance Adjust, Export CSV)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        hrms_require_post_csrf();
        $act = strtolower(hrms_scalar_str($_POST['action'] ?? ''));
        if ($act === 'export_leaves_csv') {
            if (!$canExport) {
                hrms_render_forbidden_page('Export Leave Report', ['can_export_attendance']);
            }
            $expFilters = [
                'status'      => hrms_scalar_str($_POST['status'] ?? 'all'),
                'leave_type'  => hrms_scalar_str($_POST['leave_type'] ?? ''),
                'employee_id' => hrms_scalar_str($_POST['employee_id'] ?? ''),
                'department'  => hrms_scalar_str($_POST['department'] ?? ''),
                'from_date'   => hrms_scalar_str($_POST['from_date'] ?? ''),
                'to_date'     => hrms_scalar_str($_POST['to_date'] ?? ''),
                'q'           => hrms_scalar_str($_POST['q'] ?? ''),
            ];
            $csv = hrms_build_leave_csv_string($pdo, $expFilters);
            $fname = 'pepp_hrms_leaves_' . date('Ymd_His') . '.csv';
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $fname . '"');
            header('X-Content-Type-Options: nosniff');
            echo $csv;
            exit();
        } elseif (in_array($act, ['approve', 'return_for_correction', 'reject', 'revoke_approved'], true)) {
            $reqId = hrms_strict_positive_int($_POST['request_id'] ?? ($_POST['id'] ?? 0), 'leave request ID');
            $remarks = hrms_require_scalar_input($_POST['remarks'] ?? '', 'remarks');
            hrms_review_leave_request($pdo, $reqId, $act, $remarks);
            $msgMap = [
                'approve'               => "Leave request #{$reqId} approved, balance debited, and attendance updated.",
                'return_for_correction' => "Leave request #{$reqId} returned to employee for correction (reservation retained).",
                'reject'                => "Leave request #{$reqId} rejected and reserved balance released.",
                'revoke_approved'       => "Approved leave request #{$reqId} revoked, balance restored, and attendance updated.",
            ];
            hrms_set_flash('hrms_lv', 'ok', $msgMap[$act]);
            hrms_redirect('hrms-leave-management.php?' . http_build_query($_GET));
        } elseif ($act === 'adjust_balance') {
            $empId = hrms_strict_positive_int($_POST['employee_id'] ?? 0, 'employee ID');
            $lt = hrms_require_scalar_input($_POST['leave_type'] ?? '', 'leave type');
            $dir = hrms_require_scalar_input($_POST['direction'] ?? '', 'direction');
            $days = hrms_require_scalar_input($_POST['days'] ?? '', 'days');
            $reason = hrms_require_scalar_input($_POST['reason'] ?? '', 'reason');
            $adj = hrms_admin_adjust_leave_balance($pdo, $empId, $lt, $dir, $days, $reason);
            hrms_set_flash('hrms_lv', 'ok', "Balance adjusted ({$lt}, {$dir} {$days}d). New available: {$adj['available_balance']}d.");
            hrms_redirect('hrms-leave-management.php?view=balances&emp_id=' . $empId);
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    }
}

$view = hrms_scalar_str($_GET['view'] ?? 'queue', 'queue');
if (!in_array($view, ['queue', 'balances'], true)) {
    $view = 'queue';
}

$rawStatus = hrms_scalar_str($_GET['status'] ?? 'pending', 'pending');
$filters = [
    'status'      => $rawStatus,
    'leave_type'  => hrms_scalar_str($_GET['leave_type'] ?? ''),
    'employee_id' => hrms_scalar_str($_GET['employee_id'] ?? ''),
    'department'  => hrms_scalar_str($_GET['department'] ?? ''),
    'from_date'   => hrms_scalar_str($_GET['from_date'] ?? ''),
    'to_date'     => hrms_scalar_str($_GET['to_date'] ?? ''),
    'q'           => hrms_scalar_str($_GET['q'] ?? ''),
];

$rawPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;

$kpis = hrms_get_admin_leave_kpis($pdo);
$queueData = ['rows' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
try {
    $queueData = hrms_list_leave_requests($pdo, $filters, $page, 20);
} catch (InvalidArgumentException $e) {
    $inlineError = $e->getMessage();
}

$empOpts = hrms_list_active_employees_options($pdo, false);
$depts = $pdo->query("SELECT DISTINCT department FROM employees WHERE department IS NOT NULL AND TRIM(department) != '' ORDER BY department ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];

$selectedEmpId = 0;
$selectedEmpProfile = null;
$selectedEmpSummary = null;
$selectedEmpLedger = ['rows' => [], 'total' => 0];
if ($view === 'balances') {
    $rawEmp = hrms_scalar_str($_GET['emp_id'] ?? '');
    if (preg_match('/^\d+\z/', $rawEmp) && (int)$rawEmp > 0) {
        $selectedEmpId = (int)$rawEmp;
    } elseif (!empty($empOpts)) {
        $selectedEmpId = (int)$empOpts[0]['id'];
    }
    if ($selectedEmpId > 0) {
        try {
            $selectedEmpProfile = hrms_load_employee_leave_profile($pdo, $selectedEmpId, false);
            if ($selectedEmpProfile) {
                $selectedEmpSummary = hrms_get_employee_leave_summary($pdo, $selectedEmpId);
                $selectedEmpLedger = hrms_list_employee_leave_ledger($pdo, $selectedEmpId, [], 1, 50);
            }
        } catch (Throwable $e) {
            $inlineError = $e->getMessage();
        }
    }
}

$statusCatalog = hrms_leave_status_catalog();
$portionCatalog = hrms_leave_day_portion_catalog();
$allLeaveTypes = hrms_leave_all_types();

include 'includes/admin_nav.php';
hrms_render_flash_banner('hrms_lv', $inlineError);
?>
<style>
.hlm-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:14px;}
.hlm-kpi{background:var(--card);border:1px solid var(--border);border-radius:14px;padding:14px 16px;}
.hlm-kpi-lbl{font-size:.76rem;color:var(--muted-foreground);font-weight:600;text-transform:uppercase;letter-spacing:.03em;}
.hlm-kpi-val{font-size:1.65rem;font-weight:800;color:var(--foreground);margin-top:4px;font-variant-numeric:tabular-nums;}
.hlm-bal-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-bottom:14px;}
.hlm-doc-link{display:inline-flex;align-items:center;gap:5px;max-width:190px;padding:2px 8px;font-size:.72rem;overflow:hidden;}
.hlm-doc-link span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.hlm-actions-cell{display:inline-flex;flex-wrap:wrap;gap:4px;justify-content:flex-end;max-width:210px;}
@media (max-width:1024px){.hlm-kpis{grid-template-columns:repeat(2,minmax(0,1fr));}.hlm-bal-grid{grid-template-columns:repeat(2,minmax(0,1fr));}}
@media (max-width:768px){.hlm-kpis,.hlm-bal-grid{grid-template-columns:1fr;}}
</style>

<!-- KPI Strip -->
<div class="hlm-kpis">
    <div class="hlm-kpi">
        <div class="hlm-kpi-lbl">Pending Approval</div>
        <div class="hlm-kpi-val"><?php echo (int)$kpis['pending_count']; ?></div>
    </div>
    <div class="hlm-kpi">
        <div class="hlm-kpi-lbl">Returned for Correction</div>
        <div class="hlm-kpi-val"><?php echo (int)$kpis['returned_count']; ?></div>
    </div>
    <div class="hlm-kpi">
        <div class="hlm-kpi-lbl">Approved This Month</div>
        <div class="hlm-kpi-val"><?php echo (int)$kpis['approved_this_month']; ?></div>
    </div>
    <div class="hlm-kpi">
        <div class="hlm-kpi-lbl">On Approved Leave Today</div>
        <div class="hlm-kpi-val"><?php echo (int)$kpis['on_leave_today']; ?></div>
    </div>
</div>

<!-- View Switcher -->
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;justify-content:space-between;align-items:center;">
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="hrms-leave-management.php?view=queue" data-allow-always="1" class="btn btn-sm <?php echo $view === 'queue' ? 'btn-primary' : 'btn-outline'; ?>"><i class="fas fa-inbox"></i> Approval Queue &amp; History</a>
        <a href="hrms-leave-management.php?view=balances" data-allow-always="1" class="btn btn-sm <?php echo $view === 'balances' ? 'btn-primary' : 'btn-outline'; ?>"><i class="fas fa-scale-balanced"></i> Employee Balances &amp; Ledger</a>
    </div>
    <div style="font-size:.76rem;color:var(--muted-foreground);">
        <?php if ($canApprove): ?><span class="badge green">Approve Permission Active</span><?php else: ?><span class="badge gray">Read-Only View</span><?php endif; ?>
        <?php if ($canAdjust): ?><span class="badge violet">Balance Adjustment Active</span><?php endif; ?>
    </div>
</div>

<?php if ($view === 'queue'): ?>
<!-- Filters -->
<form method="GET" class="filter-bar" style="margin-bottom:14px;">
    <input type="hidden" name="view" value="queue">
    <div class="field"><label for="q-st">Status</label>
        <select id="q-st" name="status">
            <?php foreach (array_merge($statusCatalog, ['all' => ['label' => 'All Statuses']]) as $sk => $sm): ?>
                <option value="<?php echo hrms_e($sk); ?>" <?php echo $rawStatus === $sk ? 'selected' : ''; ?>><?php echo hrms_e($sm['label']); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label for="q-lt">Leave Type</label>
        <select id="q-lt" name="leave_type">
            <option value="">All Types</option>
            <?php foreach ($allLeaveTypes as $lk => $ll): ?>
                <option value="<?php echo hrms_e($lk); ?>" <?php echo strtoupper($filters['leave_type']) === $lk ? 'selected' : ''; ?>><?php echo hrms_e($lk); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label for="q-emp">Employee</label>
        <select id="q-emp" name="employee_id">
            <option value="">All Staff</option>
            <?php foreach ($empOpts as $eo): ?>
                <option value="<?php echo (int)$eo['id']; ?>" <?php echo (string)$filters['employee_id'] === (string)$eo['id'] ? 'selected' : ''; ?>><?php echo hrms_e($eo['full_name'] . ' (' . $eo['employee_id'] . ')'); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label for="q-dept">Department</label>
        <select id="q-dept" name="department">
            <option value="">All</option>
            <?php foreach ($depts as $d): ?>
                <option value="<?php echo hrms_e($d); ?>" <?php echo $filters['department'] === $d ? 'selected' : ''; ?>><?php echo hrms_e($d); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label for="q-from">From</label><input type="date" id="q-from" name="from_date" value="<?php echo hrms_e($filters['from_date']); ?>"></div>
    <div class="field"><label for="q-to">To</label><input type="date" id="q-to" name="to_date" value="<?php echo hrms_e($filters['to_date']); ?>"></div>
    <div class="field"><label for="q-s">Search</label><input type="text" id="q-s" name="q" value="<?php echo hrms_e($filters['q']); ?>" placeholder="Name, ID, Reason"></div>
    <div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">
        <button type="submit" data-allow-always="1" class="btn btn-sm btn-primary">Filter</button>
        <a href="hrms-leave-management.php?view=queue" data-allow-always="1" class="btn btn-sm btn-outline">Reset</a>
        <?php if ($canExport): ?>
            <button type="button" data-allow-always="1" onclick="document.getElementById('hlm-csv-form').submit()" class="btn btn-sm btn-outline"><i class="fas fa-file-csv"></i> Export CSV</button>
        <?php endif; ?>
    </div>
</form>

<?php if ($canExport): ?>
<form id="hlm-csv-form" data-hrms-export-form="1" method="POST" action="hrms-leave-management.php" style="display:none;">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="export_leaves_csv">
    <?php foreach ($filters as $fk => $fv): ?>
        <input type="hidden" name="<?php echo hrms_e($fk); ?>" value="<?php echo hrms_e($fv); ?>">
    <?php endforeach; ?>
</form>
<?php endif; ?>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-calendar-minus"></i></span>
        <h2>Leave Applications (<?php echo (int)$queueData['total']; ?>)</h2>
        <div class="head-right"><span class="badge gray">Self-Approval Disabled For All Roles</span></div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Employee</th>
                    <th>Leave &amp; Dates</th>
                    <th>Chargeable (Paid / LWP)</th>
                    <th>Reason &amp; Attachment</th>
                    <th>Status</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($queueData['rows'])): ?>
                <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--muted-foreground);">No leave applications match the current filters.</td></tr>
            <?php else: foreach ($queueData['rows'] as $row):
                $stMeta = $statusCatalog[$row['status']] ?? ['label' => ucfirst((string)$row['status']), 'badge' => 'gray'];
                $isSelfReq = !empty($row['owner_admin_id']) && ((int)$row['owner_admin_id'] === $currentAdminId);
            ?>
                <tr>
                    <td>#<?php echo (int)$row['id']; ?><?php if ((int)$row['revision_count'] > 0): ?><div style="font-size:.7rem;color:var(--muted-foreground);">Rev <?php echo (int)$row['revision_count']; ?></div><?php endif; ?></td>
                    <td>
                        <strong><?php echo hrms_e($row['full_name']); ?></strong>
                        <div style="font-size:.74rem;color:var(--muted-foreground);"><?php echo hrms_e($row['emp_code']); ?> &middot; <?php echo hrms_e($row['department'] ?: '—'); ?></div>
                    </td>
                    <td style="font-size:.8rem;">
                        <span class="badge violet"><?php echo hrms_e($row['leave_type']); ?></span>
                        <strong><?php echo hrms_e($row['start_date']); ?></strong><?php if ($row['end_date'] !== $row['start_date']): ?> to <strong><?php echo hrms_e($row['end_date']); ?></strong><?php endif; ?>
                        <div style="font-size:.72rem;color:var(--muted-foreground);"><?php echo hrms_e($portionCatalog[$row['day_portion']] ?? $row['day_portion']); ?></div>
                    </td>
                    <td style="font-size:.8rem;">
                        <strong><?php echo hrms_e($row['total_days']); ?>d</strong>
                        <div style="font-size:.72rem;color:var(--muted-foreground);">
                            Paid: <?php echo hrms_e($row['paid_days']); ?>d &middot; LWP: <?php echo hrms_e($row['lwp_days']); ?>d
                            <?php if ((int)$row['lwp_consent_given'] === 1): ?><span class="badge amber" style="font-size:.65rem;">Consented</span><?php endif; ?>
                        </div>
                    </td>
                    <td style="font-size:.78rem;max-width:220px;overflow-wrap:anywhere;">
                        <div><?php echo hrms_e($row['reason']); ?></div>
                        <?php if ((int)$row['has_document'] === 1): ?>
                            <div style="margin-top:4px;">
                                <a href="api/v1/hrms/leave-attachment.php?request_id=<?php echo (int)$row['id']; ?>" data-allow-always="1" class="btn btn-sm btn-outline hlm-doc-link" title="<?php echo hrms_e($row['document_original_name'] ?: 'Document'); ?>">
                                    <i class="fas fa-paperclip"></i> <span><?php echo hrms_e($row['document_original_name'] ?: 'Document'); ?></span>
                                </a>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td style="font-size:.78rem;">
                        <span class="badge <?php echo hrms_e($stMeta['badge']); ?>"><?php echo hrms_e($stMeta['label']); ?></span>
                        <?php if (!empty($row['reviewer_username'])): ?>
                            <div style="font-size:.71rem;color:var(--muted-foreground);">By <?php echo hrms_e($row['reviewer_username']); ?></div>
                        <?php elseif (!empty($row['returned_by_username']) && $row['status'] === 'returned'): ?>
                            <div style="font-size:.71rem;color:var(--muted-foreground);">Returned by <?php echo hrms_e($row['returned_by_username']); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($row['revoked_by_username']) && $row['status'] === 'revoked'): ?>
                            <div style="font-size:.71rem;color:var(--muted-foreground);">Revoked by <?php echo hrms_e($row['revoked_by_username']); ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:right;"><div class="hlm-actions-cell">
                        <button type="button" data-allow-always="1" class="btn btn-sm btn-outline hlm-detail-btn" data-id="<?php echo (int)$row['id']; ?>">Details</button>
                        <?php if ($canApprove): ?>
                            <?php if ($isSelfReq): ?>
                                <span class="badge gray" title="OD-W2A-4: Self-approval, return, rejection, and revocation are prohibited for all accounts including Super Admin.">Self-Action Blocked</span>
                            <?php elseif ($row['status'] === 'pending'): ?>
                                <button type="button" class="btn btn-sm btn-primary hlm-action-btn" data-payload="<?php echo hrms_json_attr(['id'=>(int)$row['id'],'emp'=>$row['full_name'],'dates'=>$row['start_date'].'..'.$row['end_date'],'lt'=>$row['leave_type'],'days'=>$row['total_days'],'action'=>'approve']); ?>">Approve</button>
                                <button type="button" class="btn btn-sm btn-outline hlm-action-btn" data-payload="<?php echo hrms_json_attr(['id'=>(int)$row['id'],'emp'=>$row['full_name'],'dates'=>$row['start_date'].'..'.$row['end_date'],'lt'=>$row['leave_type'],'days'=>$row['total_days'],'action'=>'return_for_correction']); ?>">Return</button>
                                <button type="button" class="btn btn-sm btn-outline hlm-action-btn" data-payload="<?php echo hrms_json_attr(['id'=>(int)$row['id'],'emp'=>$row['full_name'],'dates'=>$row['start_date'].'..'.$row['end_date'],'lt'=>$row['leave_type'],'days'=>$row['total_days'],'action'=>'reject']); ?>">Reject</button>
                            <?php elseif ($row['status'] === 'returned'): ?>
                                <button type="button" class="btn btn-sm btn-outline hlm-action-btn" data-payload="<?php echo hrms_json_attr(['id'=>(int)$row['id'],'emp'=>$row['full_name'],'dates'=>$row['start_date'].'..'.$row['end_date'],'lt'=>$row['leave_type'],'days'=>$row['total_days'],'action'=>'reject']); ?>">Reject</button>
                            <?php elseif ($row['status'] === 'approved'): ?>
                                <button type="button" class="btn btn-sm btn-outline hlm-action-btn" data-payload="<?php echo hrms_json_attr(['id'=>(int)$row['id'],'emp'=>$row['full_name'],'dates'=>$row['start_date'].'..'.$row['end_date'],'lt'=>$row['leave_type'],'days'=>$row['total_days'],'action'=>'revoke_approved']); ?>">Revoke</button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($queueData['total_pages'] > 1): ?>
    <div class="panel-body" style="display:flex;justify-content:center;gap:6px;flex-wrap:wrap;">
        <?php for ($i = 1; $i <= $queueData['total_pages']; $i++): ?>
            <a href="?<?php echo hrms_e(http_build_query(array_merge(['view' => 'queue'], $filters, ['page' => $i]))); ?>" data-allow-always="1" class="btn btn-sm <?php echo $i === $queueData['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $i; ?></a>
        <?php endfor; ?>
    </div>
    <?php endif; ?>
</div>

<?php else: ?>
<!-- Employee Balances & Audited Manual Adjustments View -->
<form method="GET" class="filter-bar" style="margin-bottom:14px;">
    <input type="hidden" name="view" value="balances">
    <div class="field" style="min-width:260px;">
        <label for="bal-emp-select">Select Staff Member</label>
        <select id="bal-emp-select" name="emp_id" onchange="this.form.submit()">
            <?php foreach ($empOpts as $eo): ?>
                <option value="<?php echo (int)$eo['id']; ?>" <?php echo $selectedEmpId === (int)$eo['id'] ? 'selected' : ''; ?>>
                    <?php echo hrms_e($eo['full_name'] . ' (' . $eo['employee_id'] . ') — ' . ($eo['department'] ?: 'General')); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div style="display:flex;align-items:flex-end;">
        <button type="submit" data-allow-always="1" class="btn btn-sm btn-primary">Load Balances</button>
    </div>
</form>

<?php if ($selectedEmpProfile && $selectedEmpSummary):
    $isSelfBal = !empty($selectedEmpProfile['admin_id']) && ((int)$selectedEmpProfile['admin_id'] === $currentAdminId);
?>
    <div class="panel" style="margin-bottom:14px;">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-user-check"></i></span>
            <h2><?php echo hrms_e($selectedEmpProfile['full_name']); ?> (<?php echo hrms_e($selectedEmpProfile['emp_code']); ?>)</h2>
            <div class="head-right" style="font-size:.78rem;color:var(--muted-foreground);">
                Policy: <strong><?php echo hrms_e($selectedEmpSummary['policy']['policy_name']); ?></strong> &middot;
                Cycle: <strong><?php echo hrms_e($selectedEmpSummary['cycle']['cycle_start_date'] . ' to ' . $selectedEmpSummary['cycle']['cycle_end_date']); ?></strong>
            </div>
        </div>
        <div class="panel-body">
            <div class="hlm-bal-grid">
                <?php foreach (['L', 'CL', 'SL'] as $lt):
                    $b = $selectedEmpSummary['balances'][$lt];
                ?>
                <div class="hlm-kpi">
                    <div class="hlm-kpi-lbl"><?php echo hrms_e($b['label']); ?></div>
                    <div class="hlm-kpi-val"><?php echo hrms_e($b['available_balance']); ?> <span style="font-size:.76rem;color:var(--muted-foreground);">avail</span></div>
                    <div style="font-size:.75rem;color:var(--muted-foreground);margin-top:6px;">
                        Open/Accr: <strong><?php echo hrms_e(number_format((float)$b['opening_balance'] + (float)$b['accrued'], 2)); ?></strong> &middot;
                        CF: <strong><?php echo hrms_e($b['carry_forward_in']); ?></strong> &middot;
                        Adj: <strong><?php echo hrms_e($b['adjusted']); ?></strong><br>
                        Used: <strong><?php echo hrms_e($b['used_paid']); ?></strong> &middot;
                        Pending: <strong><?php echo hrms_e($b['pending_reserved_pending']); ?></strong> &middot;
                        Returned Hold: <strong><?php echo hrms_e($b['pending_reserved_returned']); ?></strong>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <?php if ($canAdjust): ?>
                <?php if ($isSelfBal): ?>
                    <div class="alert alert-warn"><i class="fas fa-shield-halved"></i><span>OD-W2A-4: Manual adjustment of your own leave balance is disabled for all accounts including Super Admin.</span></div>
                <?php else: ?>
                    <form method="POST" action="hrms-leave-management.php?view=balances&amp;emp_id=<?php echo $selectedEmpId; ?>" onsubmit="return confirm('Apply this audited manual leave balance adjustment?');" style="border-top:1px solid var(--border);padding-top:12px;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="adjust_balance">
                        <input type="hidden" name="employee_id" value="<?php echo $selectedEmpId; ?>">
                        <div style="font-weight:700;font-size:.9rem;margin-bottom:8px;"><i class="fas fa-sliders"></i> Audited Manual Balance Adjustment</div>
                        <div class="filter-bar" style="padding:0;border:none;background:transparent;">
                            <div class="field"><label for="adj-lt">Leave Type</label>
                                <select id="adj-lt" name="leave_type" required>
                                    <option value="L">Earned / Annual Leave (L)</option>
                                    <option value="CL">Casual Leave (CL)</option>
                                    <option value="SL">Sick Leave (SL)</option>
                                </select>
                            </div>
                            <div class="field"><label for="adj-dir">Direction</label>
                                <select id="adj-dir" name="direction" required>
                                    <option value="credit">Credit (+)</option>
                                    <option value="debit">Debit (-)</option>
                                </select>
                            </div>
                            <div class="field"><label for="adj-days">Days (0.50 steps)</label>
                                <input type="number" id="adj-days" name="days" step="0.50" min="0.50" max="365" required placeholder="1.00">
                            </div>
                            <div class="field" style="flex:2;min-width:220px;"><label for="adj-reason">Mandatory Audit Reason <span class="req">*</span></label>
                                <input type="text" id="adj-reason" name="reason" minlength="5" maxlength="500" required placeholder="Explain why this balance is being manually adjusted">
                            </div>
                            <div style="display:flex;align-items:flex-end;">
                                <button type="submit" class="btn btn-sm btn-primary">Apply Adjustment</button>
                            </div>
                        </div>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-book"></i></span>
            <h2>Leave Ledger — <?php echo hrms_e($selectedEmpProfile['full_name']); ?></h2>
        </div>
        <div class="panel-body flush table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Date / Time</th>
                        <th>Cycle</th>
                        <th>Type</th>
                        <th>Entry</th>
                        <th>Delta</th>
                        <th>Balance After</th>
                        <th>Actor</th>
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($selectedEmpLedger['rows'])): ?>
                    <tr><td colspan="8" style="text-align:center;padding:24px;color:var(--muted-foreground);">No ledger entries recorded for this staff member.</td></tr>
                <?php else: foreach ($selectedEmpLedger['rows'] as $le):
                    $deltaNum = (float)$le['days_delta'];
                ?>
                    <tr>
                        <td style="font-size:.78rem;white-space:nowrap;"><?php echo hrms_e($le['created_at']); ?></td>
                        <td style="font-size:.76rem;white-space:nowrap;"><?php echo hrms_e($le['cycle_start_date'] . ' → ' . $le['cycle_end_date']); ?></td>
                        <td><span class="badge violet"><?php echo hrms_e($le['leave_type']); ?></span></td>
                        <td style="font-size:.78rem;"><?php echo hrms_e(ucwords(str_replace('_', ' ', (string)$le['entry_type']))); ?></td>
                        <td style="font-weight:700;color:<?php echo $deltaNum >= 0 ? '#16a34a' : '#dc2626'; ?>;"><?php echo hrms_e(($deltaNum > 0 ? '+' : '') . $le['days_delta']); ?></td>
                        <td><strong><?php echo hrms_e($le['balance_after']); ?></strong></td>
                        <td style="font-size:.78rem;"><?php echo hrms_e($le['actor_username']); ?></td>
                        <td style="font-size:.78rem;"><?php echo hrms_e($le['remarks'] ?: '—'); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php else: ?>
    <div class="alert alert-info"><i class="fas fa-circle-info"></i><span>Select an HRMS-configured staff member to inspect balances and ledger.</span></div>
<?php endif; ?>
<?php endif; ?>

<!-- Admin Review / Return / Reject / Revoke Modal -->
<div class="modal-backdrop" id="hlm-review-modal">
    <div class="modal" style="max-width:520px;">
        <div class="modal-head">
            <h3 id="hlm-rev-title">Review Leave Application</h3>
            <button type="button" class="modal-close" onclick="closeModal('hlm-review-modal')">&times;</button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" id="hlm-rev-action" value="">
            <input type="hidden" name="request_id" id="hlm-rev-id" value="0">
            <div class="modal-body">
                <p id="hlm-rev-desc" style="margin-top:0;font-size:.86rem;"></p>
                <div class="field">
                    <label for="hlm-rev-remarks" id="hlm-rev-label">Remarks <span id="hlm-rev-req" class="req" style="display:none;">*</span></label>
                    <textarea id="hlm-rev-remarks" name="remarks" rows="3" maxlength="1000" placeholder="Enter remarks or mandatory reason"></textarea>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('hlm-review-modal')">Cancel</button>
                <button type="submit" id="hlm-rev-submit" class="btn btn-primary">Confirm Action</button>
            </div>
        </form>
    </div>
</div>

<!-- Admin Detail Modal -->
<div class="modal-backdrop" id="hlm-detail-modal">
    <div class="modal" style="max-width:680px;">
        <div class="modal-head">
            <h3 id="hlm-det-title">Leave Application Details</h3>
            <button type="button" class="modal-close" onclick="closeModal('hlm-detail-modal')">&times;</button>
        </div>
        <div class="modal-body" id="hlm-det-body" style="max-height:74vh;overflow-y:auto;">Loading...</div>
    </div>
</div>

<?php ob_start(); ?>
<script>
document.addEventListener('click', async function (e) {
    const actBtn = e.target.closest('.hlm-action-btn');
    if (actBtn) {
        try {
            const p = JSON.parse(actBtn.getAttribute('data-payload') || '{}');
            const labels = {
                approve:               { title: 'Approve Leave #' + p.id,               desc: 'Approve ' + p.lt + ' (' + p.days + 'd, ' + p.dates + ') for ' + p.emp + '? Reserved paid balance will be debited and derived attendance updated.', req: false, lbl: 'Approval Note (Optional)', btn: 'Confirm Approval' },
                return_for_correction: { title: 'Return Leave #' + p.id + ' for Correction', desc: 'Return ' + p.lt + ' (' + p.days + 'd, ' + p.dates + ') to ' + p.emp + '? Per OD-W2A-1, the balance reservation remains held while they edit or cancel.', req: true, lbl: 'Correction Instructions (Mandatory)', btn: 'Return to Employee' },
                reject:                { title: 'Reject Leave #' + p.id,                desc: 'Reject ' + p.lt + ' (' + p.days + 'd, ' + p.dates + ') for ' + p.emp + '? Any reserved paid balance will be released immediately.', req: true, lbl: 'Rejection Reason (Mandatory)', btn: 'Confirm Rejection' },
                revoke_approved:       { title: 'Revoke Approved Leave #' + p.id,       desc: 'Revoke previously approved ' + p.lt + ' (' + p.days + 'd, ' + p.dates + ') for ' + p.emp + '? Paid balance will be reversed via an immutable ledger entry (blocked if payroll-locked).', req: true, lbl: 'Revocation Reason (Mandatory)', btn: 'Confirm Revocation' }
            };
            const cfg = labels[p.action];
            if (!cfg) return;
            document.getElementById('hlm-rev-action').value = p.action;
            document.getElementById('hlm-rev-id').value = p.id;
            document.getElementById('hlm-rev-title').textContent = cfg.title;
            document.getElementById('hlm-rev-desc').textContent = cfg.desc;
            const rm = document.getElementById('hlm-rev-remarks');
            rm.required = cfg.req;
            rm.minLength = cfg.req ? 5 : 0;
            rm.value = '';
            document.getElementById('hlm-rev-req').style.display = cfg.req ? 'inline' : 'none';
            document.getElementById('hlm-rev-submit').textContent = cfg.btn;
            openModal('hlm-review-modal');
        } catch (err) {}
        return;
    }

    const detBtn = e.target.closest('.hlm-detail-btn');
    if (detBtn) {
        const reqId = detBtn.getAttribute('data-id');
        const body = document.getElementById('hlm-det-body');
        document.getElementById('hlm-det-title').textContent = 'Leave Request #' + reqId;
        body.textContent = 'Loading...';
        openModal('hlm-detail-modal');
        try {
            const resp = await fetch('api/v1/hrms/admin-leaves.php?action=detail&request_id=' + encodeURIComponent(reqId), { credentials: 'same-origin' });
            const json = await resp.json();
            body.innerHTML = '';
            if (!resp.ok || !json.success) {
                body.textContent = json.message || 'Unable to load request details.';
                return;
            }
            const d = json.data;
            const lines = [
                'Employee: ' + d.full_name + ' (' + d.emp_code + ') — ' + (d.department || 'General'),
                'Status: ' + (d.status || '').toUpperCase() + (d.revision_count > 0 ? (' | Revisions: ' + d.revision_count) : ''),
                'Leave Type: ' + d.leave_type + ' | Dates: ' + d.start_date + ' to ' + d.end_date + ' (' + d.day_portion + ')',
                'Chargeable: ' + d.total_days + 'd (Paid: ' + d.paid_days + 'd, LWP: ' + d.lwp_days + 'd)',
                'Cycle: ' + d.cycle_start_date + ' to ' + d.cycle_end_date,
                'Reason: ' + d.reason
            ];
            if (d.lwp_consent_given == 1) lines.push('Employee LWP Consent Recorded: ' + (d.lwp_consent_at || 'Yes'));
            if (d.return_remarks) lines.push('Return Remarks (' + (d.returned_by_username || 'Approver') + '): ' + d.return_remarks);
            if (d.reviewer_remarks) lines.push('Reviewer Remarks (' + (d.reviewer_username || 'Approver') + '): ' + d.reviewer_remarks);
            if (d.revoke_reason) lines.push('Revocation Reason (' + (d.revoked_by_username || 'Approver') + '): ' + d.revoke_reason);
            if (d.is_self_request) lines.push('Policy Note (OD-W2A-4): Self-approval, return, rejection, and revocation are blocked for your own request.');

            lines.forEach(function (txt) {
                const p = document.createElement('p');
                p.style.margin = '0 0 6px 0';
                p.style.fontSize = '.85rem';
                p.textContent = txt;
                body.appendChild(p);
            });

            if (d.has_document == 1) {
                const dw = document.createElement('div');
                dw.style.margin = '8px 0';
                const a = document.createElement('a');
                a.href = 'api/v1/hrms/leave-attachment.php?request_id=' + encodeURIComponent(d.id);
                a.setAttribute('data-allow-always', '1');
                a.className = 'btn btn-sm btn-outline';
                a.innerHTML = '<i class="fas fa-paperclip"></i> ';
                const sp = document.createElement('span');
                sp.textContent = d.document_original_name || 'Download Supporting Document';
                a.appendChild(sp);
                dw.appendChild(a);
                body.appendChild(dw);
            }

            if (d.days && d.days.length) {
                const h = document.createElement('div');
                h.style.fontWeight = '700';
                h.style.margin = '12px 0 6px';
                h.textContent = 'Day-Level Split (Paid vs LWP)';
                body.appendChild(h);
                const tbl = document.createElement('table');
                tbl.className = 'data-table';
                tbl.innerHTML = '<thead><tr><th>Date</th><th>Portion</th><th>Weight</th><th>Type</th><th>Active</th></tr></thead>';
                const tb = document.createElement('tbody');
                d.days.forEach(function (dr) {
                    const tr = document.createElement('tr');
                    [dr.leave_date, dr.day_portion, dr.day_weight + 'd', dr.is_lwp == 1 ? 'LWP' : 'Paid', dr.is_active == 1 ? 'Yes' : 'No'].forEach(function (val) {
                        const td = document.createElement('td');
                        td.textContent = val;
                        tr.appendChild(td);
                    });
                    tb.appendChild(tr);
                });
                tbl.appendChild(tb);
                body.appendChild(tbl);
            }
        } catch (err) {
            body.textContent = 'Network error loading request details.';
        }
    }
});

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        ['hlm-review-modal', 'hlm-detail-modal'].forEach(function (mid) {
            if (typeof closeModal === 'function') closeModal(mid);
        });
    }
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
