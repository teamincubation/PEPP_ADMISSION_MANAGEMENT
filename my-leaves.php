<?php
/**
 * PEPP ERP — HRMS Wave 2A Employee Self-Service Leave Portal
 *
 * Strictly scoped to the signed-in, attendance-eligible employee (`PEPP_SELF_SERVICE_HRMS = true`).
 * Supports balance breakdown (including OD-W2A-1 returned reservations), Apply Leave with live server
 * preview (OD-W2A-2 sandwich-off & OD-W2A-3 explicit Paid/LWP consent), returned request resubmission,
 * cancellation, protected attachment upload/download, and personal balance ledger.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
define('PEPP_SELF_SERVICE_HRMS', true);
require_once 'includes/auth.php';
require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_leave_service.php';

if (!is_attendance_eligible_staff($pdo)) {
    hrms_render_forbidden_page('My Leaves', []);
}

$page_title  = 'My Leaves';
$page_sub    = 'Leave balances, apply for leave, track requests & view your personal leave ledger';
$active_page = 'my-leaves';

if (!hrms_wave2a_schema_ready($pdo)) {
    include 'includes/admin_nav.php';
    echo '<div class="alert alert-warn" style="margin-top:8px;">'
       . '<i class="fas fa-database"></i>'
       . '<div><strong>Leave Management Schema (Migration #72) Not Installed Yet</strong><br>'
       . 'Please contact your administrator to apply Migration #72 before using <strong>My Leaves</strong>.'
       . '</div></div>';
    include 'includes/admin_footer.php';
    exit();
}

$adminId = (int)$_SESSION['admin_id'];
$profile = get_attendance_staff_profile($pdo, $adminId);
if (!$profile) {
    hrms_render_forbidden_page('My Leaves', []);
}
$employeeId = (int)$profile['employee_id'];

$initError = '';
$summary = null;
try {
    $summary = hrms_get_employee_leave_summary($pdo, $employeeId);
} catch (Throwable $e) {
    $initError = $e->getMessage();
}

$independentApprovers = hrms_count_independent_leave_approvers($pdo, $adminId);

$statusFilter = hrms_scalar_str($_GET['status'] ?? '');
$typeFilter = hrms_scalar_str($_GET['leave_type'] ?? '');
$activeTab = hrms_scalar_str($_GET['tab'] ?? 'applications', 'applications');
if (!in_array($activeTab, ['applications', 'ledger'], true)) {
    $activeTab = 'applications';
}
$rawPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;

$myApps = ['rows' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
$myLedger = ['rows' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
try {
    $myApps = hrms_list_leave_requests($pdo, [
        'employee_id' => $employeeId,
        'status'      => $statusFilter,
        'leave_type'  => $typeFilter,
    ], $activeTab === 'applications' ? $page : 1, 15);
    $myLedger = hrms_list_employee_leave_ledger($pdo, $employeeId, [
        'leave_type' => $typeFilter,
    ], $activeTab === 'ledger' ? $page : 1, 25);
} catch (InvalidArgumentException $e) {
    $initError = $e->getMessage();
}

$statusCatalog = hrms_leave_status_catalog();
$portionCatalog = hrms_leave_day_portion_catalog();
$allLeaveTypes = hrms_leave_all_types();

include 'includes/admin_nav.php';
?>
<style>
.mylv-wrap{max-width:1160px;margin:0 auto;}
.mylv-hero{background:var(--card);border:1px solid var(--border);border-radius:16px;padding:16px 18px;margin-bottom:14px;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;}
.mylv-cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:16px;}
.mylv-bal-card{background:var(--card);border:1px solid var(--border);border-radius:14px;padding:14px 16px;display:flex;flex-direction:column;gap:8px;}
.mylv-bal-top{display:flex;justify-content:space-between;align-items:center;gap:8px;}
.mylv-bal-code{font-size:.76rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--muted-foreground);}
.mylv-bal-val{font-size:1.75rem;font-weight:800;color:var(--foreground);line-height:1.1;font-variant-numeric:tabular-nums;}
.mylv-bal-meta{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:4px 8px;font-size:.74rem;color:var(--muted-foreground);border-top:1px solid var(--border);padding-top:8px;}
.mylv-bal-meta strong{color:var(--foreground);font-weight:600;}
.mylv-ret-pill{display:inline-flex;align-items:center;gap:5px;font-size:.72rem;font-weight:600;padding:3px 8px;border-radius:999px;background:var(--accent-soft);color:var(--accent-dark);border:1px solid var(--border);}
.mylv-form-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;}
.mylv-modal-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;}
.mylv-doc-link{display:inline-flex;align-items:center;gap:5px;max-width:190px;padding:2px 8px;font-size:.72rem;overflow:hidden;}
.mylv-doc-link span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.mylv-actions-cell{display:inline-flex;flex-wrap:wrap;gap:4px;justify-content:flex-end;}
.mylv-preview-box{background:var(--muted);border:1px solid var(--border);border-radius:12px;padding:12px 14px;margin-top:12px;font-size:.84rem;}
.mylv-consent-box{background:rgba(245,158,11,.10);border:1px solid rgba(245,158,11,.45);border-radius:12px;padding:12px 14px;margin-top:12px;font-size:.84rem;}
.mylv-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;}
.mylv-span-2{grid-column:span 2;}
.mylv-span-4{grid-column:span 4;}
@media (max-width:1024px){
  .mylv-cards{grid-template-columns:repeat(2,minmax(0,1fr));}
  .mylv-form-grid{grid-template-columns:repeat(2,minmax(0,1fr));}
  .mylv-span-4{grid-column:span 2;}
}
@media (max-width:768px){
  .mylv-cards,.mylv-form-grid,.mylv-modal-grid{grid-template-columns:1fr;}
  .mylv-span-2,.mylv-span-4{grid-column:span 1;}
}
</style>

<div class="mylv-wrap">
    <div id="mylv-alert-box">
        <?php if ($initError !== ''): ?>
            <div class="alert alert-error" style="margin-bottom:12px;"><i class="fas fa-circle-exclamation"></i><span><?php echo hrms_e($initError); ?></span></div>
        <?php endif; ?>
        <?php if ($independentApprovers === 0): ?>
            <div class="alert alert-warn" style="margin-bottom:12px;">
                <i class="fas fa-triangle-exclamation"></i>
                <span><strong>Configuration Notice:</strong> No independent administrator with Approve Leave permission is currently configured for your account. Submitted requests will be safely retained in <em>Pending</em> status until an independent approver is assigned (self-approval is disabled for all roles).</span>
            </div>
        <?php endif; ?>
    </div>

    <div class="mylv-hero">
        <div>
            <h2 style="margin:0;font-size:1.12rem;font-weight:700;color:var(--foreground);">
                <?php echo hrms_e($profile['full_name']); ?>
                <span class="badge violet"><?php echo hrms_e($profile['emp_code']); ?></span>
            </h2>
            <div style="font-size:.8rem;color:var(--muted-foreground);margin-top:3px;">
                <?php echo hrms_e($profile['department'] ?: 'General'); ?> &middot; <?php echo hrms_e($profile['designation'] ?: ucfirst((string)$profile['staff_category'])); ?>
                <?php if ($summary): ?>
                    &middot; Policy: <strong><?php echo hrms_e($summary['policy']['policy_name']); ?></strong>
                    &middot; Anniversary Cycle: <strong><?php echo hrms_e($summary['cycle']['cycle_start_date']); ?></strong> to <strong><?php echo hrms_e($summary['cycle']['cycle_end_date']); ?></strong>
                <?php endif; ?>
            </div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="my-attendance.php" data-allow-always="1" class="btn btn-sm btn-outline"><i class="fas fa-fingerprint"></i> My Attendance</a>
            <a href="my-hrms-notifications.php" data-allow-always="1" class="btn btn-sm btn-outline"><i class="fas fa-bell"></i> Notifications</a>
        </div>
    </div>

    <?php if ($summary): ?>
    <!-- Balance Summary Cards -->
    <div class="mylv-cards" id="mylv-balance-cards">
        <?php foreach (['L', 'CL', 'SL'] as $lt):
            $b = $summary['balances'][$lt];
            $retHeld = (float)$b['pending_reserved_returned'];
            $pendHeld = (float)$b['pending_reserved_pending'];
        ?>
        <div class="mylv-bal-card">
            <div class="mylv-bal-top">
                <span class="mylv-bal-code"><?php echo hrms_e($b['label']); ?></span>
                <?php if (!$b['rule_active']): ?>
                    <span class="badge gray">Inactive</span>
                <?php else: ?>
                    <span class="badge green">Available</span>
                <?php endif; ?>
            </div>
            <div class="mylv-bal-val"><?php echo hrms_e($b['available_balance']); ?> <span style="font-size:.78rem;font-weight:600;color:var(--muted-foreground);">days</span></div>
            <?php if ($retHeld > 0): ?>
                <div><span class="mylv-ret-pill" title="Reserved by returned request(s) awaiting your correction or cancellation"><i class="fas fa-rotate-left"></i> Held (Returned): <?php echo hrms_e($b['pending_reserved_returned']); ?>d</span></div>
            <?php endif; ?>
            <div class="mylv-bal-meta">
                <span>Opening / Accr: <strong><?php echo hrms_e(number_format((float)$b['opening_balance'] + (float)$b['accrued'], 2)); ?></strong></span>
                <span>Carry Fwd: <strong><?php echo hrms_e($b['carry_forward_in']); ?></strong></span>
                <span>Used Paid: <strong><?php echo hrms_e($b['used_paid']); ?></strong></span>
                <span>Adjusted: <strong><?php echo hrms_e($b['adjusted']); ?></strong></span>
                <span>Pending Hold: <strong><?php echo hrms_e($b['pending_reserved_pending']); ?></strong></span>
                <span>Returned Hold: <strong><?php echo hrms_e($b['pending_reserved_returned']); ?></strong></span>
            </div>
        </div>
        <?php endforeach; ?>

        <div class="mylv-bal-card">
            <div class="mylv-bal-top">
                <span class="mylv-bal-code">Leave Without Pay (LWP)</span>
                <span class="badge amber">Cycle Total</span>
            </div>
            <div class="mylv-bal-val"><?php echo hrms_e($summary['lwp_summary']['approved_days']); ?> <span style="font-size:.78rem;font-weight:600;color:var(--muted-foreground);">approved</span></div>
            <div class="mylv-bal-meta">
                <span>Pending LWP: <strong><?php echo hrms_e($summary['lwp_summary']['pending_days']); ?></strong></span>
                <span>Returned LWP: <strong><?php echo hrms_e($summary['lwp_summary']['returned_days']); ?></strong></span>
                <span style="grid-column:span 2;">Weekly offs &amp; holidays are excluded automatically (Sandwich Rule OFF).</span>
            </div>
        </div>
    </div>

    <!-- Apply Leave Panel -->
    <div class="panel" style="margin-bottom:16px;">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-plane-departure"></i></span>
            <h2>Apply for Leave</h2>
            <div class="head-right"><span class="badge blue">Server-Calculated Duration &amp; Split</span></div>
        </div>
        <div class="panel-body">
            <form id="mylv-apply-form" enctype="multipart/form-data" novalidate>
                <div class="mylv-form-grid">
                    <div class="field">
                        <label for="lv-type">Leave Type <span class="req">*</span></label>
                        <select id="lv-type" name="leave_type" required>
                            <?php foreach ($allLeaveTypes as $code => $lbl):
                                $disabled = ($code !== 'LWP' && empty($summary['balances'][$code]['rule_active']));
                                $availHint = ($code !== 'LWP') ? (' — Avail: ' . $summary['balances'][$code]['available_balance'] . 'd') : '';
                            ?>
                                <option value="<?php echo hrms_e($code); ?>" <?php echo $disabled ? 'disabled' : ''; ?>>
                                    <?php echo hrms_e($lbl . $availHint . ($disabled ? ' (Inactive)' : '')); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="lv-start">Start Date <span class="req">*</span></label>
                        <input type="date" id="lv-start" name="start_date" required>
                    </div>
                    <div class="field">
                        <label for="lv-end">End Date <span class="req">*</span></label>
                        <input type="date" id="lv-end" name="end_date" required>
                    </div>
                    <div class="field">
                        <label for="lv-portion">Day Portion <span class="req">*</span></label>
                        <select id="lv-portion" name="day_portion" required>
                            <?php foreach ($portionCatalog as $pk => $pl): ?>
                                <option value="<?php echo hrms_e($pk); ?>"><?php echo hrms_e($pl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field mylv-span-2">
                        <label for="lv-reason">Reason <span class="req">*</span></label>
                        <textarea id="lv-reason" name="reason" rows="2" maxlength="2000" required placeholder="Provide a clear reason for your leave request (5–2000 characters)"></textarea>
                    </div>
                    <div class="field mylv-span-2">
                        <label for="lv-doc">Supporting Document <span id="lv-doc-req-badge" class="badge gray" style="margin-left:4px;">Optional</span></label>
                        <input type="file" id="lv-doc" name="document" accept=".pdf,.jpg,.jpeg,.png,.webp">
                        <div id="lv-doc-hint" style="font-size:.74rem;color:var(--muted-foreground);margin-top:3px;">PDF, JPG, PNG, or WEBP (max 5 MB). Stored privately and never publicly accessible.</div>
                    </div>
                </div>

                <!-- Live Server Preview Box -->
                <div id="mylv-preview-box" class="mylv-preview-box" style="display:none;"></div>

                <!-- Explicit LWP Consent Box (OD-W2A-3) -->
                <div id="mylv-consent-box" class="mylv-consent-box" style="display:none;">
                    <div style="font-weight:700;margin-bottom:6px;"><i class="fas fa-triangle-exclamation"></i> Explicit Employee Consent Required for Leave Without Pay (LWP)</div>
                    <div id="mylv-consent-summary" style="margin-bottom:8px;"></div>
                    <label style="display:flex;align-items:flex-start;gap:8px;cursor:pointer;font-weight:600;">
                        <input type="checkbox" id="lv-lwp-consent" name="lwp_consent_confirmed" value="1" style="margin-top:3px;">
                        <span id="mylv-consent-label">I explicitly acknowledge and consent to the server-calculated Paid Leave and Leave Without Pay (LWP) split shown above.</span>
                    </label>
                </div>

                <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:14px;flex-wrap:wrap;">
                    <button type="button" id="mylv-preview-btn" data-allow-always="1" class="btn btn-outline"><i class="fas fa-calculator"></i> Calculate Preview</button>
                    <button type="submit" id="mylv-submit-btn" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Submit Leave Application</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Tabs: My Applications vs Personal Balance Ledger -->
    <div class="mylv-tabs">
        <a href="my-leaves.php?tab=applications" data-allow-always="1" class="btn btn-sm <?php echo $activeTab === 'applications' ? 'btn-primary' : 'btn-outline'; ?>">
            <i class="fas fa-list-check"></i> My Leave Applications (<?php echo (int)$myApps['total']; ?>)
        </a>
        <a href="my-leaves.php?tab=ledger" data-allow-always="1" class="btn btn-sm <?php echo $activeTab === 'ledger' ? 'btn-primary' : 'btn-outline'; ?>">
            <i class="fas fa-book"></i> My Balance Ledger (<?php echo (int)$myLedger['total']; ?>)
        </a>
    </div>

    <?php if ($activeTab === 'applications'): ?>
    <form method="GET" class="filter-bar" style="margin-bottom:12px;">
        <input type="hidden" name="tab" value="applications">
        <div class="field">
            <label for="flt-st">Status</label>
            <select id="flt-st" name="status">
                <option value="">All Statuses</option>
                <?php foreach ($statusCatalog as $sk => $sm): ?>
                    <option value="<?php echo hrms_e($sk); ?>" <?php echo $statusFilter === $sk ? 'selected' : ''; ?>><?php echo hrms_e($sm['label']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="flt-lt">Leave Type</label>
            <select id="flt-lt" name="leave_type">
                <option value="">All Types</option>
                <?php foreach ($allLeaveTypes as $lk => $ll): ?>
                    <option value="<?php echo hrms_e($lk); ?>" <?php echo strtoupper($typeFilter) === $lk ? 'selected' : ''; ?>><?php echo hrms_e($lk); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="display:flex;gap:8px;align-items:flex-end;">
            <button type="submit" data-allow-always="1" class="btn btn-sm btn-primary">Filter</button>
            <a href="my-leaves.php?tab=applications" data-allow-always="1" class="btn btn-sm btn-outline">Reset</a>
        </div>
    </form>

    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-calendar-minus"></i></span>
            <h2>My Leave Applications</h2>
        </div>
        <div class="panel-body flush table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Type &amp; Dates</th>
                        <th>Duration (Paid / LWP)</th>
                        <th>Reason &amp; Document</th>
                        <th>Status &amp; Remarks</th>
                        <th style="text-align:right;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($myApps['rows'])): ?>
                    <tr><td colspan="6" style="text-align:center;padding:24px;color:var(--muted-foreground);">You have not submitted any leave applications matching this filter.</td></tr>
                <?php else: foreach ($myApps['rows'] as $row):
                    $stMeta = $statusCatalog[$row['status']] ?? ['label' => ucfirst((string)$row['status']), 'badge' => 'gray'];
                ?>
                    <tr>
                        <td>#<?php echo (int)$row['id']; ?><?php if ((int)$row['revision_count'] > 0): ?><div style="font-size:.7rem;color:var(--muted-foreground);">Rev <?php echo (int)$row['revision_count']; ?></div><?php endif; ?></td>
                        <td style="font-size:.82rem;">
                            <span class="badge violet"><?php echo hrms_e($row['leave_type']); ?></span>
                            <strong><?php echo hrms_e($row['start_date']); ?></strong><?php if ($row['end_date'] !== $row['start_date']): ?> to <strong><?php echo hrms_e($row['end_date']); ?></strong><?php endif; ?>
                            <div style="font-size:.73rem;color:var(--muted-foreground);"><?php echo hrms_e($portionCatalog[$row['day_portion']] ?? $row['day_portion']); ?></div>
                        </td>
                        <td style="font-size:.82rem;">
                            <strong><?php echo hrms_e($row['total_days']); ?>d</strong>
                            <div style="font-size:.73rem;color:var(--muted-foreground);">
                                Paid: <?php echo hrms_e($row['paid_days']); ?>d &middot; LWP: <?php echo hrms_e($row['lwp_days']); ?>d
                                <?php if ((int)$row['lwp_consent_given'] === 1): ?><span class="badge amber" style="font-size:.66rem;">Consent Logged</span><?php endif; ?>
                            </div>
                        </td>
                        <td style="font-size:.8rem;max-width:260px;">
                            <div><?php echo hrms_e($row['reason']); ?></div>
                            <?php if ((int)$row['has_document'] === 1): ?>
                                <div style="margin-top:4px;">
                                    <a href="api/v1/hrms/leave-attachment.php?request_id=<?php echo (int)$row['id']; ?>" data-allow-always="1" class="btn btn-sm btn-outline mylv-doc-link" title="<?php echo hrms_e($row['document_original_name'] ?: 'Document'); ?>">
                                        <i class="fas fa-paperclip"></i> <span><?php echo hrms_e($row['document_original_name'] ?: 'Document'); ?></span>
                                    </a>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:.8rem;max-width:240px;">
                            <span class="badge <?php echo hrms_e($stMeta['badge']); ?>"><?php echo hrms_e($stMeta['label']); ?></span>
                            <?php if ($row['status'] === 'returned' && !empty($row['return_remarks'])): ?>
                                <div style="margin-top:4px;font-size:.75rem;color:var(--foreground);"><strong>Correction note:</strong> <?php echo hrms_e($row['return_remarks']); ?></div>
                            <?php elseif ($row['status'] === 'revoked' && !empty($row['revoke_reason'])): ?>
                                <div style="margin-top:4px;font-size:.75rem;color:var(--foreground);"><strong>Revoked:</strong> <?php echo hrms_e($row['revoke_reason']); ?></div>
                            <?php elseif (!empty($row['reviewer_remarks'])): ?>
                                <div style="margin-top:4px;font-size:.75rem;color:var(--muted-foreground);"><?php echo hrms_e($row['reviewer_remarks']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:right;"><div class="mylv-actions-cell">
                            <button type="button" data-allow-always="1" class="btn btn-sm btn-outline mylv-detail-btn" data-id="<?php echo (int)$row['id']; ?>">Details</button>
                            <?php if ($row['status'] === 'returned'): ?>
                                <button type="button" data-allow-always="1" class="btn btn-sm btn-primary mylv-resubmit-btn" data-payload="<?php echo hrms_json_attr([
                                    'id'             => (int)$row['id'],
                                    'leave_type'     => $row['leave_type'],
                                    'start_date'     => $row['start_date'],
                                    'end_date'       => $row['end_date'],
                                    'day_portion'    => $row['day_portion'],
                                    'reason'         => $row['reason'],
                                    'return_remarks' => $row['return_remarks'] ?? '',
                                    'has_document'   => (int)$row['has_document'] === 1,
                                    'document_name'  => $row['document_original_name'] ?? '',
                                ]); ?>">Edit &amp; Resubmit</button>
                            <?php endif; ?>
                            <?php if (in_array($row['status'], ['pending', 'returned'], true)): ?>
                                <button type="button" data-allow-always="1" class="btn btn-sm btn-outline mylv-cancel-btn" data-id="<?php echo (int)$row['id']; ?>">Cancel</button>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($myApps['total_pages'] > 1): ?>
        <div class="panel-body" style="display:flex;justify-content:center;gap:6px;flex-wrap:wrap;">
            <?php for ($i = 1; $i <= $myApps['total_pages']; $i++): ?>
                <a href="?<?php echo hrms_e(http_build_query(['tab' => 'applications', 'status' => $statusFilter, 'leave_type' => $typeFilter, 'page' => $i])); ?>" data-allow-always="1" class="btn btn-sm <?php echo $i === $myApps['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $i; ?></a>
            <?php endfor; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <!-- Personal Leave Balance Ledger -->
    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-book"></i></span>
            <h2>My Leave Balance Ledger (Immutable Statement)</h2>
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
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($myLedger['rows'])): ?>
                    <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--muted-foreground);">No leave ledger entries recorded yet.</td></tr>
                <?php else: foreach ($myLedger['rows'] as $le):
                    $deltaNum = (float)$le['days_delta'];
                ?>
                    <tr>
                        <td style="font-size:.78rem;white-space:nowrap;"><?php echo hrms_e($le['created_at']); ?></td>
                        <td style="font-size:.76rem;white-space:nowrap;"><?php echo hrms_e($le['cycle_start_date'] . ' → ' . $le['cycle_end_date']); ?></td>
                        <td><span class="badge violet"><?php echo hrms_e($le['leave_type']); ?></span></td>
                        <td style="font-size:.78rem;"><?php echo hrms_e(ucwords(str_replace('_', ' ', (string)$le['entry_type']))); ?></td>
                        <td style="font-weight:700;color:<?php echo $deltaNum >= 0 ? '#16a34a' : '#dc2626'; ?>;"><?php echo hrms_e(($deltaNum > 0 ? '+' : '') . $le['days_delta']); ?></td>
                        <td><strong><?php echo hrms_e($le['balance_after']); ?></strong></td>
                        <td style="font-size:.78rem;"><?php echo hrms_e($le['remarks'] ?: '—'); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($myLedger['total_pages'] > 1): ?>
        <div class="panel-body" style="display:flex;justify-content:center;gap:6px;flex-wrap:wrap;">
            <?php for ($i = 1; $i <= $myLedger['total_pages']; $i++): ?>
                <a href="?<?php echo hrms_e(http_build_query(['tab' => 'ledger', 'leave_type' => $typeFilter, 'page' => $i])); ?>" data-allow-always="1" class="btn btn-sm <?php echo $i === $myLedger['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $i; ?></a>
            <?php endfor; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<!-- Request Detail Modal -->
<div class="modal-backdrop" id="mylv-detail-modal">
    <div class="modal" style="max-width:640px;">
        <div class="modal-head">
            <h3 id="mylv-det-title">Leave Application Details</h3>
            <button type="button" class="modal-close" onclick="closeModal('mylv-detail-modal')">&times;</button>
        </div>
        <div class="modal-body" id="mylv-det-body" style="max-height:72vh;overflow-y:auto;">Loading...</div>
    </div>
</div>

<!-- Returned Request Edit & Resubmit Modal -->
<div class="modal-backdrop" id="mylv-resubmit-modal">
    <div class="modal" style="max-width:640px;">
        <div class="modal-head">
            <h3 id="resub-title">Edit &amp; Resubmit Leave Request</h3>
            <button type="button" class="modal-close" onclick="closeModal('mylv-resubmit-modal')">&times;</button>
        </div>
        <form id="mylv-resubmit-form" enctype="multipart/form-data" novalidate>
            <input type="hidden" id="resub-id" name="request_id" value="0">
            <div class="modal-body" style="max-height:72vh;overflow-y:auto;">
                <div id="resub-alert-box"></div>
                <div id="resub-return-note" class="alert alert-info" style="margin-bottom:12px;"></div>
                <div class="mylv-modal-grid">
                    <div class="field">
                        <label for="resub-type">Leave Type</label>
                        <select id="resub-type" name="leave_type">
                            <?php foreach ($allLeaveTypes as $code => $lbl): ?>
                                <option value="<?php echo hrms_e($code); ?>"><?php echo hrms_e($lbl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="resub-portion">Day Portion</label>
                        <select id="resub-portion" name="day_portion">
                            <?php foreach ($portionCatalog as $pk => $pl): ?>
                                <option value="<?php echo hrms_e($pk); ?>"><?php echo hrms_e($pl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="resub-start">Start Date</label>
                        <input type="date" id="resub-start" name="start_date" required>
                    </div>
                    <div class="field">
                        <label for="resub-end">End Date</label>
                        <input type="date" id="resub-end" name="end_date" required>
                    </div>
                    <div class="field mylv-span-2">
                        <label for="resub-reason">Updated Reason <span class="req">*</span></label>
                        <textarea id="resub-reason" name="reason" rows="2" maxlength="2000" required></textarea>
                    </div>
                    <div class="field mylv-span-2">
                        <label for="resub-doc">Supporting Document <span id="resub-existing-doc" style="font-size:.74rem;color:var(--muted-foreground);"></span></label>
                        <input type="file" id="resub-doc" name="document" accept=".pdf,.jpg,.jpeg,.png,.webp">
                    </div>
                </div>
                <div id="resub-preview-box" class="mylv-preview-box" style="display:none;"></div>
                <div id="resub-consent-box" class="mylv-consent-box" style="display:none;">
                    <div id="resub-consent-summary" style="margin-bottom:8px;"></div>
                    <label style="display:flex;align-items:flex-start;gap:8px;cursor:pointer;font-weight:600;">
                        <input type="checkbox" id="resub-lwp-consent" name="lwp_consent_confirmed" value="1" style="margin-top:3px;">
                        <span>I explicitly consent to the updated Paid Leave and LWP split shown above.</span>
                    </label>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('mylv-resubmit-modal')">Close</button>
                <button type="submit" id="resub-submit-btn" class="btn btn-primary">Resubmit Request</button>
            </div>
        </form>
    </div>
</div>

<!-- Cancel Confirmation Modal -->
<div class="modal-backdrop" id="mylv-cancel-modal">
    <div class="modal" style="max-width:440px;">
        <div class="modal-head">
            <h3 id="cancel-modal-title">Cancel Leave Request</h3>
            <button type="button" class="modal-close" onclick="closeModal('mylv-cancel-modal')">&times;</button>
        </div>
        <div class="modal-body">
            <p id="cancel-modal-desc" style="margin-top:0;font-size:.86rem;"></p>
            <div class="field">
                <label for="cancel-note">Optional Note</label>
                <input type="text" id="cancel-note" maxlength="500" placeholder="Optional reason for cancellation">
            </div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('mylv-cancel-modal')">Keep Request</button>
            <button type="button" id="cancel-confirm-btn" class="btn btn-primary">Confirm Cancellation</button>
        </div>
    </div>
</div>

<?php ob_start(); ?>
<script>
const MYLV_CSRF = <?php echo json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
let lastApplyPreview = null;
let lastResubPreview = null;
let pendingSubmitKey = null;
let cancelTargetId = 0;

function mylvGenIdemKey() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
        return 'lv-' + window.crypto.randomUUID();
    }
    return 'lv-' + Date.now() + '-' + Math.random().toString(16).slice(2, 10);
}

function mylvShowAlert(type, msg) {
    const box = document.getElementById('mylv-alert-box');
    const cls = type === 'ok' ? 'alert-success' : (type === 'warn' ? 'alert-warn' : 'alert-error');
    const div = document.createElement('div');
    div.className = 'alert ' + cls;
    div.style.marginBottom = '12px';
    const ico = document.createElement('i');
    ico.className = 'fas ' + (type === 'ok' ? 'fa-circle-check' : (type === 'warn' ? 'fa-triangle-exclamation' : 'fa-circle-exclamation'));
    const span = document.createElement('span');
    span.textContent = msg;
    div.appendChild(ico);
    div.appendChild(span);
    box.innerHTML = '';
    box.appendChild(div);
    box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function mylvRenderPreview(container, consentBox, consentSummary, data, docBadge, docHint) {
    container.innerHTML = '';
    container.style.display = 'block';

    const title = document.createElement('div');
    title.style.fontWeight = '700';
    title.style.marginBottom = '6px';
    title.textContent = 'Server Calculation: ' + data.total_days + ' chargeable working day(s) (' + data.calendar_days + ' calendar day(s))';
    container.appendChild(title);

    const splitLine = document.createElement('div');
    splitLine.textContent = 'Proposed Split — Paid (' + data.leave_type + '): ' + data.paid_days + ' day(s) | LWP: ' + data.lwp_days + ' day(s)'
        + (data.leave_type !== 'LWP' ? (' (Available Paid Balance: ' + data.available_balance_before + 'd)') : '');
    container.appendChild(splitLine);

    if (data.excluded_days && data.excluded_days.length > 0) {
        const exDiv = document.createElement('div');
        exDiv.style.marginTop = '6px';
        exDiv.style.fontSize = '.78rem';
        exDiv.style.color = 'var(--muted-foreground)';
        const labels = data.excluded_days.map(function (d) { return d.date + ' (' + d.label + ')'; }).join(', ');
        exDiv.textContent = 'Excluded Non-Working Days (Sandwich Rule OFF): ' + labels;
        container.appendChild(exDiv);
    }

    if (docBadge && docHint) {
        if (data.document_required) {
            docBadge.className = 'badge red';
            docBadge.textContent = 'Required';
            docHint.textContent = data.document_requirement_note || 'Supporting document required for this request.';
        } else {
            docBadge.className = 'badge gray';
            docBadge.textContent = 'Optional';
            docHint.textContent = 'PDF, JPG, PNG, or WEBP (max 5 MB). Stored privately and never publicly accessible.';
        }
    }

    if (data.requires_lwp_consent) {
        consentBox.style.display = 'block';
        consentSummary.textContent = 'This application includes ' + data.lwp_days + ' day(s) of Leave Without Pay (Paid: ' + data.paid_days + 'd, LWP: ' + data.lwp_days + 'd). No negative paid balance will be created.';
    } else {
        consentBox.style.display = 'none';
    }
}

async function fetchLeavePreview(mode) {
    const isResub = mode === 'resubmit';
    const lt = document.getElementById(isResub ? 'resub-type' : 'lv-type').value;
    const sd = document.getElementById(isResub ? 'resub-start' : 'lv-start').value;
    const ed = document.getElementById(isResub ? 'resub-end' : 'lv-end').value;
    const pt = document.getElementById(isResub ? 'resub-portion' : 'lv-portion').value;
    const box = document.getElementById(isResub ? 'resub-preview-box' : 'mylv-preview-box');
    const cBox = document.getElementById(isResub ? 'resub-consent-box' : 'mylv-consent-box');
    const cSum = document.getElementById(isResub ? 'resub-consent-summary' : 'mylv-consent-summary');
    const cChk = document.getElementById(isResub ? 'resub-lwp-consent' : 'lv-lwp-consent');
    if (cChk) cChk.checked = false;

    if (!sd || !ed) {
        box.style.display = 'none';
        cBox.style.display = 'none';
        return null;
    }
    const qs = new URLSearchParams({ action: 'preview', leave_type: lt, start_date: sd, end_date: ed, day_portion: pt });
    if (isResub) {
        qs.set('resubmit_request_id', document.getElementById('resub-id').value);
    }
    try {
        const resp = await fetch('api/v1/hrms/my-leaves.php?' + qs.toString(), { credentials: 'same-origin' });
        const json = await resp.json();
        if (!resp.ok || !json.success) {
            box.style.display = 'block';
            box.textContent = json.message || 'Unable to calculate preview.';
            cBox.style.display = 'none';
            if (isResub) lastResubPreview = null; else lastApplyPreview = null;
            return null;
        }
        if (isResub) lastResubPreview = json.data; else lastApplyPreview = json.data;
        mylvRenderPreview(
            box, cBox, cSum, json.data,
            isResub ? null : document.getElementById('lv-doc-req-badge'),
            isResub ? null : document.getElementById('lv-doc-hint')
        );
        return json.data;
    } catch (err) {
        box.style.display = 'block';
        box.textContent = 'Network error while calculating preview.';
        return null;
    }
}

['lv-type', 'lv-start', 'lv-end', 'lv-portion'].forEach(function (id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.addEventListener('change', function () {
        if (id === 'lv-portion' && el.value !== 'full') {
            const sd = document.getElementById('lv-start').value;
            if (sd) document.getElementById('lv-end').value = sd;
        }
        if (id === 'lv-start' && document.getElementById('lv-portion').value !== 'full') {
            document.getElementById('lv-end').value = el.value;
        }
        pendingSubmitKey = null;
        fetchLeavePreview('apply');
    });
});
const prevBtn = document.getElementById('mylv-preview-btn');
if (prevBtn) prevBtn.addEventListener('click', function () { fetchLeavePreview('apply'); });

['resub-type', 'resub-start', 'resub-end', 'resub-portion'].forEach(function (id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.addEventListener('change', function () {
        if (id === 'resub-portion' && el.value !== 'full') {
            const sd = document.getElementById('resub-start').value;
            if (sd) document.getElementById('resub-end').value = sd;
        }
        fetchLeavePreview('resubmit');
    });
});

const applyForm = document.getElementById('mylv-apply-form');
if (applyForm) {
    applyForm.addEventListener('submit', async function (e) {
        e.preventDefault();
        const btn = document.getElementById('mylv-submit-btn');
        if (!lastApplyPreview) {
            await fetchLeavePreview('apply');
        }
        if (lastApplyPreview && lastApplyPreview.requires_lwp_consent && !document.getElementById('lv-lwp-consent').checked) {
            mylvShowAlert('warn', 'Please review and check the explicit LWP consent box before submitting.');
            return;
        }
        if (!pendingSubmitKey) pendingSubmitKey = mylvGenIdemKey();
        const fd = new FormData(applyForm);
        fd.set('action', 'submit');
        fd.set('csrf_token', MYLV_CSRF);
        fd.set('idempotency_key', pendingSubmitKey);
        if (lastApplyPreview) {
            fd.set('expected_paid_days', lastApplyPreview.paid_days);
            fd.set('expected_lwp_days', lastApplyPreview.lwp_days);
        }
        btn.disabled = true;
        try {
            const resp = await fetch('api/v1/hrms/my-leaves.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': MYLV_CSRF },
                body: fd,
                credentials: 'same-origin'
            });
            const json = await resp.json();
            if (!resp.ok || !json.success) {
                if (resp.status === 409) {
                    pendingSubmitKey = null;
                    await fetchLeavePreview('apply');
                }
                mylvShowAlert('err', json.message || 'Unable to submit leave request.');
                btn.disabled = false;
                return;
            }
            pendingSubmitKey = null;
            window.location.href = 'my-leaves.php?tab=applications';
        } catch (err) {
            mylvShowAlert('err', 'Network error while submitting leave request.');
            btn.disabled = false;
        }
    });
}

const resubForm = document.getElementById('mylv-resubmit-form');
if (resubForm) {
    resubForm.addEventListener('submit', async function (e) {
        e.preventDefault();
        const btn = document.getElementById('resub-submit-btn');
        if (!lastResubPreview) {
            await fetchLeavePreview('resubmit');
        }
        if (lastResubPreview && lastResubPreview.requires_lwp_consent && !document.getElementById('resub-lwp-consent').checked) {
            const rb = document.getElementById('resub-alert-box');
            if (rb) { rb.innerHTML = ''; const d = document.createElement('div'); d.className = 'alert alert-warn'; d.style.marginBottom = '10px'; d.textContent = 'Please confirm the explicit LWP consent checkbox before resubmitting.'; rb.appendChild(d); }
            mylvShowAlert('warn', 'Please confirm the explicit LWP consent checkbox before resubmitting.');
            return;
        }
        const rbClear = document.getElementById('resub-alert-box');
        if (rbClear) rbClear.innerHTML = '';
        const fd = new FormData(resubForm);
        fd.set('action', 'resubmit');
        fd.set('csrf_token', MYLV_CSRF);
        if (lastResubPreview) {
            fd.set('expected_paid_days', lastResubPreview.paid_days);
            fd.set('expected_lwp_days', lastResubPreview.lwp_days);
        }
        btn.disabled = true;
        try {
            const resp = await fetch('api/v1/hrms/my-leaves.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': MYLV_CSRF },
                body: fd,
                credentials: 'same-origin'
            });
            const json = await resp.json();
            if (!resp.ok || !json.success) {
                if (resp.status === 409) await fetchLeavePreview('resubmit');
                const errMsg = json.message || 'Unable to resubmit leave request.';
                const rb = document.getElementById('resub-alert-box');
                if (rb) { rb.innerHTML = ''; const d = document.createElement('div'); d.className = 'alert alert-error'; d.style.marginBottom = '10px'; d.textContent = errMsg; rb.appendChild(d); }
                mylvShowAlert('err', errMsg);
                btn.disabled = false;
                return;
            }
            window.location.href = 'my-leaves.php?tab=applications';
        } catch (err) {
            mylvShowAlert('err', 'Network error while resubmitting leave request.');
            btn.disabled = false;
        }
    });
}

document.addEventListener('click', async function (e) {
    const detBtn = e.target.closest('.mylv-detail-btn');
    if (detBtn) {
        const reqId = detBtn.getAttribute('data-id');
        const body = document.getElementById('mylv-det-body');
        document.getElementById('mylv-det-title').textContent = 'Leave Request #' + reqId;
        body.textContent = 'Loading...';
        openModal('mylv-detail-modal');
        try {
            const resp = await fetch('api/v1/hrms/my-leaves.php?action=detail&request_id=' + encodeURIComponent(reqId), { credentials: 'same-origin' });
            const json = await resp.json();
            body.innerHTML = '';
            if (!resp.ok || !json.success) {
                body.textContent = json.message || 'Unable to load details.';
                return;
            }
            const d = json.data;
            const summaryLines = [
                'Status: ' + (d.status || '').toUpperCase() + (d.revision_count > 0 ? (' (Revisions: ' + d.revision_count + ')') : ''),
                'Type: ' + d.leave_type + ' | Dates: ' + d.start_date + ' to ' + d.end_date + ' (' + d.day_portion + ')',
                'Chargeable: ' + d.total_days + 'd (Paid: ' + d.paid_days + 'd, LWP: ' + d.lwp_days + 'd)',
                'Cycle: ' + d.cycle_start_date + ' to ' + d.cycle_end_date,
                'Reason: ' + d.reason
            ];
            if (d.lwp_consent_given == 1) summaryLines.push('LWP Consent Recorded At: ' + (d.lwp_consent_at || 'Recorded'));
            if (d.return_remarks) summaryLines.push('Return Remarks (' + (d.returned_by_username || 'Approver') + '): ' + d.return_remarks);
            if (d.reviewer_remarks) summaryLines.push('Reviewer Remarks (' + (d.reviewer_username || 'Approver') + '): ' + d.reviewer_remarks);
            if (d.revoke_reason) summaryLines.push('Revocation Reason (' + (d.revoked_by_username || 'Approver') + '): ' + d.revoke_reason);

            summaryLines.forEach(function (txt) {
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
                h.textContent = 'Day-Level Breakdown (Preserved for Payroll)';
                body.appendChild(h);
                const tbl = document.createElement('table');
                tbl.className = 'data-table';
                const thead = document.createElement('thead');
                thead.innerHTML = '<tr><th>Date</th><th>Portion</th><th>Weight</th><th>Classification</th><th>Active</th></tr>';
                tbl.appendChild(thead);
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
            body.textContent = 'Network error loading leave details.';
        }
        return;
    }

    const resBtn = e.target.closest('.mylv-resubmit-btn');
    if (resBtn) {
        try {
            const p = JSON.parse(resBtn.getAttribute('data-payload') || '{}');
            document.getElementById('resub-id').value = p.id;
            document.getElementById('resub-title').textContent = 'Edit & Resubmit Request #' + p.id;
            document.getElementById('resub-return-note').textContent = 'Approver correction note: ' + (p.return_remarks || 'Please review and resubmit.');
            document.getElementById('resub-type').value = p.leave_type;
            document.getElementById('resub-start').value = p.start_date;
            document.getElementById('resub-end').value = p.end_date;
            document.getElementById('resub-portion').value = p.day_portion;
            document.getElementById('resub-reason').value = p.reason || '';
            document.getElementById('resub-existing-doc').textContent = p.has_document ? ('(Current file retained: ' + (p.document_name || 'attached') + ')') : '';
            document.getElementById('resub-doc').value = '';
            lastResubPreview = null;
            openModal('mylv-resubmit-modal');
            fetchLeavePreview('resubmit');
        } catch (err) {}
        return;
    }

    const canBtn = e.target.closest('.mylv-cancel-btn');
    if (canBtn) {
        cancelTargetId = parseInt(canBtn.getAttribute('data-id') || '0', 10);
        document.getElementById('cancel-modal-title').textContent = 'Cancel Leave Request #' + cancelTargetId;
        document.getElementById('cancel-modal-desc').textContent = 'Cancel leave request #' + cancelTargetId + '? Any reserved paid balance will be released immediately.';
        document.getElementById('cancel-note').value = '';
        openModal('mylv-cancel-modal');
    }
});

const cancelConfirmBtn = document.getElementById('cancel-confirm-btn');
if (cancelConfirmBtn) {
    cancelConfirmBtn.addEventListener('click', async function () {
        if (!cancelTargetId) return;
        cancelConfirmBtn.disabled = true;
        try {
            const resp = await fetch('api/v1/hrms/my-leaves.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': MYLV_CSRF },
                body: JSON.stringify({
                    action: 'cancel',
                    csrf_token: MYLV_CSRF,
                    request_id: cancelTargetId,
                    cancel_note: document.getElementById('cancel-note').value
                }),
                credentials: 'same-origin'
            });
            const json = await resp.json();
            if (!resp.ok || !json.success) {
                closeModal('mylv-cancel-modal');
                mylvShowAlert('err', json.message || 'Unable to cancel leave request.');
                cancelConfirmBtn.disabled = false;
                return;
            }
            window.location.href = 'my-leaves.php?tab=applications';
        } catch (err) {
            mylvShowAlert('err', 'Network error while cancelling leave request.');
            cancelConfirmBtn.disabled = false;
        }
    });
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        ['mylv-detail-modal', 'mylv-resubmit-modal', 'mylv-cancel-modal'].forEach(function (mid) {
            if (typeof closeModal === 'function') closeModal(mid);
        });
    }
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
