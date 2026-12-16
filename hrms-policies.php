<?php
/**
 * PEPP ERP — HRMS Configurable Attendance, Late/Early, LOP, Overtime & Payroll Policies
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_permission('can_manage_attendance_settings');

$page_title  = 'Attendance Policies';
$page_sub    = 'Configure late arrival, early checkout, half-day, absence/LOP, overtime, auto-checkout, regularization, and notification rules';
$active_page = 'hrms-policies';

if (!hrms_schema_ready($pdo)) {
    hrms_render_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_policy_service.php';

$inlineError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        hrms_require_post_csrf();
        $action = hrms_scalar_str($_POST['action'] ?? '');
        if ($action === 'save_policy') {
            $saved = hrms_save_policy($pdo, $_POST);
            hrms_set_flash('policies', 'ok', 'Saved attendance policy "' . ($saved['policy_name'] ?? '') . '".');
            hrms_redirect('hrms-policies.php');
        } elseif ($action === 'toggle_policy') {
            $res = hrms_toggle_entity_status($pdo, 'hrms_policies', hrms_strict_positive_int($_POST['id'] ?? 0, 'policy ID'));
            hrms_set_flash('policies', 'ok', 'Policy "' . $res['label'] . '" status changed to ' . $res['new_status'] . '.');
            hrms_redirect('hrms-policies.php');
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    }
}

$policies = hrms_list_policies($pdo);
$expenseTypes = hrms_get_active_expense_types($pdo);
$hasPhase3Cols = hrms_phase3_schema_ready($pdo);
$notifDefaults = hrms_default_notification_config();
$notifLabels = [
    'notify_on_leave_apply'       => 'Notify on Leave Application',
    'notify_on_leave_decision'    => 'Notify on Leave Approval/Rejection',
    'notify_on_overtime_apply'    => 'Notify on Overtime Request',
    'notify_on_overtime_decision' => 'Notify on Overtime Approval',
    'notify_on_regularization'    => 'Notify on Regularization Requests',
    'notify_on_auto_checkout'     => 'Notify on Auto-Checkout Triggered',
    'notify_on_payroll_publish'   => 'Notify on Payslip Published',
    'notify_on_salary_paid'       => 'Notify on Salary Paid',
];

include 'includes/admin_nav.php';
hrms_render_settings_subnav($active_page, $pdo);
hrms_render_flash_banner('policies', $inlineError);
?>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-scale-balanced"></i></span>
        <h2>Attendance Policies (<?php echo count($policies); ?>)</h2>
        <div class="head-right"><button type="button" class="btn btn-sm btn-primary" onclick="openPolicyModal(null)"><i class="fas fa-plus"></i> New Attendance Policy</button></div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Policy Name</th>
                    <th>Late &amp; Early Rules</th>
                    <th>Day &amp; LOP Rules</th>
                    <th>Overtime &amp; Auto-Exit</th>
                    <th>Payroll &amp; Expense Head</th>
                    <th>Staff</th>
                    <th>Status</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($policies)): ?>
                <tr><td colspan="8" style="text-align:center;padding:24px;color:var(--muted-foreground);">No attendance policies configured yet.</td></tr>
            <?php else: foreach ($policies as $pol): ?>
                <tr>
                    <td>
                        <strong><?php echo hrms_e($pol['policy_name']); ?></strong>
                        <?php if ((int)$pol['is_default'] === 1): ?><span class="badge violet">Default</span><?php endif; ?>
                        <?php if (!empty($pol['description'])): ?><div style="font-size:.74rem;color:var(--muted-foreground);"><?php echo hrms_e($pol['description']); ?></div><?php endif; ?>
                    </td>
                    <td style="font-size:.78rem;">
                        Late grace: <?php echo (int)$pol['late_grace_minutes']; ?>m (<?php echo (int)$pol['late_allowed_per_month']; ?>/mo, rep <?php echo (int)$pol['repeated_late_threshold']; ?> &rarr; <?php echo hrms_e($pol['late_conversion_mode']); ?>)<br>
                        Early grace: <?php echo (int)$pol['early_exit_grace_minutes']; ?>m (<?php echo hrms_e($pol['early_exit_deduction_type']); ?>)
                    </td>
                    <td style="font-size:.78rem;">
                        Half: <?php echo (int)$pol['half_day_min_minutes']; ?>m &middot; Full: <?php echo (int)$pol['full_day_min_minutes']; ?>m<br>
                        LOP: <?php echo hrms_e($pol['absent_lop_ratio']); ?>x &middot; Excl Hol: <?php echo (int)$pol['exclude_holidays_from_lop'] ? 'Yes' : 'No'; ?>
                    </td>
                    <td style="font-size:.78rem;">
                        OT: <?php echo (int)$pol['overtime_enabled'] ? ('On (' . hrms_e($pol['overtime_rate_multiplier']) . 'x, cap ' . (int)$pol['overtime_max_daily_minutes'] . 'm/d)') : 'Off'; ?><br>
                        Auto-exit: +<?php echo (int)$pol['auto_checkout_delay_minutes']; ?>m (<?php echo hrms_e($pol['regular_auto_checkout_policy']); ?>) &middot; Reg window: <?php echo (int)$pol['regularization_window_days']; ?>d
                    </td>
                    <td style="font-size:.78rem;">
                        Basis: <code><?php echo hrms_e($pol['payroll_calc_basis']); ?></code><br>
                        Expense: <span class="badge blue"><?php echo hrms_e($pol['default_expense_type']); ?></span>
                    </td>
                    <td><?php echo (int)$pol['assigned_staff_count']; ?></td>
                    <td><?php echo hrms_active_badge((string)$pol['status']); ?></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <?php $isActDefPol = ((int)$pol['is_default'] === 1 && $pol['status'] === 'active'); ?>
                        <button type="button" class="btn btn-sm btn-outline hrms-edit-policy-btn" data-payload="<?php echo hrms_json_attr($pol); ?>">Edit</button>
                        <form method="POST" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="toggle_policy">
                            <input type="hidden" name="id" value="<?php echo (int)$pol['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-outline" data-hrms-action="non-destructive" <?php echo $isActDefPol ? 'disabled title="Default attendance policy cannot be deactivated. Mark another active policy as default first."' : ''; ?>><?php echo $pol['status'] === 'active' ? 'Deactivate' : 'Activate'; ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="modal-backdrop" id="policy-modal">
    <div class="modal" style="max-width:860px;">
        <div class="modal-head">
            <h3 id="pol-modal-title">Attendance Policy</h3>
            <button type="button" class="modal-close" onclick="closeModal('policy-modal')">&times;</button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="save_policy">
            <input type="hidden" name="_form_submit" value="1">
            <input type="hidden" name="id" id="pol-id" value="0">
            <div class="modal-body" style="max-height:76vh;overflow-y:auto;">
                <div class="form-grid hrms-grid-3">
                    <div class="field"><label>Policy Name <span class="req">*</span></label><input type="text" name="policy_name" id="pol-name" required></div>
                    <div class="field"><label>Status</label><select name="status" id="pol-status"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
                    <div class="field" style="display:flex;align-items:flex-end;padding-bottom:6px;"><label><input type="checkbox" name="is_default" id="pol-default" value="1"> Default Attendance Policy</label></div>
                    <div class="field full"><label>Description</label><input type="text" name="description" id="pol-desc"></div>

                    <div class="full" style="font-weight:700;border-bottom:1px solid var(--border);padding-bottom:4px;margin-top:6px;">1. Late Arrival Rules</div>
                    <div class="field"><label>Late Grace (min)</label><input type="number" name="late_grace_minutes" id="pol-lg" min="0" max="240" value="15"></div>
                    <div class="field"><label>Allowed Lates / Month</label><input type="number" name="late_allowed_per_month" id="pol-la" min="0" max="31" value="3"></div>
                    <div class="field"><label>Repeated Late Threshold</label><input type="number" name="repeated_late_threshold" id="pol-rl" min="1" max="31" value="3"></div>
                    <div class="field"><label>Conversion Mode</label><select name="late_conversion_mode" id="pol-lc"><option value="none">None</option><option value="half_day">Half Day</option><option value="deduction">Monetary Deduction</option></select></div>
                    <div class="field"><label>Late Deduction Type</label><select name="late_deduction_type" id="pol-ldt"><option value="none">None</option><option value="fixed">Fixed Amount</option><option value="per_minute">Per Minute</option><option value="day_fraction">Day Fraction</option></select></div>
                    <div class="field"><label>Late Deduction Value</label><input type="number" step="0.01" name="late_deduction_value" id="pol-ldv" min="0" value="0"></div>
                    <div class="field"><label>Max Monthly Late Deduction</label><input type="number" step="0.01" name="late_max_monthly_deduction" id="pol-lmax" min="0" value="0"></div>

                    <div class="full" style="font-weight:700;border-bottom:1px solid var(--border);padding-bottom:4px;margin-top:6px;">2. Early Checkout &amp; Working Day Thresholds</div>
                    <div class="field"><label>Early Exit Grace (min)</label><input type="number" name="early_exit_grace_minutes" id="pol-eg" min="0" max="240" value="10"></div>
                    <div class="field"><label>Early Exit Min Work (min)</label><input type="number" name="early_exit_min_work_minutes" id="pol-emw" min="0" value="240"></div>
                    <div class="field"><label>Early Half-Day Threshold (m)</label><input type="number" name="early_exit_half_day_threshold_minutes" id="pol-eht" min="0" value="240"></div>
                    <div class="field"><label>Early Deduction Type</label><select name="early_exit_deduction_type" id="pol-edt"><option value="none">None</option><option value="fixed">Fixed Amount</option><option value="per_minute">Per Minute</option><option value="day_fraction">Day Fraction</option></select></div>
                    <div class="field"><label>Early Deduction Value</label><input type="number" step="0.01" name="early_exit_deduction_value" id="pol-edv" min="0" value="0"></div>
                    <div class="field"><label>Half-Day Min Minutes</label><input type="number" name="half_day_min_minutes" id="pol-hmin" min="30" max="960" value="240"></div>
                    <div class="field"><label>Full-Day Min Minutes</label><input type="number" name="full_day_min_minutes" id="pol-fmin" min="30" max="960" value="420"></div>
                    <div class="field"><label>Half-Day LOP Ratio</label><input type="number" step="0.01" name="half_day_deduction_ratio" id="pol-hrat" min="0" max="1" value="0.50"></div>

                    <div class="full" style="font-weight:700;border-bottom:1px solid var(--border);padding-bottom:4px;margin-top:6px;">3. Absence &amp; Loss of Pay (LOP)</div>
                    <div class="field"><label>Absent LOP Ratio</label><input type="number" step="0.01" name="absent_lop_ratio" id="pol-lop" min="0" max="2" value="1.00"></div>
                    <div class="field"><label><input type="checkbox" name="auto_absent_enabled" id="pol-autoabs" value="1" checked> Auto-Absent Marking</label></div>
                    <div class="field"><label><input type="checkbox" name="exclude_holidays_from_lop" id="pol-exhol" value="1" checked> Exclude Holidays from LOP</label></div>
                    <div class="field full"><label><input type="checkbox" name="exclude_weekly_offs_from_lop" id="pol-exwo" value="1" checked> Exclude Weekly Offs from LOP</label></div>

                    <div class="full" style="font-weight:700;border-bottom:1px solid var(--border);padding-bottom:4px;margin-top:6px;">4. Overtime, Auto-Checkout &amp; Regularization</div>
                    <div class="field"><label><input type="checkbox" name="overtime_enabled" id="pol-oten" value="1" checked> Overtime Enabled</label></div>
                    <div class="field"><label>OT Min Minutes</label><input type="number" name="overtime_min_minutes" id="pol-otmin" min="0" value="30"></div>
                    <div class="field"><label>OT Max Daily (min)</label><input type="number" name="overtime_max_daily_minutes" id="pol-otday" min="0" value="240"></div>
                    <div class="field"><label>OT Max Monthly (min)</label><input type="number" name="overtime_max_monthly_minutes" id="pol-otmon" min="0" value="2400"></div>
                    <div class="field"><label>OT Rate Multiplier</label><input type="number" step="0.01" name="overtime_rate_multiplier" id="pol-otmult" min="1" max="5" value="1.50"></div>
                    <div class="field"><label>OT Auto-Exit Grace (min)</label><input type="number" name="overtime_auto_checkout_grace_minutes" id="pol-otgrace" min="0" max="180" value="15"></div>
                    <div class="field"><label>Auto-Checkout Delay (min)</label><input type="number" name="auto_checkout_delay_minutes" id="pol-adelay" min="0" max="720" value="60"></div>
                    <div class="field"><label>Regular Auto-Checkout Action</label><select name="regular_auto_checkout_policy" id="pol-racp"><option value="cap_shift_end">Cap at Shift End</option><option value="flag_only">Flag Only</option><option value="mark_half_day">Mark Half Day</option><option value="mark_incomplete">Mark Incomplete</option></select></div>
                    <div class="field"><label>OT Auto-Checkout Action</label><select name="overtime_auto_checkout_policy" id="pol-otacp"><option value="cap_approved_end">Cap Approved End</option><option value="flag_only">Flag Only</option></select></div>
                    <div class="field"><label>Regularization Window (days)</label><input type="number" name="regularization_window_days" id="pol-regwin" min="0" max="90" value="7"></div>
                    <div class="field"><label><input type="checkbox" name="regularization_require_approval" id="pol-regapp" value="1" checked> Require Approval</label></div>
                    <div class="field"><label><input type="checkbox" name="regularization_require_evidence" id="pol-regevid" value="1"> Require Evidence</label></div>

                    <?php if ($hasPhase3Cols): ?>
                    <div class="full" style="font-weight:700;border-bottom:1px solid var(--border);padding-bottom:4px;margin-top:6px;">4b. Breaks, Business Timezone &amp; GPS Client Thresholds</div>
                    <div class="field"><label>Business Timezone</label><input type="text" name="business_timezone" id="pol-tz" value="Asia/Kolkata"></div>
                    <div class="field"><label>Max Break (min)</label><input type="number" name="max_break_minutes" id="pol-maxbrk" min="0" max="480" value="60"></div>
                    <div class="field"><label><input type="checkbox" name="break_tracking_enabled" id="pol-brken" value="1"> Enable Break Tracking</label></div>
                    <div class="field"><label><input type="checkbox" name="paid_breaks" id="pol-paidbrk" value="1"> Breaks Are Paid</label></div>
                    <div class="field"><label><input type="checkbox" name="allow_self_regularization_approval" id="pol-selfreg" value="1"> Allow Self-Reg Approval (Super Admin only)</label></div>
                    <div class="field"><label>GPS Timeout (ms)</label><input type="number" name="gps_timeout_ms" id="pol-gpsto" min="3000" max="60000" value="15000"></div>
                    <div class="field"><label>GPS Max Age (ms)</label><input type="number" name="gps_max_age_ms" id="pol-gpsage" min="0" max="120000" value="30000"></div>
                    <div class="field"><label>GPS Max Accuracy (m)</label><input type="number" name="gps_max_accuracy_meters" id="pol-gpsacc" min="10" max="5000" value="150"></div>
                    <?php endif; ?>

                    <div class="full" style="font-weight:700;border-bottom:1px solid var(--border);padding-bottom:4px;margin-top:6px;">5. Payroll Calc Basis, Accounts Category &amp; Notifications</div>
                    <div class="field"><label>Payroll Calc Basis</label><select name="payroll_calc_basis" id="pol-basis"><option value="calendar_days">Calendar Days</option><option value="working_days">Working Days</option><option value="fixed_30">Fixed 30 Days</option></select></div>
                    <div class="field full">
                        <label>Default Expense Category (<code>expense_types</code>)</label>
                        <select name="default_expense_type" id="pol-exp">
                            <?php foreach ($expenseTypes as $et): ?>
                                <option value="<?php echo hrms_e($et); ?>"><?php echo hrms_e($et); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field full">
                        <label>HRMS Notification Triggers</label>
                        <div class="hrms-grid-2" style="gap:6px;">
                            <?php foreach ($notifLabels as $nk => $nl): ?>
                                <label style="font-weight:400;"><input type="checkbox" class="pol-notif-cb" name="notif[<?php echo hrms_e($nk); ?>]" value="1" checked> <?php echo hrms_e($nl); ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('policy-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Policy</button>
            </div>
        </form>
    </div>
</div>

<?php ob_start(); ?>
<script>
const NOTIF_KEYS = <?php echo json_encode(array_keys($notifDefaults), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
function openPolicyModal(p) {
    document.getElementById('pol-id').value = p ? p.id : 0;
    document.getElementById('pol-modal-title').textContent = p ? ('Edit Policy: ' + p.policy_name) : 'New Attendance Policy';
    document.getElementById('pol-name').value = p ? p.policy_name : '';
    document.getElementById('pol-status').value = p ? p.status : 'active';
    document.getElementById('pol-default').checked = p ? (parseInt(p.is_default, 10) === 1) : false;
    document.getElementById('pol-desc').value = p ? (p.description || '') : '';
    document.getElementById('pol-lg').value = p ? p.late_grace_minutes : 15;
    document.getElementById('pol-la').value = p ? p.late_allowed_per_month : 3;
    document.getElementById('pol-rl').value = p ? p.repeated_late_threshold : 3;
    document.getElementById('pol-lc').value = p ? p.late_conversion_mode : 'half_day';
    document.getElementById('pol-ldt').value = p ? p.late_deduction_type : 'none';
    document.getElementById('pol-ldv').value = p ? p.late_deduction_value : 0;
    document.getElementById('pol-lmax').value = p ? p.late_max_monthly_deduction : 0;
    document.getElementById('pol-eg').value = p ? p.early_exit_grace_minutes : 10;
    document.getElementById('pol-emw').value = p ? p.early_exit_min_work_minutes : 240;
    document.getElementById('pol-eht').value = p ? p.early_exit_half_day_threshold_minutes : 240;
    document.getElementById('pol-edt').value = p ? p.early_exit_deduction_type : 'none';
    document.getElementById('pol-edv').value = p ? p.early_exit_deduction_value : 0;
    document.getElementById('pol-hmin').value = p ? p.half_day_min_minutes : 240;
    document.getElementById('pol-fmin').value = p ? p.full_day_min_minutes : 420;
    document.getElementById('pol-hrat').value = p ? p.half_day_deduction_ratio : '0.50';
    document.getElementById('pol-lop').value = p ? p.absent_lop_ratio : '1.00';
    document.getElementById('pol-autoabs').checked = p ? (parseInt(p.auto_absent_enabled, 10) === 1) : true;
    document.getElementById('pol-exhol').checked = p ? (parseInt(p.exclude_holidays_from_lop, 10) === 1) : true;
    document.getElementById('pol-exwo').checked = p ? (parseInt(p.exclude_weekly_offs_from_lop, 10) === 1) : true;
    document.getElementById('pol-oten').checked = p ? (parseInt(p.overtime_enabled, 10) === 1) : true;
    document.getElementById('pol-otmin').value = p ? p.overtime_min_minutes : 30;
    document.getElementById('pol-otday').value = p ? p.overtime_max_daily_minutes : 240;
    document.getElementById('pol-otmon').value = p ? p.overtime_max_monthly_minutes : 2400;
    document.getElementById('pol-otmult').value = p ? p.overtime_rate_multiplier : '1.50';
    document.getElementById('pol-otgrace').value = p ? p.overtime_auto_checkout_grace_minutes : 15;
    document.getElementById('pol-adelay').value = p ? p.auto_checkout_delay_minutes : 60;
    document.getElementById('pol-racp').value = p ? p.regular_auto_checkout_policy : 'cap_shift_end';
    document.getElementById('pol-otacp').value = p ? p.overtime_auto_checkout_policy : 'cap_approved_end';
    document.getElementById('pol-regwin').value = p ? p.regularization_window_days : 7;
    document.getElementById('pol-regapp').checked = p ? (parseInt(p.regularization_require_approval, 10) === 1) : true;
    document.getElementById('pol-regevid').checked = p ? (parseInt(p.regularization_require_evidence, 10) === 1) : false;
    if (document.getElementById('pol-tz')) {
        document.getElementById('pol-tz').value = (p && p.business_timezone) ? p.business_timezone : 'Asia/Kolkata';
        document.getElementById('pol-maxbrk').value = (p && p.max_break_minutes !== undefined && p.max_break_minutes !== null) ? p.max_break_minutes : 60;
        document.getElementById('pol-brken').checked = p ? (parseInt(p.break_tracking_enabled || 0, 10) === 1) : false;
        document.getElementById('pol-paidbrk').checked = p ? (parseInt(p.paid_breaks || 0, 10) === 1) : false;
        document.getElementById('pol-selfreg').checked = p ? (parseInt(p.allow_self_regularization_approval || 0, 10) === 1) : false;
        document.getElementById('pol-gpsto').value = (p && p.gps_timeout_ms) ? p.gps_timeout_ms : 15000;
        document.getElementById('pol-gpsage').value = (p && p.gps_max_age_ms !== undefined && p.gps_max_age_ms !== null) ? p.gps_max_age_ms : 30000;
        document.getElementById('pol-gpsacc').value = (p && p.gps_max_accuracy_meters) ? p.gps_max_accuracy_meters : 150;
    }
    document.getElementById('pol-basis').value = p ? p.payroll_calc_basis : 'calendar_days';
    document.getElementById('pol-exp').value = p ? p.default_expense_type : 'Salary';
    const ncfg = (p && p.notification_config) ? p.notification_config : {};
    NOTIF_KEYS.forEach(nk => {
        const cb = document.querySelector('input[name="notif[' + nk + ']"]');
        if (cb) cb.checked = (nk in ncfg) ? !!ncfg[nk] : true;
    });
    openModal('policy-modal');
}
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.hrms-edit-policy-btn');
    if (!btn) return;
    try { openPolicyModal(JSON.parse(btn.getAttribute('data-payload') || '{}')); } catch (err) {}
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
