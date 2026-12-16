<?php
/**
 * PEPP ERP — My Regularization Requests (Staff Self-Service)
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
define('PEPP_SELF_SERVICE_HRMS', true);
require_once 'includes/auth.php';
require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_regularization_service.php';

$profile = get_attendance_staff_profile($pdo, (int)($_SESSION['admin_id'] ?? 0));
if (!$profile) {
    hrms_render_forbidden_page('My Regularization', []);
}

$page_title  = 'My Regularization';
$page_sub    = 'Request attendance time/geofence regularizations and track approval status';
$active_page = 'my-regularization';

if (!hrms_phase3_schema_ready($pdo)) {
    hrms_render_phase3_not_migrated_notice($page_title, $active_page);
}

$adminId = (int)$_SESSION['admin_id'];
$empId = (int)$profile['employee_id'];
$inlineError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        hrms_require_post_csrf();
        $act = hrms_scalar_str($_POST['action'] ?? '');
        if ($act === 'submit_regularization') {
            $saved = hrms_submit_regularization_request($pdo, $adminId, $_POST);
            hrms_set_flash('my_reg', 'ok', 'Regularization request #' . ($saved['id'] ?? '') . ' submitted for review.');
            hrms_redirect('my-regularization.php');
        } elseif ($act === 'cancel_regularization') {
            hrms_cancel_regularization_request($pdo, hrms_strict_positive_int($_POST['id'] ?? 0, 'request ID'), $adminId);
            hrms_set_flash('my_reg', 'ok', 'Regularization request cancelled.');
            hrms_redirect('my-regularization.php');
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    }
}

$prefillDate = date('Y-m-d');
$rawPrefill = hrms_scalar_str($_GET['date'] ?? '');
if ($rawPrefill !== '') {
    try {
        $prefillDate = hrms_normalize_date($rawPrefill, false, 'Date') ?: date('Y-m-d');
    } catch (InvalidArgumentException $e) {
        if ($inlineError === '') {
            $inlineError = $e->getMessage();
        }
    }
}
$policy = hrms_resolve_employee_policy($pdo, $empId, $profile);
$reqTypes = hrms_regularization_request_types();
$rawRegPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$regPage = preg_match('/^\d+\z/', $rawRegPage) ? max(1, (int)$rawRegPage) : 1;
$list = hrms_list_regularization_requests($pdo, ['employee_id' => $empId], $regPage, 20);

include 'includes/admin_nav.php';
hrms_render_flash_banner('my_reg', $inlineError);
?>
<div style="max-width:1080px;margin:0 auto;">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:14px;">
        <span class="badge blue">Window: Last <?php echo (int)($policy['regularization_window_days'] ?? 7); ?> days</span>
        <div style="display:flex;gap:8px;">
            <a href="my-attendance.php" class="btn btn-sm btn-outline"><i class="fas fa-fingerprint"></i> My Attendance</a>
            <a href="my-attendance-history.php" class="btn btn-sm btn-outline"><i class="fas fa-calendar-check"></i> History</a>
        </div>
    </div>

    <div class="panel" style="margin-bottom:16px;">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-clock-rotate-left"></i></span>
            <h2>Submit Attendance Regularization Request</h2>
        </div>
        <div class="panel-body">
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="submit_regularization">
                <div class="form-grid hrms-grid-3">
                    <div class="field">
                        <label>Attendance Date <span class="req">*</span></label>
                        <input type="date" name="attendance_date" value="<?php echo hrms_e($prefillDate); ?>" max="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    <div class="field">
                        <label>Request Type <span class="req">*</span></label>
                        <select name="request_type" required>
                            <?php foreach ($reqTypes as $rk => $rl): ?>
                                <option value="<?php echo hrms_e($rk); ?>"><?php echo hrms_e($rl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Evidence / Reference <?php echo !empty($policy['regularization_require_evidence']) ? '<span class="req">*</span>' : '(Optional)'; ?></label>
                        <input type="text" name="evidence_reference" maxlength="255" placeholder="Ticket ID, client visit note, or manager approval ref" <?php echo !empty($policy['regularization_require_evidence']) ? 'required' : ''; ?>>
                    </div>
                    <div class="field">
                        <label>Requested Check-In Time (HH:MM)</label>
                        <input type="time" name="requested_check_in">
                    </div>
                    <div class="field">
                        <label>Requested Check-Out Time (HH:MM)</label>
                        <input type="time" name="requested_check_out">
                    </div>
                    <div class="field hrms-span-2">
                        <label>Reason <span class="req">*</span></label>
                        <input type="text" name="reason" minlength="5" maxlength="1000" required placeholder="Explain missed punch, GPS/field issue, or corrected shift timings">
                    </div>
                </div>
                <div style="margin-top:12px;">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Submit Request</button>
                </div>
            </form>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-list-check"></i></span>
            <h2>My Submitted Requests (<?php echo (int)$list['total']; ?>)</h2>
        </div>
        <div class="panel-body flush table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Date</th>
                        <th>Type</th>
                        <th>Requested In / Out</th>
                        <th>Reason</th>
                        <th>Status</th>
                        <th>Reviewer Remarks</th>
                        <th style="text-align:right;">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($list['rows'])): ?>
                    <tr><td colspan="8" style="text-align:center;padding:24px;color:var(--muted-foreground);">No regularization requests submitted yet.</td></tr>
                <?php else: foreach ($list['rows'] as $row):
                    $stBadge = ['pending'=>'amber','approved'=>'green','rejected'=>'red','cancelled'=>'gray'][$row['status']] ?? 'gray';
                ?>
                    <tr>
                        <td>#<?php echo (int)$row['id']; ?></td>
                        <td><strong><?php echo hrms_e($row['attendance_date']); ?></strong></td>
                        <td style="font-size:.78rem;"><?php echo hrms_e($reqTypes[$row['request_type']] ?? $row['request_type']); ?></td>
                        <td style="font-size:.78rem;">
                            In: <?php echo !empty($row['requested_check_in']) ? hrms_e(substr($row['requested_check_in'], 11, 5)) : '—'; ?><br>
                            Out: <?php echo !empty($row['requested_check_out']) ? hrms_e(substr($row['requested_check_out'], 11, 5)) : '—'; ?>
                        </td>
                        <td style="font-size:.78rem;max-width:240px;"><?php echo hrms_e($row['reason']); ?></td>
                        <td><span class="badge <?php echo $stBadge; ?>"><?php echo hrms_e(ucfirst($row['status'])); ?></span></td>
                        <td style="font-size:.78rem;"><?php echo hrms_e($row['reviewer_remarks'] ?: '—'); ?></td>
                        <td style="text-align:right;">
                            <?php if ($row['status'] === 'pending'): ?>
                                <form method="POST" style="display:inline;">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="action" value="cancel_regularization">
                                    <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline">Cancel</button>
                                </form>
                            <?php else: ?>
                                <span style="font-size:.75rem;color:var(--muted-foreground);">Closed</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($list['total_pages'] > 1): ?>
            <div class="panel-body" style="display:flex;justify-content:center;gap:6px;flex-wrap:wrap;">
                <?php for ($i = 1; $i <= $list['total_pages']; $i++): ?>
                    <a href="?page=<?php echo $i; ?>" data-allow-always="1" class="btn btn-sm <?php echo $i === $list['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $i; ?></a>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php include 'includes/admin_footer.php';
