<?php
/**
 * PEPP ERP — HRMS Leave Policies & Joining Anniversary Cycle Calculator
 * Strictly joining-date anniversary cycle basis across L, CL, and SL.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_permission('can_manage_attendance_settings');

$page_title  = 'Leave Policies (Anniversary Cycle)';
$page_sub    = 'Configure L, CL, and SL entitlements, accrual methods, carry-forward caps, and anniversary cycle previews';
$active_page = 'hrms-leave-policies';

if (!hrms_schema_ready($pdo)) {
    hrms_render_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_leave_policy_service.php';
require_once 'includes/hrms/hrms_staff_service.php';

$inlineError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        hrms_require_post_csrf();
        $action = hrms_scalar_str($_POST['action'] ?? '');
        if ($action === 'save_leave_policy') {
            $saved = hrms_save_leave_policy($pdo, $_POST);
            hrms_set_flash('leave_policies', 'ok', 'Saved leave policy "' . ($saved['policy_name'] ?? '') . '" (' . ($saved['policy_code'] ?? '') . ').');
            hrms_redirect('hrms-leave-policies.php');
        } elseif ($action === 'toggle_leave_policy') {
            $res = hrms_toggle_entity_status($pdo, 'hrms_leave_policies', hrms_strict_positive_int($_POST['id'] ?? 0, 'leave policy ID'));
            hrms_set_flash('leave_policies', 'ok', 'Leave policy "' . $res['label'] . '" status changed to ' . $res['new_status'] . '.');
            hrms_redirect('hrms-leave-policies.php');
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    }
}

$policies = hrms_list_leave_policies($pdo);
$leaveCatalog = hrms_leave_type_catalog();
$staffOptions = hrms_list_active_employees_options($pdo, false);

// Interactive Anniversary Cycle Preview Calculator
$rawCalcEmp = hrms_scalar_str($_GET['calc_emp_id'] ?? '');
$calcEmpId = ($rawCalcEmp !== '' && preg_match('/^\d+\z/', $rawCalcEmp)) ? (int)$rawCalcEmp : 0;
$calcJoin = hrms_scalar_str($_GET['calc_join'] ?? '2026-08-15', '2026-08-15');
$calcRef = hrms_scalar_str($_GET['calc_ref'] ?? date('Y-m-d'), date('Y-m-d'));
if ($calcEmpId > 0) {
    foreach ($staffOptions as $so) {
        if ((int)$so['id'] === $calcEmpId && !empty($so['joining_date'])) {
            $calcJoin = (string)$so['joining_date'];
            break;
        }
    }
}
$cyclePreview = null;
$calcErr = '';
try {
    $cyclePreview = hrms_compute_anniversary_cycle($calcJoin, $calcRef);
} catch (Throwable $ce) {
    $calcErr = $ce->getMessage();
}

include 'includes/admin_nav.php';
hrms_render_settings_subnav($active_page, $pdo);
hrms_render_flash_banner('leave_policies', $inlineError);
?>

<div class="alert alert-info" style="margin-bottom:16px;">
    <i class="fas fa-calendar-check"></i>
    <span>All leave policies enforce individual <strong>Joining Anniversary Cycles</strong> (e.g., <code>2026-08-15 &rarr; 2027-08-14</code>). Common calendar-year or financial-year resets are disabled.</span>
</div>

<!-- Anniversary Cycle Calculator -->
<div class="panel" style="margin-bottom:16px;">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--teal-soft);color:var(--teal-ink);"><i class="fas fa-calculator"></i></span>
        <h2>Joining Anniversary Cycle Preview Calculator</h2>
    </div>
    <div class="panel-body">
        <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
            <div class="field" style="min-width:220px;">
                <label>Or Pick Staff Member</label>
                <select name="calc_emp_id" id="calc-emp-id" onchange="if(this.value){const opt=this.options[this.selectedIndex];if(opt&&opt.dataset.join){document.getElementById('calc-join').value=opt.dataset.join;}this.form.submit();}">
                    <option value="">— Manual Date Entry —</option>
                    <?php foreach ($staffOptions as $eo): if (empty($eo['joining_date'])) continue; ?>
                        <option value="<?php echo (int)$eo['id']; ?>" data-join="<?php echo hrms_e($eo['joining_date']); ?>" <?php echo (int)$eo['id'] === $calcEmpId ? 'selected' : ''; ?>>
                            <?php echo hrms_e($eo['full_name'] . ' (' . $eo['joining_date'] . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field"><label>Joining / Anchor Date</label><input type="date" name="calc_join" id="calc-join" value="<?php echo hrms_e($calcJoin); ?>" oninput="document.getElementById('calc-emp-id').value='';"></div>
            <div class="field"><label>Reference Date</label><input type="date" name="calc_ref" value="<?php echo hrms_e($calcRef); ?>"></div>
            <button type="submit" class="btn btn-sm btn-primary">Preview Cycle</button>
            <?php if ($cyclePreview): ?>
                <div style="padding:8px 14px;border-radius:8px;background:var(--card);border:1px solid var(--border);font-size:.86rem;">
                    Active Anniversary Cycle:
                    <strong><?php echo hrms_e($cyclePreview['cycle_start_date']); ?> &rarr; <?php echo hrms_e($cyclePreview['cycle_end_date']); ?></strong>
                </div>
            <?php elseif ($calcErr): ?>
                <span class="badge red"><?php echo hrms_e($calcErr); ?></span>
            <?php endif; ?>
        </form>
    </div>
</div>

<!-- Leave Policies Table -->
<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-book-medical"></i></span>
        <h2>Leave Policies (<?php echo count($policies); ?>)</h2>
        <div class="head-right"><button type="button" class="btn btn-sm btn-primary" onclick="openLeavePolicyModal(null)"><i class="fas fa-plus"></i> New Leave Policy</button></div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Code &amp; Policy</th>
                    <th>Cycle Basis</th>
                    <th>L (Earned)</th>
                    <th>CL (Casual)</th>
                    <th>SL (Sick)</th>
                    <th>Staff</th>
                    <th>Status</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($policies)): ?>
                <tr><td colspan="8" style="text-align:center;padding:24px;color:var(--muted-foreground);">No leave policies created yet.</td></tr>
            <?php else: foreach ($policies as $lp): ?>
                <tr>
                    <td>
                        <strong><?php echo hrms_e($lp['policy_name']); ?></strong>
                        <?php if ((int)$lp['is_default'] === 1): ?><span class="badge violet">Default</span><?php endif; ?>
                        <br><code><?php echo hrms_e($lp['policy_code']); ?></code>
                    </td>
                    <td><span class="badge teal">Joining Anniversary</span></td>
                    <?php foreach (['L', 'CL', 'SL'] as $lt):
                        $rl = $lp['rules'][$lt] ?? null;
                    ?>
                        <td style="font-size:.77rem;">
                            <?php if ($rl): ?>
                                <strong><?php echo hrms_e($rl['annual_entitlement']); ?> d/yr</strong> (<?php echo hrms_e($rl['accrual_method'] === 'monthly_accrual' ? 'Monthly ' . $rl['monthly_accrual_days'] : 'Upfront'); ?>)
                                <?php if (($rl['status'] ?? 'active') !== 'active'): ?><span class="badge gray" style="margin-left:4px;">Inactive</span><?php endif; ?>
                                <br>
                                CF: <?php echo (int)$rl['allow_carry_forward'] ? ('Up to ' . hrms_e($rl['max_carry_forward']) . 'd (cap ' . hrms_e($rl['max_balance_cap']) . 'd)') : 'No'; ?>
                            <?php else: ?>
                                <span style="color:var(--muted-foreground);">Unconfigured</span>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                    <td><?php echo (int)$lp['assigned_staff_count']; ?></td>
                    <td><?php echo hrms_active_badge((string)$lp['status']); ?></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <?php $isActDefLp = ((int)$lp['is_default'] === 1 && $lp['status'] === 'active'); ?>
                        <button type="button" class="btn btn-sm btn-outline hrms-edit-lp-btn" data-payload="<?php echo hrms_json_attr($lp); ?>">Edit</button>
                        <form method="POST" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="toggle_leave_policy">
                            <input type="hidden" name="id" value="<?php echo (int)$lp['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-outline" data-hrms-action="non-destructive" <?php echo $isActDefLp ? 'disabled title="Default leave policy cannot be deactivated. Mark another active leave policy as default first."' : ''; ?>><?php echo $lp['status'] === 'active' ? 'Deactivate' : 'Activate'; ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="modal-backdrop" id="leave-policy-modal">
    <div class="modal" style="max-width:860px;">
        <div class="modal-head">
            <h3 id="lp-modal-title">Leave Policy</h3>
            <button type="button" class="modal-close" onclick="closeModal('leave-policy-modal')">&times;</button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="save_leave_policy">
            <input type="hidden" name="id" id="lp-id" value="0">
            <input type="hidden" name="cycle_basis" value="joining_anniversary">
            <div class="modal-body" style="max-height:76vh;overflow-y:auto;">
                <div class="form-grid hrms-grid-3" style="margin-bottom:14px;">
                    <div class="field"><label>Policy Code <span class="req">*</span></label><input type="text" name="policy_code" id="lp-code" required placeholder="e.g. STD-ANNIV"></div>
                    <div class="field"><label>Policy Name <span class="req">*</span></label><input type="text" name="policy_name" id="lp-name" required></div>
                    <div class="field"><label>Cycle Basis</label><input type="text" value="Joining Anniversary (Locked)" readonly></div>
                    <div class="field"><label>Status</label><select name="status" id="lp-status"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
                    <div class="field" style="display:flex;align-items:flex-end;padding-bottom:6px;"><label><input type="checkbox" name="is_default" id="lp-default" value="1"> Default Leave Policy</label></div>
                    <div class="field"><label>Description</label><input type="text" name="description" id="lp-desc"></div>
                </div>

                <?php foreach ($leaveCatalog as $lt => $ltLabel): ?>
                <div style="border:1px solid var(--border);border-radius:10px;padding:12px;margin-bottom:12px;">
                    <div style="font-weight:700;margin-bottom:8px;color:var(--accent-dark);"><?php echo hrms_e($ltLabel); ?></div>
                    <div class="form-grid hrms-grid-4" style="gap:10px;">
                        <div class="field"><label>Annual Days</label><input type="number" step="0.5" min="0" max="365" name="rules[<?php echo $lt; ?>][annual_entitlement]" id="lp-<?php echo $lt; ?>-ent" value="12"></div>
                        <div class="field">
                            <label>Accrual</label>
                            <select name="rules[<?php echo $lt; ?>][accrual_method]" id="lp-<?php echo $lt; ?>-acc">
                                <option value="annual_upfront">Annual Upfront</option>
                                <option value="monthly_accrual">Monthly Accrual</option>
                            </select>
                        </div>
                        <div class="field"><label>Monthly Accrual Days</label><input type="number" step="0.25" min="0" max="31" name="rules[<?php echo $lt; ?>][monthly_accrual_days]" id="lp-<?php echo $lt; ?>-mdays" value="0"></div>
                        <div class="field"><label>Max Balance Cap</label><input type="number" step="0.5" min="0" max="365" name="rules[<?php echo $lt; ?>][max_balance_cap]" id="lp-<?php echo $lt; ?>-mcap" value="24"></div>
                        <div class="field"><label><input type="checkbox" name="rules[<?php echo $lt; ?>][allow_carry_forward]" id="lp-<?php echo $lt; ?>-cf" value="1"> Allow Carry-Forward</label></div>
                        <div class="field"><label>Max Carry-Forward</label><input type="number" step="0.5" min="0" max="365" name="rules[<?php echo $lt; ?>][max_carry_forward]" id="lp-<?php echo $lt; ?>-maxcf" value="0"></div>
                        <div class="field"><label><input type="checkbox" name="rules[<?php echo $lt; ?>][allow_half_day]" id="lp-<?php echo $lt; ?>-half" value="1" checked> Allow Half-Day</label></div>
                        <div class="field"><label>Min Notice (days)</label><input type="number" min="0" max="180" name="rules[<?php echo $lt; ?>][min_notice_days]" id="lp-<?php echo $lt; ?>-notice" value="0"></div>
                        <div class="field"><label><input type="checkbox" name="rules[<?php echo $lt; ?>][allow_encashment]" id="lp-<?php echo $lt; ?>-enc" value="1"> Allow Encashment</label></div>
                        <div class="field"><label>Max Encash Days</label><input type="number" step="0.5" min="0" max="365" name="rules[<?php echo $lt; ?>][max_encashment_days]" id="lp-<?php echo $lt; ?>-maxenc" value="0"></div>
                        <div class="field"><label><input type="checkbox" name="rules[<?php echo $lt; ?>][require_document]" id="lp-<?php echo $lt; ?>-doc" value="1"> Require Document</label></div>
                        <div class="field"><label>Doc After Days</label><input type="number" min="0" max="60" name="rules[<?php echo $lt; ?>][document_required_after_days]" id="lp-<?php echo $lt; ?>-docdays" value="0"></div>
                        <div class="field">
                            <label>Rule Status</label>
                            <select name="rules[<?php echo $lt; ?>][status]" id="lp-<?php echo $lt; ?>-status">
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('leave-policy-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Leave Policy</button>
            </div>
        </form>
    </div>
</div>

<?php ob_start(); ?>
<script>
const LEAVE_TYPES = ['L', 'CL', 'SL'];
function openLeavePolicyModal(lp) {
    document.getElementById('lp-id').value = lp ? lp.id : 0;
    document.getElementById('lp-modal-title').textContent = lp ? ('Edit Leave Policy: ' + lp.policy_code) : 'New Leave Policy (Joining Anniversary)';
    document.getElementById('lp-code').value = lp ? lp.policy_code : '';
    document.getElementById('lp-name').value = lp ? lp.policy_name : '';
    document.getElementById('lp-status').value = lp ? lp.status : 'active';
    document.getElementById('lp-desc').value = lp ? (lp.description || '') : '';
    document.getElementById('lp-default').checked = lp ? (parseInt(lp.is_default, 10) === 1) : false;

    const defaults = { L: 12, CL: 6, SL: 6 };
    LEAVE_TYPES.forEach(lt => {
        const rl = (lp && lp.rules && lp.rules[lt]) ? lp.rules[lt] : null;
        document.getElementById('lp-' + lt + '-ent').value = rl ? rl.annual_entitlement : defaults[lt];
        document.getElementById('lp-' + lt + '-acc').value = rl ? rl.accrual_method : 'annual_upfront';
        document.getElementById('lp-' + lt + '-mdays').value = rl ? rl.monthly_accrual_days : 0;
        document.getElementById('lp-' + lt + '-mcap').value = rl ? rl.max_balance_cap : 24;
        document.getElementById('lp-' + lt + '-cf').checked = rl ? (parseInt(rl.allow_carry_forward, 10) === 1) : false;
        document.getElementById('lp-' + lt + '-maxcf').value = rl ? rl.max_carry_forward : 0;
        document.getElementById('lp-' + lt + '-half').checked = rl ? (parseInt(rl.allow_half_day, 10) === 1) : true;
        document.getElementById('lp-' + lt + '-notice').value = rl ? rl.min_notice_days : 0;
        document.getElementById('lp-' + lt + '-enc').checked = rl ? (parseInt(rl.allow_encashment, 10) === 1) : false;
        document.getElementById('lp-' + lt + '-maxenc').value = rl ? rl.max_encashment_days : 0;
        document.getElementById('lp-' + lt + '-doc').checked = rl ? (parseInt(rl.require_document, 10) === 1) : false;
        document.getElementById('lp-' + lt + '-docdays').value = rl ? rl.document_required_after_days : 0;
        document.getElementById('lp-' + lt + '-status').value = rl ? (rl.status || 'active') : 'active';
    });
    openModal('leave-policy-modal');
}
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.hrms-edit-lp-btn');
    if (!btn) return;
    try { openLeavePolicyModal(JSON.parse(btn.getAttribute('data-payload') || '{}')); } catch (err) {}
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
