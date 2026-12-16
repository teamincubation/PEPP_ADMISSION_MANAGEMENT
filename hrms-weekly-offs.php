<?php
/**
 * PEPP ERP — HRMS Weekly Off Patterns & Staff Assignments
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_any_permission(['can_manage_shifts', 'can_manage_attendance_settings'], 'Weekly Offs');

$page_title  = 'Weekly Off Patterns';
$page_sub    = 'Configure fixed Sundays, every Saturday, 2nd/4th Saturdays, alternate weeks, half-day offs, and staff schedules';
$active_page = 'hrms-weekly-offs';

if (!hrms_schema_ready($pdo)) {
    hrms_render_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_shift_service.php';
require_once 'includes/hrms/hrms_staff_service.php';

$tab = hrms_scalar_str($_GET['tab'] ?? 'patterns', 'patterns') === 'assignments' ? 'assignments' : 'patterns';
$inlineError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = hrms_scalar_str($_POST['action'] ?? '');
    try {
        hrms_require_post_csrf();
        $action = $postAction;

        if ($action === 'save_pattern') {
            $dows = (array)($_POST['rule_day_of_week'] ?? []);
            $occs = (array)($_POST['rule_week_occurrence'] ?? []);
            $types = (array)($_POST['rule_off_type'] ?? []);
            $rules = [];
            foreach ($dows as $idx => $d) {
                $rules[] = [
                    'day_of_week'     => is_scalar($d) ? (int)$d : 0,
                    'week_occurrence' => isset($occs[$idx]) && is_scalar($occs[$idx]) ? (int)$occs[$idx] : 0,
                    'off_type'        => isset($types[$idx]) && is_scalar($types[$idx]) ? (string)$types[$idx] : 'full',
                ];
            }
            $saved = hrms_save_weekly_off_pattern($pdo, array_merge($_POST, ['rules' => $rules]));
            hrms_set_flash('weekly_offs', 'ok', 'Saved weekly off pattern "' . ($saved['pattern_name'] ?? '') . '".');
            hrms_redirect('hrms-weekly-offs.php?tab=patterns');
        } elseif ($action === 'toggle_pattern') {
            $res = hrms_toggle_entity_status($pdo, 'hrms_weekly_off_patterns', hrms_strict_positive_int($_POST['id'] ?? 0, 'pattern ID'));
            hrms_set_flash('weekly_offs', 'ok', 'Pattern "' . $res['label'] . '" is now ' . $res['new_status'] . '.');
            hrms_redirect('hrms-weekly-offs.php?tab=patterns');
        } elseif ($action === 'assign_weekly_off') {
            $rawPat = hrms_scalar_str($_POST['weekly_off_pattern_id'] ?? '');
            $rawEmpWo = hrms_scalar_str($_POST['employee_id'] ?? '0', '0');
            hrms_assign_staff_weekly_off(
                $pdo,
                preg_match('/^\d+\z/', $rawEmpWo) ? (int)$rawEmpWo : 0,
                ($rawPat !== '' && preg_match('/^\d+\z/', $rawPat) && (int)$rawPat > 0) ? (int)$rawPat : null,
                isset($_POST['weekly_off_effective_from']) ? hrms_scalar_str($_POST['weekly_off_effective_from']) : null,
                isset($_POST['weekly_off_effective_to']) ? hrms_scalar_str($_POST['weekly_off_effective_to']) : null
            );
            hrms_set_flash('weekly_offs', 'ok', 'Updated staff weekly off assignment.');
            hrms_redirect('hrms-weekly-offs.php?tab=assignments');
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
        if ($postAction === 'assign_weekly_off') {
            $tab = 'assignments';
        }
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
        if ($postAction === 'assign_weekly_off') {
            $tab = 'assignments';
        }
    }
}

$patterns = hrms_list_weekly_off_patterns($pdo);
$dayLabels = hrms_weekly_off_day_labels();
$occLabels = hrms_weekly_off_occurrence_labels();

$rawEvalPat = hrms_scalar_str($_GET['eval_pattern_id'] ?? '');
$evalPatternId = ($rawEvalPat !== '' && preg_match('/^\d+\z/', $rawEvalPat) && (int)$rawEvalPat > 0) ? (int)$rawEvalPat : (int)($patterns[0]['id'] ?? 0);
$rawEvalDate = hrms_scalar_str($_GET['eval_date'] ?? date('Y-m-d'), date('Y-m-d'));
$evalDate = $rawEvalDate;
$evalResult = null;
$evalErr = '';
try {
    $evalDate = hrms_normalize_date($rawEvalDate, true, 'Test Date');
    foreach ($patterns as $pat) {
        if ((int)$pat['id'] === $evalPatternId) {
            $evalResult = hrms_is_weekly_off_date($pat['rules'], $evalDate);
            break;
        }
    }
} catch (Throwable $evEx) {
    $evalErr = $evEx->getMessage();
}

$woFilters = [
    'q'                     => hrms_scalar_str($_GET['q'] ?? ''),
    'weekly_off_pattern_id' => hrms_scalar_str($_GET['pattern_id'] ?? ''),
];
$rawWoPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$woPage = preg_match('/^\d+\z/', $rawWoPage) ? max(1, (int)$rawWoPage) : 1;
$staffOptions = ($tab === 'assignments') ? hrms_list_active_employees_options($pdo, false) : [];
$staffProfiles = ($tab === 'assignments')
    ? hrms_list_staff_with_profiles($pdo, $woFilters, $woPage, 20)
    : ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 20, 'total_pages' => 1];

include 'includes/admin_nav.php';
hrms_render_settings_subnav($active_page, $pdo);
hrms_render_flash_banner('weekly_offs', $inlineError);
?>

<div class="tabs" style="margin-bottom:16px;">
    <a class="tab <?php echo $tab === 'patterns' ? 'active' : ''; ?>" href="hrms-weekly-offs.php?tab=patterns">
        <i class="fas fa-calendar-week"></i> Weekly Off Patterns <span class="count"><?php echo count($patterns); ?></span>
    </a>
    <a class="tab <?php echo $tab === 'assignments' ? 'active' : ''; ?>" href="hrms-weekly-offs.php?tab=assignments">
        <i class="fas fa-users-line"></i> Staff Assignments
    </a>
</div>

<?php if ($tab === 'patterns'): ?>
<div class="panel" style="margin-bottom:16px;">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--teal-soft);color:var(--teal-ink);"><i class="fas fa-flask"></i></span>
        <h2>Interactive Date Evaluator Preview</h2>
    </div>
    <div class="panel-body">
        <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
            <input type="hidden" name="tab" value="patterns">
            <div class="field" style="min-width:240px;">
                <label>Pattern</label>
                <select name="eval_pattern_id">
                    <?php foreach ($patterns as $pat): ?>
                        <option value="<?php echo (int)$pat['id']; ?>" <?php echo (int)$pat['id'] === $evalPatternId ? 'selected' : ''; ?>><?php echo hrms_e($pat['pattern_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Test Date</label>
                <input type="date" name="eval_date" value="<?php echo hrms_e($evalDate); ?>">
            </div>
            <button type="submit" class="btn btn-sm btn-primary">Evaluate Date</button>
            <?php if ($evalErr !== ''): ?>
                <span class="badge red"><?php echo hrms_e($evalErr); ?></span>
            <?php else: ?>
                <div style="padding:8px 14px;border-radius:8px;background:var(--card);border:1px solid var(--border);font-size:.86rem;">
                    Result for <strong><?php echo hrms_e($evalDate); ?></strong>:
                    <?php if ($evalResult === 'full'): ?>
                        <span class="badge green">Full Weekly Off</span>
                    <?php elseif ($evalResult === 'half'): ?>
                        <span class="badge amber">Half-Day Weekly Off</span>
                    <?php else: ?>
                        <span class="badge blue">Working Day</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-calendar-week"></i></span>
        <h2>Configured Weekly Off Patterns</h2>
        <div class="head-right"><button type="button" class="btn btn-sm btn-primary" onclick="openWoModal(null)"><i class="fas fa-plus"></i> New Pattern</button></div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead><tr><th>Code &amp; Name</th><th>Rules</th><th>Department</th><th>Staff Using</th><th>Status</th><th style="text-align:right;">Actions</th></tr></thead>
            <tbody>
            <?php if (empty($patterns)): ?>
                <tr><td colspan="6" style="text-align:center;padding:24px;color:var(--muted-foreground);">No weekly off patterns created yet.</td></tr>
            <?php else: foreach ($patterns as $pat): ?>
                <tr>
                    <td>
                        <strong><?php echo hrms_e($pat['pattern_name']); ?></strong>
                        <?php if ((int)$pat['is_default'] === 1): ?><span class="badge violet">Default</span><?php endif; ?>
                        <br><code><?php echo hrms_e($pat['pattern_code']); ?></code>
                    </td>
                    <td>
                        <?php foreach ($pat['rules'] as $rl):
                            $dLbl = $dayLabels[(int)$rl['day_of_week']] ?? $rl['day_of_week'];
                            $oLbl = $occLabels[(int)$rl['week_occurrence']] ?? $rl['week_occurrence'];
                        ?>
                            <div style="font-size:.8rem;margin-bottom:2px;">
                                <span class="badge <?php echo $rl['off_type'] === 'half' ? 'amber' : 'blue'; ?>"><?php echo hrms_e(ucfirst($rl['off_type'])); ?></span>
                                <?php echo hrms_e($dLbl . ' (' . $oLbl . ')'); ?>
                            </div>
                        <?php endforeach; ?>
                    </td>
                    <td><?php echo hrms_e($pat['applicable_department'] ?: 'All'); ?></td>
                    <td><?php echo (int)$pat['assigned_staff_count']; ?></td>
                    <td><?php echo hrms_active_badge((string)$pat['status']); ?></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <?php $isActDefPat = ((int)$pat['is_default'] === 1 && $pat['status'] === 'active'); ?>
                        <button type="button" class="btn btn-sm btn-outline hrms-edit-wo-btn" data-payload="<?php echo hrms_json_attr($pat); ?>">Edit</button>
                        <form method="POST" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="toggle_pattern">
                            <input type="hidden" name="id" value="<?php echo (int)$pat['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-outline" data-hrms-action="non-destructive" <?php echo $isActDefPat ? 'disabled title="Default weekly off pattern cannot be deactivated. Mark another active pattern as default first."' : ''; ?>><?php echo $pat['status'] === 'active' ? 'Deactivate' : 'Activate'; ?></button>
                        </form>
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
        <span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-user-check"></i></span>
        <h2>Assign Weekly Off Pattern to Staff</h2>
    </div>
    <div class="panel-body">
        <form method="POST" class="form-grid hrms-grid-4">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="assign_weekly_off">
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
                <label>Weekly Off Pattern</label>
                <select name="weekly_off_pattern_id">
                    <option value="">— Use Default Pattern —</option>
                    <?php foreach ($patterns as $pat): ?>
                        <option value="<?php echo (int)$pat['id']; ?>"><?php echo hrms_e($pat['pattern_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field"><label>Effective From</label><input type="date" name="weekly_off_effective_from" value="<?php echo date('Y-m-d'); ?>"></div>
            <div class="field"><label>Effective To</label><input type="date" name="weekly_off_effective_to"></div>
            <div class="full"><button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Staff Weekly Off</button></div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-users-line"></i></span>
        <h2>Current Staff Weekly Off Assignments (<?php echo (int)$staffProfiles['total']; ?>)</h2>
        <div class="head-right">
            <form method="GET" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                <input type="hidden" name="tab" value="assignments">
                <input type="text" name="q" value="<?php echo hrms_e($woFilters['q']); ?>" placeholder="Search staff code or name..." style="padding:6px 10px;border:1px solid var(--border);border-radius:8px;">
                <select name="pattern_id" style="padding:6px 8px;border:1px solid var(--border);border-radius:8px;">
                    <option value="">All Patterns</option>
                    <option value="unassigned" <?php echo $woFilters['weekly_off_pattern_id'] === 'unassigned' ? 'selected' : ''; ?>>Using Default (Null)</option>
                    <?php foreach ($patterns as $pat): ?>
                        <option value="<?php echo (int)$pat['id']; ?>" <?php echo (string)$pat['id'] === $woFilters['weekly_off_pattern_id'] ? 'selected' : ''; ?>><?php echo hrms_e($pat['pattern_name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-sm btn-outline">Filter</button>
                <a href="hrms-weekly-offs.php?tab=assignments" class="btn btn-sm btn-outline">Reset</a>
            </form>
        </div>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead><tr><th>Staff</th><th>Pattern</th><th>Effective Window</th></tr></thead>
            <tbody>
            <?php if (empty($staffProfiles['rows'])): ?>
                <tr><td colspan="3" style="text-align:center;padding:24px;color:var(--muted-foreground);">No staff records match the current filters.</td></tr>
            <?php else: foreach ($staffProfiles['rows'] as $sr): ?>
                <tr>
                    <td><strong><?php echo hrms_e($sr['full_name']); ?></strong> (<code><?php echo hrms_e($sr['emp_code']); ?></code>)</td>
                    <td><?php echo !empty($sr['weekly_off_name']) ? hrms_e($sr['weekly_off_name']) : '<span style="color:var(--muted-foreground);">Default</span>'; ?></td>
                    <td><?php echo hrms_e(($sr['weekly_off_effective_from'] ?: 'Immediate') . ' -> ' . ($sr['weekly_off_effective_to'] ?: 'Ongoing')); ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php if (($staffProfiles['total_pages'] ?? 1) > 1): ?>
        <div class="pagination">
            <?php for ($pNum = 1; $pNum <= $staffProfiles['total_pages']; $pNum++):
                $pUrl = 'hrms-weekly-offs.php?' . http_build_query(array_filter(['tab' => 'assignments', 'q' => $woFilters['q'], 'pattern_id' => $woFilters['weekly_off_pattern_id'], 'page' => $pNum], function ($v) { return $v !== '' && $v !== null; }));
            ?>
                <a href="<?php echo hrms_e($pUrl); ?>" data-allow-always="1" class="btn btn-sm <?php echo $pNum === $staffProfiles['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $pNum; ?></a>
            <?php endfor; ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="modal-backdrop" id="wo-modal">
    <div class="modal" style="max-width:720px;">
        <div class="modal-head">
            <h3 id="wo-modal-title">Weekly Off Pattern</h3>
            <button type="button" class="modal-close" onclick="closeModal('wo-modal')">&times;</button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="save_pattern">
            <input type="hidden" name="id" id="wo-id" value="0">
            <div class="modal-body" style="max-height:72vh;overflow-y:auto;">
                <div class="form-grid hrms-grid-2">
                    <div class="field"><label>Pattern Code <span class="req">*</span></label><input type="text" name="pattern_code" id="wo-code" required placeholder="e.g. SUN-2-4-SAT"></div>
                    <div class="field"><label>Pattern Name <span class="req">*</span></label><input type="text" name="pattern_name" id="wo-name" required></div>
                    <div class="field"><label>Department (optional)</label><input type="text" name="applicable_department" id="wo-dept"></div>
                    <div class="field"><label>Status</label><select name="status" id="wo-status"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
                    <div class="field full"><label>Description</label><input type="text" name="description" id="wo-desc"></div>
                    <div class="field full"><label><input type="checkbox" name="is_default" id="wo-default" value="1"> Set as Default Weekly Off Pattern</label></div>
                </div>
                <div style="margin-top:14px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                        <strong>Off Day Rules <span class="req">*</span></strong>
                        <button type="button" class="btn btn-sm btn-outline" onclick="addWoRuleRow()"><i class="fas fa-plus"></i> Add Rule</button>
                    </div>
                    <div id="wo-rules-container" style="display:grid;gap:8px;"></div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('wo-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Pattern</button>
            </div>
        </form>
    </div>
</div>

<?php ob_start(); ?>
<script>
const WO_DAYS = <?php echo json_encode($dayLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const WO_OCCS = <?php echo json_encode($occLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function addWoRuleRow(rule) {
    const wrap = document.getElementById('wo-rules-container');
    const row = document.createElement('div');
    row.className = 'hrms-wo-rule-row';
    row.style.cssText = 'padding:8px;border:1px solid var(--border);border-radius:8px;';
    const dSel = document.createElement('select');
    dSel.name = 'rule_day_of_week[]';
    Object.entries(WO_DAYS).forEach(([k, v]) => {
        const o = document.createElement('option');
        o.value = k; o.textContent = v;
        if (rule && String(rule.day_of_week) === String(k)) o.selected = true;
        dSel.appendChild(o);
    });
    const oSel = document.createElement('select');
    oSel.name = 'rule_week_occurrence[]';
    Object.entries(WO_OCCS).forEach(([k, v]) => {
        const o = document.createElement('option');
        o.value = k; o.textContent = v;
        if (rule && String(rule.week_occurrence) === String(k)) o.selected = true;
        oSel.appendChild(o);
    });
    const tSel = document.createElement('select');
    tSel.name = 'rule_off_type[]';
    [['full','Full Day Off'],['half','Half Day Off']].forEach(([k, v]) => {
        const o = document.createElement('option');
        o.value = k; o.textContent = v;
        if (rule && rule.off_type === k) o.selected = true;
        tSel.appendChild(o);
    });
    const del = document.createElement('button');
    del.type = 'button';
    del.className = 'btn btn-sm btn-soft-red';
    del.setAttribute('data-hrms-action', 'non-destructive');
    del.setAttribute('data-allow-always', '1');
    del.textContent = 'Remove';
    del.onclick = function() { if (wrap.children.length > 1) row.remove(); };
    row.appendChild(dSel); row.appendChild(oSel); row.appendChild(tSel); row.appendChild(del);
    wrap.appendChild(row);
}

function openWoModal(pat) {
    document.getElementById('wo-id').value = pat ? pat.id : 0;
    document.getElementById('wo-modal-title').textContent = pat ? ('Edit Pattern: ' + pat.pattern_code) : 'New Weekly Off Pattern';
    document.getElementById('wo-code').value = pat ? pat.pattern_code : '';
    document.getElementById('wo-name').value = pat ? pat.pattern_name : '';
    document.getElementById('wo-dept').value = pat ? (pat.applicable_department || '') : '';
    document.getElementById('wo-status').value = pat ? pat.status : 'active';
    document.getElementById('wo-desc').value = pat ? (pat.description || '') : '';
    document.getElementById('wo-default').checked = pat ? (parseInt(pat.is_default, 10) === 1) : false;
    const wrap = document.getElementById('wo-rules-container');
    wrap.innerHTML = '';
    if (pat && Array.isArray(pat.rules) && pat.rules.length > 0) {
        pat.rules.forEach(r => addWoRuleRow(r));
    } else {
        addWoRuleRow({day_of_week: 0, week_occurrence: 0, off_type: 'full'});
    }
    openModal('wo-modal');
}
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.hrms-edit-wo-btn');
    if (!btn) return;
    try { openWoModal(JSON.parse(btn.getAttribute('data-payload') || '{}')); } catch (err) {}
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
