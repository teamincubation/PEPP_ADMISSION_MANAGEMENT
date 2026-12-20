<?php
require_once 'includes/auth.php';
require_once 'config/database.php';
require_once 'includes/fee_service.php';
if (!can_access('approvals') && !can_access('students') && !can_access('onboarding') && !can_access('installments')) {
    require_permission('approvals');
}

/* View + edit a registration before approval.
   Linked from: student-approval.php (and dashboard recent registrations). */

$student_id = trim($_GET['id'] ?? '');
if ($student_id === '') {
    header('Location: student-approval.php');
    exit();
}

$message = '';
$error   = '';

// Fetch student first
try {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ?");
    $stmt->execute([$student_id]);
    $student = $stmt->fetch();
} catch (Exception $e) {
    $student = null;
}

if (!$student) {
    $active_page = 'approvals';
    $page_title  = 'Registration Details';
    $page_sub    = '';
    include 'includes/admin_nav.php';
    echo '<div class="alert alert-error"><i class="fas fa-triangle-exclamation"></i><span>Student not found.</span></div>';
    echo '<a class="btn btn-outline" href="student-approval.php"><i class="fas fa-arrow-left"></i> Back to Approvals</a>';
    include 'includes/admin_footer.php';
    exit();
}

// ── Handle update (whitelisted fields, CSRF, audit) ─────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } else {
        try {
            $updateFields = [
                'name', 'gender', 'date_of_birth', 'whatsapp_country_code', 'whatsapp_number',
                'mobile_same_as_whatsapp', 'mobile_number', 'emergency_contact', 'email',
                'college_school', 'course', 'university_board', 'remaining_semesters',
                'postal_address', 'postal_pincode', 'state', 'district', 'place_post_office',
                'pepp_course', 'pepp_academic_year', 'paid_amount', 'paid_date',
                'instagram_id', 'how_know_pepp'
            ];
            $set = [];
            $vals = [];
            $changed = [];
            foreach ($updateFields as $field) {
                if (!isset($_POST[$field])) continue;
                $value = is_array($_POST[$field]) ? implode(',', $_POST[$field]) : trim($_POST[$field]);
                if (!is_super_admin() && ($admin_credential_visibility === 'hide' || $admin_credential_visibility === 'mask')) {
                    if (in_array($field, ['email', 'whatsapp_number', 'mobile_number', 'postal_address'], true)) {
                        if (strpos($value, '*') !== false || preg_match('/^[x\s@.]+$/i', $value) || strpos($value, '<span') !== false) {
                            continue;
                        }
                    }
                }
                $set[]  = "$field = ?";
                $vals[] = $value;
                if ((string)$student[$field] !== (string)$value) $changed[] = $field;
            }

            require_once 'includes/file_helper.php';
            // Handle Photo Upload
            if (!empty($_FILES['user_photo']['name']) && $_FILES['user_photo']['error'] === UPLOAD_ERR_OK) {
                $new_photo = handle_file_upload_with_replace('user_photo', 'photos', $student['user_photo'], ['jpg', 'jpeg', 'png', 'gif', 'webp']);
                if ($new_photo) {
                    $set[] = "user_photo = ?";
                    $vals[] = $new_photo;
                    $changed[] = 'user_photo';
                }
            }
            
            // Handle Screenshot Upload
            if (!empty($_FILES['payment_screenshot']['name']) && $_FILES['payment_screenshot']['error'] === UPLOAD_ERR_OK) {
                $new_screenshot = handle_file_upload_with_replace('payment_screenshot', 'screenshots', $student['payment_screenshot'], ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf']);
                if ($new_screenshot) {
                    $set[] = "payment_screenshot = ?";
                    $vals[] = $new_screenshot;
                    $changed[] = 'payment_screenshot';
                }
            }

            if ($set) {
                $courseChanged = in_array('pepp_course', $changed, true) || in_array('pepp_academic_year', $changed, true);
                $hasSnapshotSchema = pepp_fee_column_exists($pdo, 'users', 'course_fee_snapshot');
                $newCourseRow = null;
                $oldSnapPaise = ($hasSnapshotSchema && isset($student['course_fee_snapshot']) && $student['course_fee_snapshot'] !== null && $student['course_fee_snapshot'] !== '')
                    ? pepp_rupees_to_paise($student['course_fee_snapshot'])
                    : null;
                $newSnapPaise = $oldSnapPaise;

                if ($courseChanged && $hasSnapshotSchema) {
                    $targetCourseName = trim((string)($_POST['pepp_course'] ?? $student['pepp_course']));
                    $targetYear       = trim((string)($_POST['pepp_academic_year'] ?? $student['pepp_academic_year']));
                    $newCourseRow     = pepp_resolve_course($pdo, null, $targetCourseName, $targetYear);
                    $feePolicy        = $_POST['fee_change_policy'] ?? '';
                    $policyReason     = trim((string)($_POST['course_change_reason'] ?? ''));

                    if (!in_array($feePolicy, ['keep_locked_fee', 'relock_to_new_course_catalogue'], true)) {
                        throw new RuntimeException('Changing course or academic year before approval requires choosing whether to keep the locked fee or re-lock to the new course catalogue fee.');
                    }
                    if (mb_strlen($policyReason) < 5) {
                        throw new RuntimeException('Please provide a reason (at least 5 characters) when changing course or academic year before approval.');
                    }

                    $set[]  = 'course_id = ?';
                    $vals[] = $newCourseRow ? (int)$newCourseRow['id'] : null;

                    if ($feePolicy === 'relock_to_new_course_catalogue') {
                        if (!$newCourseRow) {
                            throw new RuntimeException('Could not resolve the new course in the catalogue to re-lock its fee.');
                        }
                        $newSnapPaise = pepp_rupees_to_paise($newCourseRow['total_fee']);
                        $set[]  = 'course_fee_snapshot = ?';
                        $vals[] = pepp_paise_to_decimal_str($newSnapPaise);
                        $set[]  = 'course_fee_locked_at = ' . pepp_fee_now_sql($pdo);
                        $set[]  = 'course_fee_source = ?';
                        $vals[] = 'admin_revision';
                        $set[]  = 'fee_review_required = 0';
                        $set[]  = 'fee_review_reason = NULL';
                        $changed[] = 'course_fee_snapshot';
                    }
                }

                $pdo->beginTransaction();
                $vals[] = $student_id;
                $stmt = $pdo->prepare("UPDATE users SET " . implode(', ', $set) . " WHERE user_id = ?");
                $stmt->execute($vals);

                if ($courseChanged && $hasSnapshotSchema) {
                    pepp_insert_student_fee_revision($pdo, [
                        'user_id'                 => $student_id,
                        'revision_type'           => 'pending_course_change',
                        'old_course_id'           => $student['course_id'] ?? null,
                        'new_course_id'           => $newCourseRow ? (int)$newCourseRow['id'] : null,
                        'old_course_fee_snapshot' => $oldSnapPaise,
                        'new_course_fee_snapshot' => $newSnapPaise,
                        'reason'                  => trim((string)($_POST['course_change_reason'] ?? 'Pending course/year updated')) . ' [Policy: ' . ($_POST['fee_change_policy'] ?? '') . ']',
                        'admin_id'                => $_SESSION['admin_id'] ?? null,
                        'admin_username'          => $admin_username,
                    ]);
                }
                $pdo->commit();

                if (in_array('whatsapp_number', $changed, true) || in_array('whatsapp_country_code', $changed, true)) {
                    try {
                        require_once 'includes/communication/CommunicationEngine.php';
                        $commEngine = CommunicationEngine::getInstance($pdo);
                        $commEngine->syncStudentQueueOnNumberChange($student_id, $_POST['whatsapp_country_code'] ?? '', $_POST['whatsapp_number'] ?? '');
                    } catch (Exception $syncEx) {
                        error_log("Queue number sync error before approval: " . $syncEx->getMessage());
                    }
                }

                $message = 'Student details updated successfully.';
                if ($changed) {
                    track_record($pdo, $student_id, 'registration_edited',
                        'Fields changed before approval: ' . implode(', ', $changed), $admin_username);
                }
                // Refresh
                $stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ?");
                $stmt->execute([$student_id]);
                $student = $stmt->fetch();
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Registration edit: ' . $e->getMessage());
            $error = $e->getMessage();
        }
    }
}

// Course options
try {
    $courses = $pdo->query("SELECT course_name, total_fee, academic_year FROM pepp_courses WHERE status = 'active' ORDER BY course_name")->fetchAll();
} catch (Exception $e) { $courses = []; }
try {
    $years = $pdo->query("SELECT year FROM academic_years ORDER BY start_date DESC")->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) { $years = []; }

$fin = pepp_resolve_student_financials($pdo, $student, []);
$status_badge = $student['status'] === 'approved' ? 'green' : ($student['status'] === 'rejected' ? 'red' : 'amber');
$selected_semesters = array_filter(array_map('trim', explode(',', (string)$student['remaining_semesters'])));
$all_semesters = ['1st Semester','2nd Semester','3rd Semester','4th Semester','5th Semester','6th Semester','7th Semester','8th Semester','Already Completed','Higher Secondary Student'];

$active_page = 'approvals';
$page_title  = 'Registration Details';
$page_sub    = $student['name'] . ' · ' . $student['user_id'];
include 'includes/admin_nav.php';
?>

<div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:18px;">
    <a class="btn btn-outline" href="student-approval.php"><i class="fas fa-arrow-left"></i> Back to Approvals</a>
    <?php if ($student['status'] === 'approved'): ?>
        <a class="btn btn-soft-violet" href="student-details.php?user_id=<?php echo urlencode($student['user_id']); ?>"><i class="fas fa-user"></i> Open Student Profile</a>
    <?php endif; ?>
    <?php 
    $cleanPhone = preg_replace('/\D/', '', $student['whatsapp_country_code'] . $student['whatsapp_number']);
    if (strlen($cleanPhone) === 10) { $cleanPhone = '91' . $cleanPhone; }
    if ($cleanPhone): 
        if (is_credential_restricted('students') && !can_admin_whatsapp_chat()): ?>
            <a class="btn btn-soft-green" href="javascript:void(0)" onclick="alert('Access to student WhatsApp chat is restricted.')" style="opacity:0.6; cursor:not-allowed;" title="WhatsApp chat denied"><i class="fab fa-whatsapp"></i> View Chat</a>
        <?php else: ?>
            <a class="btn btn-soft-green" href="https://wa.me/<?php echo $cleanPhone; ?>" target="_blank"><i class="fab fa-whatsapp"></i> View Chat</a>
        <?php endif; ?>
    <?php endif; ?>
    <span class="badge <?php echo $status_badge; ?>" style="align-self:center;">Status: <?php echo ucfirst($student['status']); ?></span>
</div>

<?php if ($message): ?><div class="alert alert-success"><i class="fas fa-circle-check"></i><span><?php echo e($message); ?></span></div><?php endif; ?>
<?php if ($error):   ?><div class="alert alert-error"><i class="fas fa-triangle-exclamation"></i><span><?php echo e($error); ?></span></div><?php endif; ?>

<!-- ── EDIT FORM ── -->
<form method="POST" enctype="multipart/form-data">
    <?php echo csrf_field(); ?>

    <!-- ── REGISTRATION PAYMENT (brought to top) ── -->
    <div class="panel">
        <div class="panel-head"><span class="head-icon" style="background:var(--amber-soft);color:var(--amber-ink);"><i class="fas fa-wallet"></i></span><h2>Registration Payment &amp; Locked Fee</h2></div>
        <div class="panel-body">
            <div class="alert <?php echo !empty($fin['fee_unresolved']) ? 'alert-warn' : 'alert-info'; ?>" style="margin-bottom:14px;">
                <i class="fas fa-<?php echo !empty($fin['fee_unresolved']) ? 'triangle-exclamation' : 'lock'; ?>"></i>
                <span>
                    <?php if (!empty($fin['fee_unresolved'])): ?>
                        <strong>Historical Course Fee Review Required:</strong> Locked fee snapshot is currently unresolved.
                        <?php if ($fin['catalogue_course_fee'] !== null && !is_credential_restricted('financials')): ?>
                            Current live catalogue fee (supporting reference only — not auto-accepted): <strong><?php echo format_financial($fin['catalogue_course_fee'], 2); ?></strong>.
                        <?php endif; ?>
                        <?php if (!empty($fin['fee_review_reason'])): ?><br><small><?php echo e($fin['fee_review_reason']); ?></small><?php endif; ?>
                    <?php else: ?>
                        <strong>Locked Registration Course Fee:</strong> <?php echo format_financial($fin['enrolled_gross_fee'] ?? 0, 2); ?>
                        <?php if (!empty($fin['course_fee_source'])): ?>
                            <span class="badge gray" style="margin-left:6px;"><?php echo e($fin['course_fee_source']); ?></span>
                        <?php endif; ?>
                        <?php if (!empty($fin['historical_price_protected']) && !is_credential_restricted('financials')): ?>
                            <span class="badge blue" style="margin-left:6px;">Current catalogue: <?php echo format_financial($fin['catalogue_course_fee'], 2); ?> (protected)</span>
                        <?php endif; ?>
                    <?php endif; ?>
                </span>
            </div>
            <div class="form-grid">
                <div class="field"><label>Paid Amount (₹)</label>
                    <input type="number" name="paid_amount" min="0" step="0.01" value="<?php echo e($student['paid_amount']); ?>"></div>
                <div class="field"><label>Paid Date</label>
                    <input type="date" name="paid_date" value="<?php echo e($student['paid_date']); ?>"></div>
            </div>
        </div>
    </div>

    <!-- ── PROOFS (moved inside form and updateable) ── -->
    <div class="panel">
        <div class="panel-head">
            <span class="head-icon"><i class="fas fa-images"></i></span>
            <h2>Uploaded Documents</h2>
        </div>
        <div class="panel-body" style="display:flex; gap:28px; flex-wrap:wrap;">
            <div>
                <div class="cell-sub" style="margin-bottom:6px; font-weight:700;">STUDENT PHOTO</div>
                <?php if (!empty($student['user_photo'])): ?>
                    <a href="<?php echo e($student['user_photo']); ?>" target="_blank">
                        <img class="student-photo" src="<?php echo e($student['user_photo']); ?>" alt="Student photo">
                    </a>
                <?php else: ?><span class="badge gray">Not uploaded</span><?php endif; ?>
                <div class="field" style="margin-top: 10px;">
                    <label style="font-size:0.8rem; font-weight:600;">Update Photo</label>
                    <input type="file" name="user_photo" accept="image/*">
                </div>
            </div>
            <div>
                <div class="cell-sub" style="margin-bottom:6px; font-weight:700;">PAYMENT SCREENSHOT</div>
                <?php if (!empty($student['payment_screenshot'])): ?>
                    <a href="<?php echo e($student['payment_screenshot']); ?>" target="_blank">
                        <img class="student-photo" src="<?php echo e($student['payment_screenshot']); ?>" alt="Payment screenshot">
                    </a>
                <?php else: ?><span class="badge gray">Not uploaded</span><?php endif; ?>
                <div class="field" style="margin-top: 10px;">
                    <label style="font-size:0.8rem; font-weight:600;">Update Screenshot</label>
                    <input type="file" name="payment_screenshot" accept="image/*,application/pdf">
                </div>
            </div>
            <div>
                <div class="cell-sub" style="margin-bottom:6px; font-weight:700;">REGISTRATION META</div>
                <div class="cell-sub">IP: <?php echo e($student['ip_address'] ?: '-'); ?></div>
                <div class="cell-sub">Submitted: <?php echo $student['submit_datetime'] ? date('d M Y, h:i A', strtotime($student['submit_datetime'])) : '-'; ?></div>
                <div class="cell-sub">Terms agreed: <?php echo e($student['terms_agreed']); ?></div>
                <?php if (!empty($student['referral_code'])): ?>
                    <div class="cell-sub" style="margin-top:6px;">Referral Applied: <span class="badge violet" style="font-size:0.75rem; padding: 2px 6px; display:inline-flex; align-items:center; gap:4px;"><i class="fas fa-gift"></i> <?php echo e($student['referral_code']); ?></span> (₹<?php echo number_format((float)$student['coupon_discount'], 0); ?> discount)</div>
                <?php elseif (!empty($student['applied_coupon'])): ?>
                    <div class="cell-sub" style="margin-top:6px;">Coupon Applied: <span class="badge green" style="font-size:0.75rem; padding: 2px 6px; display:inline-flex; align-items:center; gap:4px;"><i class="fas fa-ticket"></i> <?php echo e($student['applied_coupon']); ?></span> (₹<?php echo number_format((float)$student['coupon_discount'], 0); ?> discount)</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head"><span class="head-icon"><i class="fas fa-id-card"></i></span><h2>Personal Information</h2></div>
        <div class="panel-body">
            <div class="form-grid">
                <div class="field"><label>Full Name <span class="req">*</span></label>
                    <input type="text" name="name" value="<?php echo e($student['name']); ?>" required></div>
                <div class="field"><label>Gender</label>
                    <select name="gender">
                        <?php foreach (['Male','Female','Other'] as $g): ?>
                            <option value="<?php echo $g; ?>" <?php echo $student['gender'] === $g ? 'selected' : ''; ?>><?php echo $g; ?></option>
                        <?php endforeach; ?>
                    </select></div>
                <div class="field"><label>Date of Birth</label>
                    <input type="date" name="date_of_birth" value="<?php echo e($student['date_of_birth']); ?>"></div>
                <div class="field"><label>Email <span class="req">*</span></label>
                    <input type="text" name="email" value="<?php echo htmlspecialchars(format_credential_text($student['email'], 'email'), ENT_QUOTES, 'UTF-8'); ?>" required></div>
                <div class="field"><label>Instagram ID</label>
                    <input type="text" name="instagram_id" value="<?php echo e($student['instagram_id']); ?>"></div>
                <div class="field"><label>How they heard about PEPP</label>
                    <input type="text" name="how_know_pepp" value="<?php echo e($student['how_know_pepp']); ?>"></div>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head"><span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-phone"></i></span><h2>Contact Information</h2></div>
        <div class="panel-body">
            <div class="form-grid">
                <div class="field"><label>WhatsApp Country Code</label>
                    <input type="text" name="whatsapp_country_code" value="<?php echo e($student['whatsapp_country_code']); ?>"></div>
                <div class="field"><label>WhatsApp Number <span class="req">*</span></label>
                    <input type="text" name="whatsapp_number" value="<?php echo htmlspecialchars(format_credential_text($student['whatsapp_number'], 'phone'), ENT_QUOTES, 'UTF-8'); ?>" required></div>
                <div class="field"><label>Mobile same as WhatsApp</label>
                    <select name="mobile_same_as_whatsapp">
                        <option value="yes" <?php echo $student['mobile_same_as_whatsapp'] === 'yes' ? 'selected' : ''; ?>>Yes</option>
                        <option value="no"  <?php echo $student['mobile_same_as_whatsapp'] === 'no'  ? 'selected' : ''; ?>>No</option>
                    </select></div>
                <div class="field"><label>Mobile Number</label>
                    <input type="text" name="mobile_number" value="<?php echo htmlspecialchars(format_credential_text($student['mobile_number'], 'phone'), ENT_QUOTES, 'UTF-8'); ?>"></div>
                <div class="field"><label>Emergency Contact</label>
                    <input type="text" name="emergency_contact" value="<?php echo e($student['emergency_contact']); ?>"></div>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head"><span class="head-icon" style="background:var(--green-soft);color:var(--green-ink);"><i class="fas fa-location-dot"></i></span><h2>Address</h2></div>
        <div class="panel-body">
            <div class="form-grid">
                <div class="field full"><label>Postal Address</label>
                    <textarea name="postal_address"><?php echo htmlspecialchars(format_credential_text($student['postal_address'], 'address'), ENT_QUOTES, 'UTF-8'); ?></textarea></div>
                <div class="field"><label>PIN Code</label>
                    <input type="text" name="postal_pincode" value="<?php echo e($student['postal_pincode']); ?>" maxlength="6"></div>
                <div class="field"><label>State</label>
                    <input type="text" name="state" value="<?php echo e($student['state']); ?>"></div>
                <div class="field"><label>District</label>
                    <input type="text" name="district" value="<?php echo e($student['district']); ?>"></div>
                <div class="field"><label>Place / Post Office</label>
                    <input type="text" name="place_post_office" value="<?php echo e($student['place_post_office']); ?>"></div>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head"><span class="head-icon" style="background:var(--pink-soft);color:var(--pink-ink);"><i class="fas fa-graduation-cap"></i></span><h2>Academic &amp; PEPP Course</h2></div>
        <div class="panel-body">
            <div class="form-grid">
                <div class="field"><label>College / School</label>
                    <input type="text" name="college_school" value="<?php echo e($student['college_school']); ?>"></div>
                <div class="field"><label>Current Course</label>
                    <input type="text" name="course" value="<?php echo e($student['course']); ?>"></div>
                <div class="field"><label>University / Board</label>
                    <input type="text" name="university_board" value="<?php echo e($student['university_board']); ?>"></div>
                <div class="field"><label>PEPP Course</label>
                    <select name="pepp_course" id="pepp-course">
                        <?php
                        $found = false;
                        foreach ($courses as $c) {
                            $sel = $student['pepp_course'] === $c['course_name'] ? 'selected' : '';
                            if ($sel) $found = true;
                            echo '<option value="' . e($c['course_name']) . '" ' . $sel . '>' . e($c['course_name']) . ' (₹' . number_format((float)$c['total_fee'], 0) . ')</option>';
                        }
                        if (!$found && $student['pepp_course']) {
                            echo '<option value="' . e($student['pepp_course']) . '" selected>' . e($student['pepp_course']) . '</option>';
                        }
                        ?>
                    </select></div>
                <div class="field"><label>Academic Year</label>
                    <select name="pepp_academic_year" id="pepp-academic-year">
                        <?php
                        $foundY = false;
                        foreach ($years as $y) {
                            $sel = $student['pepp_academic_year'] === $y ? 'selected' : '';
                            if ($sel) $foundY = true;
                            echo '<option value="' . e($y) . '" ' . $sel . '>' . e($y) . '</option>';
                        }
                        if (!$foundY && $student['pepp_academic_year']) {
                            echo '<option value="' . e($student['pepp_academic_year']) . '" selected>' . e($student['pepp_academic_year']) . '</option>';
                        }
                        ?>
                    </select></div>
                <div class="field full" id="pending-course-fee-policy-box" style="display:none; padding:12px 14px; border:1px solid var(--border); border-radius:10px; background:var(--surface);">
                    <label style="font-weight:700; margin-bottom:6px; display:block;"><i class="fas fa-shield-halved"></i> Course / Academic Year Change — Fee Lock Policy <span class="req">*</span></label>
                    <div style="display:flex; flex-direction:column; gap:6px; margin-bottom:10px; font-size:.84rem;">
                        <label style="display:flex; align-items:center; gap:8px; font-weight:normal; cursor:pointer;">
                            <input type="radio" name="fee_change_policy" value="keep_locked_fee" style="width:auto;"> Keep existing locked course fee snapshot
                        </label>
                        <label style="display:flex; align-items:center; gap:8px; font-weight:normal; cursor:pointer;">
                            <input type="radio" name="fee_change_policy" value="relock_to_new_course_catalogue" style="width:auto;"> Re-lock to the newly selected course's current catalogue fee
                        </label>
                    </div>
                    <label style="font-size:.8rem;">Reason for course / year change <span class="req">*</span></label>
                    <input type="text" name="course_change_reason" id="course-change-reason" placeholder="e.g. Student requested batch switch before approval (min 5 chars)">
                </div>
                <div class="field full">
                    <label>Remaining Semesters</label>
                    <div style="display:flex; gap:8px; flex-wrap:wrap;">
                        <?php foreach ($all_semesters as $sem): ?>
                            <label style="display:inline-flex;align-items:center;gap:6px;font-size:.8rem;font-weight:600;background:var(--card);border-radius:50px;padding:6px 13px;cursor:pointer;text-transform:none;letter-spacing:0;color:var(--foreground);">
                                <input type="checkbox" name="remaining_semesters[]" value="<?php echo e($sem); ?>" <?php echo in_array($sem, $selected_semesters) ? 'checked' : ''; ?> style="width:auto;accent-color:var(--accent);">
                                <?php echo e($sem); ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div style="display:flex; gap:10px; justify-content:flex-end;">
        <a class="btn btn-outline" href="student-approval.php">Cancel</a>
        <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Changes</button>
    </div>
</form>

<?php
$extra_scripts = "<script>
const activeCourses = " . json_encode($courses, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ";
const courseSel = document.getElementById('pepp-course');
const yearSel = document.getElementById('pepp-academic-year');

function filterCourses() {
    if (!courseSel || !yearSel) return;
    const selectedYear = yearSel.value;
    const currentSelectedCourse = courseSel.value || \"" . htmlspecialchars($student['pepp_course'] ?? '') . "\";
    
    courseSel.innerHTML = '';
    
    const filtered = activeCourses.filter(function(c) {
        return !selectedYear || c.academic_year === selectedYear || c.academic_year === 'All years';
    });
    
    let foundCurrent = false;
    filtered.forEach(function(c) {
        if (c.course_name === currentSelectedCourse) foundCurrent = true;
    });
    if (!foundCurrent && currentSelectedCourse) {
        const opt = document.createElement('option');
        opt.value = currentSelectedCourse;
        opt.textContent = currentSelectedCourse;
        opt.selected = true;
        courseSel.appendChild(opt);
    }

    filtered.forEach(function(c) {
        const opt = document.createElement('option');
        opt.value = c.course_name;
        opt.textContent = c.course_name + ' (₹' + Number(c.total_fee).toLocaleString('en-IN') + ')';
        if (c.course_name === currentSelectedCourse) {
            opt.selected = true;
        }
        courseSel.appendChild(opt);
    });
}

const origCourseName = " . json_encode((string)($student['pepp_course'] ?? '')) . ";
const origAcademicYear = " . json_encode((string)($student['pepp_academic_year'] ?? '')) . ";
function toggleCourseFeePolicyBox() {
    const box = document.getElementById('pending-course-fee-policy-box');
    const reasonEl = document.getElementById('course-change-reason');
    if (!box || !courseSel || !yearSel) return;
    const changed = (courseSel.value !== origCourseName || yearSel.value !== origAcademicYear);
    box.style.display = changed ? 'block' : 'none';
    if (reasonEl) reasonEl.required = changed;
    box.querySelectorAll('input[name=\"fee_change_policy\"]').forEach(r => { r.required = changed; });
}
if (courseSel) {
    courseSel.addEventListener('change', toggleCourseFeePolicyBox);
}
if (yearSel) {
    yearSel.addEventListener('change', function() { filterCourses(); toggleCourseFeePolicyBox(); });
}
filterCourses();
toggleCourseFeePolicyBox();
</script>";
include 'includes/admin_footer.php';
?>
