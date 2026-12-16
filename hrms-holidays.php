<?php
/**
 * PEPP ERP — HRMS Holiday Calendar & Validated CSV Import
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_permission('can_manage_attendance_settings');

$page_title  = 'Holiday Calendar';
$page_sub    = 'Manage public, festival, optional, and company holidays separately from L/CL/SL personal leave balances';
$active_page = 'hrms-holidays';

require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_holiday_service.php';

if (in_array(($_GET['action'] ?? ''), ['download_holiday_template', 'download_sample_csv'], true)) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="hrms_holidays_sample.csv"');
    echo "holiday_date,holiday_name,holiday_type,is_paid,departments,categories,description\n";
    echo "2026-01-26,Republic Day,public,1,,employee;intern,National holiday\n";
    echo "2026-08-15,Independence Day,public,1,,employee;intern,National holiday\n";
    echo "2026-10-20,Company Foundation Day,company,1,Academics;Operations,employee,Special celebration\n";
    exit();
}

if (!hrms_schema_ready($pdo)) {
    hrms_render_not_migrated_notice($page_title, $active_page);
}

$filters = [
    'year'         => hrms_scalar_str($_GET['year'] ?? date('Y'), date('Y')),
    'holiday_type' => hrms_scalar_str($_GET['holiday_type'] ?? ''),
    'is_paid'      => hrms_scalar_str($_GET['is_paid'] ?? ''),
    'status'       => hrms_scalar_str($_GET['status'] ?? ''),
    'q'            => hrms_scalar_str($_GET['q'] ?? ''),
];
$buildHolidayReturnUrl = function (?string $overrideYear = null) use ($filters): string {
    $params = [
        'year'         => $overrideYear !== null ? $overrideYear : hrms_scalar_str($_POST['return_year'] ?? $filters['year'], $filters['year']),
        'holiday_type' => hrms_scalar_str($_POST['return_holiday_type'] ?? $filters['holiday_type'], $filters['holiday_type']),
        'is_paid'      => hrms_scalar_str($_POST['return_is_paid'] ?? $filters['is_paid'], $filters['is_paid']),
        'status'       => hrms_scalar_str($_POST['return_status'] ?? $filters['status'], $filters['status']),
        'q'            => hrms_scalar_str($_POST['return_q'] ?? $filters['q'], $filters['q']),
    ];
    $qs = http_build_query(array_filter($params, function ($v) {
        return $v !== '' && $v !== null;
    }));
    return 'hrms-holidays.php' . ($qs !== '' ? ('?' . $qs) : '');
};

$inlineError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        hrms_require_post_csrf();
        $action = hrms_scalar_str($_POST['action'] ?? '');

        if ($action === 'save_holiday') {
            $saved = hrms_save_holiday($pdo, $_POST);
            hrms_set_flash('holidays', 'ok', 'Saved holiday "' . ($saved['holiday_name'] ?? '') . '" (' . ($saved['holiday_date'] ?? '') . ').');
            $savedYear = (string)substr((string)($saved['holiday_date'] ?? date('Y-m-d')), 0, 4);
            hrms_redirect($buildHolidayReturnUrl($savedYear));
        } elseif ($action === 'toggle_holiday') {
            $res = hrms_toggle_entity_status($pdo, 'hrms_holidays', hrms_strict_positive_int($_POST['id'] ?? 0, 'holiday ID'));
            hrms_set_flash('holidays', 'ok', 'Holiday "' . $res['label'] . '" changed to ' . $res['new_status'] . '.');
            hrms_redirect($buildHolidayReturnUrl());
        } elseif (in_array($action, ['preview_holiday_import', 'preview_csv'], true)) {
            $parsed = hrms_parse_holiday_csv_upload($pdo, $_FILES['csv_file'] ?? []);
            $_SESSION['hrms_holiday_csv_preview'] = $parsed;
            hrms_set_flash('holidays', 'info', 'CSV validated: ' . $parsed['valid_count'] . ' valid row(s), ' . $parsed['error_count'] . ' error(s). Review below before committing.');
            hrms_redirect($buildHolidayReturnUrl());
        } elseif (in_array($action, ['commit_holiday_import', 'commit_csv'], true)) {
            $previewData = $_SESSION['hrms_holiday_csv_preview'] ?? null;
            $validRows = is_array($previewData) ? (array)($previewData['valid_rows'] ?? []) : [];
            $count = hrms_commit_holiday_csv_rows($pdo, $validRows);
            unset($_SESSION['hrms_holiday_csv_preview']);
            hrms_set_flash('holidays', 'ok', "Imported {$count} valid holiday record(s) into the calendar.");
            hrms_redirect($buildHolidayReturnUrl());
        } elseif (in_array($action, ['clear_holiday_preview', 'clear_csv_preview'], true)) {
            unset($_SESSION['hrms_holiday_csv_preview']);
            hrms_redirect($buildHolidayReturnUrl());
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    }
}

$holidays = hrms_list_holidays($pdo, $filters);
$holidayTypes = hrms_holiday_types();
$csvPreview = $_SESSION['hrms_holiday_csv_preview'] ?? null;

$departments = [];
try {
    $empDepts = $pdo->query("SELECT DISTINCT department FROM employees WHERE department IS NOT NULL AND TRIM(department) != '' ORDER BY department ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $holDeptRows = $pdo->query("SELECT DISTINCT applicable_departments_json FROM hrms_holidays WHERE applicable_departments_json IS NOT NULL AND applicable_departments_json != ''")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $mergedDepts = [];
    foreach ($empDepts as $ed) {
        $t = trim((string)$ed);
        if ($t !== '') $mergedDepts[$t] = true;
    }
    foreach ($holDeptRows as $jsonStr) {
        $arr = json_decode((string)$jsonStr, true);
        if (is_array($arr)) {
            foreach ($arr as $hd) {
                $t = trim((string)$hd);
                if ($t !== '') $mergedDepts[$t] = true;
            }
        }
    }
    $departments = array_keys($mergedDepts);
    sort($departments, SORT_NATURAL | SORT_FLAG_CASE);
} catch (Throwable $e) {
    $departments = [];
}

$renderHolidayReturnInputs = static function (array $f): string {
    return '<input type="hidden" name="return_year" value="' . hrms_e($f['year']) . '">'
         . '<input type="hidden" name="return_holiday_type" value="' . hrms_e($f['holiday_type']) . '">'
         . '<input type="hidden" name="return_is_paid" value="' . hrms_e($f['is_paid']) . '">'
         . '<input type="hidden" name="return_status" value="' . hrms_e($f['status']) . '">'
         . '<input type="hidden" name="return_q" value="' . hrms_e($f['q']) . '">';
};

include 'includes/admin_nav.php';
hrms_render_settings_subnav($active_page, $pdo);
hrms_render_flash_banner('holidays', $inlineError);
?>

<div class="alert alert-info" style="margin-bottom:16px;">
    <i class="fas fa-umbrella-beach"></i>
    <span>Public and festival holidays configured here are strictly separate from personal Earned Leave (<code>L</code>), Casual Leave (<code>CL</code>), and Sick Leave (<code>SL</code>) balances.</span>
</div>

<!-- CSV Upload & Preview Panel -->
<div class="panel" style="margin-bottom:16px;">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-file-csv"></i></span>
        <h2>Bulk CSV Import (2-Step Preview &amp; Commit)</h2>
        <div class="head-right">
            <a href="hrms-holidays.php?action=download_holiday_template" class="btn btn-sm btn-outline" data-hrms-action="holiday-import" data-allow-always="1"><i class="fas fa-download"></i> Download Sample CSV</a>
        </div>
    </div>
    <div class="panel-body">
        <form method="POST" enctype="multipart/form-data" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <?php echo csrf_field(); ?>
            <?php echo $renderHolidayReturnInputs($filters); ?>
            <input type="hidden" name="action" value="preview_holiday_import">
            <input type="file" name="csv_file" accept=".csv,text/csv" required data-hrms-action="holiday-import">
            <button type="submit" class="btn btn-sm btn-primary" data-hrms-action="holiday-import"><i class="fas fa-magnifying-glass"></i> Validate &amp; Preview</button>
        </form>

        <?php if (is_array($csvPreview) && !empty($csvPreview['preview'])): ?>
            <div style="margin-top:16px;border-top:1px solid var(--border);padding-top:14px;">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
                    <div>
                        <strong>Preview:</strong> <?php echo (int)$csvPreview['total_rows']; ?> rows &middot;
                        <span class="badge green"><?php echo (int)$csvPreview['valid_count']; ?> Valid</span>
                        <span class="badge <?php echo (int)$csvPreview['error_count'] > 0 ? 'red' : 'gray'; ?>"><?php echo (int)$csvPreview['error_count']; ?> Errors</span>
                    </div>
                    <div style="display:flex;gap:8px;">
                        <form method="POST" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <?php echo $renderHolidayReturnInputs($filters); ?>
                            <input type="hidden" name="action" value="clear_holiday_preview">
                            <button type="submit" class="btn btn-sm btn-outline" data-hrms-action="holiday-import">Discard Preview</button>
                        </form>
                        <?php if ((int)$csvPreview['valid_count'] > 0): ?>
                        <form method="POST" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <?php echo $renderHolidayReturnInputs($filters); ?>
                            <input type="hidden" name="action" value="commit_holiday_import">
                            <button type="submit" class="btn btn-sm btn-success" data-hrms-action="holiday-import"><i class="fas fa-check"></i> Import <?php echo (int)$csvPreview['valid_count']; ?> Valid Holiday(s)</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="table-wrap" style="max-height:260px;overflow-y:auto;">
                    <table class="data-table">
                        <thead><tr><th>Line</th><th>Date</th><th>Holiday Name</th><th>Type</th><th>Paid</th><th>Validation Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($csvPreview['preview'] as $pr): ?>
                            <tr>
                                <td>#<?php echo (int)$pr['line']; ?></td>
                                <td><?php echo hrms_e($pr['holiday_date']); ?></td>
                                <td><?php echo hrms_e($pr['holiday_name']); ?></td>
                                <td><?php echo hrms_e($pr['holiday_type']); ?></td>
                                <td><?php echo !empty($pr['is_paid']) ? 'Paid' : 'Unpaid'; ?></td>
                                <td>
                                    <?php if (!empty($pr['valid'])): ?>
                                        <span class="badge green">Ready</span>
                                    <?php else: ?>
                                        <span class="badge red"><?php echo hrms_e(implode(' ', (array)$pr['errors'])); ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Filters & Holiday Table -->
<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-calendar-days"></i></span>
        <h2>Holidays (<?php echo count($holidays); ?>)</h2>
        <div class="head-right">
            <form method="GET" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                <input type="number" name="year" value="<?php echo hrms_e($filters['year']); ?>" min="2020" max="2040" style="width:82px;padding:6px 8px;border:1px solid var(--border);border-radius:8px;">
                <select name="holiday_type" style="padding:6px 8px;border:1px solid var(--border);border-radius:8px;">
                    <option value="">All Types</option>
                    <?php foreach ($holidayTypes as $tk => $tl): ?>
                        <option value="<?php echo hrms_e($tk); ?>" <?php echo $filters['holiday_type'] === $tk ? 'selected' : ''; ?>><?php echo hrms_e($tl); ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="is_paid" style="padding:6px 8px;border:1px solid var(--border);border-radius:8px;">
                    <option value="">Paid &amp; Unpaid</option>
                    <option value="1" <?php echo $filters['is_paid'] === '1' ? 'selected' : ''; ?>>Paid Only</option>
                    <option value="0" <?php echo $filters['is_paid'] === '0' ? 'selected' : ''; ?>>Unpaid Only</option>
                </select>
                <input type="text" name="q" value="<?php echo hrms_e($filters['q']); ?>" placeholder="Search holiday..." style="padding:6px 8px;border:1px solid var(--border);border-radius:8px;">
                <button type="submit" class="btn btn-sm btn-outline">Filter</button>
            </form>
            <button type="button" class="btn btn-sm btn-primary" onclick="openHolidayModal(null)"><i class="fas fa-plus"></i> Add Holiday</button>
        </div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead><tr><th>Date</th><th>Holiday Name</th><th>Type</th><th>Paid Status</th><th>Applicability</th><th>Status</th><th style="text-align:right;">Actions</th></tr></thead>
            <tbody>
            <?php if (empty($holidays)): ?>
                <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--muted-foreground);">No holidays found for the selected criteria.</td></tr>
            <?php else: foreach ($holidays as $h): ?>
                <tr>
                    <td><strong><?php echo hrms_e($h['holiday_date']); ?></strong></td>
                    <td><strong><?php echo hrms_e($h['holiday_name']); ?></strong><div style="font-size:.76rem;color:var(--muted-foreground);"><?php echo hrms_e($h['description'] ?? ''); ?></div></td>
                    <td><span class="badge blue"><?php echo hrms_e($holidayTypes[$h['holiday_type']] ?? $h['holiday_type']); ?></span></td>
                    <td><?php echo (int)$h['is_paid'] === 1 ? '<span class="badge green">Paid</span>' : '<span class="badge amber">Unpaid</span>'; ?></td>
                    <td style="font-size:.78rem;">
                        <div><strong>Depts:</strong> <?php echo !empty($h['applicable_departments']) ? hrms_e(implode(', ', $h['applicable_departments'])) : 'All'; ?></div>
                        <div><strong>Categories:</strong> <?php echo !empty($h['applicable_categories']) ? hrms_e(implode(', ', $h['applicable_categories'])) : 'All'; ?></div>
                    </td>
                    <td><?php echo hrms_active_badge((string)$h['status']); ?></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <button type="button" class="btn btn-sm btn-outline hrms-edit-holiday-btn" data-payload="<?php echo hrms_json_attr($h); ?>">Edit</button>
                        <form method="POST" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <?php echo $renderHolidayReturnInputs($filters); ?>
                            <input type="hidden" name="action" value="toggle_holiday">
                            <input type="hidden" name="id" value="<?php echo (int)$h['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-outline" data-hrms-action="non-destructive"><?php echo $h['status'] === 'active' ? 'Deactivate' : 'Activate'; ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="modal-backdrop" id="holiday-modal">
    <div class="modal" style="max-width:640px;">
        <div class="modal-head">
            <h3 id="hol-modal-title">Add Holiday</h3>
            <button type="button" class="modal-close" onclick="closeModal('holiday-modal')">&times;</button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <?php echo $renderHolidayReturnInputs($filters); ?>
            <input type="hidden" name="action" value="save_holiday">
            <input type="hidden" name="id" id="hol-id" value="0">
            <div class="modal-body" style="max-height:72vh;overflow-y:auto;">
                <div class="form-grid hrms-grid-2">
                    <div class="field"><label>Date <span class="req">*</span></label><input type="date" name="holiday_date" id="hol-date" required></div>
                    <div class="field"><label>Holiday Name <span class="req">*</span></label><input type="text" name="holiday_name" id="hol-name" required></div>
                    <div class="field">
                        <label>Type</label>
                        <select name="holiday_type" id="hol-type">
                            <?php foreach ($holidayTypes as $tk => $tl): ?>
                                <option value="<?php echo hrms_e($tk); ?>"><?php echo hrms_e($tl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field"><label>Status</label><select name="status" id="hol-status"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
                    <div class="field full"><label><input type="checkbox" name="is_paid" id="hol-paid" value="1" checked> Paid Holiday</label></div>
                    <div class="field full">
                        <label>Applicable Staff Categories (leave unchecked for All)</label>
                        <div style="display:flex;gap:14px;flex-wrap:wrap;">
                            <?php foreach (['employee' => 'Employees', 'intern' => 'Interns', 'faculty_salaried' => 'Salaried Faculty'] as $ck => $cl): ?>
                                <label style="font-weight:400;"><input type="checkbox" class="hol-cat-cb" name="applicable_categories[]" value="<?php echo hrms_e($ck); ?>"> <?php echo hrms_e($cl); ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="field full" id="hol-dept-container">
                        <label>Applicable Departments (leave unchecked for All)</label>
                        <div id="hol-dept-list" style="display:flex;gap:12px;flex-wrap:wrap;">
                            <?php foreach ($departments as $d): ?>
                                <label style="font-weight:400;"><input type="checkbox" class="hol-dept-cb" name="applicable_departments[]" value="<?php echo hrms_e($d); ?>"> <?php echo hrms_e($d); ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="field full"><label>Description</label><textarea name="description" id="hol-desc"></textarea></div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('holiday-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Holiday</button>
            </div>
        </form>
    </div>
</div>

<?php ob_start(); ?>
<script>
function openHolidayModal(h) {
    document.getElementById('hol-id').value = h ? h.id : 0;
    document.getElementById('hol-modal-title').textContent = h ? ('Edit Holiday: ' + h.holiday_name) : 'Add Holiday';
    document.getElementById('hol-date').value = h ? h.holiday_date : '';
    document.getElementById('hol-name').value = h ? h.holiday_name : '';
    document.getElementById('hol-type').value = h ? h.holiday_type : 'public';
    document.getElementById('hol-status').value = h ? h.status : 'active';
    document.getElementById('hol-paid').checked = h ? (parseInt(h.is_paid, 10) === 1) : true;
    document.getElementById('hol-desc').value = h ? (h.description || '') : '';
    const cats = h && Array.isArray(h.applicable_categories) ? h.applicable_categories : [];
    const depts = h && Array.isArray(h.applicable_departments) ? h.applicable_departments : [];
    document.querySelectorAll('.hol-cat-cb').forEach(cb => cb.checked = cats.includes(cb.value));
    const deptList = document.getElementById('hol-dept-list');
    if (deptList) {
        deptList.querySelectorAll('.hol-dept-dynamic').forEach(el => el.remove());
        const existingVals = new Set();
        deptList.querySelectorAll('.hol-dept-cb').forEach(cb => {
            existingVals.add(cb.value);
            cb.checked = depts.includes(cb.value);
        });
        depts.forEach(dep => {
            if (!existingVals.has(dep)) {
                const lbl = document.createElement('label');
                lbl.className = 'hol-dept-dynamic';
                lbl.style.fontWeight = '400';
                const cb = document.createElement('input');
                cb.type = 'checkbox';
                cb.className = 'hol-dept-cb';
                cb.name = 'applicable_departments[]';
                cb.value = dep;
                cb.checked = true;
                lbl.appendChild(cb);
                lbl.appendChild(document.createTextNode(' ' + dep));
                deptList.appendChild(lbl);
            }
        });
    }
    openModal('holiday-modal');
}
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.hrms-edit-holiday-btn');
    if (!btn) return;
    try { openHolidayModal(JSON.parse(btn.getAttribute('data-payload') || '{}')); } catch (err) {}
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
