<?php
/**
 * PEPP ERP — HRMS Attendance Management Dashboard (Phase 3)
 * Displays mutually exclusive summary KPIs + live attendance snapshot + pending regularizations.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_any_permission(['can_view_attendance', 'can_manage_attendance'], 'HRMS Dashboard');

$page_title  = 'HRMS Dashboard';
$page_sub    = 'Daily headcount summary, live check-in/out status & pending regularization workflow';
$active_page = 'hrms-dashboard';

require_once 'includes/hrms/hrms_ui_helpers.php';
if (!hrms_phase3_schema_ready($pdo)) {
    hrms_render_phase3_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_attendance_service.php';
require_once 'includes/hrms/hrms_regularization_service.php';

$inlineError = '';
try {
    $rawDashDate = $_GET['date'] ?? date('Y-m-d');
    if (!is_scalar($rawDashDate)) {
        throw new InvalidArgumentException('Invalid Date filter format.');
    }
    $selectedDate = hrms_normalize_date((string)$rawDashDate, false, 'Date') ?: date('Y-m-d');
} catch (InvalidArgumentException $e) {
    $inlineError = $e->getMessage();
    $selectedDate = date('Y-m-d');
}
$department = hrms_scalar_str($_GET['department'] ?? '');

$kpis = hrms_get_admin_dashboard_summary($pdo, $selectedDate, $department);
$todayRows = hrms_list_admin_attendance_register($pdo, [
    'attendance_date' => $selectedDate,
    'department'      => $department,
], 1, 15);

$pendingRegs = can_hrms_any(['can_regularize_attendance', 'can_manage_attendance'], $pdo)
    ? hrms_list_regularization_requests($pdo, ['status' => 'pending'], 1, 8)
    : ['rows' => [], 'total' => (int)$kpis['pending_regularizations']];

$depts = $pdo->query("SELECT DISTINCT department FROM employees WHERE department IS NOT NULL AND TRIM(department) != '' ORDER BY department ASC")
    ->fetchAll(PDO::FETCH_COLUMN) ?: [];

include 'includes/admin_nav.php';
hrms_render_flash_banner('hrms_dash', $inlineError);
?>
<style>
.hrms-kpi-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:16px;}
.hrms-kpi-card{background:var(--card);border:1px solid var(--border);border-radius:14px;padding:14px 16px;display:flex;flex-direction:column;gap:4px;}
.hrms-kpi-lbl{font-size:.74rem;color:var(--muted-foreground);text-transform:uppercase;letter-spacing:.04em;font-weight:600;}
.hrms-kpi-val{font-size:1.65rem;font-weight:800;color:var(--foreground);line-height:1.15;}
.hrms-kpi-val.kpi-green{color:#15803d;}
.hrms-kpi-val.kpi-red{color:#dc2626;}
.hrms-kpi-val.kpi-darkred{color:#b91c1c;}
.hrms-kpi-val.kpi-amber{color:#b45309;}
.hrms-kpi-val.kpi-blue{color:#1d4ed8;}
.hrms-kpi-val.kpi-violet{color:#6d28d9;}
html.theme-dark .hrms-kpi-val.kpi-green{color:#4ade80;}
html.theme-dark .hrms-kpi-val.kpi-red{color:#f87171;}
html.theme-dark .hrms-kpi-val.kpi-darkred{color:#fca5a5;}
html.theme-dark .hrms-kpi-val.kpi-amber{color:#fbbf24;}
html.theme-dark .hrms-kpi-val.kpi-blue{color:#60a5fa;}
html.theme-dark .hrms-kpi-val.kpi-violet{color:#c084fc;}
.hrms-kpi-sub{font-size:.73rem;color:var(--muted-foreground);}
@media (max-width:1024px){.hrms-kpi-grid{grid-template-columns:repeat(2,minmax(0,1fr));}}
@media (max-width:520px){.hrms-kpi-grid{grid-template-columns:1fr;}}
</style>

<form method="GET" class="filter-bar" style="margin-bottom:14px;">
    <div class="field"><label>Date</label><input type="date" name="date" value="<?php echo hrms_e($selectedDate); ?>"></div>
    <div class="field"><label>Department</label>
        <select name="department">
            <option value="">All Departments</option>
            <?php foreach ($depts as $d): ?>
                <option value="<?php echo hrms_e($d); ?>" <?php echo $department===$d?'selected':''; ?>><?php echo hrms_e($d); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">
        <button type="submit" data-allow-always="1" class="btn btn-sm btn-primary"><i class="fas fa-sync"></i> Refresh</button>
        <a href="hrms-attendance-register.php?attendance_date=<?php echo rawurlencode($selectedDate); ?>" data-allow-always="1" class="btn btn-sm btn-outline"><i class="fas fa-table-list"></i> Open Register</a>
        <?php if (can_hrms_any(['can_export_attendance', 'can_view_attendance'], $pdo)): ?>
            <a href="hrms-reports.php?attendance_date=<?php echo rawurlencode($selectedDate); ?>" data-allow-always="1" class="btn btn-sm btn-outline"><i class="fas fa-file-export"></i> Reports</a>
        <?php endif; ?>
    </div>
</form>

<div class="hrms-kpi-grid">
    <div class="hrms-kpi-card">
        <span class="hrms-kpi-lbl">Total Eligible Staff</span>
        <span class="hrms-kpi-val"><?php echo (int)$kpis['total_eligible_staff']; ?></span>
        <span class="hrms-kpi-sub">Active &amp; eligible on <?php echo hrms_e($selectedDate); ?></span>
    </div>
    <div class="hrms-kpi-card">
        <span class="hrms-kpi-lbl">Present (On Time)</span>
        <span class="hrms-kpi-val kpi-green"><?php echo (int)$kpis['present_on_time'] + (int)$kpis['half_day_on_time']; ?></span>
        <span class="hrms-kpi-sub">Total checked in excl. late (Half Day: <?php echo (int)$kpis['half_day_on_time']; ?>)</span>
    </div>
    <div class="hrms-kpi-card">
        <span class="hrms-kpi-lbl">Late Today</span>
        <span class="hrms-kpi-val kpi-red"><?php echo (int)$kpis['late_today']; ?></span>
        <span class="hrms-kpi-sub">Checked in beyond grace period</span>
    </div>
    <div class="hrms-kpi-card">
        <span class="hrms-kpi-lbl">Absent Today</span>
        <span class="hrms-kpi-val kpi-darkred"><?php echo (int)$kpis['absent_today']; ?></span>
        <span class="hrms-kpi-sub">Working day with no check-in (Leave: <?php echo (int)$kpis['on_leave']; ?>)</span>
    </div>
    <div class="hrms-kpi-card">
        <span class="hrms-kpi-lbl">Incomplete Attendance</span>
        <span class="hrms-kpi-val kpi-amber"><?php echo (int)$kpis['incomplete_attendance']; ?></span>
        <span class="hrms-kpi-sub">Checked in without check-out</span>
    </div>
    <div class="hrms-kpi-card">
        <span class="hrms-kpi-lbl">Weekly Off</span>
        <span class="hrms-kpi-val"><?php echo (int)$kpis['weekly_off']; ?></span>
        <span class="hrms-kpi-sub">Scheduled full weekly off</span>
    </div>
    <div class="hrms-kpi-card">
        <span class="hrms-kpi-lbl">On Holiday</span>
        <span class="hrms-kpi-val kpi-blue"><?php echo (int)$kpis['on_holiday']; ?></span>
        <span class="hrms-kpi-sub">Configured holiday</span>
    </div>
    <div class="hrms-kpi-card">
        <span class="hrms-kpi-lbl">Pending Regularizations</span>
        <span class="hrms-kpi-val kpi-violet"><?php echo (int)$kpis['pending_regularizations']; ?></span>
        <span class="hrms-kpi-sub"><a href="hrms-regularization-approvals.php" style="color:inherit;text-decoration:underline;">Review approval queue</a></span>
    </div>
</div>

<div class="panel" style="margin-bottom:16px;">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-user-clock"></i></span>
        <h2>Attendance Activity — <?php echo hrms_e($selectedDate); ?> (<?php echo (int)$todayRows['total']; ?> records)</h2>
        <div class="head-right">
            <a href="hrms-attendance-register.php?attendance_date=<?php echo rawurlencode($selectedDate); ?>" class="btn btn-sm btn-outline">View All</a>
        </div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Emp ID</th>
                    <th>Name</th>
                    <th>Department</th>
                    <th>Shift</th>
                    <th>Check-In</th>
                    <th>Check-Out</th>
                    <th>Worked</th>
                    <th>Location</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($todayRows['rows'])): ?>
                <tr><td colspan="9" style="text-align:center;padding:24px;color:var(--muted-foreground);">No attendance records recorded for <?php echo hrms_e($selectedDate); ?> yet.</td></tr>
            <?php else: foreach ($todayRows['rows'] as $r): ?>
                <tr>
                    <td><strong><?php echo hrms_e($r['emp_code']); ?></strong></td>
                    <td><?php echo hrms_e($r['full_name']); ?></td>
                    <td><?php echo hrms_e($r['department'] ?: '—'); ?></td>
                    <td style="font-size:.78rem;"><?php echo hrms_e($r['shift_name'] ?: '—'); ?></td>
                    <td><?php echo !empty($r['check_in_at']) ? hrms_e(substr($r['check_in_at'], 11, 5)) : '—'; ?></td>
                    <td><?php echo !empty($r['check_out_at']) ? hrms_e(substr($r['check_out_at'], 11, 5)) : '—'; ?></td>
                    <td><?php echo hrms_e(hrms_format_minutes_hhmm((int)$r['worked_minutes'])); ?></td>
                    <td style="font-size:.78rem;">
                        <?php echo hrms_e(ucwords(str_replace('_', ' ', (string)$r['geofence_in_status']))); ?>
                        <?php if (!empty($r['check_in_geofence_name'])): ?><div style="font-size:.71rem;color:var(--muted-foreground);"><?php echo hrms_e($r['check_in_geofence_name']); ?></div><?php endif; ?>
                    </td>
                    <td><?php echo hrms_attendance_status_badge((string)$r['attendance_status'], (int)$r['is_late'], (int)($r['is_regularized'] ?? 0)); ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (!empty($pendingRegs['rows'])): ?>
<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-clipboard-check"></i></span>
        <h2>Pending Regularization Queue (<?php echo (int)$kpis['pending_regularizations']; ?>)</h2>
        <div class="head-right"><a href="hrms-regularization-approvals.php" class="btn btn-sm btn-primary">Review Requests</a></div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr><th>#</th><th>Employee</th><th>Date</th><th>Type</th><th>Requested Times</th><th>Reason</th></tr>
            </thead>
            <tbody>
            <?php foreach ($pendingRegs['rows'] as $pr): ?>
                <tr>
                    <td>#<?php echo (int)$pr['id']; ?></td>
                    <td><strong><?php echo hrms_e($pr['full_name']); ?></strong> (<?php echo hrms_e($pr['emp_code']); ?>)</td>
                    <td><?php echo hrms_e($pr['attendance_date']); ?></td>
                    <td><span class="badge blue"><?php echo hrms_e($pr['request_type']); ?></span></td>
                    <td style="font-size:.78rem;">In: <?php echo $pr['requested_check_in'] ? hrms_e(substr($pr['requested_check_in'], 11, 5)) : '—'; ?> / Out: <?php echo $pr['requested_check_out'] ? hrms_e(substr($pr['requested_check_out'], 11, 5)) : '—'; ?></td>
                    <td style="font-size:.78rem;"><?php echo hrms_e($pr['reason']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php include 'includes/admin_footer.php';
