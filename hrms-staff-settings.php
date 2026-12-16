<?php
/**
 * PEPP ERP — HRMS Staff Eligibility & Attendance Configuration
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_permission('can_manage_attendance_settings');

$page_title  = 'HRMS Staff Eligibility';
$page_sub    = 'Configure attendance eligibility, tracking modes, policies, shifts, geofences, and admin link diagnostics';
$active_page = 'hrms-staff-settings';

if (!hrms_schema_ready($pdo)) {
    hrms_render_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_staff_service.php';
require_once 'includes/hrms/hrms_shift_service.php';
require_once 'includes/hrms/hrms_geofence_service.php';
require_once 'includes/hrms/hrms_policy_service.php';
require_once 'includes/hrms/hrms_leave_policy_service.php';

$tab = hrms_scalar_str($_GET['tab'] ?? 'staff', 'staff') === 'diagnostics' ? 'diagnostics' : 'staff';
$filters = [
    'q'           => hrms_scalar_str($_GET['q'] ?? ''),
    'category'    => hrms_scalar_str($_GET['category'] ?? ''),
    'department'  => hrms_scalar_str($_GET['department'] ?? ''),
    'emp_status'  => hrms_scalar_str($_GET['emp_status'] ?? ''),
    'eligibility' => hrms_scalar_str($_GET['eligibility'] ?? ''),
];
$rawPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;

$inlineError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        hrms_require_post_csrf();
        $action = hrms_scalar_str($_POST['action'] ?? '');
        if ($action === 'save_staff_config') {
            $empId = hrms_strict_positive_int($_POST['employee_id'] ?? 0, 'employee ID');
            $res = hrms_save_full_staff_configuration($pdo, $empId, $_POST);
            hrms_set_flash('staff_settings', 'ok', 'Saved HRMS attendance configuration for ' . ($res['employee']['full_name'] ?? ('#' . $empId)) . '.');
            $qs = http_build_query(array_filter(array_merge($filters, ['tab' => 'staff', 'page' => $page]), function ($v) {
                return $v !== '' && $v !== null;
            }));
            hrms_redirect('hrms-staff-settings.php' . ($qs ? '?' . $qs : ''));
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    }
}

$kpis = hrms_get_staff_summary_kpis($pdo);
$staffData = hrms_list_staff_with_profiles($pdo, $filters, $page, 20);
$diagnostics = ($tab === 'diagnostics') ? hrms_get_admin_linking_diagnostics($pdo) : null;

$departments = [];
try {
    $departments = $pdo->query("SELECT DISTINCT department FROM employees WHERE department IS NOT NULL AND TRIM(department) != '' ORDER BY department ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];
} catch (Throwable $e) {
    $departments = [];
}

$activePolicies = hrms_list_policies($pdo);
$activeLeavePolicies = hrms_list_leave_policies($pdo);
$activeWeeklyOffs = hrms_list_weekly_off_patterns($pdo);
$activeShifts = hrms_list_shifts($pdo, ['status' => 'active']);
$activeGeofences = hrms_list_geofences($pdo, ['status' => 'active']);
$allEmpOptions = hrms_list_active_employees_options($pdo, false);
$attModes = hrms_attendance_modes();
$geoOvModes = hrms_geofence_override_modes();

include 'includes/admin_nav.php';
hrms_render_settings_subnav($active_page, $pdo);
hrms_render_flash_banner('staff_settings', $inlineError);
?>

<div class="alert alert-info" style="margin-bottom:16px;">
    <i class="fas fa-shield-halved"></i>
    <div>
        <strong>Authoritative Source &amp; Payroll Safety:</strong>
        Identity, employment status, and bank records stay strictly in <code>employees</code> (never duplicated here).
        Monthly payroll remains disabled (<code>payroll_enabled = 0</code>) for every employee, intern, and faculty member until explicit Phase 5 Salary Profiles are configured.
    </div>
</div>

<div class="stats-grid" style="margin-bottom:18px;">
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Total Staff Records</span><span class="stat-icon violet"><i class="fas fa-users"></i></span></div>
        <div class="stat-value"><?php echo (int)$kpis['total_employees']; ?></div>
        <div class="stat-hint"><?php echo (int)$kpis['active_employees']; ?> active employment status</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Attendance Eligible (Effective)</span><span class="stat-icon green"><i class="fas fa-fingerprint"></i></span></div>
        <div class="stat-value"><?php echo (int)$kpis['active_eligible']; ?></div>
        <div class="stat-hint"><?php echo (int)$kpis['attendance_eligible']; ?> flagged in profiles</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Eligible Interns</span><span class="stat-icon blue"><i class="fas fa-user-graduate"></i></span></div>
        <div class="stat-value"><?php echo (int)$kpis['eligible_interns']; ?></div>
        <div class="stat-hint">Bounded by internship end dates</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Unlinked Active Staff</span><span class="stat-icon amber"><i class="fas fa-link-slash"></i></span></div>
        <div class="stat-value"><?php echo (int)$kpis['unlinked_active']; ?></div>
        <div class="stat-hint"><a href="hrms-staff-settings.php?tab=diagnostics">Review 5-bucket diagnostics</a></div>
    </div>
</div>

<div class="tabs" style="margin-bottom:16px;">
    <a class="tab <?php echo $tab === 'staff' ? 'active' : ''; ?>" href="hrms-staff-settings.php?tab=staff">
        <i class="fas fa-users-gear"></i> Staff Eligibility &amp; Policies
        <span class="count"><?php echo (int)$staffData['total']; ?></span>
    </a>
    <a class="tab <?php echo $tab === 'diagnostics' ? 'active' : ''; ?>" href="hrms-staff-settings.php?tab=diagnostics">
        <i class="fas fa-stethoscope"></i> Admin Linking Diagnostics
    </a>
</div>

<?php if ($tab === 'staff'): ?>
<div class="panel" style="margin-bottom:16px;">
    <div class="panel-body">
        <form method="GET" class="filter-bar" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
            <input type="hidden" name="tab" value="staff">
            <div class="field grow-2">
                <label>Search Staff</label>
                <input type="text" name="q" value="<?php echo hrms_e($filters['q']); ?>" placeholder="Code, name, email, mobile, admin username...">
            </div>
            <div class="field">
                <label>Category</label>
                <select name="category">
                    <option value="">All Categories</option>
                    <option value="employee" <?php echo $filters['category'] === 'employee' ? 'selected' : ''; ?>>Employee</option>
                    <option value="intern" <?php echo $filters['category'] === 'intern' ? 'selected' : ''; ?>>Intern</option>
                    <option value="faculty" <?php echo $filters['category'] === 'faculty' ? 'selected' : ''; ?>>Faculty</option>
                </select>
            </div>
            <div class="field">
                <label>Department</label>
                <select name="department">
                    <option value="">All Departments</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?php echo hrms_e($d); ?>" <?php echo $filters['department'] === $d ? 'selected' : ''; ?>><?php echo hrms_e($d); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Employment Status</label>
                <select name="emp_status">
                    <option value="">All Statuses</option>
                    <option value="active_group" <?php echo $filters['emp_status'] === 'active_group' ? 'selected' : ''; ?>>Active Group</option>
                    <option value="inactive_group" <?php echo $filters['emp_status'] === 'inactive_group' ? 'selected' : ''; ?>>Inactive / Exited Group</option>
                    <?php foreach ([
                        'active' => 'Active',
                        'probation' => 'Probation',
                        'contract' => 'Contract',
                        'notice_period' => 'Notice Period',
                        'on_leave' => 'On Leave',
                        'inactive' => 'Inactive',
                        'suspended' => 'Suspended',
                        'terminated' => 'Terminated',
                        'resigned' => 'Resigned',
                        'contract_ended' => 'Contract Ended',
                        'completed' => 'Completed',
                    ] as $esk => $esl): ?>
                        <option value="<?php echo hrms_e($esk); ?>" <?php echo $filters['emp_status'] === $esk ? 'selected' : ''; ?>><?php echo hrms_e($esl); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>HRMS Eligibility</label>
                <select name="eligibility">
                    <option value="">All</option>
                    <option value="eligible" <?php echo $filters['eligibility'] === 'eligible' ? 'selected' : ''; ?>>Attendance Enabled</option>
                    <option value="disabled" <?php echo $filters['eligibility'] === 'disabled' ? 'selected' : ''; ?>>Disabled / Not Enabled</option>
                    <option value="unconfigured" <?php echo $filters['eligibility'] === 'unconfigured' ? 'selected' : ''; ?>>Unconfigured Profile</option>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter"></i> Apply</button>
                <a href="hrms-staff-settings.php" class="btn btn-outline btn-sm">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-id-card-clip"></i></span>
        <h2>Authoritative Staff Roster (<?php echo (int)$staffData['total']; ?>)</h2>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Staff &amp; Role</th>
                    <th>Admin Account Link</th>
                    <th>Employment</th>
                    <th>Attendance Eligibility</th>
                    <th>Mode &amp; Geofence</th>
                    <th>Assigned Policies &amp; Shift</th>
                    <th>Payroll</th>
                    <th style="text-align:right;">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($staffData['rows'])): ?>
                <tr><td colspan="8" style="text-align:center;padding:28px;color:var(--muted-foreground);">No staff records match the current filters.</td></tr>
            <?php else: ?>
                <?php foreach ($staffData['rows'] as $row):
                    $isElig = (int)$row['attendance_eligible'] === 1;
                    $activeShift = $row['active_shift'] ?? null;
                    $activeGeo = $row['active_geofence'] ?? null;
                    $modalPayload = [
                        'employee_id'                    => (int)$row['emp_id'],
                        'emp_code'                       => (string)$row['emp_code'],
                        'full_name'                      => (string)$row['full_name'],
                        'application_for'                => (string)$row['application_for'],
                        'emp_status'                     => (string)$row['emp_status'],
                        'joining_date'                   => (string)($row['joining_date'] ?? ''),
                        'internship_ends_on'             => (string)($row['internship_ends_on'] ?? ''),
                        'admin_username'                 => (string)($row['admin_username'] ?? ''),
                        'attendance_eligible'            => (int)$row['attendance_eligible'],
                        'eligibility_start_date'         => (string)($row['eligibility_start_date'] ?? ''),
                        'eligibility_end_date'           => (string)($row['eligibility_end_date'] ?? ''),
                        'leave_cycle_anchor_date'        => (string)($row['leave_cycle_anchor_date'] ?? ($row['joining_date'] ?? '')),
                        'attendance_mode'                => (string)$row['attendance_mode'],
                        'reporting_manager_employee_id'  => $row['reporting_manager_employee_id'] ? (int)$row['reporting_manager_employee_id'] : '',
                        'policy_id'                      => $row['policy_id'] ? (int)$row['policy_id'] : '',
                        'leave_policy_id'                => $row['leave_policy_id'] ? (int)$row['leave_policy_id'] : '',
                        'weekly_off_pattern_id'          => $row['weekly_off_pattern_id'] ? (int)$row['weekly_off_pattern_id'] : '',
                        'weekly_off_effective_from'      => (string)($row['weekly_off_effective_from'] ?? ''),
                        'weekly_off_effective_to'        => (string)($row['weekly_off_effective_to'] ?? ''),
                        'shift_id'                       => $activeShift ? (int)$activeShift['shift_id'] : '',
                        'shift_effective_from'           => date('Y-m-d'),
                        'current_shift_from'             => $activeShift ? (string)$activeShift['effective_from'] : '',
                        'geofence_override_mode'         => $activeGeo ? (string)$activeGeo['override_mode'] : 'use_default',
                        'geofence_id'                    => ($activeGeo && !empty($activeGeo['geofence_id'])) ? (int)$activeGeo['geofence_id'] : '',
                        'custom_radius_meters'           => ($activeGeo && !empty($activeGeo['custom_radius_meters'])) ? (int)$activeGeo['custom_radius_meters'] : '',
                        'geofence_effective_from'        => ($activeGeo && !empty($activeGeo['effective_from'])) ? (string)$activeGeo['effective_from'] : '',
                        'geofence_effective_to'          => ($activeGeo && !empty($activeGeo['effective_to'])) ? (string)$activeGeo['effective_to'] : '',
                    ];
                ?>
                <tr>
                    <td>
                        <strong><?php echo hrms_e($row['full_name']); ?></strong><br>
                        <span style="font-size:.76rem;color:var(--muted-foreground);">
                            <code><?php echo hrms_e($row['emp_code']); ?></code>
                            &middot; <span class="badge blue"><?php echo hrms_e(ucfirst($row['application_for'])); ?></span>
                            <?php if (!empty($row['department'])): ?> &middot; <?php echo hrms_e($row['department']); ?><?php endif; ?>
                        </span>
                    </td>
                    <td>
                        <?php if (!empty($row['admin_id'])): ?>
                            <code>@<?php echo hrms_e($row['admin_username']); ?></code>
                            <div style="margin-top:3px;">
                                <?php echo ($row['admin_status'] === 'active') ? '<span class="badge green">Admin Active</span>' : '<span class="badge red">Admin Inactive</span>'; ?>
                            </div>
                        <?php else: ?>
                            <span class="badge amber"><i class="fas fa-link-slash"></i> Unlinked</span>
                            <div style="font-size:.72rem;margin-top:2px;"><a href="admin-management.php">Link in Admin Mgmt</a></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php echo hrms_emp_status_badge((string)$row['emp_status']); ?>
                        <?php if (!empty($row['joining_date'])): ?>
                            <div style="font-size:.73rem;color:var(--muted-foreground);margin-top:2px;">Joined: <?php echo hrms_e($row['joining_date']); ?></div>
                        <?php endif; ?>
                        <?php if ($row['application_for'] === 'intern' && !empty($row['internship_ends_on'])): ?>
                            <div style="font-size:.72rem;color:var(--amber-ink);">Ends: <?php echo hrms_e($row['internship_ends_on']); ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($isElig): ?>
                            <span class="badge green"><i class="fas fa-check"></i> Enabled</span>
                            <div style="font-size:.72rem;color:var(--muted-foreground);margin-top:2px;">
                                <?php echo hrms_e($row['eligibility_start_date'] ?: 'Immediate'); ?> &rarr; <?php echo hrms_e($row['eligibility_end_date'] ?: 'Ongoing'); ?>
                            </div>
                        <?php else: ?>
                            <span class="badge gray">Disabled</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="font-size:.8rem;font-weight:600;"><?php echo hrms_e($attModes[$row['attendance_mode']] ?? $row['attendance_mode']); ?></div>
                        <div style="font-size:.73rem;color:var(--muted-foreground);margin-top:2px;">
                            <?php if ($activeGeo): ?>
                                Override: <strong><?php echo hrms_e($geoOvModes[$activeGeo['override_mode']] ?? $activeGeo['override_mode']); ?></strong>
                                <?php if (!empty($activeGeo['location_name'])): ?>(<?php echo hrms_e($activeGeo['location_name']); ?>)<?php endif; ?>
                            <?php else: ?>
                                Default office geofence
                            <?php endif; ?>
                        </div>
                    </td>
                    <td style="font-size:.78rem;">
                        <div><strong>Shift:</strong> <?php echo $activeShift ? hrms_e($activeShift['shift_name'] . ' (' . $activeShift['shift_code'] . ')') : '<span style="color:var(--muted-foreground);">Unassigned</span>'; ?></div>
                        <div><strong>Policy:</strong> <?php echo !empty($row['policy_name']) ? hrms_e($row['policy_name']) : 'Default'; ?></div>
                        <div><strong>Leave:</strong> <?php echo !empty($row['leave_policy_name']) ? hrms_e($row['leave_policy_name']) : 'Default'; ?></div>
                        <div><strong>Weekly Off:</strong> <?php echo !empty($row['weekly_off_name']) ? hrms_e($row['weekly_off_name']) : 'Default'; ?></div>
                    </td>
                    <td>
                        <span class="badge gray" title="Payroll stays off in Phase 2 until Phase 5 Salary Profiles"><i class="fas fa-lock"></i> Off (Phase 5)</span>
                    </td>
                    <td style="text-align:right;">
                        <button type="button" class="btn btn-sm btn-primary hrms-edit-staff-btn" data-payload="<?php echo hrms_json_attr($modalPayload); ?>">
                            <i class="fas fa-sliders"></i> Configure
                        </button>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($staffData['total_pages'] > 1): ?>
        <div class="pagination">
            <?php for ($pNum = 1; $pNum <= $staffData['total_pages']; $pNum++):
                $pUrl = 'hrms-staff-settings.php?' . http_build_query(array_merge($filters, ['tab' => 'staff', 'page' => $pNum]));
            ?>
                <a href="<?php echo hrms_e($pUrl); ?>" data-allow-always="1" class="btn btn-sm <?php echo $pNum === $staffData['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $pNum; ?></a>
            <?php endfor; ?>
        </div>
    <?php endif; ?>
</div>

<?php else: /* diagnostics tab */ ?>
<div style="display:grid;gap:16px;">
    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--amber-soft);color:var(--amber-ink);"><i class="fas fa-user-slash"></i></span>
            <h2>1. Active Employees &amp; Interns Without Linked Admin Account (<?php echo count($diagnostics['unlinked_active_employees']); ?>)</h2>
            <div class="head-right"><a href="admin-management.php" class="btn btn-sm btn-outline">Open Admin Management</a></div>
        </div>
        <div class="panel-body flush table-wrap">
            <table class="data-table">
                <thead><tr><th>Code</th><th>Name</th><th>Category</th><th>Department</th><th>Email / Mobile</th><th>HRMS Flag</th></tr></thead>
                <tbody>
                <?php if (empty($diagnostics['unlinked_active_employees'])): ?>
                    <tr><td colspan="6" style="text-align:center;color:var(--muted-foreground);padding:16px;">All active employees/interns are linked to an admin account.</td></tr>
                <?php else: foreach ($diagnostics['unlinked_active_employees'] as $u): ?>
                    <tr>
                        <td><code><?php echo hrms_e($u['employee_id']); ?></code></td>
                        <td><strong><?php echo hrms_e($u['full_name']); ?></strong></td>
                        <td><span class="badge blue"><?php echo hrms_e($u['application_for']); ?></span></td>
                        <td><?php echo hrms_e($u['department'] ?: '—'); ?></td>
                        <td style="font-size:.8rem;"><?php echo hrms_e($u['email']); ?><br><?php echo hrms_e($u['mobile_number']); ?></td>
                        <td><?php echo (int)$u['attendance_eligible'] === 1 ? '<span class="badge amber">Eligible but Unlinked</span>' : '<span class="badge gray">Off</span>'; ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--card);color:var(--muted-foreground);"><i class="fas fa-chalkboard-user"></i></span>
            <h2>1b. Active Faculty Without Linked Admin Account (Informational — <?php echo count($diagnostics['unlinked_active_faculty'] ?? []); ?>)</h2>
        </div>
        <div class="panel-body flush table-wrap">
            <table class="data-table">
                <thead><tr><th>Code</th><th>Name</th><th>Category</th><th>Department</th><th>Email / Mobile</th><th>Session Note</th></tr></thead>
                <tbody>
                <?php if (empty($diagnostics['unlinked_active_faculty'])): ?>
                    <tr><td colspan="6" style="text-align:center;color:var(--muted-foreground);padding:16px;">No unlinked active faculty records.</td></tr>
                <?php else: foreach ($diagnostics['unlinked_active_faculty'] as $uf): ?>
                    <tr>
                        <td><code><?php echo hrms_e($uf['employee_id']); ?></code></td>
                        <td><strong><?php echo hrms_e($uf['full_name']); ?></strong></td>
                        <td><span class="badge gray"><?php echo hrms_e($uf['application_for']); ?></span></td>
                        <td><?php echo hrms_e($uf['department'] ?: '—'); ?></td>
                        <td style="font-size:.8rem;"><?php echo hrms_e($uf['email']); ?><br><?php echo hrms_e($uf['mobile_number']); ?></td>
                        <td><span class="badge gray">Guest Faculty uses Session Attendance unless salaried &amp; opted in</span></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-user-shield"></i></span>
            <h2>2. Active Admin Accounts Without Linked Employee Record (<?php echo count($diagnostics['unlinked_active_admins']); ?>)</h2>
        </div>
        <div class="panel-body flush table-wrap">
            <table class="data-table">
                <thead><tr><th>Username</th><th>Full Name</th><th>Role / Type</th><th>Email</th><th>Last Login</th></tr></thead>
                <tbody>
                <?php if (empty($diagnostics['unlinked_active_admins'])): ?>
                    <tr><td colspan="5" style="text-align:center;color:var(--muted-foreground);padding:16px;">Every active admin is linked to an employee record.</td></tr>
                <?php else: foreach ($diagnostics['unlinked_active_admins'] as $a): ?>
                    <tr>
                        <td><code>@<?php echo hrms_e($a['username']); ?></code></td>
                        <td><?php echo hrms_e($a['full_name'] ?: '—'); ?></td>
                        <td><span class="badge violet"><?php echo hrms_e($a['role']); ?></span> <span class="badge gray"><?php echo hrms_e($a['admin_type']); ?></span></td>
                        <td><?php echo hrms_e($a['email'] ?: '—'); ?></td>
                        <td style="font-size:.8rem;"><?php echo hrms_e($a['last_login_at'] ?: 'Never'); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--violet-soft,var(--accent-soft));color:var(--accent-dark);"><i class="fas fa-clone"></i></span>
            <h2>3. Duplicate Emails &amp; Potential Admin-Staff Matches (<?php echo count($diagnostics['multiple_employee_matches']) + count($diagnostics['potential_email_matches']); ?>)</h2>
        </div>
        <div class="panel-body">
            <?php if (empty($diagnostics['multiple_employee_matches']) && empty($diagnostics['potential_email_matches'])): ?>
                <div style="color:var(--muted-foreground);font-size:.88rem;">No ambiguous email duplicates or pending email matches detected.</div>
            <?php else: ?>
                <?php if (!empty($diagnostics['multiple_employee_matches'])): ?>
                    <h4 style="margin:0 0 8px;">Duplicate Emails Across Staff Records</h4>
                    <?php foreach ($diagnostics['multiple_employee_matches'] as $grp): ?>
                        <div style="padding:10px;border:1px solid var(--border);border-radius:10px;margin-bottom:8px;">
                            <strong><?php echo hrms_e($grp['email']); ?></strong> (<?php echo (int)$grp['count']; ?> records):
                            <?php foreach ($grp['records'] as $rec): ?>
                                <span class="badge blue" style="margin-left:4px;"><?php echo hrms_e($rec['employee_id'] . ' - ' . $rec['full_name'] . ' (' . $rec['application_for'] . ')'); ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if (!empty($diagnostics['potential_email_matches'])): ?>
                    <h4 style="margin:12px 0 8px;">Manual Link Candidates (Never Auto-Linked)</h4>
                    <div class="table-wrap"><table class="data-table">
                        <thead><tr><th>Admin</th><th>Employee</th><th>Email</th><th>Action</th></tr></thead>
                        <tbody>
                        <?php foreach ($diagnostics['potential_email_matches'] as $pm): ?>
                            <tr>
                                <td><code>@<?php echo hrms_e($pm['username']); ?></code> (<?php echo hrms_e($pm['admin_name']); ?>)</td>
                                <td><code><?php echo hrms_e($pm['emp_code']); ?></code> — <?php echo hrms_e($pm['emp_name']); ?></td>
                                <td><?php echo hrms_e($pm['admin_email']); ?></td>
                                <td><a href="admin-management.php" class="btn btn-sm btn-outline">Verify &amp; Link Safely</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--red-soft);color:var(--red-ink);"><i class="fas fa-user-lock"></i></span>
            <h2>4. Inactive Linked Accounts (<?php echo count($diagnostics['inactive_linked_accounts']); ?>)</h2>
        </div>
        <div class="panel-body flush table-wrap">
            <table class="data-table">
                <thead><tr><th>Employee</th><th>Emp Status</th><th>Linked Admin</th><th>Admin Status</th><th>HRMS Eligible Flag</th></tr></thead>
                <tbody>
                <?php if (empty($diagnostics['inactive_linked_accounts'])): ?>
                    <tr><td colspan="5" style="text-align:center;color:var(--muted-foreground);padding:16px;">No inactive linked accounts found.</td></tr>
                <?php else: foreach ($diagnostics['inactive_linked_accounts'] as $il): ?>
                    <tr>
                        <td><code><?php echo hrms_e($il['emp_code']); ?></code> <?php echo hrms_e($il['full_name']); ?></td>
                        <td><?php echo hrms_emp_status_badge((string)$il['emp_status']); ?></td>
                        <td><code>@<?php echo hrms_e($il['username']); ?></code></td>
                        <td><?php echo $il['admin_status'] === 'active' ? '<span class="badge green">active</span>' : '<span class="badge red">' . hrms_e($il['admin_status']) . '</span>'; ?></td>
                        <td><?php echo (int)$il['attendance_eligible'] === 1 ? '<span class="badge amber">Blocked at Runtime</span>' : '<span class="badge gray">Off</span>'; ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--amber-soft);color:var(--amber-ink);"><i class="fas fa-calendar-xmark"></i></span>
            <h2>5. Expired Attendance Eligibility / Ended Internships (<?php echo count($diagnostics['expired_eligibility_staff']); ?>)</h2>
        </div>
        <div class="panel-body flush table-wrap">
            <table class="data-table">
                <thead><tr><th>Employee</th><th>Category</th><th>Eligibility End Date</th><th>Internship End Date</th><th>Emp Status</th></tr></thead>
                <tbody>
                <?php if (empty($diagnostics['expired_eligibility_staff'])): ?>
                    <tr><td colspan="5" style="text-align:center;color:var(--muted-foreground);padding:16px;">No expired eligibility windows or ended internships currently flagged eligible.</td></tr>
                <?php else: foreach ($diagnostics['expired_eligibility_staff'] as $ex): ?>
                    <tr>
                        <td><code><?php echo hrms_e($ex['emp_code']); ?></code> <?php echo hrms_e($ex['full_name']); ?></td>
                        <td><span class="badge blue"><?php echo hrms_e($ex['application_for']); ?></span></td>
                        <td><?php echo hrms_e($ex['eligibility_end_date'] ?: '—'); ?></td>
                        <td><?php echo hrms_e($ex['internship_ends_on'] ?: '—'); ?></td>
                        <td><?php echo hrms_emp_status_badge((string)$ex['emp_status']); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Staff Configuration Modal -->
<div class="modal-backdrop" id="staff-config-modal">
    <div class="modal" style="max-width:760px;">
        <div class="modal-head">
            <h3><i class="fas fa-sliders" style="color:var(--accent);margin-right:6px;"></i>Configure Staff HRMS Profile: <span id="sc-title-name"></span></h3>
            <button type="button" class="modal-close" onclick="closeModal('staff-config-modal')">&times;</button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="save_staff_config">
            <input type="hidden" name="employee_id" id="sc-emp-id" value="">
            <div class="modal-body" style="max-height:72vh;overflow-y:auto;">
                <div id="sc-meta-bar" style="font-size:.8rem;color:var(--muted-foreground);margin-bottom:14px;"></div>
                <div class="form-grid hrms-grid-2">
                    <div class="field full">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                            <input type="checkbox" name="attendance_eligible" id="sc-elig" value="1" style="width:16px;height:16px;accent-color:var(--accent);">
                            <span>Enable Self-Service &amp; Attendance Tracking (<code>attendance_eligible</code>)</span>
                        </label>
                    </div>
                    <div class="field">
                        <label>Eligibility Start Date</label>
                        <input type="date" name="eligibility_start_date" id="sc-start">
                    </div>
                    <div class="field">
                        <label>Eligibility End Date</label>
                        <input type="date" name="eligibility_end_date" id="sc-end">
                    </div>
                    <div class="field">
                        <label>Leave Cycle Anchor Date (Anniversary)</label>
                        <input type="date" name="leave_cycle_anchor_date" id="sc-anchor">
                    </div>
                    <div class="field">
                        <label>Attendance Mode</label>
                        <select name="attendance_mode" id="sc-mode">
                            <?php foreach ($attModes as $mk => $ml): ?>
                                <option value="<?php echo hrms_e($mk); ?>"><?php echo hrms_e($ml); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Reporting Manager</label>
                        <select name="reporting_manager_employee_id" id="sc-manager">
                            <option value="">— None Assigned —</option>
                            <?php foreach ($allEmpOptions as $eo): ?>
                                <option value="<?php echo (int)$eo['id']; ?>"><?php echo hrms_e($eo['full_name'] . ' (' . $eo['employee_id'] . ')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Attendance Policy</label>
                        <select name="policy_id" id="sc-policy">
                            <option value="">— Use Default Policy —</option>
                            <?php foreach ($activePolicies as $pol): ?>
                                <option value="<?php echo (int)$pol['id']; ?>"><?php echo hrms_e($pol['policy_name'] . ((int)$pol['is_default'] === 1 ? ' (Default)' : '')); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Leave Policy (Anniversary Basis)</label>
                        <select name="leave_policy_id" id="sc-lpolicy">
                            <option value="">— Use Default Leave Policy —</option>
                            <?php foreach ($activeLeavePolicies as $lp): ?>
                                <option value="<?php echo (int)$lp['id']; ?>"><?php echo hrms_e($lp['policy_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Weekly Off Pattern</label>
                        <select name="weekly_off_pattern_id" id="sc-wo">
                            <option value="">— Use Default Pattern —</option>
                            <?php foreach ($activeWeeklyOffs as $wo): ?>
                                <option value="<?php echo (int)$wo['id']; ?>"><?php echo hrms_e($wo['pattern_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Weekly Off Effective From</label>
                        <input type="date" name="weekly_off_effective_from" id="sc-wo-from">
                    </div>
                    <div class="field">
                        <label>Weekly Off Effective To</label>
                        <input type="date" name="weekly_off_effective_to" id="sc-wo-to">
                    </div>
                    <div class="field">
                        <label>Primary Shift Assignment</label>
                        <select name="shift_id" id="sc-shift">
                            <option value="">— Keep / Do Not Assign Shift Here —</option>
                            <?php foreach ($activeShifts as $sh): ?>
                                <option value="<?php echo (int)$sh['id']; ?>"><?php echo hrms_e($sh['shift_name'] . ' (' . substr((string)$sh['start_time'], 0, 5) . '-' . substr((string)$sh['end_time'], 0, 5) . ')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Shift Effective From</label>
                        <input type="date" name="shift_effective_from" id="sc-shift-from" value="<?php echo date('Y-m-d'); ?>">
                        <div class="help" id="sc-shift-hint"></div>
                    </div>
                    <div class="field">
                        <label>Geofence Override Mode</label>
                        <select name="geofence_override_mode" id="sc-geo-mode" onchange="syncModalGeoFields()">
                            <?php foreach ($geoOvModes as $gk => $gl): ?>
                                <option value="<?php echo hrms_e($gk); ?>"><?php echo hrms_e($gl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Assigned Geofence Location</label>
                        <select name="geofence_id" id="sc-geo-id">
                            <option value="">— Default Active Office —</option>
                            <?php foreach ($activeGeofences as $gf): ?>
                                <option value="<?php echo (int)$gf['id']; ?>"><?php echo hrms_e($gf['location_name'] . ' (' . (int)$gf['radius_meters'] . 'm)'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Custom Radius Override (m)</label>
                        <input type="number" name="custom_radius_meters" id="sc-geo-radius" min="10" max="50000" placeholder="Optional 10-50000">
                    </div>
                    <div class="field full">
                        <label style="display:flex;align-items:center;gap:8px;opacity:.65;cursor:not-allowed;">
                            <input type="checkbox" disabled>
                            <span>Enable Monthly Payroll (<code>payroll_enabled = 0</code> — Locked until Phase 5 explicit Salary Profiles)</span>
                        </label>
                    </div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('staff-config-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Staff Configuration</button>
            </div>
        </form>
    </div>
</div>

<?php ob_start(); ?>
<script>
function syncModalGeoFields() {
    const modeEl = document.getElementById('sc-geo-mode');
    const geoEl = document.getElementById('sc-geo-id');
    const radEl = document.getElementById('sc-geo-radius');
    if (!modeEl || !geoEl || !radEl) return;
    const m = modeEl.value;
    if (m === 'use_default' || m === 'exempt') {
        geoEl.value = '';
        geoEl.disabled = true;
        radEl.value = '';
        radEl.disabled = true;
    } else if (m === 'assign_geofence') {
        geoEl.disabled = false;
        radEl.value = '';
        radEl.disabled = true;
    } else {
        geoEl.disabled = false;
        radEl.disabled = false;
    }
}
function openStaffConfigModal(d) {
    document.getElementById('sc-emp-id').value = d.employee_id || '';
    document.getElementById('sc-title-name').textContent = (d.full_name || '') + ' (' + (d.emp_code || '') + ')';
    document.getElementById('sc-meta-bar').textContent =
        'Category: ' + (d.application_for || '') +
        ' | Status: ' + (d.emp_status || '') +
        ' | Admin: ' + (d.admin_username ? '@' + d.admin_username : 'Unlinked') +
        (d.internship_ends_on ? (' | Internship ends: ' + d.internship_ends_on) : '');
    document.getElementById('sc-elig').checked = parseInt(d.attendance_eligible || 0, 10) === 1;
    document.getElementById('sc-start').value = d.eligibility_start_date || '';
    document.getElementById('sc-end').value = d.eligibility_end_date || '';
    document.getElementById('sc-anchor').value = d.leave_cycle_anchor_date || '';
    document.getElementById('sc-mode').value = d.attendance_mode || 'geofence_gps';
    document.getElementById('sc-manager').value = d.reporting_manager_employee_id || '';
    document.getElementById('sc-policy').value = d.policy_id || '';
    document.getElementById('sc-lpolicy').value = d.leave_policy_id || '';
    document.getElementById('sc-wo').value = d.weekly_off_pattern_id || '';
    document.getElementById('sc-wo-from').value = d.weekly_off_effective_from || '';
    document.getElementById('sc-wo-to').value = d.weekly_off_effective_to || '';
    document.getElementById('sc-shift').value = d.shift_id || '';
    document.getElementById('sc-shift-from').value = d.shift_effective_from || '<?php echo date('Y-m-d'); ?>';
    const shiftHintEl = document.getElementById('sc-shift-hint');
    if (shiftHintEl) {
        shiftHintEl.textContent = d.current_shift_from ? ('Current active shift effective from ' + d.current_shift_from) : '';
    }
    document.getElementById('sc-geo-mode').value = d.geofence_override_mode || 'use_default';
    document.getElementById('sc-geo-id').value = d.geofence_id || '';
    document.getElementById('sc-geo-radius').value = d.custom_radius_meters || '';
    syncModalGeoFields();
    openModal('staff-config-modal');
}
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.hrms-edit-staff-btn');
    if (!btn) return;
    try { openStaffConfigModal(JSON.parse(btn.getAttribute('data-payload') || '{}')); } catch (err) {}
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
