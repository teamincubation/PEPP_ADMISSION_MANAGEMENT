<?php
/**
 * PEPP ERP — HRMS Shift Management & Staff Shift Assignments
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_any_permission(['can_manage_shifts', 'can_manage_attendance_settings'], 'Shift Management');

$page_title  = 'Shift Management';
$page_sub    = 'Define fixed, flexible, and overnight shifts and manage effective-dated staff assignments';
$active_page = 'hrms-shifts';

if (!hrms_schema_ready($pdo)) {
    hrms_render_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_shift_service.php';
require_once 'includes/hrms/hrms_staff_service.php';

$tab = hrms_scalar_str($_GET['tab'] ?? 'templates', 'templates') === 'assignments' ? 'assignments' : 'templates';
$inlineError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = hrms_scalar_str($_POST['action'] ?? '');
    try {
        hrms_require_post_csrf();
        $action = $postAction;

        if ($action === 'save_shift') {
            $saved = hrms_save_shift($pdo, $_POST);
            hrms_set_flash('shifts', 'ok', 'Saved shift "' . ($saved['shift_name'] ?? '') . '". Historical attendance records remain preserved.');
            hrms_redirect('hrms-shifts.php?tab=templates');
        } elseif ($action === 'toggle_shift') {
            $res = hrms_toggle_entity_status($pdo, 'hrms_shifts', hrms_strict_positive_int($_POST['id'] ?? 0, 'shift ID'));
            hrms_set_flash('shifts', 'ok', 'Shift "' . $res['label'] . '" status changed to ' . $res['new_status'] . '.');
            hrms_redirect('hrms-shifts.php?tab=templates');
        } elseif ($action === 'delete_shift') {
            hrms_delete_shift_if_unused($pdo, hrms_strict_positive_int($_POST['id'] ?? 0, 'shift ID'));
            hrms_set_flash('shifts', 'ok', 'Deleted unused shift template.');
            hrms_redirect('hrms-shifts.php?tab=templates');
        } elseif ($action === 'assign_shift') {
            $rawEmpShift = hrms_scalar_str($_POST['employee_id'] ?? '0', '0');
            $rawShiftId = hrms_scalar_str($_POST['shift_id'] ?? '0', '0');
            hrms_assign_staff_shift($pdo, [
                'employee_id'         => preg_match('/^\d+\z/', $rawEmpShift) ? (int)$rawEmpShift : 0,
                'shift_id'            => preg_match('/^\d+\z/', $rawShiftId) ? (int)$rawShiftId : 0,
                'effective_from'      => hrms_scalar_str($_POST['effective_from'] ?? ''),
                'effective_to'        => isset($_POST['effective_to']) ? hrms_scalar_str($_POST['effective_to']) : null,
                'is_primary'          => !empty($_POST['is_primary']) ? 1 : 0,
                'auto_close_previous' => !empty($_POST['auto_close_previous']),
                'remarks'             => hrms_scalar_str($_POST['remarks'] ?? ''),
            ]);
            hrms_set_flash('shifts', 'ok', 'Assigned staff shift schedule.');
            hrms_redirect('hrms-shifts.php?tab=assignments');
        } elseif ($action === 'close_shift') {
            hrms_close_staff_shift($pdo, hrms_strict_positive_int($_POST['assignment_id'] ?? 0, 'shift assignment ID'), hrms_scalar_str($_POST['effective_to'] ?? ''));
            hrms_set_flash('shifts', 'ok', 'Closed staff shift assignment effective end date.');
            hrms_redirect('hrms-shifts.php?tab=assignments');
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
        if (in_array($postAction, ['assign_shift', 'close_shift'], true)) {
            $tab = 'assignments';
        }
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
        if (in_array($postAction, ['assign_shift', 'close_shift'], true)) {
            $tab = 'assignments';
        }
    }
}

$tplFilters = [
    'q'          => hrms_scalar_str($_GET['q'] ?? ''),
    'shift_type' => hrms_scalar_str($_GET['shift_type'] ?? ''),
    'status'     => hrms_scalar_str($_GET['status'] ?? ''),
];
$rawEmpFlt = hrms_scalar_str($_GET['employee_id'] ?? '');
$rawShiftFlt = hrms_scalar_str($_GET['shift_id'] ?? '');
$assFilters = [
    'q'           => hrms_scalar_str($_GET['ass_q'] ?? ''),
    'employee_id' => ($rawEmpFlt !== '' && preg_match('/^\d+\z/', $rawEmpFlt)) ? (int)$rawEmpFlt : 0,
    'shift_id'    => ($rawShiftFlt !== '' && preg_match('/^\d+\z/', $rawShiftFlt)) ? (int)$rawShiftFlt : 0,
    'state'       => hrms_scalar_str($_GET['state'] ?? ''),
    'is_primary'  => hrms_scalar_str($_GET['is_primary'] ?? ''),
];
$rawAssPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$assPage = preg_match('/^\d+\z/', $rawAssPage) ? max(1, (int)$rawAssPage) : 1;

$shifts = hrms_list_shifts($pdo, $tplFilters);
$activeShifts = hrms_list_shifts($pdo, ['status' => 'active']);
$assignmentsData = ($tab === 'assignments')
    ? hrms_list_staff_shift_assignments_paginated($pdo, $assFilters, $assPage, 20)
    : ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 20, 'total_pages' => 1];
$assignments = $assignmentsData['rows'];
$staffOptions = hrms_list_active_employees_options($pdo, false);

include 'includes/admin_nav.php';
hrms_render_settings_subnav($active_page, $pdo);
hrms_render_flash_banner('shifts', $inlineError);
?>

<div class="tabs" style="margin-bottom:16px;">
    <a class="tab <?php echo $tab === 'templates' ? 'active' : ''; ?>" href="hrms-shifts.php?tab=templates">
        <i class="fas fa-clock"></i> Shift Templates <span class="count"><?php echo count($shifts); ?></span>
    </a>
    <a class="tab <?php echo $tab === 'assignments' ? 'active' : ''; ?>" href="hrms-shifts.php?tab=assignments">
        <i class="fas fa-user-clock"></i> Staff Shift Assignments
    </a>
</div>

<?php if ($tab === 'templates'): ?>
<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-clock"></i></span>
        <h2>Shift Templates</h2>
        <div class="head-right">
            <form method="GET" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                <input type="hidden" name="tab" value="templates">
                <input type="text" name="q" value="<?php echo hrms_e($tplFilters['q']); ?>" placeholder="Code or name..." style="padding:6px 10px;border:1px solid var(--border);border-radius:8px;">
                <select name="shift_type" style="padding:6px 10px;border:1px solid var(--border);border-radius:8px;">
                    <option value="">All Types</option>
                    <option value="fixed" <?php echo $tplFilters['shift_type'] === 'fixed' ? 'selected' : ''; ?>>Fixed</option>
                    <option value="flexible" <?php echo $tplFilters['shift_type'] === 'flexible' ? 'selected' : ''; ?>>Flexible</option>
                    <option value="overnight" <?php echo $tplFilters['shift_type'] === 'overnight' ? 'selected' : ''; ?>>Overnight</option>
                </select>
                <button type="submit" class="btn btn-sm btn-outline">Filter</button>
            </form>
            <button type="button" class="btn btn-sm btn-primary" onclick="openShiftModal(null)"><i class="fas fa-plus"></i> New Shift</button>
        </div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Shift Code &amp; Name</th>
                    <th>Type</th>
                    <th>Schedule Window</th>
                    <th>Work &amp; Thresholds</th>
                    <th>Grace / Auto-Exit</th>
                    <th>References</th>
                    <th>Status</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($shifts)): ?>
                <tr><td colspan="8" style="text-align:center;padding:24px;color:var(--muted-foreground);">No shifts defined yet.</td></tr>
            <?php else: foreach ($shifts as $sh):
                $win = hrms_calculate_shift_window($sh, date('Y-m-d'));
                $canDelete = ((int)$sh['total_assigned_count'] === 0 && (int)$sh['historical_records_count'] === 0 && (int)$sh['overtime_requests_count'] === 0);
            ?>
                <tr>
                    <td>
                        <strong><?php echo hrms_e($sh['shift_name']); ?></strong><br>
                        <code><?php echo hrms_e($sh['shift_code']); ?></code>
                    </td>
                    <td>
                        <span class="badge <?php echo $sh['shift_type'] === 'overnight' ? 'violet' : ($sh['shift_type'] === 'flexible' ? 'teal' : 'blue'); ?>">
                            <?php echo hrms_e(ucfirst($sh['shift_type'])); ?>
                        </span>
                    </td>
                    <td style="font-size:.82rem;">
                        <strong><?php echo hrms_e(substr((string)$sh['start_time'], 0, 5)); ?> &rarr; <?php echo hrms_e(substr((string)$sh['end_time'], 0, 5)); ?></strong>
                        <?php if ((int)$sh['is_overnight'] === 1): ?><span class="badge amber">+1 day</span><?php endif; ?>
                        <div style="font-size:.72rem;color:var(--muted-foreground);">Gross <?php echo (int)$win['gross_minutes']; ?>m &middot; Net <?php echo (int)$win['net_minutes']; ?>m</div>
                    </td>
                    <td style="font-size:.78rem;">
                        Break: <?php echo (int)$sh['break_minutes']; ?>m &middot; Exp: <?php echo (int)$sh['expected_work_minutes']; ?>m<br>
                        Half: <?php echo (int)$sh['min_half_day_minutes']; ?>m &middot; Full: <?php echo (int)$sh['min_full_day_minutes']; ?>m
                    </td>
                    <td style="font-size:.78rem;">
                        Late: <?php echo (int)$sh['late_grace_minutes']; ?>m<br>
                        Early: <?php echo (int)$sh['early_checkout_grace_minutes']; ?>m &middot; Auto: <?php echo (int)$sh['auto_checkout_delay_minutes']; ?>m
                    </td>
                    <td style="font-size:.78rem;">
                        <?php echo (int)$sh['active_assigned_count']; ?> active / <?php echo (int)$sh['total_assigned_count']; ?> total<br>
                        <?php echo (int)$sh['historical_records_count']; ?> att &middot; <?php echo (int)$sh['overtime_requests_count']; ?> OT
                    </td>
                    <td><?php echo hrms_active_badge((string)$sh['status']); ?></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <button type="button" class="btn btn-sm btn-outline hrms-edit-shift-btn" data-payload="<?php echo hrms_json_attr($sh); ?>">Edit</button>
                        <form method="POST" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="toggle_shift">
                            <input type="hidden" name="id" value="<?php echo (int)$sh['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-outline" data-hrms-action="non-destructive"><?php echo $sh['status'] === 'active' ? 'Deactivate' : 'Activate'; ?></button>
                        </form>
                        <?php if ($canDelete): ?>
                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete unused shift <?php echo hrms_e($sh['shift_code']); ?>?');">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="delete_shift">
                            <input type="hidden" name="id" value="<?php echo (int)$sh['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-danger" data-destructive-delete="1">Delete</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php else: ?>
<div class="panel" style="margin-bottom:16px;">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-plus"></i></span>
        <h2>Assign Shift to Staff (Effective-Dated)</h2>
    </div>
    <div class="panel-body">
        <form method="POST" class="form-grid hrms-grid-3">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="assign_shift">
            <div class="field">
                <label>Staff Member <span class="req">*</span></label>
                <select name="employee_id" required>
                    <option value="">— Select Staff —</option>
                    <?php foreach ($staffOptions as $eo): ?>
                        <option value="<?php echo (int)$eo['id']; ?>"><?php echo hrms_e($eo['full_name'] . ' (' . $eo['employee_id'] . ')'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Active Shift <span class="req">*</span></label>
                <select name="shift_id" required>
                    <option value="">— Select Shift —</option>
                    <?php foreach ($activeShifts as $as): ?>
                        <option value="<?php echo (int)$as['id']; ?>"><?php echo hrms_e($as['shift_code'] . ' — ' . $as['shift_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Effective From <span class="req">*</span></label>
                <input type="date" name="effective_from" value="<?php echo date('Y-m-d'); ?>" required>
            </div>
            <div class="field">
                <label>Effective To (optional)</label>
                <input type="date" name="effective_to">
            </div>
            <div class="field">
                <label>Remarks</label>
                <input type="text" name="remarks" placeholder="Optional note">
            </div>
            <div class="field" style="display:flex;flex-direction:column;justify-content:center;gap:6px;">
                <label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" name="is_primary" value="1" checked> Primary Shift</label>
                <label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" name="auto_close_previous" value="1" checked> Auto-close prior open shift</label>
            </div>
            <div class="full"><button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Assign Shift</button></div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--green-soft);color:var(--green-ink);"><i class="fas fa-list"></i></span>
        <h2>Assignment History (<?php echo (int)$assignmentsData['total']; ?>)</h2>
        <div class="head-right">
            <form method="GET" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                <input type="hidden" name="tab" value="assignments">
                <input type="text" name="ass_q" value="<?php echo hrms_e($assFilters['q']); ?>" placeholder="Search staff or shift..." style="padding:6px 10px;border:1px solid var(--border);border-radius:8px;">
                <select name="employee_id" style="padding:6px 8px;border:1px solid var(--border);border-radius:8px;">
                    <option value="">All Staff</option>
                    <?php foreach ($staffOptions as $eo): ?>
                        <option value="<?php echo (int)$eo['id']; ?>" <?php echo (int)$eo['id'] === (int)$assFilters['employee_id'] ? 'selected' : ''; ?>><?php echo hrms_e($eo['full_name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="shift_id" style="padding:6px 8px;border:1px solid var(--border);border-radius:8px;">
                    <option value="">All Shifts</option>
                    <?php foreach ($shifts as $shOpt): ?>
                        <option value="<?php echo (int)$shOpt['id']; ?>" <?php echo (int)$shOpt['id'] === (int)$assFilters['shift_id'] ? 'selected' : ''; ?>><?php echo hrms_e($shOpt['shift_code']); ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="state" style="padding:6px 8px;border:1px solid var(--border);border-radius:8px;">
                    <option value="">All States</option>
                    <option value="active" <?php echo $assFilters['state'] === 'active' ? 'selected' : ''; ?>>Active Today</option>
                    <option value="upcoming" <?php echo $assFilters['state'] === 'upcoming' ? 'selected' : ''; ?>>Upcoming</option>
                    <option value="closed" <?php echo $assFilters['state'] === 'closed' ? 'selected' : ''; ?>>Closed</option>
                </select>
                <select name="is_primary" style="padding:6px 8px;border:1px solid var(--border);border-radius:8px;">
                    <option value="">All Priorities</option>
                    <option value="1" <?php echo $assFilters['is_primary'] === '1' ? 'selected' : ''; ?>>Primary</option>
                    <option value="0" <?php echo $assFilters['is_primary'] === '0' ? 'selected' : ''; ?>>Secondary</option>
                </select>
                <button type="submit" class="btn btn-sm btn-outline">Filter</button>
                <a href="hrms-shifts.php?tab=assignments" class="btn btn-sm btn-outline">Reset</a>
            </form>
        </div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead><tr><th>Staff</th><th>Shift</th><th>Window</th><th>Priority</th><th>Remarks</th><th style="text-align:right;">Close Assignment</th></tr></thead>
            <tbody>
            <?php if (empty($assignments)): ?>
                <tr><td colspan="6" style="text-align:center;padding:24px;color:var(--muted-foreground);">No staff shift assignments match the current filters.</td></tr>
            <?php else: foreach ($assignments as $asg): ?>
                <tr>
                    <td><strong><?php echo hrms_e($asg['full_name']); ?></strong> <br><code><?php echo hrms_e($asg['emp_code']); ?></code></td>
                    <td><code><?php echo hrms_e($asg['shift_code']); ?></code> &mdash; <?php echo hrms_e($asg['shift_name']); ?></td>
                    <td><?php echo hrms_e($asg['effective_from']); ?> &rarr; <?php echo hrms_e($asg['effective_to'] ?: 'Ongoing'); ?></td>
                    <td><?php echo (int)$asg['is_primary'] === 1 ? '<span class="badge green">Primary</span>' : '<span class="badge gray">Secondary</span>'; ?></td>
                    <td><?php echo hrms_e($asg['remarks'] ?: '—'); ?></td>
                    <td style="text-align:right;">
                        <?php if ($asg['effective_to'] === null): ?>
                        <form method="POST" style="display:inline-flex;gap:4px;align-items:center;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="close_shift">
                            <input type="hidden" name="assignment_id" value="<?php echo (int)$asg['id']; ?>">
                            <input type="date" name="effective_to" value="<?php echo date('Y-m-d'); ?>" required style="padding:4px 6px;border:1px solid var(--border);border-radius:6px;font-size:.78rem;">
                            <button type="submit" class="btn btn-sm btn-outline" data-hrms-action="non-destructive">Close</button>
                        </form>
                        <?php else: ?>
                            <span class="badge gray">Closed</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($assignmentsData['total_pages'] > 1): ?>
        <div class="pagination">
            <?php for ($pNum = 1; $pNum <= $assignmentsData['total_pages']; $pNum++):
                $pUrl = 'hrms-shifts.php?' . http_build_query(array_filter(array_merge($assFilters, ['tab' => 'assignments', 'page' => $pNum]), function ($v) { return $v !== '' && $v !== 0 && $v !== null; }));
            ?>
                <a href="<?php echo hrms_e($pUrl); ?>" data-allow-always="1" class="btn btn-sm <?php echo $pNum === $assignmentsData['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $pNum; ?></a>
            <?php endfor; ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="modal-backdrop" id="shift-modal">
    <div class="modal" style="max-width:680px;">
        <div class="modal-head">
            <h3 id="sh-modal-title">Shift Template</h3>
            <button type="button" class="modal-close" onclick="closeModal('shift-modal')">&times;</button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="save_shift">
            <input type="hidden" name="id" id="sh-id" value="0">
            <div class="modal-body" style="max-height:72vh;overflow-y:auto;">
                <div class="form-grid hrms-grid-2">
                    <div class="field"><label>Shift Code <span class="req">*</span></label><input type="text" name="shift_code" id="sh-code" required placeholder="e.g. DAY-STD"></div>
                    <div class="field"><label>Shift Name <span class="req">*</span></label><input type="text" name="shift_name" id="sh-name" required></div>
                    <div class="field">
                        <label>Shift Type</label>
                        <select name="shift_type" id="sh-type">
                            <option value="fixed">Fixed Daytime</option>
                            <option value="flexible">Flexible</option>
                            <option value="overnight">Overnight (Ends Next Day)</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Status</label>
                        <select name="status" id="sh-status"><option value="active">Active</option><option value="inactive">Inactive</option></select>
                    </div>
                    <div class="field"><label>Start Time <span class="req">*</span></label><input type="time" name="start_time" id="sh-start" required></div>
                    <div class="field"><label>End Time <span class="req">*</span></label><input type="time" name="end_time" id="sh-end" required></div>
                    <div class="field"><label>Break Minutes</label><input type="number" name="break_minutes" id="sh-break" min="0" max="480" value="45"></div>
                    <div class="field"><label>Expected Work Minutes</label><input type="number" name="expected_work_minutes" id="sh-exp" min="60" max="960" value="480"></div>
                    <div class="field"><label>Min Half-Day Minutes</label><input type="number" name="min_half_day_minutes" id="sh-half" min="30" max="960" value="240"></div>
                    <div class="field"><label>Min Full-Day Minutes</label><input type="number" name="min_full_day_minutes" id="sh-full" min="30" max="960" value="420"></div>
                    <div class="field"><label>Late Grace Minutes</label><input type="number" name="late_grace_minutes" id="sh-lgrace" min="0" max="240" value="15"></div>
                    <div class="field"><label>Early Checkout Grace (min)</label><input type="number" name="early_checkout_grace_minutes" id="sh-egrace" min="0" max="240" value="10"></div>
                    <div class="field full"><label>Auto-Checkout Delay Minutes</label><input type="number" name="auto_checkout_delay_minutes" id="sh-adelay" min="0" max="720" value="60"></div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('shift-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Shift</button>
            </div>
        </form>
    </div>
</div>

<?php ob_start(); ?>
<script>
function openShiftModal(sh) {
    document.getElementById('sh-id').value = sh ? sh.id : 0;
    document.getElementById('sh-modal-title').textContent = sh ? ('Edit Shift: ' + sh.shift_code) : 'Create New Shift';
    document.getElementById('sh-code').value = sh ? sh.shift_code : '';
    document.getElementById('sh-name').value = sh ? sh.shift_name : '';
    document.getElementById('sh-type').value = sh ? sh.shift_type : 'fixed';
    document.getElementById('sh-status').value = sh ? sh.status : 'active';
    document.getElementById('sh-start').value = sh ? String(sh.start_time).slice(0, 5) : '09:30';
    document.getElementById('sh-end').value = sh ? String(sh.end_time).slice(0, 5) : '18:15';
    document.getElementById('sh-break').value = sh ? sh.break_minutes : 45;
    document.getElementById('sh-exp').value = sh ? sh.expected_work_minutes : 480;
    document.getElementById('sh-half').value = sh ? sh.min_half_day_minutes : 240;
    document.getElementById('sh-full').value = sh ? sh.min_full_day_minutes : 420;
    document.getElementById('sh-lgrace').value = sh ? sh.late_grace_minutes : 15;
    document.getElementById('sh-egrace').value = sh ? sh.early_checkout_grace_minutes : 10;
    document.getElementById('sh-adelay').value = sh ? sh.auto_checkout_delay_minutes : 60;
    openModal('shift-modal');
}
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.hrms-edit-shift-btn');
    if (!btn) return;
    try { openShiftModal(JSON.parse(btn.getAttribute('data-payload') || '{}')); } catch (err) {}
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
