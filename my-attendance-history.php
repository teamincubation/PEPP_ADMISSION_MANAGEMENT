<?php
/**
 * PEPP ERP — My Attendance History (Staff Self-Service, Mobile-Friendly)
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
define('PEPP_SELF_SERVICE_HRMS', true);
require_once 'includes/auth.php';
require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_attendance_service.php';

$profile = get_attendance_staff_profile($pdo, (int)($_SESSION['admin_id'] ?? 0));
if (!$profile) {
    hrms_render_forbidden_page('Attendance History', []);
}

$page_title  = 'Attendance History';
$page_sub    = 'Personal daily attendance log, worked duration, late/early flags & regularization links';
$active_page = 'my-attendance-history';

if (!hrms_phase3_schema_ready($pdo)) {
    hrms_render_phase3_not_migrated_notice($page_title, $active_page);
}

$filters = [
    'month'     => hrms_scalar_str($_GET['month'] ?? date('Y-m'), date('Y-m')),
    'from_date' => hrms_scalar_str($_GET['from_date'] ?? ''),
    'to_date'   => hrms_scalar_str($_GET['to_date'] ?? ''),
    'status'    => hrms_scalar_str($_GET['status'] ?? ''),
];
if ($filters['from_date'] !== '' || $filters['to_date'] !== '') {
    $filters['month'] = '';
}
$rawHistPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$page = preg_match('/^\d+\z/', $rawHistPage) ? max(1, (int)$rawHistPage) : 1;
$inlineError = '';
try {
    $data = hrms_get_staff_attendance_history($pdo, (int)$profile['employee_id'], $filters, $page, 20);
} catch (InvalidArgumentException $e) {
    $inlineError = $e->getMessage();
    $data = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 20, 'total_pages' => 1, 'summary' => []];
}
$summary = $data['summary'];

include 'includes/admin_nav.php';
hrms_render_flash_banner('my_hist', $inlineError);
?>
<div style="max-width:1120px;margin:0 auto;">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <span class="badge green">Present: <?php echo (int)($summary['present_days'] ?? 0); ?></span>
            <span class="badge amber">Half Day: <?php echo (int)($summary['half_days'] ?? 0); ?></span>
            <span class="badge amber">Incomplete: <?php echo (int)($summary['incomplete_days'] ?? 0); ?></span>
            <span class="badge red">Late: <?php echo (int)($summary['late_days'] ?? 0); ?></span>
            <span class="badge blue">Worked: <?php echo hrms_e(hrms_format_minutes_hhmm((int)($summary['total_worked_minutes'] ?? 0))); ?></span>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="my-attendance.php" class="btn btn-sm btn-outline"><i class="fas fa-fingerprint"></i> Today's Punch</a>
            <a href="my-regularization.php" class="btn btn-sm btn-primary"><i class="fas fa-clock-rotate-left"></i> Request Regularization</a>
        </div>
    </div>

    <form method="GET" class="filter-bar" style="margin-bottom:14px;">
        <div class="field"><label>Month</label><input type="month" name="month" value="<?php echo hrms_e($filters['month']); ?>"></div>
        <div class="field"><label>From</label><input type="date" name="from_date" value="<?php echo hrms_e($filters['from_date']); ?>"></div>
        <div class="field"><label>To</label><input type="date" name="to_date" value="<?php echo hrms_e($filters['to_date']); ?>"></div>
        <div class="field"><label>Status</label>
            <select name="status">
                <option value="">All Statuses</option>
                <?php foreach (['present'=>'Present','late'=>'Late Arrival','half_day'=>'Half Day','incomplete'=>'Incomplete','absent'=>'Absent','regularized'=>'Regularized'] as $sk=>$sl): ?>
                    <option value="<?php echo hrms_e($sk); ?>" <?php echo $filters['status']===$sk?'selected':''; ?>><?php echo hrms_e($sl); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="display:flex;gap:8px;align-items:flex-end;">
            <button type="submit" data-allow-always="1" class="btn btn-sm btn-primary">Filter</button>
            <a href="my-attendance-history.php" data-allow-always="1" class="btn btn-sm btn-outline">Reset</a>
        </div>
    </form>

    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-calendar-check"></i></span>
            <h2>Attendance Records (<?php echo (int)$data['total']; ?>)</h2>
        </div>
        <div class="panel-body flush table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Shift</th>
                        <th>Check-In</th>
                        <th>Check-Out</th>
                        <th>Worked</th>
                        <th>Late / Early</th>
                        <th>Geofence</th>
                        <th>Status</th>
                        <th style="text-align:right;">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($data['rows'])): ?>
                    <tr><td colspan="9" style="text-align:center;padding:24px;color:var(--muted-foreground);">No attendance records found for the selected filter.</td></tr>
                <?php else: foreach ($data['rows'] as $r): ?>
                    <tr>
                        <td><strong><?php echo hrms_e($r['attendance_date']); ?></strong></td>
                        <td style="font-size:.78rem;"><?php echo hrms_e($r['shift_name'] ?: ($r['shift_code'] ?: '—')); ?></td>
                        <td><?php echo !empty($r['check_in_at']) ? hrms_e(substr($r['check_in_at'], 11, 5)) : '—'; ?></td>
                        <td>
                            <?php echo !empty($r['check_out_at']) ? hrms_e(substr($r['check_out_at'], 11, 5)) : '—'; ?>
                            <?php if ((int)$r['is_auto_checked_out'] === 1): ?><span class="badge gray" title="Processed by auto-checkout cron">Auto</span><?php endif; ?>
                        </td>
                        <td><?php echo hrms_e(hrms_format_minutes_hhmm((int)$r['worked_minutes'])); ?></td>
                        <td style="font-size:.78rem;">
                            <?php echo (int)$r['late_minutes'] > 0 ? '<span class="badge red">+' . (int)$r['late_minutes'] . 'm late</span> ' : ''; ?>
                            <?php echo (int)$r['early_exit_minutes'] > 0 ? '<span class="badge amber">-' . (int)$r['early_exit_minutes'] . 'm early</span>' : ''; ?>
                            <?php if ((int)$r['late_minutes'] === 0 && (int)$r['early_exit_minutes'] === 0) echo 'On Time'; ?>
                        </td>
                        <td style="font-size:.78rem;">
                            In: <?php echo hrms_e(ucwords(str_replace('_', ' ', (string)$r['geofence_in_status']))); ?><br>
                            Out: <?php echo hrms_e(ucwords(str_replace('_', ' ', (string)$r['geofence_out_status']))); ?>
                        </td>
                        <td><?php echo hrms_attendance_status_badge((string)$r['attendance_status'], (int)$r['is_late'], (int)($r['is_regularized'] ?? 0)); ?></td>
                        <td style="text-align:right;white-space:nowrap;">
                            <?php if ((int)$r['has_pending_reg'] > 0): ?>
                                <span class="badge blue">Pending Reg</span>
                            <?php else: ?>
                                <a href="my-regularization.php?date=<?php echo rawurlencode((string)$r['attendance_date']); ?>" class="btn btn-sm btn-outline">Regularize</a>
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
                    $qs = http_build_query(array_merge($filters, ['page' => $i]));
                ?>
                    <a href="?<?php echo hrms_e($qs); ?>" data-allow-always="1" class="btn btn-sm <?php echo $i === $data['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $i; ?></a>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php include 'includes/admin_footer.php';
