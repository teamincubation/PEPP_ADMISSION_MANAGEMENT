<?php
require_once 'includes/auth.php';
require_once 'config/database.php';
require_once 'includes/fee_service.php';
require_permission('courses');

/* Course catalogue management (Course Fee Protection / OD-CF-6):
   - Dedicated catalogue fee permission (can_admin_manage_course_fees())
   - Metadata edits separated from fee changes
   - Mandatory reason + explicit confirmation + pepp_course_price_history audit trail
   - Course-ID scoped student counts, deletes, and rename cascades
   - Zero mutation of existing students' locked fee snapshots, totals, installments, or invoices */

$canManageFees       = can_admin_manage_course_fees();
$finRestricted       = is_credential_restricted('financials');
$canEditCourse       = can_admin_edit();
$uiProtectionEnabled = pepp_fee_protection_ui_enabled($pdo);
$hasCourseIdCol      = pepp_fee_column_exists($pdo, 'users', 'course_id');
$hasPriceHistoryTbl  = pepp_fee_table_exists($pdo, 'pepp_course_price_history');

// ── AJAX: Course Price History (read-only, strictly scoped, zero student PII) ──
if (isset($_GET['action']) && $_GET['action'] === 'price_history') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    if ($finRestricted) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Access denied for restricted financial credentials.']);
        exit;
    }
    if (!$hasPriceHistoryTbl) {
        echo json_encode(['ok' => true, 'history' => [], 'notice' => 'Price history table not yet installed (Migration #74).']);
        exit;
    }
    try {
        $cid = isset($_GET['course_id']) ? (int)$_GET['course_id'] : 0;
        if ($cid > 0) {
            $st = $pdo->prepare("
                SELECT id, course_id, course_name, academic_year, previous_fee, new_fee,
                       change_type, effective_at, changed_by_username, reason, protected_students_count
                  FROM pepp_course_price_history
                 WHERE course_id = ?
                 ORDER BY effective_at DESC, id DESC
                 LIMIT 200
            ");
            $st->execute([$cid]);
        } else {
            $st = $pdo->query("
                SELECT id, course_id, course_name, academic_year, previous_fee, new_fee,
                       change_type, effective_at, changed_by_username, reason, protected_students_count
                  FROM pepp_course_price_history
                 ORDER BY effective_at DESC, id DESC
                 LIMIT 200
            ");
        }
        echo json_encode(['ok' => true, 'history' => $st ? $st->fetchAll(PDO::FETCH_ASSOC) : []]);
    } catch (Throwable $e) {
        error_log('Course price history AJAX: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Could not load price history.']);
    }
    exit;
}

$success_message = '';
$error_message   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $error_message = 'Security token mismatch. Please retry.';
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'add_course') {
                if (!$canEditCourse) {
                    $error_message = 'Access Denied: You do not have permission to add courses.';
                } else {
                    $name = trim($_POST['course_name'] ?? '');
                    $code = trim($_POST['course_code'] ?? '');
                    $year = trim($_POST['academic_year'] ?? '');
                    $type = in_array($_POST['course_type'] ?? '', ['UG', 'PG', 'NCET', 'NET', 'KESA'], true) ? $_POST['course_type'] : 'UG';

                    $rawFee = $_POST['total_fee'] ?? '0';
                    $feePaise = ($finRestricted || !$canManageFees)
                        ? 0
                        : pepp_parse_non_negative_paise($rawFee, 'Course fee');

                    if (!$canManageFees && !$finRestricted && trim((string)$rawFee) !== '' && pepp_parse_non_negative_paise($rawFee, 'Course fee') > 0) {
                        $error_message = 'Access Denied: You do not have authority to set catalogue course fees. Request catalogue fee permission or ask Super Admin.';
                    } elseif ($name === '') {
                        $error_message = 'Course name is required.';
                    } elseif ($year === '') {
                        $error_message = 'Academic year is required.';
                    } else {
                        $stmt = $pdo->prepare("SELECT COUNT(*) FROM pepp_courses WHERE course_name = ? AND academic_year = ?");
                        $stmt->execute([$name, $year]);
                        if ((int)$stmt->fetchColumn() > 0) {
                            $error_message = 'A course with this name already exists for that academic year.';
                        } else {
                            $nowSql = pepp_fee_now_sql($pdo);
                            $pdo->beginTransaction();
                            $stmt = $pdo->prepare("INSERT INTO pepp_courses (course_name, course_code, academic_year, total_fee, course_type, status, created_at) VALUES (?, ?, ?, ?, ?, 'active', {$nowSql})");
                            $stmt->execute([$name, $code, $year, pepp_paise_to_decimal_str($feePaise), $type]);
                            $newCourseId = (int)$pdo->lastInsertId();

                            pepp_insert_course_price_history($pdo, [
                                'course_id'                => $newCourseId,
                                'course_name'              => $name,
                                'academic_year'            => $year,
                                'previous_fee_paise'       => null,
                                'new_fee_paise'            => $feePaise,
                                'change_type'              => 'initial_seed',
                                'admin_id'                 => $_SESSION['admin_id'] ?? null,
                                'admin_username'           => $admin_username,
                                'reason'                   => 'Course created in catalogue',
                                'protected_students_count' => 0,
                            ]);
                            $pdo->commit();
                            log_admin_activity($pdo, $admin_username, 'course_created', "Added course \"{$name}\" ({$year}) at catalogue fee " . pepp_format_paise_inr($feePaise, true));
                            $success_message = "Course \"{$name}\" added.";
                        }
                    }
                }
            } elseif ($action === 'update_course') {
                if (!$canEditCourse) {
                    $error_message = 'Access Denied: You do not have permission to edit courses.';
                } else {
                    $input = [
                        'course_id'            => (int)($_POST['course_id'] ?? 0),
                        'course_name'          => trim($_POST['course_name'] ?? ''),
                        'course_code'          => trim($_POST['course_code'] ?? ''),
                        'academic_year'        => trim($_POST['academic_year'] ?? ''),
                        'course_type'          => $_POST['course_type'] ?? 'UG',
                        'price_change_reason'  => $_POST['price_change_reason'] ?? '',
                        'confirm_price_change' => isset($_POST['confirm_price_change']) && $_POST['confirm_price_change'] === '1',
                    ];
                    if (!$finRestricted && $canManageFees && isset($_POST['total_fee'])) {
                        $input['total_fee'] = $_POST['total_fee'];
                    } elseif (!$finRestricted && !$canManageFees && isset($_POST['total_fee'])) {
                        // Pass submitted fee through so the service enforces strict denial if someone tampered with the disabled input
                        $input['total_fee'] = $_POST['total_fee'];
                    }

                    $res = pepp_update_catalogue_course_tx($pdo, $input, [
                        'admin_id'               => $_SESSION['admin_id'] ?? null,
                        'admin_username'         => $admin_username,
                        'can_manage_course_fees' => ($canManageFees && !$finRestricted),
                    ]);

                    if (!empty($res['fee_changed'])) {
                        $success_message = sprintf(
                            'Course updated. Catalogue fee changed from %s to %s for future registrations. %d existing student record(s) remain protected at their locked fee.',
                            pepp_format_paise_inr((int)$res['old_fee_paise'], true),
                            pepp_format_paise_inr((int)$res['new_fee_paise'], true),
                            (int)$res['protected_students_count']
                        );
                    } else {
                        $success_message = 'Course metadata updated (catalogue fee unchanged).';
                    }
                }
            } elseif ($action === 'toggle_status') {
                if (!$canEditCourse) {
                    $error_message = 'Access Denied: You do not have permission to change course status.';
                } else {
                    $id = (int)($_POST['course_id'] ?? 0);
                    $stmt = $pdo->prepare("UPDATE pepp_courses SET status = CASE WHEN status = 'active' THEN 'inactive' ELSE 'active' END WHERE id = ?");
                    $stmt->execute([$id]);
                    log_admin_activity($pdo, $admin_username, 'course_status_toggled', "Toggled active/inactive status for course ID #{$id}");
                    $success_message = 'Course status updated.';
                }
            } elseif ($action === 'delete_course') {
                if (!can_delete()) {
                    $error_message = 'Only the Super Admin can delete courses. You can set the course inactive instead.';
                } else {
                    $id = (int)($_POST['course_id'] ?? 0);
                    $cStmt = $pdo->prepare("SELECT id, course_name, academic_year FROM pepp_courses WHERE id = ? LIMIT 1");
                    $cStmt->execute([$id]);
                    $cRow = $cStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$cRow) {
                        $error_message = 'Course not found.';
                    } else {
                        if ($hasCourseIdCol) {
                            $stmt = $pdo->prepare("
                                SELECT COUNT(*) FROM users
                                 WHERE course_id = ?
                                    OR (course_id IS NULL AND pepp_course = ? AND (? = 'All years' OR pepp_academic_year = ?))
                            ");
                            $stmt->execute([$id, $cRow['course_name'], $cRow['academic_year'], $cRow['academic_year']]);
                        } else {
                            $stmt = $pdo->prepare("
                                SELECT COUNT(*) FROM users
                                 WHERE pepp_course = ? AND (? = 'All years' OR pepp_academic_year = ?)
                            ");
                            $stmt->execute([$cRow['course_name'], $cRow['academic_year'], $cRow['academic_year']]);
                        }
                        $enrolled = (int)$stmt->fetchColumn();
                        if ($enrolled > 0) {
                            $error_message = "Cannot delete: {$enrolled} student record(s) are linked to this course. Set it inactive instead.";
                        } else {
                            $pdo->prepare("DELETE FROM pepp_courses WHERE id = ?")->execute([$id]);
                            log_admin_activity($pdo, $admin_username, 'course_deleted', "Deleted course \"{$cRow['course_name']}\" ({$cRow['academic_year']}, #{$id})");
                            $success_message = 'Course deleted.';
                        }
                    }
                }
            }
        } catch (InvalidArgumentException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error_message = $e->getMessage();
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error_message = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Course mgmt: ' . $e->getMessage());
            $error_message = 'Database error while saving changes.';
        }
    }
}

// ── Data ────────────────────────────────────────────────────────
$courses = [];
try {
    $studentCountSubquery = $hasCourseIdCol
        ? "(SELECT COUNT(*) FROM users u WHERE (u.course_id = pc.id OR (u.course_id IS NULL AND u.pepp_course = pc.course_name AND (pc.academic_year = 'All years' OR u.pepp_academic_year = pc.academic_year))) AND u.status = 'approved')"
        : "(SELECT COUNT(*) FROM users u WHERE u.pepp_course = pc.course_name AND (pc.academic_year = 'All years' OR u.pepp_academic_year = pc.academic_year) AND u.status = 'approved')";
    $allStudentsSubquery = $hasCourseIdCol
        ? "(SELECT COUNT(*) FROM users u WHERE (u.course_id = pc.id OR (u.course_id IS NULL AND u.pepp_course = pc.course_name AND (pc.academic_year = 'All years' OR u.pepp_academic_year = pc.academic_year))))"
        : "(SELECT COUNT(*) FROM users u WHERE u.pepp_course = pc.course_name AND (pc.academic_year = 'All years' OR u.pepp_academic_year = pc.academic_year))";
    $historyCountSubquery = $hasPriceHistoryTbl
        ? "(SELECT COUNT(*) FROM pepp_course_price_history h WHERE h.course_id = pc.id)"
        : "0";

    $courses = $pdo->query("
        SELECT pc.*,
               {$studentCountSubquery} AS student_count,
               {$allStudentsSubquery} AS total_linked_students,
               {$historyCountSubquery} AS price_history_count
        FROM pepp_courses pc
        ORDER BY pc.academic_year DESC, pc.course_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Course list: ' . $e->getMessage());
    $error_message = $error_message ?: 'Could not load courses.';
}
try {
    $years = $pdo->query("SELECT year FROM academic_years ORDER BY start_date DESC")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $years = [];
}
if (empty($years)) {
    $years = [date('Y') . '-' . substr((string)(date('Y') + 1), 2)];
}

$active_total = count(array_filter($courses, function ($c) { return $c['status'] === 'active'; }));
$total_price_revisions = 0;
foreach ($courses as $c) {
    $total_price_revisions += (int)($c['price_history_count'] ?? 0);
}

$active_page = 'courses';
$page_title  = 'Course Management';
$page_sub    = 'Catalogue pricing for new registrations, with immutable historical student fee protection';
include 'includes/admin_nav.php';
?>

<?php if ($success_message): ?><div class="alert alert-success"><i class="fas fa-circle-check"></i><span><?php echo e($success_message); ?></span></div><?php endif; ?>
<?php if ($error_message):   ?><div class="alert alert-error"><i class="fas fa-triangle-exclamation"></i><span><?php echo e($error_message); ?></span></div><?php endif; ?>

<?php if ($uiProtectionEnabled): ?>
<div class="alert alert-info fee-protection-banner" style="display:flex; align-items:flex-start; justify-content:space-between; gap:12px; flex-wrap:wrap;">
    <div style="display:flex; align-items:flex-start; gap:10px; flex:1; min-width:260px;">
        <i class="fas fa-shield-halved" style="margin-top:2px;"></i>
        <span>
            <strong>Historical Course Fee Protection Active:</strong>
            Updating a catalogue fee applies <strong>only to future registrations</strong> (while honoring active 30-minute signed quotes already displayed to applicants). Existing pending and approved students remain locked at their enrolled course fee.
            <?php if (!$canManageFees): ?>
                <br><em style="font-size:.82rem;">Your account can update course metadata, while catalogue fee edits require delegated <strong>Catalogue Course Fee Authority</strong> from Super Admin.</em>
            <?php endif; ?>
        </span>
    </div>
    <?php if (!$finRestricted): ?>
    <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
        <button type="button" class="btn btn-sm btn-outline" onclick="openPriceHistory(0, 'All Courses')"><i class="fas fa-clock-rotate-left"></i> Price History</button>
        <?php if (is_super_admin() || can_access('fee-reconciliation') || $canManageFees): ?>
        <a href="fee-reconciliation.php" class="btn btn-sm btn-outline"><i class="fas fa-scale-balanced"></i> Fee Reconciliation</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Total Courses</span><span class="stat-icon blue"><i class="fas fa-book-open"></i></span></div>
        <div class="stat-value"><?php echo count($courses); ?></div>
        <div class="stat-hint"><?php echo $active_total; ?> active</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Academic Years</span><span class="stat-icon violet"><i class="fas fa-calendar-days"></i></span></div>
        <div class="stat-value"><?php echo count($years); ?></div>
        <div class="stat-hint">Manage in <a href="settings.php">Settings</a></div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Fee Authority</span><span class="stat-icon <?php echo $canManageFees ? 'green' : 'amber'; ?>"><i class="fas fa-<?php echo $canManageFees ? 'user-shield' : 'lock'; ?>"></i></span></div>
        <div class="stat-value" style="font-size:1.15rem;"><?php echo $canManageFees ? 'Authorized' : 'Metadata Only'; ?></div>
        <div class="stat-hint"><?php echo $hasPriceHistoryTbl ? ($total_price_revisions . ' price history record(s)') : 'Run Migration #74 for history'; ?></div>
    </div>
</div>

<!-- ── ADD COURSE ── -->
<?php if ($canEditCourse): ?>
<div class="panel">
    <div class="panel-head"><span class="head-icon"><i class="fas fa-plus"></i></span><h2>Add Course</h2></div>
    <div class="panel-body">
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="add_course">
            <div class="form-grid">
                <div class="field"><label>Course Name <span class="req">*</span></label><input type="text" name="course_name" required placeholder="e.g. MA/MSc Psychology (Premium)"></div>
                <div class="field"><label>Course Code</label><input type="text" name="course_code" placeholder="e.g. PSY-PRM"></div>
                <div class="field"><label>Type</label>
                    <select name="course_type"><?php foreach (['UG','PG','NCET','NET','KESA'] as $t) echo "<option>$t</option>"; ?></select></div>
                <div class="field"><label>Academic Year</label>
                    <select name="academic_year"><option value="All years">All years</option><?php foreach ($years as $y) echo '<option>' . e($y) . '</option>'; ?></select></div>
                <?php if ($finRestricted): ?>
                    <div class="field"><label>Catalogue Fee (₹)</label><input type="text" disabled value="***" style="cursor:not-allowed; opacity:.7;"></div>
                <?php elseif (!$canManageFees): ?>
                    <div class="field">
                        <label>Catalogue Fee (₹) <span class="badge gray" style="font-size:.65rem;">Locked</span></label>
                        <input type="number" disabled value="0" style="cursor:not-allowed; opacity:.7;">
                        <small class="cell-sub">Requires Catalogue Course Fee Authority to set fees.</small>
                    </div>
                <?php else: ?>
                    <div class="field"><label>Catalogue Fee (₹)</label><input type="number" name="total_fee" min="0" step="0.01" value="0"></div>
                <?php endif; ?>
            </div>
            <div style="display:flex; justify-content:flex-end; margin-top:14px;">
                <button type="submit" class="btn btn-primary"><i class="fas fa-plus"></i> Add Course</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ── COURSE LIST ── -->
<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-list"></i></span>
        <h2>Courses (<?php echo count($courses); ?>)</h2>
        <?php if (!$finRestricted && $hasPriceHistoryTbl): ?>
        <div class="head-right">
            <button type="button" class="btn btn-sm btn-outline" onclick="openPriceHistory(0, 'All Courses')"><i class="fas fa-clock-rotate-left"></i> All Price History</button>
        </div>
        <?php endif; ?>
    </div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($courses)): ?>
            <div class="empty-state"><i class="fas fa-book-open"></i><p>No courses yet - add the first one above.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>Course</th><th>Type</th><th>Year</th><th>Current Catalogue Fee</th><th>Protected Students</th><th>Status</th><th style="text-align:right;">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($courses as $c): ?>
                <tr>
                    <td>
                        <div class="cell-main"><?php echo e($c['course_name']); ?></div>
                        <?php if ($c['course_code']): ?><div class="cell-sub"><?php echo e($c['course_code']); ?></div><?php endif; ?>
                    </td>
                    <td><span class="badge violet"><?php echo e($c['course_type']); ?></span></td>
                    <td class="cell-sub"><?php echo e($c['academic_year']); ?></td>
                    <td class="cell-main"><?php echo format_financial($c['total_fee'], 0); ?></td>
                    <td>
                        <?php if ((int)$c['student_count'] > 0): ?>
                            <span class="badge blue" title="Approved students linked to this course"><?php echo (int)$c['student_count']; ?> approved</span>
                        <?php else: ?><span class="cell-sub">0 approved</span><?php endif; ?>
                        <?php $pendingDiff = max(0, (int)$c['total_linked_students'] - (int)$c['student_count']); ?>
                        <?php if ($pendingDiff > 0): ?>
                            <div class="cell-sub" style="margin-top:2px;">+ <?php echo $pendingDiff; ?> other</div>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge <?php echo $c['status'] === 'active' ? 'green' : 'gray'; ?>"><?php echo ucfirst($c['status']); ?></span></td>
                    <td style="text-align:right; white-space:nowrap;">
                        <?php if (!$finRestricted && $hasPriceHistoryTbl): ?>
                        <button type="button" class="btn btn-sm btn-outline" title="View price history" onclick='openPriceHistory(<?php echo (int)$c["id"]; ?>, <?php echo json_encode($c["course_name"] . " (" . $c["academic_year"] . ")", JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                            <i class="fas fa-clock-rotate-left"></i>
                        </button>
                        <?php endif; ?>
                        <?php if ($canEditCourse): ?>
                        <button type="button" class="btn btn-sm btn-outline" title="Edit course" onclick='openEdit(<?php echo json_encode([
                            "id" => (int)$c["id"],
                            "name" => $c["course_name"],
                            "code" => (string)$c["course_code"],
                            "year" => $c["academic_year"],
                            "fee" => (float)$c["total_fee"],
                            "type" => $c["course_type"],
                            "students" => (int)$c["total_linked_students"],
                        ], JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'><i class="fas fa-pen"></i></button>
                        <form method="POST" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="toggle_status">
                            <input type="hidden" name="course_id" value="<?php echo (int)$c['id']; ?>">
                            <button type="submit" class="btn btn-sm <?php echo $c['status'] === 'active' ? 'btn-soft-amber' : 'btn-soft-green'; ?>" title="<?php echo $c['status'] === 'active' ? 'Deactivate' : 'Activate'; ?>">
                                <i class="fas fa-power-off"></i>
                            </button>
                        </form>
                        <?php endif; ?>
                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this course? Only possible when no students are linked.');">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="delete_course">
                            <input type="hidden" name="course_id" value="<?php echo (int)$c['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-soft-red" <?php echo !can_delete() ? 'disabled title="Super Admin only"' : ((int)$c['total_linked_students'] > 0 ? 'disabled title="Students linked - set inactive instead"' : ''); ?>><i class="fas fa-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- ── EDIT COURSE MODAL ── -->
<div class="modal-backdrop" id="edit-modal">
    <div class="modal" style="max-width:580px;">
        <div class="modal-head">
            <h3><i class="fas fa-pen" style="color:var(--accent);"></i> Edit Course</h3>
            <button type="button" class="modal-close" onclick="closeModal('edit-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <form method="POST" id="edit-course-form" onsubmit="return validateCourseEditForm()">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="update_course">
            <input type="hidden" name="course_id" id="ed-id">
            <div class="modal-body" style="max-height:72vh; overflow-y:auto;">
                <div class="form-grid">
                    <div class="field full"><label>Course Name <span class="req">*</span></label><input type="text" name="course_name" id="ed-name" required></div>
                    <div class="field"><label>Code</label><input type="text" name="course_code" id="ed-code"></div>
                    <div class="field"><label>Type</label>
                        <select name="course_type" id="ed-type"><?php foreach (['UG','PG','NCET','NET','KESA'] as $t) echo "<option>$t</option>"; ?></select></div>
                    <div class="field"><label>Academic Year</label>
                        <select name="academic_year" id="ed-year"><option value="All years">All years</option><?php foreach ($years as $y) echo '<option>' . e($y) . '</option>'; ?></select></div>
                    <div class="field">
                        <label>Current Catalogue Fee</label>
                        <input type="text" id="ed-current-fee-display" readonly style="opacity:.85; font-weight:700; cursor:default;">
                    </div>
                    <?php if ($finRestricted): ?>
                        <div class="field"><label>Proposed New Fee (₹)</label><input type="text" disabled value="***" style="cursor:not-allowed; opacity:.7;"></div>
                    <?php elseif (!$canManageFees): ?>
                        <div class="field">
                            <label>Proposed New Fee (₹) <span class="badge gray" style="font-size:.65rem;">Protected</span></label>
                            <input type="number" id="ed-fee-locked" disabled step="0.01" style="cursor:not-allowed; opacity:.7;">
                            <small class="cell-sub">Only Super Admin or delegated fee managers may change fees.</small>
                        </div>
                    <?php else: ?>
                        <div class="field">
                            <label>Proposed New Fee (₹)</label>
                            <input type="number" name="total_fee" id="ed-fee" min="0" step="0.01" oninput="onEditFeeInput()">
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Dynamic Fee Change Audit & Confirmation Block (shown ONLY when fee changes) -->
                <?php if ($canManageFees && !$finRestricted): ?>
                <div id="ed-fee-change-panel" class="fee-change-confirm-box" style="display:none; margin-top:14px;">
                    <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap; margin-bottom:8px;">
                        <strong style="font-size:.86rem;"><i class="fas fa-indian-rupee-sign"></i> Catalogue Fee Change Summary</strong>
                        <span id="ed-fee-delta-badge" class="badge amber"></span>
                    </div>
                    <div style="font-size:.82rem; line-height:1.5; margin-bottom:10px;">
                        <?php if ($uiProtectionEnabled): ?>
                        <div class="fee-protection-pill" style="margin-bottom:8px;">
                            <i class="fas fa-shield-halved"></i>
                            <span>
                                <strong><span id="ed-protected-count">0</span> existing student(s) remain locked at their enrolled fee.</strong>
                                This change applies strictly to new registrations (valid 30-minute registration quotes already open will still be honored).
                            </span>
                        </div>
                        <?php else: ?>
                        <div class="cell-sub" style="margin-bottom:8px;">
                            <i class="fas fa-circle-info"></i> Existing students linked to this course: <strong id="ed-protected-count">0</strong>. Complete Migration #74 &amp; backfill before enabling the protection notice flag.
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="field" style="margin-bottom:10px;">
                        <label for="ed-price-reason">Reason for Fee Change <span class="req">*</span></label>
                        <textarea name="price_change_reason" id="ed-price-reason" rows="2" maxlength="500" placeholder="e.g. Updated fee revision for 2026-27 Phase 2 intake (min 5 characters)"></textarea>
                    </div>
                    <label style="display:flex; align-items:flex-start; gap:8px; font-size:.82rem; cursor:pointer; font-weight:600;">
                        <input type="checkbox" name="confirm_price_change" id="ed-confirm-price" value="1" style="margin-top:3px; width:16px; height:16px; accent-color:var(--accent);">
                        <span>I confirm this catalogue fee change is for future registrations only and will be recorded in the permanent Price History audit log.</span>
                    </label>
                </div>
                <?php endif; ?>

                <div class="alert alert-info" style="margin-top:12px; margin-bottom:0;">
                    <i class="fas fa-circle-info"></i>
                    <span>Renaming a course updates only students linked to this exact course &amp; academic year (never across unrelated years).</span>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal('edit-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Course</button>
            </div>
        </form>
    </div>
</div>

<!-- ── PRICE HISTORY MODAL ── -->
<div class="modal-backdrop" id="price-history-modal">
    <div class="modal" style="max-width:960px; width:94vw;">
        <div class="modal-head">
            <h3><i class="fas fa-clock-rotate-left" style="color:var(--accent);"></i> Catalogue Price History — <span id="ph-title">All Courses</span></h3>
            <button type="button" class="modal-close" onclick="closeModal('price-history-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <div class="modal-body" style="max-height:70vh; overflow-y:auto;">
            <div id="ph-loading" class="cell-sub" style="padding:20px; text-align:center;"><i class="fas fa-spinner fa-spin"></i> Loading price history…</div>
            <div id="ph-content" style="display:none;"></div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn btn-outline" onclick="closeModal('price-history-modal')">Close</button>
        </div>
    </div>
</div>

<?php
ob_start();
?>
<script>
let currentEditingCourse = null;

function formatInrClient(val) {
    const num = Number(val || 0);
    return '₹' + num.toLocaleString('en-IN', { minimumFractionDigits: num % 1 === 0 ? 0 : 2, maximumFractionDigits: 2 });
}

function openEdit(c) {
    currentEditingCourse = c;
    document.getElementById('ed-id').value = c.id;
    document.getElementById('ed-name').value = c.name;
    document.getElementById('ed-code').value = c.code;
    document.getElementById('ed-type').value = c.type;
    document.getElementById('ed-year').value = c.year;

    const curDisp = document.getElementById('ed-current-fee-display');
    if (curDisp) curDisp.value = <?php echo $finRestricted ? "'***'" : "formatInrClient(c.fee)"; ?>;

    const edFee = document.getElementById('ed-fee');
    if (edFee) edFee.value = Number(c.fee || 0).toFixed(2).replace(/\.00$/, '');
    const edFeeLocked = document.getElementById('ed-fee-locked');
    if (edFeeLocked) edFeeLocked.value = Number(c.fee || 0).toFixed(2).replace(/\.00$/, '');

    const prot = document.getElementById('ed-protected-count');
    if (prot) prot.textContent = String(c.students || 0);

    const reasonEl = document.getElementById('ed-price-reason');
    if (reasonEl) { reasonEl.value = ''; reasonEl.required = false; }
    const confirmEl = document.getElementById('ed-confirm-price');
    if (confirmEl) { confirmEl.checked = false; confirmEl.required = false; }

    onEditFeeInput();
    openModal('edit-modal');
}

function onEditFeeInput() {
    const edFee = document.getElementById('ed-fee');
    const panel = document.getElementById('ed-fee-change-panel');
    if (!edFee || !panel || !currentEditingCourse) return;

    const oldPaise = Math.round(Number(currentEditingCourse.fee || 0) * 100);
    const newVal = edFee.value === '' ? Number(currentEditingCourse.fee || 0) : Number(edFee.value);
    const newPaise = isNaN(newVal) ? oldPaise : Math.round(newVal * 100);
    const changed = (newPaise !== oldPaise);

    panel.style.display = changed ? 'block' : 'none';
    const reasonEl = document.getElementById('ed-price-reason');
    const confirmEl = document.getElementById('ed-confirm-price');
    if (reasonEl) reasonEl.required = changed;
    if (confirmEl) confirmEl.required = changed;

    if (changed) {
        const diff = (newPaise - oldPaise) / 100;
        const badge = document.getElementById('ed-fee-delta-badge');
        if (badge) {
            badge.className = 'badge ' + (diff > 0 ? 'amber' : 'blue');
            badge.textContent = (diff > 0 ? '+' : '-') + formatInrClient(Math.abs(diff)) + ' (' + formatInrClient(oldPaise / 100) + ' → ' + formatInrClient(newPaise / 100) + ')';
        }
    }
}

function validateCourseEditForm() {
    const edFee = document.getElementById('ed-fee');
    if (!edFee || !currentEditingCourse) return true;
    const oldPaise = Math.round(Number(currentEditingCourse.fee || 0) * 100);
    const newPaise = Math.round(Number(edFee.value || 0) * 100);
    if (newPaise !== oldPaise) {
        const reason = (document.getElementById('ed-price-reason')?.value || '').trim();
        const confirmed = document.getElementById('ed-confirm-price')?.checked;
        if (reason.length < 5) {
            alert('Please enter a reason (at least 5 characters) for changing the catalogue fee.');
            return false;
        }
        if (!confirmed) {
            alert('Please tick the confirmation checkbox before saving a catalogue fee change.');
            return false;
        }
        return confirm(
            'Confirm catalogue fee update for "' + currentEditingCourse.name + '":\n' +
            formatInrClient(oldPaise / 100) + ' → ' + formatInrClient(newPaise / 100) + '\n\n' +
            'Existing students (' + (currentEditingCourse.students || 0) + ') will remain protected at their locked fee.'
        );
    }
    return true;
}

function escapeHtmlSafe(str) {
    return String(str == null ? '' : str)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

function openPriceHistory(courseId, title) {
    document.getElementById('ph-title').textContent = title || 'All Courses';
    document.getElementById('ph-loading').style.display = 'block';
    document.getElementById('ph-content').style.display = 'none';
    openModal('price-history-modal');

    fetch('course-management.php?action=price_history&course_id=' + encodeURIComponent(courseId))
        .then(r => r.json())
        .then(data => {
            document.getElementById('ph-loading').style.display = 'none';
            const box = document.getElementById('ph-content');
            box.style.display = 'block';
            if (!data.ok) {
                box.innerHTML = '<div class="alert alert-error"><i class="fas fa-triangle-exclamation"></i><span>' + escapeHtmlSafe(data.error || 'Failed to load history.') + '</span></div>';
                return;
            }
            const rows = data.history || [];
            if (rows.length === 0) {
                box.innerHTML = '<div class="empty-state"><i class="fas fa-clock-rotate-left"></i><p>' + escapeHtmlSafe(data.notice || 'No price history records yet for this selection.') + '</p></div>';
                return;
            }
            let html = '<div class="table-wrap"><table class="data-table"><thead><tr><th>Effective At</th><th>Course</th><th>Change</th><th>Type</th><th>Protected</th><th>By &amp; Reason</th></tr></thead><tbody>';
            rows.forEach(h => {
                const prevStr = h.previous_fee === null ? '<em>Initial</em>' : formatInrClient(h.previous_fee);
                const newStr  = formatInrClient(h.new_fee);
                const badgeCls = h.change_type === 'increase' ? 'amber' : (h.change_type === 'decrease' ? 'blue' : 'gray');
                html += '<tr>'
                    + '<td class="cell-sub" style="white-space:nowrap;">' + escapeHtmlSafe(h.effective_at) + '</td>'
                    + '<td><div class="cell-main">' + escapeHtmlSafe(h.course_name) + '</div><div class="cell-sub">' + escapeHtmlSafe(h.academic_year) + '</div></td>'
                    + '<td style="white-space:nowrap;">' + prevStr + ' &rarr; <strong>' + newStr + '</strong></td>'
                    + '<td><span class="badge ' + badgeCls + '">' + escapeHtmlSafe(h.change_type) + '</span></td>'
                    + '<td class="cell-sub">' + escapeHtmlSafe(h.protected_students_count) + '</td>'
                    + '<td style="white-space:normal; word-break:break-word; min-width:190px; max-width:280px;"><div class="cell-main" style="font-size:.8rem;">' + escapeHtmlSafe(h.changed_by_username) + '</div><div class="cell-sub" style="white-space:normal; word-break:break-word;">' + escapeHtmlSafe(h.reason || '—') + '</div></td>'
                    + '</tr>';
            });
            html += '</tbody></table></div>';
            box.innerHTML = html;
        })
        .catch(() => {
            document.getElementById('ph-loading').style.display = 'none';
            const box = document.getElementById('ph-content');
            box.style.display = 'block';
            box.innerHTML = '<div class="alert alert-error"><i class="fas fa-triangle-exclamation"></i><span>Network error while loading price history.</span></div>';
        });
}
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
?>
