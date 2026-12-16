<?php
/**
 * PEPP ERP — HRMS Attendance Register, Details Modal & Controlled Manual Correction (Phase 3)
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_any_permission(['can_view_attendance', 'can_manage_attendance'], 'Attendance Register');

$page_title  = 'Attendance Register';
$page_sub    = 'Server-filtered daily/range attendance logs, immutable event inspection & audited corrections';
$active_page = 'hrms-register';

require_once 'includes/hrms/hrms_ui_helpers.php';
if (!hrms_phase3_schema_ready($pdo)) {
    hrms_render_phase3_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_attendance_service.php';
require_once 'includes/hrms/hrms_staff_service.php';

$canManage = can_hrms('can_manage_attendance', $pdo);
$canViewGps = hrms_can_view_detailed_location($pdo);
$canExport = can_hrms('can_export_attendance', $pdo);
$inlineError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        hrms_require_post_csrf();
        $act = hrms_scalar_str($_POST['action'] ?? '');
        if ($act === 'correct_attendance') {
            $rawRecId = $_POST['attendance_record_id'] ?? '';
            if (!is_scalar($rawRecId) || is_bool($rawRecId) || ($rawRecId !== '' && !preg_match('/^\d+\z/', (string)$rawRecId))) {
                throw new InvalidArgumentException('Invalid attendance record ID.', 422);
            }
            $recId = ($rawRecId === '') ? 0 : (int)$rawRecId;
            hrms_admin_correct_attendance($pdo, $recId, $_POST);
            hrms_set_flash('att_reg', 'ok', 'Attendance record saved and audited successfully.');
            hrms_redirect('hrms-attendance-register.php?' . http_build_query($_GET));
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    }
}

$filters = [
    'attendance_date' => hrms_scalar_str($_GET['attendance_date'] ?? ''),
    'from_date'       => hrms_scalar_str($_GET['from_date'] ?? ''),
    'to_date'         => hrms_scalar_str($_GET['to_date'] ?? ''),
    'employee_id'     => hrms_scalar_str($_GET['employee_id'] ?? ''),
    'department'      => hrms_scalar_str($_GET['department'] ?? ''),
    'designation'     => hrms_scalar_str($_GET['designation'] ?? ''),
    'shift_id'        => hrms_scalar_str($_GET['shift_id'] ?? ''),
    'status'          => hrms_scalar_str($_GET['status'] ?? ''),
    'source'          => hrms_scalar_str($_GET['source'] ?? ''),
    'q'               => hrms_scalar_str($_GET['q'] ?? ''),
];
if ($filters['attendance_date'] === '' && $filters['from_date'] === '' && $filters['to_date'] === '') {
    $filters['from_date'] = date('Y-m-01');
    $filters['to_date'] = date('Y-m-d');
}

$rawPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
try {
    $data = hrms_list_admin_attendance_register($pdo, $filters, $page, 25);
} catch (InvalidArgumentException $e) {
    $inlineError = $e->getMessage();
    $data = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'total_pages' => 1];
}

$empOpts = hrms_list_active_employees_options($pdo, false);
$shifts = hrms_list_shifts($pdo);
$depts = $pdo->query("SELECT DISTINCT department FROM employees WHERE department IS NOT NULL AND TRIM(department) != '' ORDER BY department ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];
$desigs = $pdo->query("SELECT DISTINCT designation FROM employees WHERE designation IS NOT NULL AND TRIM(designation) != '' ORDER BY designation ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];

include 'includes/admin_nav.php';
hrms_render_flash_banner('att_reg', $inlineError);
?>

<form method="GET" class="filter-bar" style="margin-bottom:14px;">
    <div class="field"><label>Exact Date</label><input type="date" name="attendance_date" value="<?php echo hrms_e($filters['attendance_date']); ?>"></div>
    <div class="field"><label>From</label><input type="date" name="from_date" value="<?php echo hrms_e($filters['from_date']); ?>"></div>
    <div class="field"><label>To</label><input type="date" name="to_date" value="<?php echo hrms_e($filters['to_date']); ?>"></div>
    <div class="field"><label>Search Staff</label><input type="text" name="q" value="<?php echo hrms_e($filters['q']); ?>" placeholder="Name, ID, Dept"></div>
    <div class="field"><label>Employee</label>
        <select name="employee_id">
            <option value="">All Staff</option>
            <?php foreach ($empOpts as $eo): ?>
                <option value="<?php echo (int)$eo['id']; ?>" <?php echo (string)$filters['employee_id']===(string)$eo['id']?'selected':''; ?>><?php echo hrms_e($eo['full_name'] . ' (' . $eo['employee_id'] . ')'); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label>Department</label>
        <select name="department">
            <option value="">All</option>
            <?php foreach ($depts as $d): ?>
                <option value="<?php echo hrms_e($d); ?>" <?php echo $filters['department']===$d?'selected':''; ?>><?php echo hrms_e($d); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label>Designation</label>
        <select name="designation">
            <option value="">All</option>
            <?php foreach ($desigs as $dg): ?>
                <option value="<?php echo hrms_e($dg); ?>" <?php echo $filters['designation']===$dg?'selected':''; ?>><?php echo hrms_e($dg); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label>Shift</label>
        <select name="shift_id">
            <option value="">All</option>
            <?php foreach ($shifts as $sh): ?>
                <option value="<?php echo (int)$sh['id']; ?>" <?php echo (string)$filters['shift_id']===(string)$sh['id']?'selected':''; ?>><?php echo hrms_e($sh['shift_name']); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label>Status</label>
        <select name="status">
            <option value="">All</option>
            <?php foreach (['present'=>'Present','late'=>'Late','half_day'=>'Half Day','incomplete'=>'Incomplete','absent'=>'Absent','regularized'=>'Regularized','weekly_off'=>'Weekly Off','holiday'=>'Holiday'] as $sk=>$sl): ?>
                <option value="<?php echo hrms_e($sk); ?>" <?php echo $filters['status']===$sk?'selected':''; ?>><?php echo hrms_e($sl); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label>Source</label>
        <select name="source">
            <option value="">All</option>
            <?php foreach (['web_gps'=>'Web / GPS','regularization'=>'Regularization','admin_override'=>'Admin Override'] as $srcK=>$srcL): ?>
                <option value="<?php echo hrms_e($srcK); ?>" <?php echo $filters['source']===$srcK?'selected':''; ?>><?php echo hrms_e($srcL); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">
        <button type="submit" data-allow-always="1" class="btn btn-sm btn-primary">Filter</button>
        <a href="hrms-attendance-register.php" data-allow-always="1" class="btn btn-sm btn-outline">Reset</a>
        <?php if ($canManage): ?>
            <button type="button" class="btn btn-sm btn-primary" onclick="openCorrectionModal(null)"><i class="fas fa-plus"></i> Add / Correct</button>
        <?php endif; ?>
        <?php if ($canExport): ?>
            <button type="button" data-allow-always="1" onclick="document.getElementById('reg-csv-export-form').submit()" class="btn btn-sm btn-outline"><i class="fas fa-file-csv"></i> Export CSV</button>
        <?php endif; ?>
    </div>
</form>

<?php if ($canExport): ?>
<form id="reg-csv-export-form" data-hrms-export-form="1" method="POST" action="hrms-reports.php" style="display:none;">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="export_csv">
    <input type="hidden" name="report_type" value="daily">
    <?php foreach ($filters as $fk => $fv): ?>
        <input type="hidden" name="<?php echo hrms_e($fk); ?>" value="<?php echo hrms_e($fv); ?>">
    <?php endforeach; ?>
</form>
<?php endif; ?>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-table-list"></i></span>
        <h2>Attendance Register (<?php echo (int)$data['total']; ?>)</h2>
        <div class="head-right" style="font-size:.76rem;color:var(--muted-foreground);">
            <?php echo $canViewGps ? '<span class="badge teal">Detailed GPS Authorized</span>' : '<span class="badge gray">GPS Coordinates Redacted</span>'; ?>
        </div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Emp ID</th>
                    <th>Employee</th>
                    <th>Department</th>
                    <th>Shift</th>
                    <th>Check-In</th>
                    <th>Check-Out</th>
                    <th>Worked</th>
                    <th>Late / Early</th>
                    <th>Location Validation</th>
                    <th>Status</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($data['rows'])): ?>
                <tr><td colspan="12" style="text-align:center;padding:24px;color:var(--muted-foreground);">No matching attendance records found.</td></tr>
            <?php else: foreach ($data['rows'] as $r): ?>
                <tr>
                    <td><strong><?php echo hrms_e($r['attendance_date']); ?></strong></td>
                    <td><?php echo hrms_e($r['emp_code']); ?></td>
                    <td><?php echo hrms_e($r['full_name']); ?></td>
                    <td style="font-size:.78rem;"><?php echo hrms_e($r['department'] ?: '—'); ?></td>
                    <td style="font-size:.78rem;"><?php echo hrms_e($r['shift_code'] ?: '—'); ?></td>
                    <td><?php echo !empty($r['check_in_at']) ? hrms_e(substr($r['check_in_at'], 11, 5)) : '—'; ?></td>
                    <td>
                        <?php echo !empty($r['check_out_at']) ? hrms_e(substr($r['check_out_at'], 11, 5)) : '—'; ?>
                        <?php if ((int)$r['is_auto_checked_out'] === 1): ?><span class="badge gray">Auto</span><?php endif; ?>
                    </td>
                    <td><?php echo hrms_e(hrms_format_minutes_hhmm((int)$r['worked_minutes'])); ?></td>
                    <td style="font-size:.78rem;">
                        <?php echo (int)$r['late_minutes'] > 0 ? '<span class="badge red">+' . (int)$r['late_minutes'] . 'm</span> ' : ''; ?>
                        <?php echo (int)$r['early_exit_minutes'] > 0 ? '<span class="badge amber">-' . (int)$r['early_exit_minutes'] . 'm</span>' : ''; ?>
                        <?php if ((int)$r['late_minutes'] === 0 && (int)$r['early_exit_minutes'] === 0) echo '—'; ?>
                    </td>
                    <td style="font-size:.76rem;">
                        In: <?php echo hrms_e(ucwords(str_replace('_', ' ', (string)$r['geofence_in_status']))); ?><br>
                        Out: <?php echo hrms_e(ucwords(str_replace('_', ' ', (string)$r['geofence_out_status']))); ?>
                    </td>
                    <td><?php echo hrms_attendance_status_badge((string)$r['attendance_status'], (int)$r['is_late'], (int)($r['is_regularized'] ?? 0)); ?></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <button type="button" data-allow-always="1" class="btn btn-sm btn-outline" onclick="openDetailsModal(<?php echo (int)$r['id']; ?>)">Details</button>
                        <?php if ($canManage && (int)($r['payroll_locked'] ?? 0) === 0): ?>
                            <button type="button" class="btn btn-sm btn-outline hrms-correct-btn" data-payload="<?php echo hrms_json_attr([
                                'id' => (int)$r['id'],
                                'employee_id' => (int)$r['employee_id'],
                                'full_name' => $r['full_name'],
                                'attendance_date' => $r['attendance_date'],
                                'check_in_at' => $r['check_in_at'],
                                'check_out_at' => $r['check_out_at'],
                                'break_minutes' => (int)$r['break_minutes'],
                                'attendance_status' => $r['attendance_status'],
                            ]); ?>">Correct</button>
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

<!-- Details Modal -->
<div class="modal-backdrop" id="att-detail-modal">
    <div class="modal" style="max-width:780px;">
        <div class="modal-head">
            <h3 id="det-title">Attendance Details</h3>
            <button type="button" class="modal-close" onclick="closeModal('att-detail-modal')">&times;</button>
        </div>
        <div class="modal-body" id="det-body" style="max-height:74vh;overflow-y:auto;">Loading...</div>
    </div>
</div>

<?php if ($canManage): ?>
<!-- Admin Correction Modal -->
<div class="modal-backdrop" id="att-correct-modal">
    <div class="modal" style="max-width:640px;">
        <div class="modal-head">
            <h3 id="cor-title">Administrative Attendance Correction</h3>
            <button type="button" class="modal-close" onclick="closeModal('att-correct-modal')">&times;</button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="correct_attendance">
            <input type="hidden" name="attendance_record_id" id="cor-rec-id" value="0">
            <div class="modal-body">
                <div class="form-grid hrms-grid-2">
                    <div class="field"><label>Employee <span class="req">*</span></label>
                        <select name="employee_id" id="cor-emp-id" required>
                            <option value="">Select staff...</option>
                            <?php foreach ($empOpts as $eo): ?>
                                <option value="<?php echo (int)$eo['id']; ?>"><?php echo hrms_e($eo['full_name'] . ' (' . $eo['employee_id'] . ')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field"><label>Attendance Date <span class="req">*</span></label><input type="date" name="attendance_date" id="cor-date" value="<?php echo date('Y-m-d'); ?>" required></div>
                    <div class="field"><label>Check-In (YYYY-MM-DD HH:MM)</label><input type="text" name="check_in_at" id="cor-in" placeholder="2026-12-06 09:00"></div>
                    <div class="field"><label>Check-Out (YYYY-MM-DD HH:MM)</label><input type="text" name="check_out_at" id="cor-out" placeholder="2026-12-06 18:00"></div>
                    <div class="field"><label>Break Minutes</label><input type="number" min="0" name="break_minutes" id="cor-brk" value="0"></div>
                    <div class="field"><label>Status Override (blank = Auto Calc)</label>
                        <select name="attendance_status" id="cor-status">
                            <option value="">Auto-calculate from policy</option>
                            <?php foreach (['present'=>'Present','half_day'=>'Half Day','incomplete'=>'Incomplete','absent'=>'Absent','weekly_off'=>'Weekly Off','holiday'=>'Holiday'] as $sk=>$sl): ?>
                                <option value="<?php echo hrms_e($sk); ?>"><?php echo hrms_e($sl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field hrms-span-2"><label>Audit Reason <span class="req">*</span></label><input type="text" name="reason" id="cor-reason" minlength="5" required placeholder="Mandatory administrative audit reason"></div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('att-correct-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Audited Correction</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php ob_start(); ?>
<script>
function esc(v) {
    const d = document.createElement('div');
    d.textContent = v == null ? '' : String(v);
    return d.innerHTML;
}
async function openDetailsModal(id) {
    document.getElementById('det-title').textContent = 'Attendance Record #' + id;
    document.getElementById('det-body').innerHTML = 'Loading attendance events...';
    openModal('att-detail-modal');
    try {
        const resp = await fetch('api/v1/hrms/admin-attendance.php?action=details&id=' + encodeURIComponent(id), {
            headers: { 'Accept': 'application/json' }
        });
        const json = await resp.json();
        if (!resp.ok || !json.success) {
            document.getElementById('det-body').innerHTML = '<div class="alert alert-error">' + esc(json.message || 'Failed to load details') + '</div>';
            return;
        }
        const d = json.data;
        const r = d.record;
        let html = '<div style="margin-bottom:12px;font-size:.86rem;">'
            + '<strong>' + esc(r.full_name) + ' (' + esc(r.emp_code) + ')</strong> &middot; Date: <strong>' + esc(r.attendance_date) + '</strong><br>'
            + 'Shift: ' + esc(r.shift_name || '—') + ' | Status: <strong>' + esc(r.attendance_status) + '</strong> | Worked: ' + esc(r.worked_minutes) + 'm | Break: ' + esc(r.break_minutes) + 'm<br>'
            + 'Check-In: ' + esc(r.check_in_at || '—') + ' (' + esc(r.geofence_in_status) + ') | Check-Out: ' + esc(r.check_out_at || '—') + ' (' + esc(r.geofence_out_status) + ')'
            + (d.location_redacted ? '<br><span class="badge gray" style="margin-top:4px;">GPS coordinates hidden (requires Manage Attendance or Manage Geofence permission)</span>' : '<br><span class="badge teal" style="margin-top:4px;">In Coords: ' + esc(r.check_in_latitude ?? '—') + ', ' + esc(r.check_in_longitude ?? '—') + ' | Out Coords: ' + esc(r.check_out_latitude ?? '—') + ', ' + esc(r.check_out_longitude ?? '—') + '</span>')
            + '</div>';

        html += '<h4 style="margin:10px 0 6px;">Immutable Event History (' + d.events.length + ')</h4>';
        if (!d.events.length) {
            html += '<p style="font-size:.82rem;color:var(--muted-foreground);">No events recorded.</p>';
        } else {
            html += '<div class="table-wrap"><table class="data-table"><thead><tr><th>Event</th><th>Local Time</th><th>UTC</th><th>Actor</th><th>Source</th></tr></thead><tbody>';
            d.events.forEach(ev => {
                html += '<tr><td><span class="badge blue">' + esc(ev.event_type) + '</span></td><td>' + esc(ev.event_at_local) + '</td><td>' + esc(ev.event_at_utc) + '</td><td>' + esc(ev.actor_username || 'System') + '</td><td>' + esc(ev.source) + '</td></tr>';
            });
            html += '</tbody></table></div>';
        }
        document.getElementById('det-body').innerHTML = html;
    } catch (e) {
        document.getElementById('det-body').innerHTML = '<div class="alert alert-error">Error loading record details.</div>';
    }
}
function openCorrectionModal(data) {
    const recEl = document.getElementById('cor-rec-id');
    if (!recEl) return;
    recEl.value = data ? data.id : 0;
    document.getElementById('cor-title').textContent = data ? ('Correct Attendance #' + data.id + ' (' + data.full_name + ')') : 'Add / Correct Attendance Record';
    document.getElementById('cor-emp-id').value = data ? data.employee_id : '';
    document.getElementById('cor-date').value = data ? data.attendance_date : '<?php echo date('Y-m-d'); ?>';
    document.getElementById('cor-in').value = (data && data.check_in_at) ? data.check_in_at : '';
    document.getElementById('cor-out').value = (data && data.check_out_at) ? data.check_out_at : '';
    document.getElementById('cor-brk').value = data ? (data.break_minutes || 0) : 0;
    document.getElementById('cor-status').value = '';
    document.getElementById('cor-reason').value = '';
    openModal('att-correct-modal');
}
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.hrms-correct-btn');
    if (!btn) return;
    try { openCorrectionModal(JSON.parse(btn.getAttribute('data-payload') || '{}')); } catch (err) {}
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
