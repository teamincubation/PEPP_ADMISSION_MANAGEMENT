<?php
/**
 * PEPP ERP — HRMS Attendance Reports & Formula-Safe CSV Exports (Phase 3)
 * Implements 8 report views with permission-checked CSV export (no GPS coords exposed).
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_any_permission(['can_export_attendance', 'can_view_attendance'], 'Attendance Reports');

$page_title  = 'Attendance Reports';
$page_sub    = 'Daily, Monthly, Employee, Department, Late, Early Exit, Incomplete & Regularization reports';
$active_page = 'hrms-reports';

require_once 'includes/hrms/hrms_ui_helpers.php';
if (!hrms_phase3_schema_ready($pdo)) {
    hrms_render_phase3_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_attendance_service.php';
require_once 'includes/hrms/hrms_report_service.php';
require_once 'includes/hrms/hrms_staff_service.php';

$catalog = hrms_report_catalog();
$srcInput = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$rawScalar = static function ($val): string {
    return is_scalar($val) ? trim((string)$val) : '';
};
$reportType = $rawScalar($srcInput['report_type'] ?? 'daily');
if ($reportType === '' || !isset($catalog[$reportType])) {
    $reportType = 'daily';
}

$filters = [
    'attendance_date' => $rawScalar($srcInput['attendance_date'] ?? ''),
    'month'           => $rawScalar($srcInput['month'] ?? ''),
    'from_date'       => $rawScalar($srcInput['from_date'] ?? ''),
    'to_date'         => $rawScalar($srcInput['to_date'] ?? ''),
    'employee_id'     => $rawScalar($srcInput['employee_id'] ?? ''),
    'department'      => $rawScalar($srcInput['department'] ?? ''),
    'designation'     => $rawScalar($srcInput['designation'] ?? ''),
    'shift_id'        => $rawScalar($srcInput['shift_id'] ?? ''),
    'status'          => $rawScalar($srcInput['status'] ?? ''),
    'source'          => $rawScalar($srcInput['source'] ?? ''),
];
if ($filters['attendance_date'] === '' && $filters['month'] === '' && $filters['from_date'] === '' && $filters['to_date'] === '') {
    $filters['month'] = date('Y-m');
}

$canExport = can_hrms('can_export_attendance', $pdo);
$inlineError = '';

// Block unsafe GET CSV downloads cleanly (M-1: POST + CSRF required)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && strtolower($rawScalar($_GET['action'] ?? '')) === 'export_csv') {
    http_response_code(405);
    $inlineError = 'CSV export requires a CSRF-protected POST submission. Use the Export CSV button below.';
}

// CSV Export Handler (strictly POST + CSRF + permission checked + formula-safe)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        hrms_require_post_csrf();
        $action = strtolower($rawScalar($_POST['action'] ?? ''));
        if ($action === 'export_csv') {
            if (!$canExport) {
                hrms_render_forbidden_page('Export Attendance Reports', ['can_export_attendance']);
            }
            $csvContent = hrms_build_report_csv_string($pdo, $reportType, $filters);
            $fname = 'pepp_hrms_' . preg_replace('/[^a-z0-9_]/', '', $reportType) . '_' . date('Ymd_His') . '.csv';
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $fname . '"');
            echo $csvContent;
            exit();
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    }
}

$rawPage = $rawScalar($_GET['page'] ?? '1');
$page = ctype_digit($rawPage) ? max(1, (int)$rawPage) : 1;
try {
    $reportData = hrms_generate_report_data($pdo, $reportType, $filters, $page, 30, false);
} catch (InvalidArgumentException $e) {
    $inlineError = $e->getMessage();
    $reportData = [
        'report_type' => $reportType,
        'columns'     => ['Info'],
        'keys'        => [],
        'rows'        => [],
        'total'       => 0,
        'page'        => 1,
        'total_pages' => 1,
    ];
}

$empOpts = hrms_list_active_employees_options($pdo, false);
$shifts = hrms_list_shifts($pdo);
$depts = $pdo->query("SELECT DISTINCT department FROM employees WHERE department IS NOT NULL AND TRIM(department) != '' ORDER BY department ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];

include 'includes/admin_nav.php';
hrms_render_flash_banner('hrms_rep', $inlineError);
?>

<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;padding:10px 12px;background:var(--card);border:1px solid var(--border);border-radius:12px;">
    <?php foreach ($catalog as $rk => $rmeta):
        $qs = http_build_query(array_merge($filters, ['report_type' => $rk]));
        $cls = ($rk === $reportType) ? 'btn btn-sm btn-primary' : 'btn btn-sm btn-outline';
    ?>
        <a href="?<?php echo hrms_e($qs); ?>" data-allow-always="1" class="<?php echo $cls; ?>"><i class="<?php echo hrms_e($rmeta['icon']); ?>"></i> <?php echo hrms_e($rmeta['label']); ?></a>
    <?php endforeach; ?>
</div>

<form method="GET" class="filter-bar" style="margin-bottom:14px;">
    <input type="hidden" name="report_type" value="<?php echo hrms_e($reportType); ?>">
    <div class="field"><label>Month</label><input type="month" name="month" value="<?php echo hrms_e($filters['month']); ?>"></div>
    <div class="field"><label>From</label><input type="date" name="from_date" value="<?php echo hrms_e($filters['from_date']); ?>"></div>
    <div class="field"><label>To</label><input type="date" name="to_date" value="<?php echo hrms_e($filters['to_date']); ?>"></div>
    <div class="field"><label>Employee</label>
        <select name="employee_id">
            <option value="">All Staff</option>
            <?php foreach ($empOpts as $eo): ?>
                <option value="<?php echo (int)$eo['id']; ?>" <?php echo (string)$filters['employee_id']===(string)$eo['id']?'selected':''; ?>><?php echo hrms_e($eo['full_name']); ?></option>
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
    <div class="field"><label>Shift</label>
        <select name="shift_id">
            <option value="">All</option>
            <?php foreach ($shifts as $sh): ?>
                <option value="<?php echo (int)$sh['id']; ?>" <?php echo (string)$filters['shift_id']===(string)$sh['id']?'selected':''; ?>><?php echo hrms_e($sh['shift_name']); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">
        <button type="submit" data-allow-always="1" class="btn btn-sm btn-primary">Run Report</button>
        <a href="hrms-reports.php?report_type=<?php echo rawurlencode($reportType); ?>" data-allow-always="1" class="btn btn-sm btn-outline">Reset</a>
        <?php if ($canExport): ?>
            <button type="button" data-allow-always="1" onclick="document.getElementById('rep-export-post-form').submit()" class="btn btn-sm btn-primary"><i class="fas fa-download"></i> Export CSV</button>
        <?php endif; ?>
    </div>
</form>

<?php if ($canExport): ?>
<form id="rep-export-post-form" data-hrms-export-form="1" method="POST" action="hrms-reports.php" style="display:none;">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="export_csv">
    <input type="hidden" name="report_type" value="<?php echo hrms_e($reportType); ?>">
    <?php foreach ($filters as $fk => $fv): ?>
        <input type="hidden" name="<?php echo hrms_e($fk); ?>" value="<?php echo hrms_e($fv); ?>">
    <?php endforeach; ?>
</form>
<?php endif; ?>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="<?php echo hrms_e($catalog[$reportType]['icon']); ?>"></i></span>
        <h2><?php echo hrms_e($catalog[$reportType]['label']); ?> (<?php echo (int)$reportData['total']; ?> rows)</h2>
        <div class="head-right"><span class="badge gray">GPS Coordinates Excluded</span></div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <?php foreach ($reportData['columns'] as $colTitle): ?>
                        <th><?php echo hrms_e($colTitle); ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($reportData['rows'])): ?>
                <tr><td colspan="<?php echo count($reportData['columns']); ?>" style="text-align:center;padding:24px;color:var(--muted-foreground);">No report records found for these filters.</td></tr>
            <?php else: foreach ($reportData['rows'] as $row): ?>
                <tr>
                    <?php foreach ($reportData['keys'] as $k): ?>
                        <td><?php echo hrms_e($row[$k] ?? '—'); ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($reportData['total_pages'] > 1): ?>
        <div class="panel-body" style="display:flex;justify-content:center;gap:6px;flex-wrap:wrap;">
            <?php for ($i = 1; $i <= $reportData['total_pages']; $i++):
                $pQs = http_build_query(array_merge($filters, ['report_type' => $reportType, 'page' => $i]));
            ?>
                <a href="?<?php echo hrms_e($pQs); ?>" data-allow-always="1" class="btn btn-sm <?php echo $i === $reportData['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $i; ?></a>
            <?php endfor; ?>
        </div>
    <?php endif; ?>
</div>
<?php include 'includes/admin_footer.php';
