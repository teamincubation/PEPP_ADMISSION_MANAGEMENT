<?php
require_once 'includes/auth.php';
require_once 'config/database.php';
if (!can_access('students')) {
    require_permission('students');
}
if (file_exists(__DIR__ . '/includes/referral_helper.php')) {
    require_once __DIR__ . '/includes/referral_helper.php';
}
require_once __DIR__ . '/includes/fee_service.php';

/* Self-healing database structure setup */
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `student_remarks` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` VARCHAR(50) NOT NULL,
            `remark` TEXT NOT NULL,
            `created_by` VARCHAR(100) NOT NULL,
            `reminder_id` INT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            KEY `idx_stud_rem_uid` (`user_id`),
            KEY `idx_stud_rem_reminder` (`reminder_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
} catch (Exception $e) {
    error_log("Failed to create student_remarks table: " . $e->getMessage());
}

try {
    $cols = $pdo->query("SHOW COLUMNS FROM reminders LIKE 'student_id'")->fetch();
    if (!$cols) {
        $pdo->exec("ALTER TABLE reminders ADD COLUMN student_id VARCHAR(50) NULL");
    }
} catch (Exception $e) {
    error_log("Failed to alter reminders table: " . $e->getMessage());
}

/* Full profile of an approved/registered student.
   Linked from: studentpage.php, dashboard.php, phpinstalmentpaymentupdate.php. */

$user_id = trim($_GET['user_id'] ?? '');
if ($user_id === '') {
    header('Location: studentpage.php');
    exit();
}

$message = '';
$error   = '';

// ── Load student (canonical course_id / year-scoped resolution, never unscoped course_name JOIN) ──
if (!function_exists('load_student')) {
    function load_student($pdo, $user_id) {
        return pepp_load_student_with_course($pdo, (string)$user_id, false);
    }
}

try {
    $student = load_student($pdo, $user_id);
} catch (Exception $e) {
    $student = null;
}

if (!$student) {
    $active_page = 'students';
    $page_title  = 'Student Profile';
    $page_sub    = '';
    include 'includes/admin_nav.php';
    echo '<div class="alert alert-error"><i class="fas fa-triangle-exclamation"></i><span>Student not found.</span></div>';
    echo '<a class="btn btn-outline" href="studentpage.php"><i class="fas fa-arrow-left"></i> Back to Students</a>';
    include 'includes/admin_footer.php';
    exit();
}

// Load all active courses for migration compatibility (same academic year or 'All years', excluding current course)
$all_eligible_courses = [];
try {
    $curCid = !empty($student['course_id']) ? (int)$student['course_id'] : (int)($student['resolved_course_id'] ?? 0);
    $stmt_courses = $pdo->prepare("
        SELECT id, course_name, course_code, total_fee, course_type, academic_year
        FROM pepp_courses
        WHERE status = 'active'
          AND (academic_year = ? OR academic_year = 'All years')
          AND id <> ?
          AND course_name != ?
        ORDER BY course_name ASC
    ");
    $stmt_courses->execute([$student['pepp_academic_year'], $curCid, $student['pepp_course']]);
    $all_eligible_courses = $stmt_courses->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("Failed to load courses for migration: " . $e->getMessage());
}

// Load all active payment accounts
$all_payment_accounts = [];
try {
    $all_payment_accounts = $pdo->query("SELECT id, account_name, is_public, banking_details FROM payment_accounts WHERE status = 'active' ORDER BY account_name")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("Failed to load payment accounts: " . $e->getMessage());
}

/* ── EXPORT INSTALLMENTS TO EXCEL ── */
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    if (!can_admin_export()) {
        die("<div style='color:#ef4444; font-family:sans-serif; text-align:center; margin-top:50px; padding:20px; border:1px solid #fca5a5; background:#fef2f2; border-radius:12px; max-width:500px; margin-left:auto; margin-right:auto;'><h3>Access Denied</h3><p>You do not have permission to export data.</p></div>");
    }
    try {
        $stmt_inst = $pdo->prepare("SELECT * FROM instalment_details WHERE user_id = ? ORDER BY instalment_number ASC");
        $stmt_inst->execute([$user_id]);
        $rows = $stmt_inst->fetchAll(PDO::FETCH_ASSOC);

        log_admin_activity($pdo, $admin_username, 'data_export', "Exported installment schedule for student {$user_id} (" . count($rows) . ' rows)');

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="student-installments-' . $user_id . '-' . date('Y-m-d-Hi') . '.csv"');
        $out = fopen('php://output', 'w');
        fputs($out, "\xEF\xBB\xBF"); // UTF-8 BOM
        fputcsv($out, ['Student ID', 'Student Name', 'Installment #', 'Amount (₹)', 'Due Date', 'Status', 'Paid Date', 'Payment Reference']);

        foreach ($rows as $r) {
            fputcsv($out, [
                $student['user_id'],
                $student['name'],
                $r['instalment_number'],
                $r['amount'],
                $r['due_date'] ? date('d M Y', strtotime($r['due_date'])) : '-',
                ucfirst($r['status'] ?: 'pending'),
                $r['paid_date'] ? date('d M Y', strtotime($r['paid_date'])) : '-',
                $r['payment_reference'] ?: '-'
            ]);
        }
        fclose($out);
        exit();
    } catch (Exception $e) {
        die("Export failed: " . htmlspecialchars($e->getMessage()));
    }
}

/* ── POST: update attachments (photo / screenshot) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_attachments') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } else {
        try {
            require_once 'includes/file_helper.php';
            $photo_updated = false;
            $screenshot_updated = false;

            $pdo->beginTransaction();

            // Handle Photo Upload
            if (!empty($_FILES['user_photo']['name']) && $_FILES['user_photo']['error'] === UPLOAD_ERR_OK) {
                $new_photo = handle_file_upload_with_replace('user_photo', 'photos', $student['user_photo'], ['jpg', 'jpeg', 'png', 'gif', 'webp']);
                if ($new_photo) {
                    $stmt = $pdo->prepare("UPDATE users SET user_photo = ? WHERE user_id = ?");
                    $stmt->execute([$new_photo, $user_id]);
                    track_record($pdo, $user_id, 'photo_updated', "Updated profile photo", $admin_username);
                    $photo_updated = true;
                } else {
                    throw new Exception("Failed to upload student photo. Only image formats (jpg, png, gif, webp) are allowed.");
                }
            }

            // Handle Screenshot Upload
            if (!empty($_FILES['payment_screenshot']['name']) && $_FILES['payment_screenshot']['error'] === UPLOAD_ERR_OK) {
                $new_screenshot = handle_file_upload_with_replace('payment_screenshot', 'screenshots', $student['payment_screenshot'], ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf']);
                if ($new_screenshot) {
                    $stmt = $pdo->prepare("UPDATE users SET payment_screenshot = ? WHERE user_id = ?");
                    $stmt->execute([$new_screenshot, $user_id]);
                    track_record($pdo, $user_id, 'receipt_updated', "Updated registration payment receipt", $admin_username);
                    $screenshot_updated = true;
                } else {
                    throw new Exception("Failed to upload receipt screenshot. Formats allowed: image or pdf.");
                }
            }

            $pdo->commit();

            if ($photo_updated || $screenshot_updated) {
                $message = "Attachments updated successfully.";
                log_admin_activity($pdo, $admin_username, 'attachments_updated', "Updated attachments for student {$user_id}");
                $student = load_student($pdo, $user_id);
            } else {
                $error = "No files selected or uploaded.";
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Update attachments: ' . $e->getMessage());
            $error = 'Error updating attachments: ' . $e->getMessage();
        }
    }
}

/* ── POST: safe approval reversal (OD-CF-8 — Super Admin only; NEVER deletes invoices) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revert_to_pending') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } elseif (!is_super_admin()) {
        $error = 'Only the Super Admin can revert an approved student to the pending list.';
    } else {
        try {
            $revReason = trim((string)($_POST['revert_reason'] ?? ''));
            pepp_safe_revert_approval_tx($pdo, $user_id, $revReason, [
                'is_super_admin' => true,
                'admin_id'       => $_SESSION['admin_id'] ?? null,
                'admin_username' => $admin_username,
            ]);
            header('Location: student-approval.php?reverted=' . urlencode($student['name']));
            exit();
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Revert to pending: ' . $e->getMessage());
            $error = 'Error reverting the student to pending.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_student') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } elseif (!can_delete()) {
        $error = 'Only the Super Admin can delete student data.';
    } else {
        try {
            $pdo->beginTransaction();
            if (function_exists('cleanup_referral_and_coupon_for_user')) {
                cleanup_referral_and_coupon_for_user($pdo, $user_id);
            }
            // Permanent record before removal
            $stmt = $pdo->prepare("
                INSERT INTO student_approval_history (user_id, action, approved_by, payment_mode, approval_date, notes)
                VALUES (?, 'deleted', ?, 'Online', NOW(), ?)
            ");
            $stmt->execute([$user_id, $admin_username, 'Student deleted by Super Admin: ' . $student['name'] . ' / ' . $student['email']]);
            $pdo->prepare("DELETE FROM instalment_details WHERE user_id = ?")->execute([$user_id]);
            $pdo->prepare("DELETE FROM installment_configuration WHERE user_id = ?")->execute([$user_id]);
            $pdo->prepare("DELETE FROM student_onboarding WHERE user_id = ?")->execute([$user_id]);
            $pdo->prepare("DELETE FROM users WHERE user_id = ?")->execute([$user_id]);
            $pdo->commit();
            track_record($pdo, $user_id, 'student_deleted', 'Student and related records deleted by Super Admin', $admin_username);
            log_admin_activity($pdo, $admin_username, 'student_deleted', "Deleted student {$user_id} ({$student['name']}) with all related data");
            header('Location: studentpage.php?deleted=' . urlencode($student['name']));
            exit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Student delete: ' . $e->getMessage());
            $error = 'Error deleting the student.';
        }
    }
}

/* ── POST: update_status ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } else {
        try {
            $new_status = $_POST['student_status'] ?? '';
            $allowed = ['active', 'inactive', 'suspended', 'completed', 'dropout'];
            if (!in_array($new_status, $allowed, true)) {
                $error = 'Invalid status.';
            } else {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("UPDATE users SET student_status = ?, course_status = ? WHERE user_id = ?");
                $course_status = $new_status === 'inactive' ? 'suspended' : ($new_status === 'completed' ? 'completed' : (($new_status === 'suspended' || $new_status === 'dropout') ? 'suspended' : 'active'));
                $stmt->execute([$new_status, $course_status, $user_id]);

                if ($new_status === 'dropout') {
                    $pdo->prepare("DELETE FROM instalment_details WHERE user_id = ? AND status = 'pending' AND paid_date IS NULL")->execute([$user_id]);
                }

                status_log($pdo, $user_id, $student['student_status'] ?: 'active', $new_status, trim($_POST['reason'] ?? 'Status updated by admin'), $admin_username);
                track_record($pdo, $user_id, 'status_changed', "Student status: " . ($student['student_status'] ?: 'active') . " → {$new_status}", $admin_username);
                $pdo->commit();

                $message = "Student status updated successfully.";
                $student = load_student($pdo, $user_id);
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Update student status: ' . $e->getMessage());
            $error = 'Error updating student status: ' . $e->getMessage();
        }
    }
}

/* ── POST: edit_installment_due_dates (OD-CF-5 — due-date-only, zero monetary changes) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_installment_due_dates') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } elseif (is_credential_restricted('financials') || !can_admin_edit()) {
        $error = 'Access Denied: You do not have permission to edit installment due dates.';
    } else {
        try {
            $dueMap = [];
            foreach ($_POST as $k => $v) {
                if (preg_match('/^due_only_(\d+)$/', (string)$k, $m)) {
                    $dueMap[(int)$m[1]] = trim((string)$v);
                }
            }
            $res = pepp_edit_installment_due_dates_tx(
                $pdo,
                $user_id,
                $dueMap,
                trim((string)($_POST['due_date_reason'] ?? '')),
                ['admin_id' => $_SESSION['admin_id'] ?? null, 'admin_username' => $admin_username]
            );
            $message = empty($res['changes'])
                ? 'No due dates were changed (all installment amounts preserved unchanged).'
                : 'Installment due date(s) updated with zero monetary changes: ' . implode('; ', $res['changes']);
            $student = load_student($pdo, $user_id);
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Edit due dates: ' . $e->getMessage());
            $error = 'Error saving installment due dates.';
        }
    }
}

/* ── POST: edit_installments (OD-CF-9 — atomic discount + unpaid schedule anchored to locked snapshot) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_installments') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } elseif (is_credential_restricted('financials') || !can_admin_edit()) {
        $error = 'Access Denied: You do not have permission to modify financial details.';
    } else {
        try {
            $res = pepp_adjust_discount_and_schedule_tx($pdo, $user_id, $_POST, [
                'is_super_admin' => is_super_admin(),
                'admin_id'       => $_SESSION['admin_id'] ?? null,
                'admin_username' => $admin_username,
            ]);
            $message = 'Discount and installment schedule updated atomically (locked base fee preserved). Revised net payable: ₹' . number_format((float)$res['new_total_fee'], 2);
            $student = load_student($pdo, $user_id);
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Edit installments: ' . $e->getMessage());
            $error = 'Error saving installments.';
        }
    }
}

/* ── POST: revise_student_fee (OD-CF-7 / OD-CF-3 / OD-CF-4 — Super Admin ONLY base fee override / reconciliation) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revise_student_fee') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } elseif (!is_super_admin()) {
        $error = 'Access Denied: Only the Super Admin may revise or reconcile a student\'s agreed base course fee.';
    } else {
        try {
            $res = pepp_revise_student_base_fee_tx($pdo, $user_id, [
                'mode'                       => $_POST['revision_mode'] ?? 'override',
                'proposed_gross_fee'         => $_POST['proposed_gross_fee'] ?? null,
                'revised_discount'           => $_POST['revised_discount'] ?? '',
                'revision_reason'            => $_POST['revision_reason'] ?? '',
                'evidence_ref'               => $_POST['evidence_ref'] ?? '',
                'confirm_fee_revision'       => isset($_POST['confirm_fee_revision']) && $_POST['confirm_fee_revision'] === '1',
                'preserve_existing_total_fee'=> isset($_POST['preserve_existing_total_fee']) && $_POST['preserve_existing_total_fee'] === '1',
                'auto_redistribute_pending'  => isset($_POST['auto_redistribute_pending']) && $_POST['auto_redistribute_pending'] === '1',
                'confirm_overpayment_ack'    => isset($_POST['confirm_overpayment_ack']) && $_POST['confirm_overpayment_ack'] === '1',
            ], [
                'is_super_admin' => true,
                'admin_id'       => $_SESSION['admin_id'] ?? null,
                'admin_username' => $admin_username,
            ]);
            $message = 'Student locked base fee updated to ₹' . number_format((float)$res['new_gross_fee'], 2) . ' and recorded in the immutable audit log.';
            $student = load_student($pdo, $user_id);
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Revise student fee: ' . $e->getMessage());
            $error = 'Error revising student base fee.';
        }
    }
}

/* ── POST: update_onboarding ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_onboarding') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } else {
        try {
            $app  = isset($_POST['app_access_provided']) ? 'Yes' : 'No';
            $sav  = isset($_POST['saved_to_contacts']) ? 'Yes' : 'No';
            $wa   = isset($_POST['added_whatsapp_groups']) ? 'Yes' : 'No';
            $sem  = isset($_POST['semester_guide_provided']) ? 'Yes' : 'No';

            $all_checked = ($app === 'Yes' && $sav === 'Yes' && $wa === 'Yes' && $sem === 'Yes');

            $pdo->beginTransaction();

            // Check if onboarding row exists
            $stmt = $pdo->prepare("SELECT id FROM student_onboarding WHERE user_id = ?");
            $stmt->execute([$user_id]);
            $exists = $stmt->fetch();

            if ($exists) {
                $stmt = $pdo->prepare("
                    UPDATE student_onboarding SET
                        app_access_provided = ?,
                        saved_to_contacts = ?,
                        added_whatsapp_groups = ?,
                        semester_guide_provided = ?,
                        onboarded_by = ?,
                        onboarded_at = COALESCE(onboarded_at, NOW()),
                        updated_at = NOW()
                    WHERE user_id = ?
                ");
                $stmt->execute([$app, $sav, $wa, $sem, $admin_username, $user_id]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO student_onboarding
                        (user_id, app_access_provided, saved_to_contacts, added_whatsapp_groups, semester_guide_provided, onboarded_by, onboarded_at, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW())
                ");
                $stmt->execute([$user_id, $app, $sav, $wa, $sem, $admin_username]);
            }

            $onb_status = $all_checked ? 'completed' : 'pending';

            $stmt = $pdo->prepare("UPDATE users SET onboarding_status = ?, course_access_provided = ? WHERE user_id = ?");
            $stmt->execute([$onb_status, $app === 'Yes' ? 'yes' : 'no', $user_id]);

            $pdo->commit();

            track_record($pdo, $user_id, 'onboarding_updated',
                "Onboarding checklist updated. App: $app, Contacts: $sav, WhatsApp: $wa, Sem Guide: $sem. Status: $onb_status", $admin_username);
            log_admin_activity($pdo, $admin_username, 'onboarding_updated',
                "Updated onboarding checklist for student $user_id. Status: $onb_status");

            $message = 'Onboarding checklist updated successfully.';
            $student = load_student($pdo, $user_id);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Onboarding edit: ' . $e->getMessage());
            $error = 'Error updating onboarding checklist.';
        }
    }
}

/* ── POST: add_remark ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_remark') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } else {
        $remark = trim($_POST['remark'] ?? '');
        $set_reminder = isset($_POST['set_reminder']);
        $rem_title = trim($_POST['reminder_title'] ?? '');
        $rem_time = $_POST['reminder_time'] ?? '';

        if ($remark === '') {
            $error = 'Remark cannot be empty.';
        } else {
            try {
                $pdo->beginTransaction();
                $reminder_id = null;
                if ($set_reminder && $rem_title !== '' && $rem_time !== '') {
                    $ts = strtotime(str_replace('T', ' ', $rem_time));
                    if ($ts) {
                        $stmt = $pdo->prepare("
                            INSERT INTO reminders (title, notes, remind_at, assigned_to, status, created_by, student_id, created_at)
                            VALUES (?, ?, ?, ?, 'pending', ?, ?, NOW())
                        ");
                        $stmt->execute([$rem_title, $remark, date('Y-m-d H:i:s', $ts), $admin_username, $admin_username, $user_id]);
                        $reminder_id = $pdo->lastInsertId();
                    }
                }

                $stmt = $pdo->prepare("
                    INSERT INTO student_remarks (user_id, remark, created_by, reminder_id, created_at)
                    VALUES (?, ?, ?, ?, NOW())
                ");
                $stmt->execute([$user_id, $remark, $admin_username, $reminder_id]);

                $pdo->commit();

                track_record($pdo, $user_id, 'remark_added', "Remark: $remark" . ($reminder_id ? " (Reminder scheduled)" : ""), $admin_username);
                log_admin_activity($pdo, $admin_username, 'remark_added', "Added remark/note for student $user_id");
                $message = 'Remark/note saved successfully.';
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Add remark error: ' . $e->getMessage());
                $error = 'Error saving remark/note.';
            }
        }
    }
}

/* ── POST: edit_remark ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_remark') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } else {
        $remark_id = (int)$_POST['remark_id'];
        $remark = trim($_POST['remark'] ?? '');
        if ($remark === '') {
            $error = 'Remark cannot be empty.';
        } else {
            try {
                $stmt = $pdo->prepare("SELECT * FROM student_remarks WHERE id = ? AND user_id = ?");
                $stmt->execute([$remark_id, $user_id]);
                $old = $stmt->fetch();
                if ($old) {
                    $pdo->prepare("UPDATE student_remarks SET remark = ? WHERE id = ?")->execute([$remark, $remark_id]);
                    if ($old['reminder_id']) {
                        $pdo->prepare("UPDATE reminders SET notes = ? WHERE id = ? AND status = 'pending'")->execute([$remark, $old['reminder_id']]);
                    }
                    track_record($pdo, $user_id, 'remark_edited', "Old: {$old['remark']} -> New: $remark", $admin_username);
                    log_admin_activity($pdo, $admin_username, 'remark_edited', "Edited remark $remark_id for student $user_id");
                    $message = 'Remark/note updated successfully.';
                }
            } catch (Exception $e) {
                error_log('Edit remark error: ' . $e->getMessage());
                $error = 'Error editing remark/note.';
            }
        }
    }
}

/* ── POST: delete_remark ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_remark') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } else {
        $remark_id = (int)$_POST['remark_id'];
        try {
            $stmt = $pdo->prepare("SELECT * FROM student_remarks WHERE id = ? AND user_id = ?");
            $stmt->execute([$remark_id, $user_id]);
            $rem = $stmt->fetch();
            if ($rem) {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM student_remarks WHERE id = ?")->execute([$remark_id]);
                $pdo->commit();
                track_record($pdo, $user_id, 'remark_deleted', "Deleted remark: {$rem['remark']}", $admin_username);
                log_admin_activity($pdo, $admin_username, 'remark_deleted', "Deleted remark $remark_id for student $user_id");
                $message = 'Remark/note deleted successfully.';
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Delete remark error: ' . $e->getMessage());
            $error = 'Error deleting remark/note.';
        }
    }
}

/* ── POST: edit core details (whitelist, CSRF, audit — OD-CF-9: discount/payment_plan removed from ordinary edit!) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array(($_POST['action'] ?? ''), ['delete_student', 'revert_to_pending', 'edit_installments', 'edit_installment_due_dates', 'revise_student_fee', 'update_attachments', 'update_status', 'update_onboarding', 'add_remark', 'edit_remark', 'delete_remark', 'migrate_course'], true)) {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } else {
        try {
            $editable = [
                'name', 'email', 'whatsapp_country_code', 'whatsapp_number', 'mobile_number',
                'emergency_contact', 'postal_address', 'postal_pincode', 'state', 'district',
                'place_post_office', 'college_school', 'course', 'university_board',
                'instagram_id', 'peppkit_eligible', 'discount_remark'
            ];
            $set = []; $vals = []; $changed = [];
            foreach ($editable as $f) {
                if (!isset($_POST[$f])) continue;
                $v = trim((string)$_POST[$f]);
                if (!is_super_admin() && ($admin_credential_visibility === 'hide' || $admin_credential_visibility === 'mask')) {
                    if (in_array($f, ['email', 'whatsapp_number', 'mobile_number', 'postal_address'], true)) {
                        if (strpos($v, '*') !== false || preg_match('/^[x\s@.]+$/i', $v) || strpos($v, '<span') !== false) {
                            continue;
                        }
                    }
                }
                $set[] = "$f = ?";
                $vals[] = $v;
                if ((string)$student[$f] !== $v) $changed[] = $f;
            }
            if ($set) {
                $vals[] = $user_id;
                $pdo->prepare("UPDATE users SET " . implode(', ', $set) . " WHERE user_id = ?")->execute($vals);

                if (in_array('whatsapp_number', $changed, true) || in_array('whatsapp_country_code', $changed, true)) {
                    try {
                        require_once 'includes/communication/CommunicationEngine.php';
                        $commEngine = CommunicationEngine::getInstance($pdo);
                        $commEngine->syncStudentQueueOnNumberChange($user_id, $_POST['whatsapp_country_code'] ?? '', $_POST['whatsapp_number'] ?? '');
                    } catch (Exception $syncEx) {
                        error_log("Queue number sync error: " . $syncEx->getMessage());
                    }
                }

                if ($changed) {
                    track_record($pdo, $user_id, 'profile_edited', 'Fields changed: ' . implode(', ', $changed), $admin_username);
                }
                $message = 'Profile updated successfully.';
                $student = load_student($pdo, $user_id);
            }
        } catch (Exception $e) {
            error_log('Profile edit: ' . $e->getMessage());
            $error = 'Error saving profile changes.';
        }
    }
}

/* ── POST: migrate_course ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'migrate_course') {
    if (!csrf_verify()) {
        $error = 'Security token mismatch. Please retry.';
    } elseif (!can_access('students') || is_credential_restricted('financials')) {
        $error = 'Access Denied: You do not have permission to migrate or upgrade student courses.';
    } else {
        try {
            $target_course_id = (int)($_POST['target_course_id'] ?? 0);
            $new_plan = $_POST['payment_plan'] ?? 'One Time';
            $migration_reason = trim($_POST['migration_reason'] ?? '');

            if (empty($migration_reason)) {
                throw new Exception("Migration reason is required.");
            }

            $pdo->beginTransaction();

            $lock_sql = pepp_fee_for_update($pdo);
            $hasSnapSchema = pepp_fee_column_exists($pdo, 'users', 'course_fee_snapshot');

            // Lock student row directly without unscoped course_name JOIN
            $stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1" . $lock_sql);
            $stmt->execute([$user_id]);
            $student_locked = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$student_locked) {
                throw new Exception("Student not found.");
            }
            if ($student_locked['status'] !== 'approved') {
                throw new Exception("Student is not approved.");
            }

            if ($hasSnapSchema && ($student_locked['course_fee_snapshot'] === null || $student_locked['course_fee_snapshot'] === '' || (int)($student_locked['fee_review_required'] ?? 0) === 1)) {
                throw new Exception("This student's historical course fee snapshot is unresolved or flagged for review. A Super Admin must reconcile and lock the historical fee before migrating courses.");
            }

            $oldCourseRow = pepp_resolve_course(
                $pdo,
                !empty($student_locked['course_id']) ? (int)$student_locked['course_id'] : null,
                (string)($student_locked['pepp_course'] ?? ''),
                (string)($student_locked['pepp_academic_year'] ?? '')
            );
            $oldCourseId = !empty($student_locked['course_id'])
                ? (int)$student_locked['course_id']
                : ($oldCourseRow ? (int)$oldCourseRow['id'] : null);

            // Load target course details
            $stmt_tc = $pdo->prepare("SELECT * FROM pepp_courses WHERE id = ? LIMIT 1" . $lock_sql);
            $stmt_tc->execute([$target_course_id]);
            $target_course = $stmt_tc->fetch(PDO::FETCH_ASSOC);
            if (!$target_course || $target_course['status'] !== 'active') {
                throw new Exception("Target course not found or inactive.");
            }
            if ($target_course['academic_year'] !== $student_locked['pepp_academic_year'] && $target_course['academic_year'] !== 'All years') {
                throw new Exception("Target course is not in the same academic year (" . $student_locked['pepp_academic_year'] . ").");
            }
            if ((int)$target_course['id'] === $oldCourseId || $target_course['course_name'] === $student_locked['pepp_course']) {
                throw new Exception("Target course must be different from current course.");
            }

            // Anchor strictly to the student's LOCKED course_fee_snapshot (prevents false downgrade blocks after catalogue price increases!)
            $current_course_fee_paise = $hasSnapSchema
                ? pepp_rupees_to_paise($student_locked['course_fee_snapshot'])
                : ($oldCourseRow ? pepp_rupees_to_paise($oldCourseRow['total_fee']) : 0);
            $target_course_fee_paise = pepp_rupees_to_paise($target_course['total_fee']);
            $current_course_fee = pepp_paise_to_rupees($current_course_fee_paise);
            $target_course_fee  = pepp_paise_to_rupees($target_course_fee_paise);

            if ($target_course_fee_paise < $current_course_fee_paise) {
                throw new Exception("Accidental downgrade blocked. Target course fee (" . pepp_format_paise_inr($target_course_fee_paise, true) . ") is lower than the student's locked enrolled course fee (" . pepp_format_paise_inr($current_course_fee_paise, true) . ").");
            }

            // Financial Ledger Calculations in exact integer paise
            $reg_paid_paise = pepp_rupees_to_paise($student_locked['paid_amount'] ?? 0);
            $reg_paid = pepp_paise_to_rupees($reg_paid_paise);

            // Fetch all installments
            $stmt_insts = $pdo->prepare("SELECT * FROM instalment_details WHERE user_id = ? ORDER BY instalment_number ASC" . $lock_sql);
            $stmt_insts->execute([$user_id]);
            $current_installments = $stmt_insts->fetchAll(PDO::FETCH_ASSOC);

            // Detect in-flight payment submissions awaiting review
            foreach ($current_installments as $inst) {
                if ($inst['status'] === 'pending' && !empty($inst['paid_date'])) {
                    $inst_num = (int)$inst['instalment_number'];
                    throw new Exception("Course migration cannot proceed while a payment is awaiting review for installment #{$inst_num}. Please approve or reject the submitted payment first.");
                }
            }

            $inst_paid_paise = 0;
            $paid_count = 1; // Registration payment is installment #1
            $already_paid_data = [];
            foreach ($current_installments as $inst) {
                if (in_array($inst['status'], ['approved', 'paid'], true)) {
                    $eff = ($inst['paid_amount'] !== null && $inst['paid_amount'] !== '') ? $inst['paid_amount'] : $inst['amount'];
                    $inst_paid_paise += pepp_rupees_to_paise($eff);
                    $paid_count++;
                    $already_paid_data[$inst['instalment_number']] = $inst;
                }
            }
            $inst_paid = pepp_paise_to_rupees($inst_paid_paise);
            $total_collected_paise = $reg_paid_paise + $inst_paid_paise;
            $total_collected = pepp_paise_to_rupees($total_collected_paise);
            $new_outstanding_paise = max(0, $target_course_fee_paise - $total_collected_paise);
            $upgrade_amount_paise  = max(0, $target_course_fee_paise - $current_course_fee_paise);
            $new_outstanding = pepp_paise_to_rupees($new_outstanding_paise);
            $upgrade_amount  = pepp_paise_to_rupees($upgrade_amount_paise);

            $immediate_payment = isset($_POST['upgrade_paid_immediately']);
            $immediate_amount_paise = 0;
            $immediate_amount = 0.0;
            if ($immediate_payment) {
                $immediate_amount_paise = pepp_parse_non_negative_paise($_POST['immediate_amount'] ?? 0, 'Immediate payment amount');
                if ($immediate_amount_paise <= 0) {
                    throw new Exception("Immediate payment amount must be greater than zero.");
                }
                if ($immediate_amount_paise > $new_outstanding_paise) {
                    throw new Exception("Immediate payment (" . pepp_format_paise_inr($immediate_amount_paise, true) . ") cannot exceed the new outstanding balance (" . pepp_format_paise_inr($new_outstanding_paise, true) . ").");
                }
                $new_outstanding_paise = max(0, $new_outstanding_paise - $immediate_amount_paise);
                $immediate_amount = pepp_paise_to_rupees($immediate_amount_paise);
                $new_outstanding  = pepp_paise_to_rupees($new_outstanding_paise);
            }

            // Verify new plan counts
            $new_count = 1;
            if ($new_plan !== 'One Time') {
                $new_count = (int)explode(' ', $new_plan)[0];
            }

            if ($new_outstanding > 0 && $new_plan === 'One Time') {
                throw new Exception("Outstanding balance remaining. You must select an installment plan to schedule remaining payments.");
            }
            if ($new_count < $paid_count + ($immediate_payment ? 1 : 0)) {
                $min_allowed = $paid_count + ($immediate_payment ? 1 : 0);
                throw new Exception("New plan term cannot be less than currently paid/approved installments count ($min_allowed).");
            }

            // Rebuild schedule data
            $new_installments_data = [];
            $sum_installments_paise = 0;

            // Determine starting point for dynamic scheduled fields
            $start_inst = 2;

            // If immediate payment occurs, it consumes the next available installment number
            $immediate_inst_num = null;
            if ($immediate_payment) {
                // Find next installment number that is not paid
                $immediate_inst_num = $paid_count + 1;
                $start_inst = $immediate_inst_num + 1;
            }

            for ($i = 2; $i <= $new_count; $i++) {
                if (isset($already_paid_data[$i])) {
                    // Paid installment: lock values
                    $new_installments_data[$i] = [
                        'amount' => (float)$already_paid_data[$i]['amount'],
                        'due_date' => $already_paid_data[$i]['due_date'],
                        'status' => $already_paid_data[$i]['status'],
                        'paid_amount' => $already_paid_data[$i]['paid_amount'],
                        'paid_date' => $already_paid_data[$i]['paid_date'],
                        'payment_reference' => $already_paid_data[$i]['payment_reference'],
                        'payment_mode' => $already_paid_data[$i]['payment_mode'],
                        'payment_account_id' => $already_paid_data[$i]['payment_account_id']
                    ];
                } elseif ($i === $immediate_inst_num) {
                    // This row is for the immediate upgrade payment
                    $pay_mode = $_POST['immediate_payment_mode'] ?? 'Online';
                    $pay_account = !empty($_POST['immediate_payment_account_id']) ? (int)$_POST['immediate_payment_account_id'] : null;
                    $pay_date = $_POST['immediate_paid_date'] ?? date('Y-m-d');
                    $pay_ref = trim($_POST['immediate_payment_reference'] ?? '');

                    if (!in_array($pay_mode, ['Online','Cash','100% Scholarship','Pay later'], true)) {
                        throw new Exception("Please select a valid payment mode.");
                    }
                    if (!$pay_account) {
                        throw new Exception("Please select the payment account that received the money.");
                    }

                    $new_installments_data[$i] = [
                        'amount' => $immediate_amount,
                        'due_date' => $pay_date,
                        'status' => 'approved',
                        'paid_amount' => $immediate_amount,
                        'paid_date' => $pay_date,
                        'payment_reference' => $pay_ref ?: 'Immediate Upgrade Payment',
                        'payment_mode' => $pay_mode,
                        'payment_account_id' => $pay_account
                    ];
                } else {
                    // Upcoming pending installment from modal post inputs (exact integer paise)
                    $amtPaise = pepp_parse_non_negative_paise($_POST["inst_{$i}_amount"] ?? 0, "Installment #$i amount");
                    $due = $_POST["inst_{$i}_due_date"] ?? '';
                    if ($amtPaise < 100) {
                        throw new Exception("Installment #$i amount must be at least ₹1.00.");
                    }
                    if (empty($due)) {
                        throw new Exception("Due date for installment #$i is required.");
                    }
                    $new_installments_data[$i] = [
                        'amount' => pepp_paise_to_decimal_str($amtPaise),
                        'due_date' => $due,
                        'status' => 'pending',
                        'paid_amount' => null,
                        'paid_date' => null,
                        'payment_reference' => null,
                        'payment_mode' => null,
                        'payment_account_id' => null
                    ];
                    $sum_installments_paise += $amtPaise;
                }
            }

            // Check that scheduled pending installments equal the expected balance in exact integer paise
            if ($new_outstanding_paise > 0 && $sum_installments_paise !== $new_outstanding_paise) {
                throw new Exception("Total scheduled installments (" . pepp_format_paise_inr($sum_installments_paise, true) . ") must exactly equal the remaining outstanding balance (" . pepp_format_paise_inr($new_outstanding_paise, true) . ").");
            }

            // --- WRITES START ---
            $now_dt = date('Y-m-d H:i:s');

            // 1. Delete all non-paid installments
            $pdo->prepare("DELETE FROM instalment_details WHERE user_id = ? AND status NOT IN ('approved', 'paid') AND paid_date IS NULL")->execute([$user_id]);

            // 2. Insert new/rebuilt schedule
            $ins = $pdo->prepare("
                INSERT INTO instalment_details (user_id, instalment_number, amount, due_date, status, paid_amount, paid_date, payment_reference, payment_mode, payment_account_id, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $immediate_inserted_id = null;
            foreach ($new_installments_data as $num => $data) {
                // If this installment was already paid in the past, its row with original ID and invoice link is preserved
                if (isset($already_paid_data[$num])) {
                    continue;
                }

                $ins->execute([
                    $user_id, $num, $data['amount'], $data['due_date'],
                    $data['status'], $data['paid_amount'], $data['paid_date'], $data['payment_reference'],
                    $data['payment_mode'], $data['payment_account_id'], $now_dt, $now_dt
                ]);
                if ($num === $immediate_inst_num) {
                    $immediate_inserted_id = (int)$pdo->lastInsertId();
                }
            }

            // 3. Update student record & lock new course_id + course_fee_snapshot (course_migration)
            $targetFeeDec = pepp_paise_to_decimal_str($target_course_fee_paise);
            if ($hasSnapSchema) {
                $stmt_upd = $pdo->prepare("
                    UPDATE users SET
                        pepp_course = ?,
                        course_id = ?,
                        course_fee_snapshot = ?,
                        course_fee_locked_at = ?,
                        course_fee_source = 'course_migration',
                        fee_review_required = 0,
                        fee_review_reason = NULL,
                        total_fee = ?,
                        discount_amount = 0.00,
                        discount_remark = 'Discount reset during course migration',
                        payment_plan = ?,
                        updated_at = ?
                    WHERE user_id = ?
                ");
                $stmt_upd->execute([
                    $target_course['course_name'],
                    (int)$target_course['id'],
                    $targetFeeDec,
                    $now_dt,
                    $targetFeeDec,
                    $new_plan,
                    $now_dt,
                    $user_id
                ]);
            } else {
                $stmt_upd = $pdo->prepare("
                    UPDATE users SET
                        pepp_course = ?,
                        total_fee = ?,
                        discount_amount = 0.00,
                        discount_remark = 'Discount reset during course migration',
                        payment_plan = ?,
                        updated_at = ?
                    WHERE user_id = ?
                ");
                $stmt_upd->execute([
                    $target_course['course_name'],
                    $targetFeeDec,
                    $new_plan,
                    $now_dt,
                    $user_id
                ]);
            }

            pepp_insert_student_fee_revision($pdo, [
                'user_id'                 => $user_id,
                'revision_type'           => 'course_migration',
                'old_course_id'           => $oldCourseId,
                'new_course_id'           => (int)$target_course['id'],
                'old_course_fee_snapshot' => $current_course_fee_paise,
                'new_course_fee_snapshot' => $target_course_fee_paise,
                'old_discount_amount'     => pepp_rupees_to_paise($student_locked['discount_amount'] ?? 0),
                'new_discount_amount'     => 0,
                'old_total_fee'           => pepp_rupees_to_paise($student_locked['total_fee'] ?? 0),
                'new_total_fee'           => $target_course_fee_paise,
                'reason'                  => $migration_reason,
                'admin_id'                => $_SESSION['admin_id'] ?? null,
                'admin_username'          => $admin_username,
            ]);

            // 4. Record course migration history
            $revised_schedule = 'One Time payment plan, no outstanding balance.';
            $pending_installments = [];
            foreach ($new_installments_data as $iNum => $inst) {
                if ($inst['status'] === 'pending') {
                    $pending_installments[] = $inst;
                }
            }
            if (!empty($pending_installments)) {
                $cnt = count($pending_installments);
                $first = $pending_installments[0];
                $formattedAmt = number_format((float)$first['amount']);
                $formattedDate = date('d M Y', strtotime($first['due_date']));
                if ($cnt === 1) {
                    $revised_schedule = "1 installment of ₹{$formattedAmt}, due {$formattedDate}";
                } else {
                    $revised_schedule = "{$cnt} installments of ₹{$formattedAmt} each, starting {$formattedDate}";
                }
            }

            $stmt_hist = $pdo->prepare("
                INSERT INTO student_course_migrations
                    (user_id, old_course, old_course_id, old_course_fee, new_course, new_course_id, new_course_fee, payment_plan, paid_amount_at_migration, outstanding_before, outstanding_after, upgrade_amount, migration_reason, migrated_by, migrated_at, revised_installment_schedule)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $outstanding_before = pepp_paise_to_rupees(max(0, $current_course_fee_paise - $total_collected_paise));
            $stmt_hist->execute([
                $user_id,
                $student_locked['pepp_course'],
                $oldCourseId,
                $current_course_fee,
                $target_course['course_name'],
                $target_course['id'],
                $target_course_fee,
                $new_plan,
                $total_collected,
                $outstanding_before,
                $new_outstanding,
                $immediate_payment ? $immediate_amount : $upgrade_amount,
                $migration_reason,
                $admin_username,
                $now_dt,
                $revised_schedule
            ]);

            // 5. Generate invoice for immediate payment if completed
            $invoice_note = '';
            if ($immediate_payment && $immediate_inserted_id) {
                require_once 'includes/invoice_helper.php';
                [$inv_ok, $inv_msg, $inv_id, $inv_no] = generate_payment_invoice($pdo, [
                    'source' => 'installment',
                    'source_ref' => $immediate_inserted_id,
                    'user_id' => $user_id,
                    'amount' => $immediate_amount,
                    'account_id' => $pay_account,
                    'payment_mode' => $pay_mode,
                    'paid_date' => $pay_date,
                    'instalment_number' => $immediate_inst_num,
                    'generated_by' => $admin_username,
                    'send_email' => true
                ]);
                if ($inv_ok && $inv_no) {
                    $invoice_note = " Invoice $inv_no generated.";
                }
            }

            // Pre-Commit Invariant Integrity Checks
            $chk_dup = $pdo->prepare("SELECT COUNT(*), COUNT(DISTINCT instalment_number) FROM instalment_details WHERE user_id = ?");
            $chk_dup->execute([$user_id]);
            [$tot_insts, $dist_insts] = $chk_dup->fetch(PDO::FETCH_NUM);
            if ($tot_insts !== $dist_insts) {
                throw new Exception("Integrity violation: Duplicate installment numbers detected after course migration.");
            }

            $chk_paid = $pdo->prepare("SELECT COALESCE(SUM(COALESCE(paid_amount, amount)), 0) FROM instalment_details WHERE user_id = ? AND status IN ('approved', 'paid')");
            $chk_paid->execute([$user_id]);
            $post_approved_sum = (float)$chk_paid->fetchColumn();
            $expected_approved_sum = $inst_paid + ($immediate_payment ? $immediate_amount : 0.0);
            if (round($post_approved_sum, 2) !== round($expected_approved_sum, 2)) {
                throw new Exception("Integrity violation: Historical approved installment revenue was altered during course migration.");
            }

            $pdo->commit();

            // WhatsApp Course Migration Auto-Notification (After Commit)
            try {
                require_once 'includes/communication/CommunicationEngine.php';
                $commEngine = CommunicationEngine::getInstance($pdo);

                $migration_log_id = (int)$pdo->query("SELECT id FROM student_course_migrations WHERE user_id = " . $pdo->quote($user_id) . " ORDER BY id DESC LIMIT 1")->fetchColumn();

                if ($migration_log_id > 0) {
                    // Check duplicate send protection
                    $stmtCheckDup = $pdo->prepare("
                        SELECT COUNT(*) FROM communication_queue
                        WHERE student_uid = ?
                          AND event_name = 'course_migration_completed'
                          AND template_data LIKE ?
                    ");
                    $stmtCheckDup->execute([$user_id, '%"migration_id":' . $migration_log_id . '%']);
                    $already_sent = (int)$stmtCheckDup->fetchColumn() > 0;

                    if (!$already_sent) {
                        $phone = ($student_locked['whatsapp_country_code'] ?? '') . ($student_locked['whatsapp_number'] ?? '');

                        if (!empty($phone)) {
                            $contextData = [
                                'student_uid' => $user_id,
                                'student_name' => $student_locked['name'] ?? '',
                                'student_id' => $user_id,
                                'whatsapp_number' => $phone,
                                'student_email' => $student_locked['email'] ?? '',
                                'current_course_name' => $target_course['course_name'],
                                'previous_course_name' => $student_locked['pepp_course'],
                                'new_course_name' => $target_course['course_name'],
                                'current_course_fee' => number_format($target_course_fee),
                                'previous_course_fee' => number_format($current_course_fee),
                                'new_course_fee' => number_format($target_course_fee),
                                'migration_amount_paid' => number_format($immediate_payment ? $immediate_amount : 0.0),
                                'upgrade_amount' => number_format($upgrade_amount),
                                'outstanding_balance' => number_format($outstanding_before),
                                'new_outstanding_balance' => number_format($new_outstanding),
                                'migration_date' => date('d M Y', strtotime($now_dt)),
                                'migration_reason' => $migration_reason,
                                'total_paid' => number_format($total_collected),
                                'registration_fee_paid' => number_format((float)($student_locked['paid_amount'] ?? 0)),
                                'installment_paid' => number_format(max(0.0, $total_collected - (float)($student_locked['paid_amount'] ?? 0))),
                                'payment_plan' => $new_plan,
                                'academic_year' => $student_locked['pepp_academic_year'] ?? '',
                                'previous_academic_year' => $student_locked['pepp_academic_year'] ?? '',
                                'new_academic_year' => $student_locked['pepp_academic_year'] ?? '',
                                'updated_payment_details' => $revised_schedule,
                                'migration_id' => $migration_log_id
                            ];

                            $commEngine->sendEventNotification('course_migration_completed', $phone, $contextData, $admin_username);
                        }
                    }
                }
            } catch (Exception $commEx) {
                error_log("Failed to queue WhatsApp course migration completed notification: " . $commEx->getMessage());
            }

            status_log($pdo, $user_id, $student_locked['pepp_course'], $target_course['course_name'], "Course migrated: " . $migration_reason, $admin_username);
            track_record($pdo, $user_id, 'course_migrated', "Migrated from {$student_locked['pepp_course']} to {$target_course['course_name']}. Plan: $new_plan.$invoice_note", $admin_username);
            log_admin_activity($pdo, $admin_username, 'course_migrated', "Migrated student $user_id from {$student_locked['pepp_course']} to {$target_course['course_name']}");

            $message = "Course migrated successfully.$invoice_note";
            $student = load_student($pdo, $user_id);

        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Course migration error: ' . $e->getMessage());
            if (strpos($e->getMessage(), 'student_course_migrations') !== false || strpos($e->getMessage(), '42S02') !== false || strpos($e->getMessage(), 'Base table or view not found') !== false) {
                $error = 'Course migration is temporarily unavailable because the migration database setup has not been completed. Please contact the Superadmin.';
            } else {
                $error = 'Course migration could not be completed. ' . $e->getMessage();
            }
        }
    }
    if (PHP_SAPI === 'cli' && isset($_SERVER['HTTP_X_TESTING_MODE']) && $_SERVER['HTTP_X_TESTING_MODE'] === 'true') {
        return;
    }
}

/* ── Related records ────────────────────────────────────────────── */
$installments = $approval_history = $status_logs = $track_records = [];
$onboarding = null;
try {
    $stmt = $pdo->prepare("SELECT * FROM instalment_details WHERE user_id = ? ORDER BY instalment_number ASC");
    $stmt->execute([$user_id]);
    $installments = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT h.*, pa.account_name FROM student_approval_history h LEFT JOIN payment_accounts pa ON pa.id = h.payment_account_id WHERE h.user_id = ? ORDER BY h.approval_date DESC");
    $stmt->execute([$user_id]);
    $approval_history = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT * FROM student_status_log WHERE user_id = ? ORDER BY changed_at DESC LIMIT 30");
    $stmt->execute([$user_id]);
    $status_logs = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT * FROM track_records WHERE user_id = ? ORDER BY performed_at DESC LIMIT 30");
    $stmt->execute([$user_id]);
    $track_records = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT * FROM student_onboarding WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $onboarding = $stmt->fetch();
} catch (Exception $e) {
    error_log('Profile related: ' . $e->getMessage());
}

/* ── Authoritative Payment Summary (pepp_resolve_student_financials — supports ₹0.00 scholarships & locked snapshots) ── */
$fin = pepp_resolve_student_financials($pdo, $student, $installments);
$reg_paid        = $fin['reg_paid'];
$inst_paid       = $fin['inst_paid'];
$inst_due        = $fin['scheduled_pending_amount'];
$total_collected = $fin['collected_amount'];
$net_payable     = $fin['net_payable'] !== null ? $fin['net_payable'] : 0.0;
$balance         = $fin['outstanding_balance'] !== null ? $fin['outstanding_balance'] : 0.0;
$overpaid_amt    = $fin['overpaid_amount'];
$locked_gross_fee = $fin['enrolled_gross_fee'];
$catalogue_fee    = $fin['catalogue_course_fee'];
$fee_unresolved   = $fin['fee_unresolved'] && pepp_fee_column_exists($pdo, 'users', 'course_fee_snapshot');

// Load student fee revision history (if Migration #74 installed)
$fee_revisions = [];
if (pepp_fee_table_exists($pdo, 'student_fee_revisions')) {
    try {
        $stRev = $pdo->prepare("SELECT * FROM student_fee_revisions WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 30");
        $stRev->execute([$user_id]);
        $fee_revisions = $stRev->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}

$st = $student['student_status'] ?: 'active';
$stBadge = $st === 'active' ? 'green' : ($st === 'completed' ? 'blue' : (($st === 'suspended' || $st === 'dropout') ? 'red' : 'gray'));
$days = $student['course_duration_date'] ? (int)floor((strtotime($student['course_duration_date']) - strtotime(date('Y-m-d'))) / 86400) : null;

$active_page = 'students';
$page_title  = 'Student Profile';
$page_sub    = $student['name'] . ' · ' . trim(($student['whatsapp_country_code'] ?? '') . ' ' . format_credential_text($student['whatsapp_number'], 'phone'));
include 'includes/admin_nav.php';
?>

<div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:18px; align-items:center;">
    <a class="btn btn-outline" href="studentpage.php"><i class="fas fa-arrow-left"></i> All Students</a>
    <span class="badge <?php echo $stBadge; ?>" style="cursor:pointer; display:inline-flex; align-items:center; gap:6px;" onclick="openStatusChangeModal('<?php echo htmlspecialchars($student['user_id']); ?>', '<?php echo htmlspecialchars(addslashes($student['name'])); ?>', '<?php echo $st; ?>')" title="Change Status">Status: <?php echo ucfirst($st); ?> <i class="fas fa-pen" style="font-size:0.7rem; opacity:0.8;"></i></span>
    <span class="badge <?php echo $student['onboarding_status'] === 'completed' ? 'green' : 'amber'; ?>">
        Onboarding: <?php echo ucfirst($student['onboarding_status'] ?: 'pending'); ?>
    </span>
    <?php if ($student['course_duration_date']): ?>
        <span class="badge <?php echo $days !== null && $days < 0 ? 'red' : ($days !== null && $days <= 7 ? 'amber' : 'blue'); ?>">
            Access until <?php echo date('d M Y', strtotime($student['course_duration_date'])); ?><?php echo $days !== null ? ($days < 0 ? ' (expired)' : " ({$days}d left)") : ''; ?>
        </span>
    <?php endif; ?>
    <div style="margin-left:auto; display:flex; gap:8px;">
        <?php
        $raw_wa = preg_replace('/\D/', '', $student['whatsapp_country_code'] . $student['whatsapp_number']);
        $use_wa = (is_credential_restricted('students') && !can_admin_whatsapp_chat()) ? '' : $raw_wa;

        if (is_credential_restricted('students') && !can_admin_whatsapp_chat()): ?>
            <a class="btn btn-sm btn-whatsapp" href="javascript:void(0)" onclick="alert('Access to student WhatsApp chat is restricted.')" style="opacity:0.6; cursor:not-allowed;" title="WhatsApp chat denied"><i class="fab fa-whatsapp"></i> WhatsApp</a>
        <?php else: ?>
            <a class="btn btn-sm btn-whatsapp" href="https://wa.me/<?php echo e($use_wa); ?>" target="_blank"><i class="fab fa-whatsapp"></i> WhatsApp</a>
        <?php endif; ?>

        <?php if (!is_credential_restricted('students') || can_admin_copy_original_email()): ?>
            <a class="btn btn-sm btn-outline" href="mailto:<?php echo e($student['email']); ?>"><i class="fas fa-envelope"></i> Email</a>
        <?php else: ?>
            <a class="btn btn-sm btn-outline" href="javascript:void(0)" onclick="alert('Access to student email is restricted.')" style="opacity:0.6; cursor:not-allowed;" title="Email restricted"><i class="fas fa-envelope"></i> Email</a>
        <?php endif; ?>

        <?php if (can_admin_phone_call()): ?>
            <a class="btn btn-sm btn-outline" href="tel:<?php echo e($raw_wa); ?>"><i class="fas fa-phone"></i> Call</a>
        <?php else: ?>
            <a class="btn btn-sm btn-outline" href="javascript:void(0)" onclick="alert('Access to call student is restricted.')" style="opacity:0.6; cursor:not-allowed;" title="Call restricted"><i class="fas fa-phone"></i> Call</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($message): ?><div class="alert alert-success"><i class="fas fa-circle-check"></i><span><?php echo e($message); ?></span></div><?php endif; ?>
<?php if ($error):   ?><div class="alert alert-error"><i class="fas fa-triangle-exclamation"></i><span><?php echo e($error); ?></span></div><?php endif; ?>

<?php if ($fee_unresolved): ?>
<div class="alert alert-warn" style="display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap;">
    <div style="display:flex; align-items:flex-start; gap:10px; flex:1; min-width:240px;">
        <i class="fas fa-triangle-exclamation" style="margin-top:2px;"></i>
        <span>
            <strong>Historical Course Fee Review Required:</strong>
            This student's locked gross course fee snapshot is unresolved or flagged for review. Discount adjustments and course migration are safely paused until a Super Admin confirms the agreed base fee.
            <?php if (!empty($fin['fee_review_reason'])): ?><br><small><?php echo e($fin['fee_review_reason']); ?></small><?php endif; ?>
        </span>
    </div>
    <?php if (is_super_admin()): ?>
    <button type="button" class="btn btn-sm btn-primary" onclick="openReviseFeeModal('reconcile')"><i class="fas fa-scale-balanced"></i> Reconcile Historical Fee</button>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($overpaid_amt > 0 && !is_credential_restricted('financials')): ?>
<div class="alert alert-info">
    <i class="fas fa-circle-info"></i>
    <span><strong>Account Credit / Overpayment Detected:</strong> Collected (<?php echo format_financial($total_collected, 2); ?>) exceeds net payable (<?php echo format_financial($net_payable, 2); ?>) by <strong><?php echo format_financial($overpaid_amt, 2); ?></strong>. Historical receipts remain preserved; review in <a href="fee-reconciliation.php">Fee Reconciliation</a>.</span>
</div>
<?php endif; ?>

<!-- ── PAYMENT SUMMARY ── -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Net Payable</span><span class="stat-icon violet"><i class="fas fa-tag"></i></span></div>
        <div class="stat-value"><?php echo $fin['net_payable'] !== null ? format_financial($net_payable, 0) : '<span class="badge amber">Review Req.</span>'; ?></div>
        <div class="stat-hint">
            Locked gross <?php echo $locked_gross_fee !== null ? format_financial($locked_gross_fee, 0) : '<em>Unresolved</em>'; ?>
            · Discount <?php echo format_financial($student['discount_amount'], 0); ?>
            <?php if (!empty($fin['historical_price_protected']) && !is_credential_restricted('financials')): ?>
                <div style="margin-top:3px;"><span class="badge blue" style="font-size:.66rem;"><i class="fas fa-shield-halved"></i> Live catalogue: <?php echo format_financial($catalogue_fee, 0); ?></span></div>
            <?php endif; ?>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Collected</span><span class="stat-icon green"><i class="fas fa-indian-rupee-sign"></i></span></div>
        <div class="stat-value"><?php echo format_financial($total_collected, 0); ?></div>
        <div class="stat-hint">Reg <?php echo format_financial($reg_paid, 0); ?> · Installments <?php echo format_financial($inst_paid, 0); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Balance</span><span class="stat-icon <?php echo $balance > 0 ? 'amber' : 'green'; ?>"><i class="fas fa-scale-balanced"></i></span></div>
        <div class="stat-value"><?php echo format_financial($balance, 0); ?></div>
        <div class="stat-hint">
            Scheduled unpaid <?php echo format_financial($inst_due, 0); ?>
            <?php if ($overpaid_amt > 0): ?> · <span class="badge blue" style="font-size:.66rem;">Credit <?php echo format_financial($overpaid_amt, 2); ?></span><?php endif; ?>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Plan</span><span class="stat-icon blue"><i class="fas fa-calendar-days"></i></span></div>
        <div class="stat-value" style="font-size:1.1rem; line-height:2.1;"><?php echo e($student['payment_plan'] ?: 'One Time'); ?></div>
        <div class="stat-hint"><?php echo e($student['payment_mode'] ?: '-'); ?><?php echo $student['payment_account_name'] ? ' · ' . e($student['payment_account_name']) : ''; ?></div>
    </div>
</div>

<!-- ── PHOTO + OVERVIEW ── -->
<div class="panel">
    <div class="panel-head"><span class="head-icon"><i class="fas fa-id-card"></i></span><h2>Overview</h2></div>
    <div class="panel-body" style="display:flex; gap:24px; flex-wrap:wrap;">
        <div style="flex-shrink:0; display:flex; flex-direction:column; align-items:center; gap:8px;">
            <div style="position:relative;">
                <?php echo render_photo_box($student['user_photo'] ?? '', 110); ?>
                <button class="btn btn-sm btn-soft-violet" onclick="openModal('update-attachments-modal')" style="margin-top:8px; display:flex; align-items:center; gap:6px; font-size:0.75rem; width:100%; justify-content:center;">
                    <i class="fas fa-edit"></i> Edit Attachments
                </button>
            </div>
            <?php if (!empty($student['payment_screenshot'])): ?>
                <div style="margin-top:2px;">
                    <?php if (upload_is_image($student['payment_screenshot'])): ?>
                        <a class="proof-link" href="<?php echo e($student['payment_screenshot']); ?>" target="_blank"><i class="fas fa-receipt"></i> Reg. receipt</a>
                    <?php elseif (upload_is_pdf($student['payment_screenshot'])): ?>
                        <a class="proof-link" href="<?php echo e($student['payment_screenshot']); ?>" target="_blank" style="color:#dc2626;"><i class="fas fa-file-pdf"></i> Reg. receipt (PDF)</a>
                    <?php else: ?>
                        <a class="proof-link" href="<?php echo e($student['payment_screenshot']); ?>" target="_blank"><i class="fas fa-file-lines"></i> Reg. receipt</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="detail-list" style="flex:1;">
            <div class="detail-row"><div class="dl">WhatsApp Number</div><div class="dv"><?php echo trim(($student['whatsapp_country_code'] ?? '') . ' ' . format_credential($student['whatsapp_number'], 'phone')); ?></div></div>
            <div class="detail-row"><div class="dl">Gender / DOB</div><div class="dv"><?php echo e($student['gender']); ?> · <?php echo $student['date_of_birth'] ? date('d M Y', strtotime($student['date_of_birth'])) : '-'; ?></div></div>
            <div class="detail-row"><div class="dl">PEPP Course</div><div class="dv" style="display:flex; justify-content:space-between; align-items:center; width:100%;"><?php echo e($student['pepp_course']); ?> (<?php echo e($student['pepp_academic_year']); ?>) <?php if ($student['status'] === 'approved' && !is_credential_restricted('financials') && can_access('students')): ?><button class="btn btn-xs btn-soft-violet" onclick="openMigrateCourseModal()" style="font-size:0.75rem; padding: 2px 8px; margin-left:10px;"><i class="fas fa-shuffle"></i> Migrate / Upgrade</button><?php endif; ?></div></div>
            <div class="detail-row"><div class="dl">Joined</div><div class="dv"><?php echo $student['joined_date'] ? date('d M Y', strtotime($student['joined_date'])) : '-'; ?></div></div>
            <div class="detail-row"><div class="dl">Approved by</div><div class="dv"><?php echo e($student['approved_by'] ?: '-'); ?><?php echo $student['approval_date'] ? ' · ' . date('d M Y', strtotime($student['approval_date'])) : ''; ?></div></div>
            <div class="detail-row"><div class="dl">PEPP Kit</div><div class="dv"><?php echo e($student['peppkit_eligible'] ?: 'Not Eligible'); ?></div></div>
            <div class="detail-row"><div class="dl">College / School</div><div class="dv"><?php echo e($student['college_school']); ?></div></div>
            <div class="detail-row"><div class="dl">Current course</div><div class="dv"><?php echo e($student['course']); ?> - <?php echo e($student['university_board']); ?></div></div>
            <div class="detail-row"><div class="dl">Remaining semesters</div><div class="dv"><?php echo e($student['remaining_semesters'] ?: '-'); ?></div></div>
            <div class="detail-row"><div class="dl">Address</div><div class="dv"><?php echo format_credential($student['postal_address'], 'address'); ?>, <?php echo e($student['place_post_office']); ?>, <?php echo e($student['district']); ?>, <?php echo e($student['state']); ?> - <?php echo e($student['postal_pincode']); ?></div></div>
            <div class="detail-row"><div class="dl">Registered</div><div class="dv"><?php echo date('d M Y, h:i A', strtotime($student['created_at'])); ?><?php echo $student['ip_address'] ? ' · IP ' . e($student['ip_address']) : ''; ?></div></div>
            <div class="detail-row"><div class="dl">Source</div><div class="dv"><?php echo e($student['how_know_pepp'] ?: '-'); ?></div></div>
            <?php if (!empty($student['referral_code'])): ?>
                <div class="detail-row"><div class="dl">Referral Code</div><div class="dv"><span class="badge violet" style="font-size:0.75rem; padding: 2px 8px; display:inline-flex; align-items:center; gap:4px;"><i class="fas fa-gift"></i> <?php echo e($student['referral_code']); ?></span> (<?php echo format_financial($student['coupon_discount'], 0); ?> discount)</div></div>
            <?php elseif (!empty($student['applied_coupon'])): ?>
                <div class="detail-row"><div class="dl">Applied Coupon</div><div class="dv"><span class="badge green" style="font-size:0.75rem; padding: 2px 8px; display:inline-flex; align-items:center; gap:4px;"><i class="fas fa-ticket"></i> <?php echo e($student['applied_coupon']); ?></span> (<?php echo format_financial($student['coupon_discount'], 0); ?> discount)</div></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ── INSTALLMENTS ── -->
<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--pink-soft);color:var(--pink-ink);"><i class="fas fa-money-bill-wave"></i></span>
        <h2>Installments</h2>
        <div class="head-right" style="display:flex; gap:8px; align-items:center;">
            <?php if (can_admin_export()): ?>
                <a class="btn btn-sm btn-soft-green" href="?user_id=<?php echo urlencode($student['user_id']); ?>&export=excel"><i class="fas fa-file-excel"></i> Export to Excel</a>
            <?php endif; ?>
            <?php if ($student['status'] === 'approved' && !is_credential_restricted('financials') && can_admin_edit()): ?>
                <button type="button" class="btn btn-sm btn-outline" onclick="openEditInstallmentsModal('due-dates')"><i class="fas fa-calendar-pen"></i> Edit Due Dates</button>
                <button type="button" class="btn btn-sm btn-primary" onclick="openEditInstallmentsModal('discount')"><i class="fas fa-sliders"></i> Adjust Discount / Schedule</button>
            <?php endif; ?>
            <?php if (is_super_admin()): ?>
                <button type="button" class="btn btn-sm btn-soft-amber" onclick="openReviseFeeModal('<?php echo $fee_unresolved ? 'reconcile' : 'override'; ?>')"><i class="fas fa-scale-balanced"></i> <?php echo $fee_unresolved ? 'Reconcile Fee' : 'Revise Base Fee'; ?></button>
            <?php endif; ?>
            <a class="btn btn-sm btn-outline" href="phpinstalmentpaymentupdate.php">All payments <i class="fas fa-arrow-right"></i></a>
        </div>
    </div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($installments)): ?>
            <div class="empty-state"><i class="fas fa-circle-check"></i><p>No installments scheduled - one-time payment plan.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>#</th><th>Amount</th><th>Due Date</th><th>Paid Date</th><th>Proof</th><th>Status</th><th>Reviewed by</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($installments as $i):
                $ist = $i['status'];
                $iRej = ($ist === 'pending' && !$i['paid_date'] && !empty($i['rejected_at']));
                $isOverdue = $ist === 'pending' && !$i['paid_date'] && !$iRej && strtotime($i['due_date']) < time();
                $b = in_array($ist, ['approved','paid']) ? 'green' : ($ist === 'rejected' || $iRej ? 'red' : ($isOverdue ? 'red' : 'amber'));
                $label = in_array($ist, ['approved','paid']) ? 'Approved' : ($ist === 'rejected' ? 'Rejected' : ($iRej ? 'Awaiting re-payment' : ($i['paid_date'] ? 'Pending review' : ($isOverdue ? 'Overdue' : 'Upcoming'))));
            ?>
                <tr>
                    <td class="cell-main">#<?php echo (int)$i['instalment_number']; ?></td>
                    <td>
                        <?php echo format_financial($i['amount'], 0); ?>
                        <?php if ($i['paid_amount'] && (float)$i['paid_amount'] !== (float)$i['amount']): ?>
                            <div class="cell-sub">paid <?php echo format_financial($i['paid_amount'], 0); ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="cell-sub"><?php echo date('d M Y', strtotime($i['due_date'])); ?></td>
                    <td class="cell-sub"><?php echo $i['paid_date'] ? date('d M Y', strtotime($i['paid_date'])) : '-'; ?></td>
                    <td><?php if ($i['payment_reference']): ?><a class="proof-link" href="<?php echo e($i['payment_reference']); ?>" target="_blank"><i class="fas fa-receipt"></i> View</a><?php else: ?><span class="cell-sub">-</span><?php endif; ?></td>
                    <td><span class="badge <?php echo $b; ?>"><?php echo $label; ?></span></td>
                    <td class="cell-sub"><?php echo e($i['approved_by'] ?: $i['rejected_by'] ?: '-'); ?></td>
                    <td><?php if ($ist === 'pending' && $i['paid_date']): ?><a class="btn btn-sm btn-soft-violet" href="payment-review.php?id=<?php echo (int)$i['id']; ?>"><i class="fas fa-magnifying-glass"></i> Review</a><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- ── EDIT PROFILE ── -->
<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-pen-to-square"></i></span><h2>Edit Details</h2></div>
    <div class="panel-body">
        <form method="POST">
            <?php echo csrf_field(); ?>
            <div class="form-grid">
                <div class="field"><label>Name</label><input type="text" name="name" value="<?php echo e($student['name']); ?>"></div>
                <div class="field"><label>Email</label><input type="text" name="email" value="<?php echo htmlspecialchars(format_credential_text($student['email'], 'email'), ENT_QUOTES, 'UTF-8'); ?>"></div>
                <div class="field"><label>WhatsApp Code</label><input type="text" name="whatsapp_country_code" value="<?php echo e($student['whatsapp_country_code']); ?>"></div>
                <div class="field"><label>WhatsApp Number</label><input type="text" name="whatsapp_number" value="<?php echo htmlspecialchars(format_credential_text($student['whatsapp_number'], 'phone'), ENT_QUOTES, 'UTF-8'); ?>"></div>
                <div class="field"><label>Mobile Number</label><input type="text" name="mobile_number" value="<?php echo htmlspecialchars(format_credential_text($student['mobile_number'], 'phone'), ENT_QUOTES, 'UTF-8'); ?>"></div>
                <div class="field"><label>Emergency Contact</label><input type="text" name="emergency_contact" value="<?php echo e($student['emergency_contact']); ?>"></div>
                <div class="field full"><label>Postal Address</label><textarea name="postal_address"><?php echo htmlspecialchars(format_credential_text($student['postal_address'], 'address'), ENT_QUOTES, 'UTF-8'); ?></textarea></div>
                <div class="field"><label>PIN Code</label><input type="text" name="postal_pincode" value="<?php echo e($student['postal_pincode']); ?>"></div>
                <div class="field"><label>State</label><input type="text" name="state" value="<?php echo e($student['state']); ?>"></div>
                <div class="field"><label>District</label><input type="text" name="district" value="<?php echo e($student['district']); ?>"></div>
                <div class="field"><label>Place / Post Office</label><input type="text" name="place_post_office" value="<?php echo e($student['place_post_office']); ?>"></div>
                <div class="field"><label>College / School</label><input type="text" name="college_school" value="<?php echo e($student['college_school']); ?>"></div>
                <div class="field"><label>Current Course</label><input type="text" name="course" value="<?php echo e($student['course']); ?>"></div>
                <div class="field"><label>University / Board</label><input type="text" name="university_board" value="<?php echo e($student['university_board']); ?>"></div>
                <div class="field"><label>Instagram</label><input type="text" name="instagram_id" value="<?php echo e($student['instagram_id']); ?>"></div>
                <div class="field"><label>PEPP Kit</label>
                    <select name="peppkit_eligible">
                        <option value="Not Eligible" <?php echo $student['peppkit_eligible'] !== 'Eligible' ? 'selected' : ''; ?>>Not Eligible</option>
                        <option value="Eligible" <?php echo $student['peppkit_eligible'] === 'Eligible' ? 'selected' : ''; ?>>Eligible</option>
                    </select></div>
                <div class="field">
                    <label>Payment Plan (Managed via Schedule Workflow)</label>
                    <input type="text" readonly value="<?php echo e($student['payment_plan'] ?: 'One Time'); ?>" style="opacity:.8; cursor:default;">
                </div>
                <div class="field">
                    <label>Approved Discount (₹) <span class="badge gray" style="font-size:.64rem;">Atomic Workflow Only</span></label>
                    <div style="display:flex; gap:8px; align-items:center;">
                        <input type="text" readonly value="<?php echo is_credential_restricted('financials') ? '***' : e(number_format((float)$student['discount_amount'], 2)); ?>" style="opacity:.8; cursor:default; flex:1;">
                        <?php if ($student['status'] === 'approved' && !is_credential_restricted('financials') && can_admin_edit()): ?>
                            <button type="button" class="btn btn-sm btn-outline" onclick="openEditInstallmentsModal('discount')" title="Adjust discount and installment schedule atomically"><i class="fas fa-sliders"></i> Adjust</button>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="field"><label>Discount Remark</label><input type="text" name="discount_remark" value="<?php echo e($student['discount_remark']); ?>"></div>
            </div>
            <div style="display:flex; justify-content:flex-end; margin-top:16px;">
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- ── ONBOARDING RECORD ── -->
<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--teal-soft);color:var(--teal-ink);"><i class="fas fa-handshake"></i></span>
        <h2>Onboarding Checklist</h2>
        <div class="head-right"><a class="btn btn-sm btn-outline" href="studentonboarding.php">Onboarding queue <i class="fas fa-arrow-right"></i></a></div>
    </div>
    <div class="panel-body">
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="update_onboarding">
            <div style="display:flex; flex-direction:column; gap:12px; margin-bottom:15px;">
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin:0; cursor:pointer;">
                    <input type="checkbox" name="app_access_provided" value="Yes" <?php echo ($onboarding && $onboarding['app_access_provided'] === 'Yes') ? 'checked' : ''; ?>>
                    App access provided
                </label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin:0; cursor:pointer;">
                    <input type="checkbox" name="saved_to_contacts" value="Yes" <?php echo ($onboarding && $onboarding['saved_to_contacts'] === 'Yes') ? 'checked' : ''; ?>>
                    Saved to contacts
                </label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin:0; cursor:pointer;">
                    <input type="checkbox" name="added_whatsapp_groups" value="Yes" <?php echo ($onboarding && $onboarding['added_whatsapp_groups'] === 'Yes') ? 'checked' : ''; ?>>
                    Added to WhatsApp groups
                </label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin:0; cursor:pointer;">
                    <input type="checkbox" name="semester_guide_provided" value="Yes" <?php echo ($onboarding && $onboarding['semester_guide_provided'] === 'Yes') ? 'checked' : ''; ?>>
                    Semester guide provided
                </label>
            </div>
            <?php if ($onboarding): ?>
                <div class="cell-sub" style="margin-bottom:12px;">
                    Last updated by: <strong><?php echo e($onboarding['onboarded_by']); ?></strong> on <?php echo date('d M Y, h:i A', strtotime($onboarding['updated_at'] ?: $onboarding['onboarded_at'])); ?>
                </div>
            <?php endif; ?>
            <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-save"></i> Save Onboarding Checklist</button>
        </form>
    </div>
</div>

<!-- ── HISTORY & LOGS ── -->
<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--amber-soft);color:var(--amber-ink);"><i class="fas fa-clock-rotate-left"></i></span><h2>Approval History</h2></div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($approval_history)): ?>
            <div class="empty-state"><i class="fas fa-clock-rotate-left"></i><p>No approval events recorded.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>Action</th><th>By</th><th>Mode / Account</th><th>Plan</th><th>Discount</th><th>Date</th><th>Notes</th></tr></thead>
            <tbody>
            <?php foreach ($approval_history as $h): ?>
                <tr>
                    <td><span class="badge <?php echo $h['action'] === 'approved' ? 'green' : ($h['action'] === 'rejected' ? 'red' : 'gray'); ?>"><?php echo ucfirst($h['action']); ?></span></td>
                    <td class="cell-sub"><?php echo e($h['approved_by']); ?></td>
                    <td class="cell-sub"><?php echo e($h['payment_mode']); ?><?php echo $h['account_name'] ? ' · ' . e($h['account_name']) : ''; ?></td>
                    <td class="cell-sub"><?php echo e($h['payment_plan']); ?></td>
                    <td class="cell-sub"><?php echo format_financial($h['discount_amount'], 0); ?></td>
                    <td class="cell-sub"><?php echo date('d M Y, h:i A', strtotime($h['approval_date'])); ?></td>
                    <td class="cell-sub"><?php echo e($h['notes'] ?: $h['discount_remark'] ?: '-'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- ── COURSE MIGRATION HISTORY ── -->
<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--violet-soft);color:var(--violet-ink);"><i class="fas fa-shuffle"></i></span>
        <h2>Course Migration History</h2>
    </div>
    <div class="panel-body flush table-wrap">
        <?php
        $migrations = [];
        try {
            $stmt = $pdo->prepare("SELECT * FROM student_course_migrations WHERE user_id = ? ORDER BY migrated_at DESC");
            $stmt->execute([$user_id]);
            $migrations = $stmt->fetchAll();
        } catch (Exception $e) {}

        if (empty($migrations)):
        ?>
            <div class="empty-state"><i class="fas fa-shuffle"></i><p>No course migrations recorded.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Previous Course</th>
                    <th>New Course</th>
                    <th>Paid at Migration</th>
                    <th>Upgrade Fee</th>
                    <th>New Outstanding</th>
                    <th>Payment Schedule</th>
                    <th>Reason</th>
                    <th>By</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($migrations as $m): ?>
                <tr>
                    <td class="cell-sub"><?php echo date('d M Y, h:i A', strtotime($m['migrated_at'])); ?></td>
                    <td>
                        <?php echo e($m['old_course']); ?>
                        <div class="cell-sub">Fee: <?php echo format_financial($m['old_course_fee'], 0); ?></div>
                    </td>
                    <td>
                        <strong><?php echo e($m['new_course']); ?></strong>
                        <div class="cell-sub">Fee: <?php echo format_financial($m['new_course_fee'], 0); ?></div>
                    </td>
                    <td class="cell-sub"><?php echo format_financial($m['paid_amount_at_migration'], 0); ?></td>
                    <td>
                        <?php echo format_financial($m['upgrade_amount'], 0); ?>
                        <?php if ($m['outstanding_after'] > 0): ?>
                            <div class="cell-sub">(Pending)</div>
                        <?php else: ?>
                            <div class="cell-sub" style="color:var(--green-ink);">(Paid)</div>
                        <?php endif; ?>
                    </td>
                    <td class="cell-sub"><?php echo format_financial($m['outstanding_after'], 0); ?></td>
                    <td class="cell-sub" style="font-size:0.8rem; color:#4b5563; font-weight:500;"><?php echo e($m['revised_installment_schedule'] ?? 'One Time / None'); ?></td>
                    <td class="cell-sub" style="word-break:break-word; max-width:200px;"><?php echo e($m['migration_reason']); ?></td>
                    <td class="cell-sub"><?php echo e($m['migrated_by']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- ── REMARKS & REMINDERS ── -->
<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-ink);"><i class="fas fa-clipboard"></i></span>
        <h2>Remarks &amp; Reminders</h2>
        <div class="head-right">
            <button class="btn btn-sm btn-primary" onclick="openAddRemarkModal()"><i class="fas fa-plus"></i> Add Remark / Note</button>
        </div>
    </div>
    <div class="panel-body flush table-wrap">
        <?php
        $remarks = [];
        try {
            $stmt = $pdo->prepare("
                SELECT sr.*, r.title AS reminder_title, r.remind_at, r.status AS reminder_status
                FROM student_remarks sr
                LEFT JOIN reminders r ON r.id = sr.reminder_id
                WHERE sr.user_id = ?
                ORDER BY sr.created_at DESC
            ");
            $stmt->execute([$user_id]);
            $remarks = $stmt->fetchAll();
        } catch (Exception $e) {}

        if (empty($remarks)):
        ?>
            <div class="empty-state" style="padding:20px;"><i class="fas fa-clipboard"></i><p>No remarks or notes added yet.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>By</th>
                    <th>Remark / Note</th>
                    <th>Linked Reminder</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($remarks as $rem): ?>
                <tr>
                    <td class="cell-sub" style="white-space:nowrap;"><?php echo date('d M Y, h:i A', strtotime($rem['created_at'])); ?></td>
                    <td class="cell-sub"><?php echo e($rem['created_by']); ?></td>
                    <td style="word-break:break-word; max-width:300px;"><?php echo nl2br(e($rem['remark'])); ?></td>
                    <td class="cell-sub">
                        <?php if ($rem['reminder_id']): ?>
                            <strong><?php echo e($rem['reminder_title']); ?></strong><br>
                            <i class="fas fa-clock"></i> <?php echo date('d M Y, h:i A', strtotime($rem['remind_at'])); ?><br>
                            <span class="badge <?php echo $rem['reminder_status'] === 'completed' ? 'green' : ($rem['reminder_status'] === 'dismissed' ? 'gray' : 'amber'); ?>">
                                <?php echo ucfirst($rem['reminder_status']); ?>
                            </span>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                    <td style="text-align:right; white-space:nowrap;">
                        <button class="btn btn-sm btn-soft-blue" onclick='openEditRemarkModal(<?php echo json_encode($rem, JSON_HEX_APOS|JSON_HEX_QUOT); ?>)'><i class="fas fa-pen"></i></button>
                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this remark?');">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="delete_remark">
                            <input type="hidden" name="remark_id" value="<?php echo (int)$rem['id']; ?>">
                            <button class="btn btn-sm btn-soft-red"><i class="fas fa-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- ── STUDENT FEE REVISION HISTORY ── -->
<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--amber-soft);color:var(--amber-ink);"><i class="fas fa-scale-balanced"></i></span>
        <h2>Fee Revision &amp; Audit History</h2>
    </div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($fee_revisions)): ?>
            <div class="empty-state"><i class="fas fa-shield-halved"></i><p>No individual fee revisions recorded — enrolled fee remains untouched.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>When</th><th>Type</th><th>Gross Snapshot</th><th>Discount</th><th>Net Payable</th><th>Authorized By &amp; Reason</th></tr></thead>
            <tbody>
            <?php foreach ($fee_revisions as $fr): ?>
                <tr>
                    <td class="cell-sub" style="white-space:nowrap;"><?php echo date('d M Y, h:i A', strtotime($fr['created_at'])); ?></td>
                    <td><span class="badge violet"><?php echo e(ucwords(str_replace('_', ' ', (string)$fr['revision_type']))); ?></span></td>
                    <td class="cell-sub" style="white-space:nowrap;">
                        <?php echo $fr['old_course_fee_snapshot'] !== null ? format_financial($fr['old_course_fee_snapshot'], 2) : '<em>NULL</em>'; ?>
                        &rarr;
                        <strong><?php echo $fr['new_course_fee_snapshot'] !== null ? format_financial($fr['new_course_fee_snapshot'], 2) : '<em>NULL</em>'; ?></strong>
                    </td>
                    <td class="cell-sub" style="white-space:nowrap;">
                        <?php echo $fr['old_discount_amount'] !== null ? format_financial($fr['old_discount_amount'], 2) : '-'; ?>
                        &rarr;
                        <?php echo $fr['new_discount_amount'] !== null ? format_financial($fr['new_discount_amount'], 2) : '-'; ?>
                    </td>
                    <td class="cell-sub" style="white-space:nowrap;">
                        <?php echo $fr['old_total_fee'] !== null ? format_financial($fr['old_total_fee'], 2) : '-'; ?>
                        &rarr;
                        <strong><?php echo $fr['new_total_fee'] !== null ? format_financial($fr['new_total_fee'], 2) : '-'; ?></strong>
                    </td>
                    <td class="cell-sub">
                        <strong><?php echo e($fr['authorized_by_username']); ?></strong>: <?php echo e($fr['reason']); ?>
                        <?php if (!empty($fr['evidence_ref'])): ?><div style="font-size:.72rem;">Ref: <?php echo e($fr['evidence_ref']); ?></div><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<div class="panel">
    <div class="panel-head"><span class="head-icon" style="background:var(--card);color:var(--secondary);"><i class="fas fa-list-ul"></i></span><h2>Activity Log</h2></div>
    <div class="panel-body flush table-wrap">
        <?php if (empty($status_logs) && empty($track_records)): ?>
            <div class="empty-state"><i class="fas fa-list-ul"></i><p>No activity recorded.</p></div>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>When</th><th>Type</th><th>Details</th><th>By</th></tr></thead>
            <tbody>
            <?php
            $events = [];
            foreach ($status_logs as $l) {
                $events[] = [
                    'time' => $l['changed_at'],
                    'type' => $l['old_status'] === 'remark' ? 'Remark' : 'Status: ' . $l['old_status'] . ' → ' . $l['new_status'],
                    'details' => $l['reason'],
                    'by' => $l['changed_by'],
                ];
            }
            foreach ($track_records as $t) {
                $events[] = [
                    'time' => $t['performed_at'],
                    'type' => ucwords(str_replace('_', ' ', $t['action_type'])),
                    'details' => $t['action_details'],
                    'by' => $t['performed_by'],
                ];
            }
            usort($events, function ($a, $b) { return strtotime($b['time']) <=> strtotime($a['time']); });
            foreach (array_slice($events, 0, 40) as $ev): ?>
                <tr>
                    <td class="cell-sub" style="white-space:nowrap;"><?php echo date('d M Y, h:i A', strtotime($ev['time'])); ?></td>
                    <td><span class="badge gray"><?php echo e($ev['type']); ?></span></td>
                    <td class="cell-sub"><?php echo e($ev['details'] ?: '-'); ?></td>
                    <td class="cell-sub"><?php echo e($ev['by']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php if (can_delete()): ?>
<!-- ── DANGER ZONE (Super Admin only) ── -->
<div class="panel" style="border-color:#fecaca;">
    <div class="panel-head" style="background:var(--red-soft);">
        <span class="head-icon" style="background:#fff;color:var(--red-ink);"><i class="fas fa-triangle-exclamation"></i></span>
        <h2 style="color:var(--red-ink);">Danger Zone - Super Admin</h2>
    </div>
    <div class="panel-body" style="display:flex; gap:16px; align-items:center; flex-wrap:wrap;">
        <?php if ($student['status'] === 'approved'):
            $revertBlocked = ($fin['has_paid_installments'] || $fin['inflight_installment_num'] !== null);
        ?>
        <div style="flex:1; min-width:240px;">
            <div class="cell-main">Revert approval - move back to pending (Safe Mode)</div>
            <div class="cell-sub">
                Returns the student to Approvals while <strong>preserving the locked course fee snapshot, registration payment, and all issued historical invoices</strong> (invoices are never deleted or auto-voided).
                <?php if ($revertBlocked): ?>
                    <br><strong style="color:var(--red-ink);">Blocked:</strong> This student has paid or submitted installment records. Use Course Migration, Discount Adjustment, or Revise Base Fee instead.
                <?php endif; ?>
            </div>
        </div>
        <button type="button" class="btn btn-soft-amber" <?php echo $revertBlocked ? 'disabled title="Blocked while installment payments exist"' : 'onclick="openModal(\'revert-approval-modal\')"'; ?>>
            <i class="fas fa-rotate-left"></i> Revert to Pending
        </button>
        <div style="flex-basis:100%; height:0; border-top:1px dashed var(--border); margin:4px 0;"></div>
        <?php endif; ?>
        <div style="flex:1; min-width:240px;">
            <div class="cell-main">Delete this student permanently</div>
            <div class="cell-sub">Removes the student, all installments, onboarding records and configuration. A deletion record is kept in the approval history and activity log. This cannot be undone.</div>
        </div>
        <form method="POST" onsubmit="return confirm('PERMANENTLY DELETE ' + <?php echo json_encode($student['name']); ?> + ' (<?php echo e($student['user_id']); ?>) and ALL related data?\n\nThis cannot be undone.');">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="delete_student">
            <button type="submit" class="btn btn-danger"><i class="fas fa-trash"></i> Delete Student &amp; All Data</button>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ── DUAL-MODE INSTALLMENT & ATOMIC DISCOUNT MODAL (OD-CF-5 & OD-CF-9) ── -->
<div class="modal-backdrop" id="edit-installments-modal">
    <div class="modal" style="max-width:680px; width:94%;">
        <div class="modal-head">
            <h3><i class="fas fa-sliders" style="color:var(--accent);"></i> Financial Schedule &amp; Discount Controls</h3>
            <button type="button" class="modal-close" onclick="closeModal('edit-installments-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <div style="display:flex; gap:8px; padding:12px 20px 0; border-bottom:1px solid var(--border); background:var(--surface);">
            <button type="button" class="btn btn-sm btn-primary" id="ei-tab-btn-discount" onclick="switchEITab('discount')" style="border-bottom-left-radius:0; border-bottom-right-radius:0;">
                <i class="fas fa-sliders"></i> Adjust Discount &amp; Redistribute Schedule
            </button>
            <button type="button" class="btn btn-sm btn-outline" id="ei-tab-btn-due" onclick="switchEITab('due-dates')" style="border-bottom-left-radius:0; border-bottom-right-radius:0;">
                <i class="fas fa-calendar-pen"></i> Edit Due Dates Only
            </button>
        </div>

        <!-- TAB 1: ATOMIC DISCOUNT + SCHEDULE REDISTRIBUTION (OD-CF-9) -->
        <form method="POST" id="edit-installments-form" onsubmit="return validateAtomicDiscountForm()">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="edit_installments">
            <input type="hidden" name="expected_total_fee" value="<?php echo e(number_format((float)$student['total_fee'], 2, '.', '')); ?>">
            <input type="hidden" name="expected_discount" value="<?php echo e(number_format((float)$student['discount_amount'], 2, '.', '')); ?>">
            <input type="hidden" name="expected_collected_total" value="<?php echo e(number_format((float)$total_collected, 2, '.', '')); ?>">
            <div class="modal-body" style="max-height:68vh; overflow-y:auto;">
                <?php if ($fee_unresolved): ?>
                <div class="alert alert-error" style="margin-bottom:12px;">
                    <i class="fas fa-lock"></i>
                    <span><strong>Historical Fee Unresolved:</strong> Discount and schedule redistribution are locked until a Super Admin reconciles the student's base course fee. You may still use the <strong>Edit Due Dates Only</strong> tab.</span>
                </div>
                <?php endif; ?>

                <div class="fee-preview-grid" style="margin-bottom:14px;">
                    <div class="fee-preview-cell">
                        <span>Locked Gross Fee</span>
                        <strong><?php echo $locked_gross_fee !== null ? format_financial($locked_gross_fee, 2) : 'Unresolved'; ?></strong>
                    </div>
                    <div class="fee-preview-cell">
                        <span>Actual Collected</span>
                        <strong><?php echo format_financial($total_collected, 2); ?></strong>
                    </div>
                    <div class="fee-preview-cell">
                        <span>Revised Net Payable</span>
                        <strong id="ei-preview-net">—</strong>
                    </div>
                    <div class="fee-preview-cell">
                        <span>Revised Remaining</span>
                        <strong id="ei-preview-rem">—</strong>
                    </div>
                </div>

                <div id="ei-overpayment-warning" class="alert alert-warn" style="display:none; margin-bottom:12px;">
                    <i class="fas fa-triangle-exclamation"></i>
                    <div>
                        <div id="ei-overpayment-text"></div>
                        <?php if (is_super_admin()): ?>
                        <label style="display:flex; align-items:flex-start; gap:8px; margin-top:8px; font-weight:700; cursor:pointer;">
                            <input type="checkbox" name="confirm_overpayment_reconciliation" id="ei-overpay-cb" value="1" style="margin-top:2px; width:16px; height:16px;">
                            <span>Super Admin Overpayment Reconciliation: acknowledge excess credit (no silent refund or negative balance will be created).</span>
                        </label>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label>Proposed Approved Discount (₹)</label>
                        <input type="number" name="discount_amount" id="ei-discount" min="0" step="0.01" value="<?php echo e($student['discount_amount']); ?>" oninput="recalcEI()">
                    </div>
                    <div class="field">
                        <label>Discount Remark</label>
                        <input type="text" name="discount_remark" id="ei-discount-remark" value="<?php echo e($student['discount_remark']); ?>" placeholder="Optional remark">
                    </div>
                    <div class="field">
                        <label>Payment Plan</label>
                        <select name="payment_plan" id="ei-plan" onchange="generateEIFields(true)">
                            <?php foreach (['One Time','2 Installments','3 Installments','4 Installments','5 Installments'] as $pl): ?>
                                <option value="<?php echo $pl; ?>"><?php echo $pl; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Adjustment Reason <span class="req">*</span></label>
                        <input type="text" name="adjustment_reason" id="ei-reason" required minlength="3" placeholder="e.g. Approved merit discount / installment reschedule">
                    </div>
                </div>

                <div style="margin-top:14px; border-top:1px dashed var(--border); padding-top:12px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; gap:8px; flex-wrap:wrap;">
                        <div style="font-weight:700; font-size:0.85rem;">Unpaid Installment Redistribution (Paid rows locked)</div>
                        <button type="button" class="btn btn-xs btn-outline" onclick="generateEIFields(true)"><i class="fas fa-wand-magic-sparkles"></i> Auto-Split Exact Balance</button>
                    </div>
                    <div id="ei-fields-container"></div>
                    <div id="ei-sum-status" style="margin-top:8px; font-size:.82rem; font-weight:700;"></div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal('edit-installments-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary" id="ei-submit-btn" <?php echo $fee_unresolved ? 'disabled' : ''; ?>><i class="fas fa-floppy-disk"></i> Save Atomic Adjustment</button>
            </div>
        </form>

        <!-- TAB 2: DUE-DATE-ONLY EDIT (OD-CF-5 — works on legacy rounding & overpaid schedules!) -->
        <form method="POST" id="edit-due-dates-form" style="display:none;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="edit_installment_due_dates">
            <div class="modal-body" style="max-height:68vh; overflow-y:auto;">
                <div class="alert alert-info" style="margin-bottom:12px; font-size:.82rem;">
                    <i class="fas fa-calendar-check"></i>
                    <span><strong>Zero Monetary Mutation:</strong> Only unpaid installment due dates are updated here. Locked gross fee, discount, net payable, and installment rupee amounts stay untouched (safe for legacy schedules).</span>
                </div>
                <?php
                $editableDueRows = array_values(array_filter($installments, function ($r) {
                    return ($r['status'] ?? '') === 'pending' && empty($r['paid_date']);
                }));
                if (empty($editableDueRows)): ?>
                    <div class="empty-state"><i class="fas fa-calendar-check"></i><p>No editable unpaid pending installments.</p></div>
                <?php else: ?>
                    <?php foreach ($editableDueRows as $er): ?>
                    <div style="display:grid; grid-template-columns:110px 1fr 1.2fr; gap:10px; align-items:center; margin-bottom:8px;">
                        <div style="font-weight:700; font-size:.84rem;">Installment #<?php echo (int)$er['instalment_number']; ?></div>
                        <input type="text" readonly value="<?php echo format_financial($er['amount'], 2); ?>" style="opacity:.75; cursor:default;">
                        <input type="date" name="due_only_<?php echo (int)$er['instalment_number']; ?>" value="<?php echo e($er['due_date']); ?>" required>
                    </div>
                    <?php endforeach; ?>
                    <div class="field" style="margin-top:12px;">
                        <label>Reason for Due Date Change (optional)</label>
                        <input type="text" name="due_date_reason" placeholder="e.g. Student requested 15-day extension">
                    </div>
                <?php endif; ?>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal('edit-installments-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary" <?php echo empty($editableDueRows) ? 'disabled' : ''; ?>><i class="fas fa-calendar-check"></i> Save Due Dates Only</button>
            </div>
        </form>
    </div>
</div>

<?php if (is_super_admin()): ?>
<!-- ── SUPER ADMIN: INDIVIDUAL BASE FEE OVERRIDE / RECONCILIATION MODAL (OD-CF-7 / OD-CF-3 / OD-CF-4) ── -->
<div class="modal-backdrop" id="revise-fee-modal">
    <div class="modal" style="max-width:620px; width:94%;">
        <div class="modal-head">
            <h3><i class="fas fa-scale-balanced" style="color:var(--amber-ink);"></i> <span id="rf-modal-title">Revise Student Base Course Fee (Super Admin)</span></h3>
            <button type="button" class="modal-close" onclick="closeModal('revise-fee-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <form method="POST" id="revise-fee-form">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="revise_student_fee">
            <input type="hidden" name="revision_mode" id="rf-mode" value="override">
            <div class="modal-body" style="max-height:70vh; overflow-y:auto;">
                <div class="alert alert-warn" style="margin-bottom:12px; font-size:.82rem;">
                    <i class="fas fa-shield-halved"></i>
                    <span>This authorized action modifies ONLY this individual student's locked base fee snapshot. Catalogue prices, historical paid installments, and issued invoices are never modified.</span>
                </div>

                <div class="fee-preview-grid" style="margin-bottom:14px;">
                    <div class="fee-preview-cell">
                        <span>Current Locked Gross</span>
                        <strong><?php echo $locked_gross_fee !== null ? format_financial($locked_gross_fee, 2) : 'Unresolved (NULL)'; ?></strong>
                    </div>
                    <div class="fee-preview-cell">
                        <span>Live Catalogue Ref</span>
                        <strong><?php echo $catalogue_fee !== null ? format_financial($catalogue_fee, 2) : '—'; ?></strong>
                    </div>
                    <div class="fee-preview-cell">
                        <span>Actual Collected</span>
                        <strong><?php echo format_financial($total_collected, 2); ?></strong>
                    </div>
                    <div class="fee-preview-cell">
                        <span>Projected Outstanding</span>
                        <strong id="rf-preview-outstanding">—</strong>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label>Proposed Agreed Gross Fee (₹) <span class="req">*</span></label>
                        <input type="number" name="proposed_gross_fee" id="rf-proposed-gross" min="0" step="0.01" required value="<?php echo $locked_gross_fee !== null ? e(number_format($locked_gross_fee, 2, '.', '')) : ''; ?>" oninput="recalcRF()">
                    </div>
                    <div class="field">
                        <label>Revised Discount (₹)</label>
                        <input type="number" name="revised_discount" id="rf-revised-discount" min="0" step="0.01" value="<?php echo e(number_format((float)$student['discount_amount'], 2, '.', '')); ?>" oninput="recalcRF()">
                    </div>
                    <div class="field">
                        <label>Projected Net Payable</label>
                        <input type="text" id="rf-preview-net" readonly style="font-weight:700; opacity:.85;">
                    </div>
                    <div class="field">
                        <label>Evidence Reference (optional)</label>
                        <input type="text" name="evidence_ref" placeholder="e.g. Receipt / Email / Ticket #">
                    </div>
                    <div class="field full">
                        <label>Mandatory Revision Reason <span class="req">*</span></label>
                        <textarea name="revision_reason" rows="2" required minlength="5" placeholder="Document why this individual student's agreed base fee is being reconciled or overridden (min 5 chars)"></textarea>
                    </div>
                </div>

                <div style="display:flex; flex-direction:column; gap:8px; margin-top:10px; font-size:.82rem;">
                    <?php if ($student['status'] === 'approved'): ?>
                    <label id="rf-preserve-total-wrap" style="display:none; align-items:flex-start; gap:8px; cursor:pointer;">
                        <input type="checkbox" name="preserve_existing_total_fee" id="rf-preserve-total" value="1" onchange="recalcRF()" style="margin-top:2px; width:16px; height:16px;">
                        <span><strong>Reconciliation Only:</strong> Preserve existing approved net payable (<?php echo format_financial($net_payable, 2); ?>) and existing installments unchanged; only record verified gross snapshot.</span>
                    </label>
                    <label style="display:flex; align-items:flex-start; gap:8px; cursor:pointer;">
                        <input type="checkbox" name="auto_redistribute_pending" id="rf-auto-redist" value="1" style="margin-top:2px; width:16px; height:16px;">
                        <span>Automatically redistribute remaining unpaid balance across existing pending installments (using exact integer paise).</span>
                    </label>
                    <?php endif; ?>
                    <label id="rf-overpay-ack-wrap" style="display:none; align-items:flex-start; gap:8px; cursor:pointer; color:var(--amber-ink); font-weight:700;">
                        <input type="checkbox" name="confirm_overpayment_ack" id="rf-overpay-ack" value="1" style="margin-top:2px; width:16px; height:16px;">
                        <span>I acknowledge revised net payable is below actual collected payments (excess will show as account credit).</span>
                    </label>
                    <label style="display:flex; align-items:flex-start; gap:8px; cursor:pointer; font-weight:700;">
                        <input type="checkbox" name="confirm_fee_revision" value="1" required style="margin-top:2px; width:16px; height:16px; accent-color:var(--accent);">
                        <span>I confirm this individual student base fee revision and authorize logging it permanently in <code>student_fee_revisions</code>.</span>
                    </label>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal('revise-fee-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-lock"></i> Confirm Base Fee Revision</button>
            </div>
        </form>
    </div>
</div>

<!-- ── SUPER ADMIN: SAFE REVERT APPROVAL MODAL (OD-CF-8) ── -->
<div class="modal-backdrop" id="revert-approval-modal">
    <div class="modal" style="max-width:520px; width:92%;">
        <div class="modal-head">
            <h3><i class="fas fa-rotate-left" style="color:var(--amber-ink);"></i> Safe Approval Reversal</h3>
            <button type="button" class="modal-close" onclick="closeModal('revert-approval-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="revert_to_pending">
            <div class="modal-body">
                <div class="alert alert-info" style="margin-bottom:12px; font-size:.82rem;">
                    <i class="fas fa-shield-halved"></i>
                    <span>
                        Reverting <strong><?php echo e($student['name']); ?></strong> to pending preserves their locked course fee snapshot, registration payment, and any issued registration invoice (invoices are never deleted or auto-voided).
                    </span>
                </div>
                <div class="field full">
                    <label>Mandatory Reason for Reversal <span class="req">*</span></label>
                    <textarea name="revert_reason" rows="2" required minlength="5" placeholder="e.g. Incorrect payment plan or PEPP kit status selected at approval (min 5 chars)"></textarea>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal('revert-approval-modal')">Cancel</button>
                <button type="submit" class="btn btn-soft-amber"><i class="fas fa-rotate-left"></i> Confirm Revert to Pending</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ── ADD REMARK MODAL ── -->
<div class="modal-backdrop" id="add-remark-modal">
    <div class="modal" style="max-width:460px; width:90%;">
        <div class="modal-head">
            <h3><i class="fas fa-clipboard" style="color:var(--accent);"></i> Add Remark / Note</h3>
            <button class="modal-close" onclick="closeModal('add-remark-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="add_remark">
            <div class="modal-body">
                <div class="field full" style="margin-bottom:12px;">
                    <label>Remark / Note <span class="req">*</span></label>
                    <textarea name="remark" rows="3" required placeholder="Enter note details here..."></textarea>
                </div>
                <div style="margin-bottom:12px;">
                    <label style="display:inline-flex; align-items:center; gap:8px; font-weight:normal; margin:0; cursor:pointer;">
                        <input type="checkbox" id="add-set-reminder" name="set_reminder" onchange="toggleAddReminderFields()">
                        Schedule a reminder with this note
                    </label>
                </div>
                <div id="add-reminder-fields" style="display:none; border-top:1px dashed var(--border); padding-top:12px; margin-top:8px;">
                    <div class="field full" style="margin-bottom:10px;">
                        <label>Reminder Title <span class="req">*</span></label>
                        <input type="text" id="add-rem-title" name="reminder_title" placeholder="e.g. Call student for follow up">
                    </div>
                    <div class="field full">
                        <label>Date &amp; Time <span class="req">*</span></label>
                        <input type="datetime-local" id="add-rem-time" name="reminder_time" value="<?php echo date('Y-m-d\TH:i', strtotime('+1 hour')); ?>">
                    </div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal('add-remark-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save Remark</button>
            </div>
        </form>
    </div>
</div>

<!-- ── EDIT REMARK MODAL ── -->
<div class="modal-backdrop" id="edit-remark-modal">
    <div class="modal" style="max-width:460px; width:90%;">
        <div class="modal-head">
            <h3><i class="fas fa-clipboard" style="color:var(--accent);"></i> Edit Remark / Note</h3>
            <button class="modal-close" onclick="closeModal('edit-remark-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="edit_remark">
            <input type="hidden" name="remark_id" id="er-remark-id">
            <div class="modal-body">
                <div class="field full">
                    <label>Remark / Note <span class="req">*</span></label>
                    <textarea name="remark" id="er-remark-text" rows="4" required></textarea>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal('edit-remark-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Update Remark</button>
            </div>
        </form>
    </div>
</div>

<script>
var COURSE_FEE = <?php echo is_credential_restricted('financials') ? '0' : ($locked_gross_fee !== null ? (float)$locked_gross_fee : 0); ?>;
var FEE_UNRESOLVED = <?php echo $fee_unresolved ? 'true' : 'false'; ?>;
var IS_SUPER_ADMIN_CLIENT = <?php echo is_super_admin() ? 'true' : 'false'; ?>;
var REG_PAID = <?php echo is_credential_restricted('financials') ? '0' : (float)$reg_paid; ?>;
var TOTAL_COLLECTED_CLIENT = <?php echo is_credential_restricted('financials') ? '0' : (float)$total_collected; ?>;
var EXISTING_INSTALLMENTS = <?php echo json_encode($installments, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
var CURRENT_PLAN = <?php echo json_encode($student['payment_plan'] ?: 'One Time'); ?>;

function distributePaiseSD(remainingPaise, slots) {
    if (slots <= 0) return [];
    if (remainingPaise <= 0) return Array(slots).fill(0);
    if (slots === 1) return [remainingPaise];
    if (remainingPaise % 100 === 0) {
        var rs = Math.floor(remainingPaise / 100);
        var base = Math.floor(rs / slots);
        var rem = rs - (base * slots);
        var arr = Array(slots).fill(base * 100);
        arr[slots - 1] += rem * 100;
        return arr;
    }
    var baseP = Math.floor(remainingPaise / slots);
    var remP = remainingPaise - (baseP * slots);
    var arrP = Array(slots).fill(baseP);
    arrP[slots - 1] += remP;
    return arrP;
}

function fmtInrSD(v) {
    return '₹' + Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function switchEITab(tab) {
    var discForm = document.getElementById('edit-installments-form');
    var dueForm  = document.getElementById('edit-due-dates-form');
    var btnDisc  = document.getElementById('ei-tab-btn-discount');
    var btnDue   = document.getElementById('ei-tab-btn-due');
    if (tab === 'due-dates') {
        if (discForm) discForm.style.display = 'none';
        if (dueForm)  dueForm.style.display = 'block';
        if (btnDisc)  btnDisc.className = 'btn btn-sm btn-outline';
        if (btnDue)   btnDue.className  = 'btn btn-sm btn-primary';
    } else {
        if (discForm) discForm.style.display = 'block';
        if (dueForm)  dueForm.style.display = 'none';
        if (btnDisc)  btnDisc.className = 'btn btn-sm btn-primary';
        if (btnDue)   btnDue.className  = 'btn btn-sm btn-outline';
    }
}

function openEditInstallmentsModal(tab) {
    document.getElementById('ei-discount').value = <?php echo (float)$student['discount_amount']; ?>;
    document.getElementById('ei-plan').value = CURRENT_PLAN;
    switchEITab(tab || 'discount');
    recalcEI();
    generateEIFields(false);
    openModal('edit-installments-modal');
}

function recalcEI() {
    var grossP = Math.round(COURSE_FEE * 100);
    var discP  = Math.max(0, Math.round((parseFloat(document.getElementById('ei-discount').value) || 0) * 100));
    var netP   = Math.max(0, grossP - discP);
    var colP   = Math.round(TOTAL_COLLECTED_CLIENT * 100);
    var remP   = Math.max(0, netP - colP);
    var overP  = Math.max(0, colP - netP);

    var netEl = document.getElementById('ei-preview-net');
    var remEl = document.getElementById('ei-preview-rem');
    if (netEl) netEl.textContent = FEE_UNRESOLVED ? 'Unresolved' : fmtInrSD(netP / 100);
    if (remEl) remEl.textContent = FEE_UNRESOLVED ? 'Unresolved' : fmtInrSD(remP / 100);

    var warnBox = document.getElementById('ei-overpayment-warning');
    var warnTxt = document.getElementById('ei-overpayment-text');
    var submitBtn = document.getElementById('ei-submit-btn');
    if (warnBox && warnTxt) {
        if (!FEE_UNRESOLVED && overP > 0) {
            warnBox.style.display = 'flex';
            warnTxt.textContent = 'Overpayment Warning: Revised net payable (' + fmtInrSD(netP / 100) + ') is below actual collected (' + fmtInrSD(colP / 100) + ') by ' + fmtInrSD(overP / 100) + '. Negative balances and silent refunds are not allowed.';
            if (submitBtn && !IS_SUPER_ADMIN_CLIENT) submitBtn.disabled = true;
        } else {
            warnBox.style.display = 'none';
            if (submitBtn && !FEE_UNRESOLVED) submitBtn.disabled = false;
        }
    }
    updateEISumStatus();
}

function generateEIFields(autoSplit) {
    var plan = document.getElementById('ei-plan').value;
    var count = (plan !== 'One Time') ? (parseInt(plan, 10) || 1) : 1;
    var container = document.getElementById('ei-fields-container');
    container.innerHTML = '';

    var inFlightInst = EXISTING_INSTALLMENTS.find(inst => inst.status === 'pending' && inst.paid_date);
    var submitBtn = document.getElementById('ei-submit-btn');

    if (inFlightInst) {
        if (submitBtn) submitBtn.disabled = true;
        var alertDiv = document.createElement('div');
        alertDiv.className = 'alert alert-error';
        alertDiv.style.cssText = 'margin-bottom:12px; font-size:0.82rem; line-height:1.4;';
        alertDiv.innerHTML = '<i class="fas fa-triangle-exclamation"></i> <span><strong>Payment Awaiting Review:</strong> Installment #' + inFlightInst.instalment_number + ' has a submitted payment receipt awaiting verification. Approve or reject it first.</span>';
        container.appendChild(alertDiv);
    } else if (submitBtn && !FEE_UNRESOLVED) {
        submitBtn.disabled = false;
    }

    if (count <= 1) {
        var emptyMsg = document.createElement('div');
        emptyMsg.className = 'cell-sub';
        emptyMsg.innerText = 'One-time payment plan. No future installments scheduled.';
        container.appendChild(emptyMsg);
        updateEISumStatus();
        return;
    }

    var grossP = Math.round(COURSE_FEE * 100);
    var discP  = Math.max(0, Math.round((parseFloat(document.getElementById('ei-discount').value) || 0) * 100));
    var remP   = Math.max(0, Math.max(0, grossP - discP) - Math.round(TOTAL_COLLECTED_CLIENT * 100));

    var unpaidNums = [];
    for (var k = 2; k <= count; k++) {
        var exK = EXISTING_INSTALLMENTS.find(inst => parseInt(inst.instalment_number, 10) === k);
        var isPaidK = exK && (exK.status === 'approved' || exK.status === 'paid');
        if (!isPaidK) unpaidNums.push(k);
    }
    var splitParts = distributePaiseSD(remP, unpaidNums.length);
    var splitMap = {};
    unpaidNums.forEach(function (num, idx) { splitMap[num] = splitParts[idx]; });

    for (var i = 2; i <= count; i++) {
        var existing = EXISTING_INSTALLMENTS.find(inst => parseInt(inst.instalment_number, 10) === i);
        var status = existing ? existing.status : 'pending';
        var isApproved = existing && (status === 'approved' || status === 'paid');
        var isInFlight = existing && status === 'pending' && existing.paid_date;
        var isLocked = isApproved || isInFlight;

        var amt = existing ? parseFloat(existing.amount) : '';
        if (!isLocked && (autoSplit || amt === '')) {
            amt = ((splitMap[i] || 0) / 100).toFixed(2).replace(/\.00$/, '');
        }
        var due = existing ? existing.due_date : '';
        if (!due && !isLocked) {
            var dDef = new Date(); dDef.setMonth(dDef.getMonth() + (i - 1));
            due = dDef.toISOString().slice(0, 10);
        }

        var statusBadge = isApproved
            ? '<span class="badge green">Paid</span>'
            : (isInFlight ? '<span class="badge amber">Review Req.</span>' : '<span class="badge gray">Unpaid</span>');

        var row = document.createElement('div');
        row.style.cssText = 'display:flex; gap:10px; align-items:center; margin-bottom:8px;';
        row.innerHTML =
            '<div style="font-weight:700; font-size:0.8rem; width:100px;">Installment #' + i + ':</div>' +
            '<div style="flex:1;"><input type="number" name="inst_' + i + '_amount" value="' + amt + '" min="1" step="0.01" required class="form-input ei-amt-input" data-locked="' + (isLocked ? '1' : '0') + '" oninput="updateEISumStatus()" style="padding:6px 10px;' + (isLocked ? ' opacity:.7;' : '') + '"' + (isLocked ? ' readonly' : '') + '></div>' +
            '<div style="flex:1.2;"><input type="date" name="inst_' + i + '_due_date" value="' + due + '" required class="form-input" style="padding:6px 10px;' + (isLocked ? ' opacity:.7;' : '') + '"' + (isLocked ? ' readonly' : '') + '></div>' +
            '<div style="width:82px; font-size:0.75rem; text-align:right; font-weight:700;">' + statusBadge + '</div>';
        container.appendChild(row);
    }
    updateEISumStatus();
}

function updateEISumStatus() {
    var statusEl = document.getElementById('ei-sum-status');
    if (!statusEl) return;
    var grossP = Math.round(COURSE_FEE * 100);
    var discP  = Math.max(0, Math.round((parseFloat(document.getElementById('ei-discount').value) || 0) * 100));
    var remP   = Math.max(0, Math.max(0, grossP - discP) - Math.round(TOTAL_COLLECTED_CLIENT * 100));
    var schedP = 0;
    document.querySelectorAll('#ei-fields-container .ei-amt-input').forEach(function (inp) {
        if (inp.dataset.locked !== '1') {
            schedP += Math.round((parseFloat(inp.value) || 0) * 100);
        }
    });
    if (remP === 0 && schedP === 0) {
        statusEl.style.color = 'var(--green-ink)';
        statusEl.textContent = 'Exact Match: ₹0.00 remaining balance.';
    } else if (schedP === remP) {
        statusEl.style.color = 'var(--green-ink)';
        statusEl.textContent = 'Exact Match: Scheduled unpaid (' + fmtInrSD(schedP / 100) + ') equals remaining balance (' + fmtInrSD(remP / 100) + ').';
    } else {
        statusEl.style.color = 'var(--red-ink)';
        statusEl.textContent = 'Mismatch: Scheduled unpaid (' + fmtInrSD(schedP / 100) + ') must equal remaining balance (' + fmtInrSD(remP / 100) + ').';
    }
}

function validateAtomicDiscountForm() {
    if (FEE_UNRESOLVED) {
        alert('Historical course fee is unresolved. Super Admin must reconcile the base fee first.');
        return false;
    }
    return true;
}

function openReviseFeeModal(mode) {
    var m = (mode === 'reconcile') ? 'reconcile' : 'override';
    var modeEl = document.getElementById('rf-mode');
    if (modeEl) modeEl.value = m;
    var titleEl = document.getElementById('rf-modal-title');
    if (titleEl) titleEl.textContent = (m === 'reconcile') ? 'Reconcile Historical Course Fee (Super Admin)' : 'Revise Individual Student Base Fee (Super Admin)';
    var presWrap = document.getElementById('rf-preserve-total-wrap');
    if (presWrap) presWrap.style.display = (m === 'reconcile') ? 'flex' : 'none';
    recalcRF();
    openModal('revise-fee-modal');
}

function recalcRF() {
    var gEl = document.getElementById('rf-proposed-gross');
    var dEl = document.getElementById('rf-revised-discount');
    if (!gEl) return;
    var gP = Math.max(0, Math.round((parseFloat(gEl.value) || 0) * 100));
    var dP = Math.max(0, Math.round((parseFloat(dEl ? dEl.value : 0) || 0) * 100));
    var pres = document.getElementById('rf-preserve-total')?.checked;
    var netP = pres ? Math.round(<?php echo (float)$net_payable; ?> * 100) : Math.max(0, gP - dP);
    var colP = Math.round(TOTAL_COLLECTED_CLIENT * 100);
    var remP = Math.max(0, netP - colP);
    var netDisp = document.getElementById('rf-preview-net');
    var outDisp = document.getElementById('rf-preview-outstanding');
    if (netDisp) netDisp.value = fmtInrSD(netP / 100);
    if (outDisp) outDisp.textContent = fmtInrSD(remP / 100);
    var ackWrap = document.getElementById('rf-overpay-ack-wrap');
    var ackCb   = document.getElementById('rf-overpay-ack');
    if (ackWrap) {
        var over = (!pres && netP < colP);
        ackWrap.style.display = over ? 'flex' : 'none';
        if (ackCb) ackCb.required = over;
    }
}

function openAddRemarkModal() {
    document.getElementById('add-set-reminder').checked = false;
    document.getElementById('add-rem-title').required = false;
    document.getElementById('add-rem-time').required = false;
    document.getElementById('add-reminder-fields').style.display = 'none';
    openModal('add-remark-modal');
}

function toggleAddReminderFields() {
    var checked = document.getElementById('add-set-reminder').checked;
    document.getElementById('add-reminder-fields').style.display = checked ? 'block' : 'none';
    document.getElementById('add-rem-title').required = checked;
    document.getElementById('add-rem-time').required = checked;
}

function openEditRemarkModal(rem) {
    document.getElementById('er-remark-id').value = rem.id;
    document.getElementById('er-remark-text').value = rem.remark;
    openModal('edit-remark-modal');
}

function openStatusChangeModal(userId, name, status) {
    document.getElementById('st-user-id').value = userId;
    document.getElementById('st-name').innerText = name;
    document.getElementById('st-status').value = status;
    openModal('status-modal');
}
</script>

<!-- ── STATUS MODAL ── -->
<div class="modal-backdrop" id="status-modal">
    <div class="modal" style="max-width:440px;">
        <div class="modal-head">
            <h3><i class="fas fa-user-gear" style="color:var(--amber);"></i> Change Student Status</h3>
            <button class="modal-close" onclick="closeModal('status-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="update_status">
            <input type="hidden" name="user_id" id="st-user-id">
            <div class="modal-body">
                <p id="st-name" style="font-weight:700; margin-bottom:12px;"></p>
                <div class="field" style="margin-bottom:12px;">
                    <label>New status</label>
                    <select name="student_status" id="st-status">
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                        <option value="suspended">Suspended</option>
                        <option value="completed">Completed</option>
                        <option value="dropout">Dropout</option>
                    </select>
                </div>
                <div class="field">
                    <label>Reason</label>
                    <input type="text" name="reason" placeholder="Why is this changing?">
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal('status-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Update Status</button>
            </div>
        </form>
    </div>
</div>

<!-- ── UPDATE ATTACHMENTS MODAL ── -->
<div class="modal-backdrop" id="update-attachments-modal">
    <div class="modal" style="max-width:440px;">
        <div class="modal-head">
            <h3><i class="fas fa-file-arrow-up" style="color:var(--accent);"></i> Update Attachments</h3>
            <button class="modal-close" onclick="closeModal('update-attachments-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <form method="POST" enctype="multipart/form-data">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="update_attachments">
            <div class="modal-body">
                <div class="field" style="margin-bottom:12px;">
                    <label>Student Photo</label>
                    <input type="file" name="user_photo" accept="image/*">
                    <p style="font-size:0.75rem; color:var(--text-muted); margin-top:2px;">Leave empty to keep existing photo.</p>
                </div>
                <div class="field">
                    <label>Payment Receipt Screenshot</label>
                    <input type="file" name="payment_screenshot" accept="image/*,application/pdf">
                    <p style="font-size:0.75rem; color:var(--text-muted); margin-top:2px;">Leave empty to keep existing screenshot.</p>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal('update-attachments-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Changes</button>
            </div>
        </form>
    </div>
</div>
<!-- ── MIGRATE / UPGRADE COURSE MODAL ── -->
<div class="modal-backdrop" id="migrate-course-modal">
    <div class="modal" style="max-width:920px; width:95%;">
        <div class="modal-head">
            <h3><i class="fas fa-shuffle" style="color:var(--accent);"></i> Migrate / Upgrade Course</h3>
            <button class="modal-close" onclick="closeModal('migrate-course-modal')"><i class="fas fa-xmark"></i></button>
        </div>
        <form method="POST" id="migrate-course-form" onsubmit="return validateMigrationSubmit()">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="migrate_course">

            <div class="modal-body">
                <style>
                #migrate-course-modal .modal-body {
                    padding: 20px;
                    font-family: sans-serif;
                    color: #1e293b;
                }
                #migrate-course-modal .preview-card {
                    background: #f5f3ff;
                    border: 1px solid #ddd6fe;
                    border-radius: 12px;
                    padding: 16px;
                    margin-bottom: 20px;
                    display: flex;
                    gap: 16px;
                    align-items: stretch;
                }
                #migrate-course-modal .preview-section {
                    flex: 1.2;
                }
                #migrate-course-modal .preview-title {
                    font-size: 0.85rem;
                    font-weight: 700;
                    color: #6366f1;
                    margin-bottom: 10px;
                    text-transform: uppercase;
                    letter-spacing: 0.5px;
                }
                #migrate-course-modal .preview-grid {
                    display: grid;
                    grid-template-columns: auto 1fr;
                    row-gap: 6px;
                    column-gap: 12px;
                    font-size: 0.85rem;
                }
                #migrate-course-modal .preview-label {
                    color: #64748b;
                }
                #migrate-course-modal .preview-value {
                    font-weight: 600;
                    text-align: right;
                    color: #1e293b;
                }
                #migrate-course-modal .preview-arrow-col {
                    display: flex;
                    flex-direction: column;
                    justify-content: space-around;
                    align-items: center;
                    color: #a78bfa;
                    font-weight: bold;
                    padding: 18px 0;
                }
                #migrate-course-modal .preview-cards-col {
                    width: 180px;
                    display: flex;
                    flex-direction: column;
                    gap: 8px;
                    justify-content: center;
                }
                #migrate-course-modal .mini-info-card {
                    background: #ffffff;
                    border: 1px solid #e9d5ff;
                    border-radius: 8px;
                    padding: 8px 10px;
                    display: flex;
                    align-items: center;
                    gap: 8px;
                }
                #migrate-course-modal .mini-info-card i {
                    color: #8b5cf6;
                    background: #ede9fe;
                    width: 26px;
                    height: 26px;
                    border-radius: 50%;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    font-size: 0.8rem;
                }
                #migrate-course-modal .mini-info-card .mic-label {
                    font-size: 0.65rem;
                    color: #64748b;
                    margin-bottom: 1px;
                }
                #migrate-course-modal .mini-info-card .mic-val {
                    font-size: 0.75rem;
                    font-weight: 700;
                    color: #1e293b;
                }

                #migrate-course-modal .four-cols-summary {
                    display: grid;
                    grid-template-columns: repeat(4, 1fr);
                    gap: 12px;
                    margin-bottom: 20px;
                }
                #migrate-course-modal .summary-box {
                    background: #f8fafc;
                    border: 1px solid #e2e8f0;
                    border-radius: 8px;
                    padding: 10px 12px;
                }
                #migrate-course-modal .summary-box label {
                    font-size: 0.65rem;
                    font-weight: 700;
                    color: #64748b;
                    text-transform: uppercase;
                    margin-bottom: 4px;
                    display: block;
                }
                #migrate-course-modal .summary-box input {
                    width: 100%;
                    border: none;
                    background: transparent;
                    padding: 0;
                    font-size: 0.9rem;
                    font-weight: 700;
                    color: #0f172a;
                    outline: none;
                }

                #migrate-course-modal .immediate-pay-row {
                    background: #ffffff;
                    border: 1px solid #e2e8f0;
                    border-radius: 8px;
                    padding: 12px 16px;
                    margin-bottom: 20px;
                }
                #migrate-course-modal .immediate-fields-wrapper {
                    display: grid;
                    grid-template-columns: 1.2fr 1fr 1fr;
                    gap: 12px;
                    margin-top: 10px;
                }
                #migrate-course-modal .input-with-icon {
                    position: relative;
                    display: flex;
                    align-items: center;
                }
                #migrate-course-modal .input-with-icon .prepend-icon {
                    position: absolute;
                    left: 10px;
                    color: #64748b;
                    font-size: 0.85rem;
                }
                #migrate-course-modal .input-with-icon input {
                    padding-left: 24px;
                }

                #migrate-course-modal .plan-and-balance-row {
                    display: grid;
                    grid-template-columns: 2fr 1.2fr;
                    gap: 16px;
                    margin-bottom: 20px;
                    align-items: end;
                }
                #migrate-course-modal .balance-highlight-box {
                    background: #fff5f5;
                    border: 1px solid #fed7d7;
                    border-radius: 8px;
                    padding: 8px 12px;
                }
                #migrate-course-modal .balance-highlight-box label {
                    font-size: 0.65rem;
                    font-weight: 700;
                    color: #991b1b;
                    text-transform: uppercase;
                    margin-bottom: 2px;
                    display: block;
                }
                #migrate-course-modal .balance-highlight-box .bal-val {
                    font-size: 1rem;
                    font-weight: 800;
                    color: #dc2626;
                }

                #migrate-course-modal .breakdown-table {
                    width: 100%;
                    border-collapse: collapse;
                    margin-bottom: 12px;
                }
                #migrate-course-modal .breakdown-table th {
                    background: #f1f5f9;
                    color: #475569;
                    font-size: 0.7rem;
                    font-weight: 700;
                    text-align: left;
                    padding: 8px 12px;
                    border-bottom: 1px solid #e2e8f0;
                    text-transform: uppercase;
                }
                #migrate-course-modal .breakdown-table td {
                    padding: 6px 12px;
                    border-bottom: 1px solid #e2e8f0;
                    font-size: 0.8rem;
                    color: #1e293b;
                    vertical-align: middle;
                }
                #migrate-course-modal .breakdown-total-row {
                    background: #ecfdf5;
                    border: 1px dashed #10b981;
                    border-radius: 8px;
                    padding: 10px 12px;
                    display: flex;
                    justify-content: space-between;
                    align-items: center;
                    font-weight: 700;
                    font-size: 0.85rem;
                    color: #065f46;
                    margin-bottom: 15px;
                }

                #migrate-course-modal .reason-character-counter {
                    display: flex;
                    justify-content: space-between;
                    font-size: 0.7rem;
                    color: #64748b;
                    margin-top: 2px;
                }

                #migrate-course-modal .form-label-styled {
                    font-size: 0.7rem;
                    font-weight: 700;
                    color: #475569;
                    text-transform: uppercase;
                    margin-bottom: 4px;
                    display: block;
                }
                </style>

                <!-- Current vs Target Enrollment Preview Card -->
                <div class="preview-card">
                    <!-- Current -->
                    <div class="preview-section">
                        <div class="preview-title">Current Enrollment</div>
                        <div class="preview-grid">
                            <div class="preview-label">Current Course</div>
                            <div class="preview-value"><?php echo htmlspecialchars($student['pepp_course']); ?></div>

                            <div class="preview-label">Locked Enrolled Course Fee</div>
                            <div class="preview-value"><?php echo $locked_gross_fee !== null ? '₹' . number_format($locked_gross_fee, 2) : 'Unresolved'; ?></div>

                            <div class="preview-label">Payment Plan</div>
                            <div class="preview-value"><?php echo htmlspecialchars($student['payment_plan'] ?: 'One Time'); ?></div>

                            <div class="preview-label">Total Collected</div>
                            <div class="preview-value" style="color:var(--green-ink); font-weight:700;">₹<?php echo number_format($total_collected, 2); ?></div>

                            <div class="preview-label">Outstanding</div>
                            <div class="preview-value" style="color:#ef4444; font-weight:700;">₹<?php echo number_format($balance, 2); ?></div>
                        </div>
                    </div>

                    <!-- Arrows -->
                    <div class="preview-arrow-col">
                        <div>&nbsp;</div>
                        <div><i class="fas fa-arrow-right"></i></div>
                        <div><i class="fas fa-arrow-right"></i></div>
                        <div><i class="fas fa-arrow-right"></i></div>
                        <div><i class="fas fa-arrow-right"></i></div>
                    </div>

                    <!-- Target Preview -->
                    <div class="preview-section">
                        <div class="preview-title">Target Enrollment (Preview)</div>
                        <div class="preview-grid">
                            <div class="preview-label">Target Course Fee</div>
                            <div class="preview-value" id="mc-preview-target-fee">₹0.00</div>

                            <div class="preview-label">Credit Carried Forward <i class="fas fa-circle-info" style="color:#6366f1; cursor:help;" title="Already collected balance being migrated to new course."></i></div>
                            <div class="preview-value" style="color:var(--green-ink); font-weight:700;">₹<?php echo number_format($total_collected, 2); ?></div>

                            <div class="preview-label">Upgrade Difference</div>
                            <div class="preview-value" id="mc-preview-diff">₹0.00</div>

                            <div class="preview-label">New Outstanding Balance</div>
                            <div class="preview-value" id="mc-preview-new-outstanding" style="color:#ef4444; font-weight:700;">₹0.00</div>
                        </div>
                    </div>

                    <!-- Right columns with cards -->
                    <div class="preview-cards-col">
                        <div class="mini-info-card">
                            <i class="fas fa-user-graduate"></i>
                            <div>
                                <div class="mic-label">Academic Year</div>
                                <div class="mic-val"><?php echo htmlspecialchars($student['pepp_academic_year']); ?></div>
                            </div>
                        </div>
                        <div class="mini-info-card">
                            <i class="fas fa-credit-card"></i>
                            <div>
                                <div class="mic-label">Current Plan</div>
                                <div class="mic-val"><?php echo htmlspecialchars($student['payment_plan'] ?: 'One Time'); ?></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Target Course Selection -->
                <div class="field full" style="margin-bottom: 20px;">
                    <label class="form-label-styled">Select Target Course <span class="req">*</span></label>
                    <select name="target_course_id" id="mc-target-course" required onchange="calculateMigration()" class="form-input" style="height: 38px;">
                        <option value="">-- Choose Course --</option>
                        <?php foreach ($all_eligible_courses as $c):
                            $baseForCompare = ($locked_gross_fee !== null) ? (float)$locked_gross_fee : (float)($student['course_fee'] ?? 0);
                            $isLower = (float)$c['total_fee'] < $baseForCompare;
                            $displayFee = '₹' . number_format($c['total_fee'], 0);
                            $optLabel = htmlspecialchars($c['course_name']) . " (" . $displayFee . ")";
                            if ($isLower) {
                                $optLabel .= " - [Not eligible — lower fee than locked enrolled fee]";
                            }
                        ?>
                            <option value="<?php echo $c['id']; ?>" data-fee="<?php echo (float)$c['total_fee']; ?>" <?php echo $isLower ? 'disabled style="color:var(--text-muted); font-style:italic;"' : ''; ?>>
                                <?php echo $optLabel; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Summary Boxes -->
                <div class="four-cols-summary">
                    <div class="summary-box">
                        <label>Target Course Fee</label>
                        <input type="text" id="mc-target-fee" readonly>
                    </div>
                    <div class="summary-box">
                        <label>Credit Carried Forward</label>
                        <input type="text" id="mc-credited" readonly value="₹<?php echo number_format($total_collected, 2); ?>">
                    </div>
                    <div class="summary-box">
                        <label>Upgrade Difference</label>
                        <input type="text" id="mc-upgrade-diff" readonly style="color: #6366f1;">
                    </div>
                    <div class="summary-box">
                        <label>New Outstanding Balance</label>
                        <input type="text" id="mc-new-outstanding" readonly style="color: #ef4444;">
                    </div>
                </div>

                <!-- Immediate Payment Options -->
                <div class="immediate-pay-row">
                    <label style="display:inline-flex; align-items:center; gap:8px; font-weight:700; font-size:0.75rem; color:#475569; margin:0; cursor:pointer; text-transform:uppercase;">
                        <input type="checkbox" name="upgrade_paid_immediately" id="mc-immediate-chk" onchange="toggleImmediateFields()">
                        Collect immediate upgrade payment (Optional) <i class="fas fa-circle-info" style="margin-left: 2px;" title="Record upgrade payment collection completed instantly during course migration."></i>
                    </label>

                    <div id="mc-immediate-fields" style="display:none; border-top:1px solid #e2e8f0; margin-top:12px; padding-top:12px;">
                        <div class="immediate-fields-wrapper">
                            <div>
                                <label class="form-label-styled">Immediate Payment Amount</label>
                                <div class="input-with-icon">
                                    <span class="prepend-icon">₹</span>
                                    <input type="number" name="immediate_amount" id="mc-immediate-amount" min="1" step="0.01" class="form-input" style="padding-left: 24px;" oninput="calculateMigration()">
                                </div>
                            </div>
                            <div>
                                <label class="form-label-styled">Payment Mode</label>
                                <select name="immediate_payment_mode" class="form-input" style="height: 38px;">
                                    <option value="Online">Online</option>
                                    <option value="Cash">Cash</option>
                                    <option value="100% Scholarship">100% Scholarship</option>
                                    <option value="Pay later">Pay later</option>
                                </select>
                            </div>
                            <div>
                                <label class="form-label-styled">Payment Date</label>
                                <input type="date" name="immediate_paid_date" class="form-input" value="<?php echo date('Y-m-d'); ?>" onchange="calculateMigration()">
                            </div>
                        </div>
                        <div class="form-grid" style="margin-top: 10px; grid-template-columns: 1fr 1fr; gap: 12px;">
                            <div class="field">
                                <label class="form-label-styled">Payment Account <span class="req">*</span></label>
                                <select name="immediate_payment_account_id" class="form-input" style="height: 38px;">
                                    <option value="">-- Select Account --</option>
                                    <?php foreach ($all_payment_accounts as $acc): ?>
                                        <option value="<?php echo $acc['id']; ?>"><?php echo htmlspecialchars($acc['account_name']); ?><?php echo $acc['banking_details'] ? " ({$acc['banking_details']})" : ""; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label class="form-label-styled">Payment Reference / Transaction ID</label>
                                <input type="text" name="immediate_payment_reference" class="form-input" placeholder="e.g. UPI Ref / Bank Reference Details">
                            </div>
                        </div>
                        <div style="font-size:0.75rem; color:var(--text-muted); margin-top:8px;" id="mc-amount-limit-note">
                            Note: Amount must be between ₹0.00 and ₹0.00
                        </div>
                    </div>
                </div>

                <!-- Plan and Balance Display -->
                <div class="plan-and-balance-row" id="mc-installment-section" style="display:none;">
                    <div>
                        <label class="form-label-styled">Payment Plan After Migration <span class="req">*</span></label>
                        <select name="payment_plan" id="mc-plan" onchange="generateMigrationEIFields()" class="form-input" style="height: 38px;">
                            <?php foreach (['One Time','2 Installments','3 Installments','4 Installments','5 Installments'] as $pl): ?>
                                <option value="<?php echo $pl; ?>"><?php echo $pl; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="balance-highlight-box">
                        <label>Revised Outstanding Balance</label>
                        <div class="bal-val" id="mc-revised-outstanding-display">₹0.00</div>
                    </div>
                </div>

                <!-- Installment Fields -->
                <div id="mc-fields-container" style="margin-bottom: 20px;"></div>

                <!-- Reason for Migration -->
                <div class="field full" style="margin-top:15px; border-top:1px dashed var(--border); padding-top:12px;">
                    <label class="form-label-styled">Reason for Migration / Upgrade <span class="req">*</span></label>
                    <textarea name="migration_reason" id="mc-reason-textarea" rows="2" maxlength="255" required placeholder="Describe the reason for this course migration / upgrade..." class="form-input" oninput="updateCharCount()"></textarea>
                    <div class="reason-character-counter">
                        <span>Maximum 255 characters</span>
                        <span id="mc-char-count">0 / 255</span>
                    </div>
                </div>
            </div>

            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal('migrate-course-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary" style="background:#6366f1; border-color:#6366f1;"><i class="fas fa-shuffle"></i> Complete Migration</button>
            </div>
        </form>
    </div>
</div>

<script>
var MC_TOTAL_COLLECTED = <?php echo (float)$total_collected; ?>;
var MC_CURRENT_FEE = <?php echo ($locked_gross_fee !== null) ? (float)$locked_gross_fee : (float)($student['course_fee'] ?? 0); ?>;
var MC_EXISTING_INSTALLMENTS = <?php echo json_encode($installments, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
var MC_CURRENT_PLAN = <?php echo json_encode($student['payment_plan'] ?: 'One Time'); ?>;

function openMigrateCourseModal() {
    // Detect in-flight payment submissions awaiting review
    var inFlightInst = MC_EXISTING_INSTALLMENTS.find(inst => inst.status === 'pending' && inst.paid_date);
    var submitBtn = document.querySelector('#migrate-course-form button[type="submit"]');
    var alertEl = document.getElementById('mc-inflight-alert');
    if (inFlightInst) {
        if (!alertEl) {
            alertEl = document.createElement('div');
            alertEl.id = 'mc-inflight-alert';
            alertEl.className = 'alert alert-danger';
            alertEl.style.cssText = 'margin-bottom:12px; font-size:0.82rem; line-height:1.4;';
            var modalBody = document.querySelector('#migrate-course-modal .modal-body');
            if (modalBody) modalBody.insertBefore(alertEl, modalBody.firstChild);
        }
        alertEl.innerHTML = '<i class="fas fa-triangle-exclamation"></i> <strong>Payment Awaiting Review:</strong> Installment #' + inFlightInst.instalment_number + ' has a submitted payment receipt awaiting admin verification. Course migration cannot proceed until this payment is approved or rejected.';
        alertEl.style.display = 'block';
        if (submitBtn) submitBtn.disabled = true;
    } else {
        if (alertEl) alertEl.style.display = 'none';
        if (submitBtn) submitBtn.disabled = false;
    }

    document.getElementById('mc-target-course').value = '';
    document.getElementById('mc-target-fee').value = '';
    document.getElementById('mc-upgrade-diff').value = '';
    document.getElementById('mc-new-outstanding').value = '';
    document.getElementById('mc-preview-target-fee').innerText = '₹0.00';
    document.getElementById('mc-preview-diff').innerText = '₹0.00';
    document.getElementById('mc-preview-new-outstanding').innerText = '₹0.00';
    document.getElementById('mc-immediate-chk').checked = false;
    document.getElementById('mc-immediate-amount').value = '';
    document.getElementById('mc-immediate-fields').style.display = 'none';
    document.getElementById('mc-installment-section').style.display = 'none';
    document.getElementById('mc-fields-container').innerHTML = '';
    document.getElementById('mc-reason-textarea').value = '';
    updateCharCount();
    document.getElementById('mc-plan').value = MC_CURRENT_PLAN;
    openModal('migrate-course-modal');
}

function toggleImmediateFields() {
    var checked = document.getElementById('mc-immediate-chk').checked;
    document.getElementById('mc-immediate-fields').style.display = checked ? 'block' : 'none';
    document.getElementById('mc-immediate-amount').required = checked;

    // Set immediate payment amount to upgrade difference by default
    if (checked) {
        var opt = document.getElementById('mc-target-course').selectedOptions[0];
        if (opt && opt.value) {
            var targetFee = parseFloat(opt.getAttribute('data-fee')) || 0;
            var diff = Math.max(0, targetFee - MC_CURRENT_FEE);
            document.getElementById('mc-immediate-amount').value = diff.toFixed(2);
        }
    } else {
        document.getElementById('mc-immediate-amount').value = '';
    }

    calculateMigration();
}

function calculateMigration() {
    var select = document.getElementById('mc-target-course');
    var opt = select.selectedOptions[0];
    if (!opt || !opt.value) {
        document.getElementById('mc-target-fee').value = '';
        document.getElementById('mc-upgrade-diff').value = '';
        document.getElementById('mc-new-outstanding').value = '';
        document.getElementById('mc-preview-target-fee').innerText = '₹0.00';
        document.getElementById('mc-preview-diff').innerText = '₹0.00';
        document.getElementById('mc-preview-new-outstanding').innerText = '₹0.00';
        document.getElementById('mc-installment-section').style.display = 'none';
        return;
    }

    var targetFee = parseFloat(opt.getAttribute('data-fee')) || 0;
    var diff = Math.max(0, targetFee - MC_CURRENT_FEE);
    var newOutstanding = Math.max(0, targetFee - MC_TOTAL_COLLECTED);

    document.getElementById('mc-target-fee').value = '₹' + targetFee.toLocaleString('en-IN', {minimumFractionDigits: 2});
    document.getElementById('mc-upgrade-diff').value = '₹' + diff.toLocaleString('en-IN', {minimumFractionDigits: 2});

    // Populate top target enrollment previews
    document.getElementById('mc-preview-target-fee').innerText = '₹' + targetFee.toLocaleString('en-IN', {minimumFractionDigits: 2});
    document.getElementById('mc-preview-diff').innerText = '₹' + diff.toLocaleString('en-IN', {minimumFractionDigits: 2});
    document.getElementById('mc-preview-new-outstanding').innerText = '₹' + newOutstanding.toLocaleString('en-IN', {minimumFractionDigits: 2});

    // Update note inside immediate payment fields
    var noteEl = document.getElementById('mc-amount-limit-note');
    if (noteEl) {
        noteEl.innerHTML = 'Note: Amount must be between ₹0.00 and ₹' + newOutstanding.toLocaleString('en-IN', {minimumFractionDigits: 2});
    }

    // Deduct immediate payment if checked
    var immediateAmt = 0;
    if (document.getElementById('mc-immediate-chk').checked) {
        immediateAmt = parseFloat(document.getElementById('mc-immediate-amount').value) || 0;
        if (immediateAmt > newOutstanding) {
            immediateAmt = newOutstanding;
            document.getElementById('mc-immediate-amount').value = immediateAmt.toFixed(2);
        }
        newOutstanding = Math.max(0, newOutstanding - immediateAmt);
    }

    document.getElementById('mc-new-outstanding').value = '₹' + newOutstanding.toLocaleString('en-IN', {minimumFractionDigits: 2});
    document.getElementById('mc-revised-outstanding-display').innerText = '₹' + newOutstanding.toLocaleString('en-IN', {minimumFractionDigits: 2});

    if (newOutstanding > 0) {
        document.getElementById('mc-installment-section').style.display = 'grid';
        // Auto-shift plan from One Time if there is a remaining outstanding balance
        if (document.getElementById('mc-plan').value === 'One Time') {
            document.getElementById('mc-plan').value = '2 Installments';
        }
        generateMigrationEIFields();
    } else {
        document.getElementById('mc-installment-section').style.display = 'none';
        document.getElementById('mc-fields-container').innerHTML = '';
    }
}

function generateMigrationEIFields() {
    var plan = document.getElementById('mc-plan').value;
    var count = 1;
    if (plan !== 'One Time') {
        count = parseInt(plan) || 1;
    }

    var container = document.getElementById('mc-fields-container');
    container.innerHTML = '';

    var select = document.getElementById('mc-target-course');
    var opt = select.selectedOptions[0];
    if (!opt || !opt.value) return;

    var targetFee = parseFloat(opt.getAttribute('data-fee')) || 0;
    var newOutstanding = Math.max(0, targetFee - MC_TOTAL_COLLECTED);
    var immediateAmt = 0;

    var immediateActive = document.getElementById('mc-immediate-chk').checked;
    if (immediateActive) {
        immediateAmt = parseFloat(document.getElementById('mc-immediate-amount').value) || 0;
        newOutstanding = Math.max(0, newOutstanding - immediateAmt);
    }

    if (count <= 1) {
        container.innerHTML = '<div style="font-size:0.85rem; color:var(--text-muted); padding: 10px 0;">One-time payment plan. No future installments scheduled.</div>';
        return;
    }

    // Count paid/approved installments
    var paidCount = 1; // Reg is always paid
    var paidInstallments = [];
    MC_EXISTING_INSTALLMENTS.forEach(function(inst) {
        var status = inst.status;
        var isPaid = (status === 'approved' || status === 'paid' || inst.paid_date);
        if (isPaid) {
            paidCount++;
            paidInstallments.push(inst);
        }
    });

    var immediateInstNum = null;
    if (immediateActive) {
        immediateInstNum = paidCount + 1;
    }

    // Distribute remaining outstanding evenly across upcoming pending installments
    var pendingCount = count - paidCount - (immediateActive ? 1 : 0);
    var valPerPending = pendingCount > 0 ? Math.floor(newOutstanding / pendingCount) : 0;
    var lastPendingRemainder = pendingCount > 0 ? (newOutstanding - (valPerPending * pendingCount)) : 0;

    // Create table structure matching reference screenshot
    var table = document.createElement('table');
    table.className = 'breakdown-table';
    table.style.width = '100%';
    table.innerHTML = `
        <thead>
            <tr>
                <th style="width: 50px;">#</th>
                <th>Installment Date</th>
                <th>Amount (₹)</th>
                <th>Status</th>
                <th style="width: 60px; text-align: center;">Actions</th>
            </tr>
        </thead>
        <tbody></tbody>
    `;
    var tbody = table.querySelector('tbody');

    var currentPendingIndex = 0;
    for (var i = 2; i <= count; i++) {
        var tr = document.createElement('tr');

        var existingPaid = MC_EXISTING_INSTALLMENTS.find(inst => parseInt(inst.instalment_number) === i && (inst.status === 'approved' || inst.status === 'paid' || inst.paid_date));

        if (existingPaid) {
            var amt = parseFloat(existingPaid.paid_amount || existingPaid.amount);
            tr.innerHTML = `
                <td style="font-weight:700;">${i}</td>
                <td>
                    <input type="date" readonly class="form-input" style="padding:6px 10px; background:var(--gray-100); color:var(--text-muted); border: 1px solid var(--border);" value="${existingPaid.due_date}">
                </td>
                <td>
                    <input type="number" readonly class="form-input" style="padding:6px 10px; background:var(--gray-100); color:var(--text-muted); border: 1px solid var(--border);" value="${amt}">
                </td>
                <td><span class="badge green">Paid</span></td>
                <td style="text-align: center;">-</td>
            `;
        } else if (i === immediateInstNum) {
            tr.innerHTML = `
                <td style="font-weight:700; color:var(--accent);">${i}</td>
                <td>
                    <input type="date" readonly class="form-input" style="padding:6px 10px; background:var(--gray-100); color:var(--accent); border: 1px solid var(--border);" value="${document.querySelector('[name=immediate_paid_date]').value}">
                </td>
                <td>
                    <input type="number" readonly class="form-input" style="padding:6px 10px; background:var(--gray-100); color:var(--accent); border: 1px solid var(--border);" value="${immediateAmt}">
                </td>
                <td><span class="badge green">Immediate Paid</span></td>
                <td style="text-align: center;">-</td>
            `;
        } else {
            currentPendingIndex++;
            var calculatedAmt = valPerPending;
            if (currentPendingIndex === pendingCount) {
                calculatedAmt += lastPendingRemainder;
            }

            var existingInst = MC_EXISTING_INSTALLMENTS.find(inst => parseInt(inst.instalment_number) === i);
            var dueVal = existingInst ? existingInst.due_date : '';

            tr.innerHTML = `
                <td style="font-weight:700;">${i}</td>
                <td>
                    <input type="date" name="inst_${i}_due_date" class="form-input" style="padding:6px 10px; border: 1px solid var(--border);" value="${dueVal}" required>
                </td>
                <td>
                    <input type="number" name="inst_${i}_amount" class="form-input inst-amount-input" style="padding:6px 10px; border: 1px solid var(--border);" value="${calculatedAmt}" min="1" step="0.01" oninput="updatePendingTotal()" required>
                </td>
                <td><span class="badge gray">Pending</span></td>
                <td style="text-align: center;">
                    <button type="button" class="btn btn-xs" style="padding:4px 8px; border:none; background:transparent; color:#ef4444;" onclick="alert('To change the breakdown, select a different installment plan above or adjust the installment amounts directly.')"><i class="fas fa-trash-can"></i></button>
                </td>
            `;
        }
        tbody.appendChild(tr);
    }
    container.appendChild(table);

    // Add total row at the bottom
    var totalDiv = document.createElement('div');
    totalDiv.className = 'breakdown-total-row';
    totalDiv.innerHTML = `
        <span>Total Pending Amount</span>
        <span id="mc-pending-total-val">₹0.00</span>
    `;
    container.appendChild(totalDiv);
    updatePendingTotal();
}

function updatePendingTotal() {
    var sum = 0;
    var inputs = document.querySelectorAll('.inst-amount-input');
    inputs.forEach(function(inp) {
        sum += parseFloat(inp.value) || 0;
    });
    var el = document.getElementById('mc-pending-total-val');
    if (el) {
        el.innerText = '₹' + sum.toLocaleString('en-IN', {minimumFractionDigits: 2});
    }
}

function updateCharCount() {
    var val = document.getElementById('mc-reason-textarea').value;
    document.getElementById('mc-char-count').innerText = val.length + ' / 255';
}

function validateMigrationSubmit() {
    var select = document.getElementById('mc-target-course');
    if (!select.value) {
        alert('Please select a target course.');
        return false;
    }

    var plan = document.getElementById('mc-plan').value;
    var targetFee = parseFloat(select.selectedOptions[0].getAttribute('data-fee')) || 0;
    var newOutstanding = Math.max(0, targetFee - MC_TOTAL_COLLECTED);

    var immediateActive = document.getElementById('mc-immediate-chk').checked;
    if (immediateActive) {
        var immediateAmt = parseFloat(document.getElementById('mc-immediate-amount').value) || 0;
        if (immediateAmt <= 0) {
            alert('Immediate payment amount must be greater than zero.');
            return false;
        }
        if (immediateAmt > newOutstanding) {
            alert('Immediate payment cannot exceed the outstanding balance.');
            return false;
        }

        var payAcc = document.querySelector('[name=immediate_payment_account_id]').value;
        if (!payAcc) {
            alert('Please select the payment account for the immediate payment.');
            return false;
        }
        newOutstanding = Math.max(0, newOutstanding - immediateAmt);
    }

    if (newOutstanding > 0) {
        if (plan === 'One Time') {
            alert('Outstanding balance remains. You must select an installment plan.');
            return false;
        }

        // Validate sum of pending installments
        var sum = 0;
        var inputs = document.querySelectorAll('.inst-amount-input');
        inputs.forEach(function(inp) {
            sum += parseFloat(inp.value) || 0;
        });

        if (Math.abs(sum - newOutstanding) > 0.01) {
            alert('The sum of scheduled installments (₹' + sum.toFixed(2) + ') must exactly equal the remaining outstanding balance (₹' + newOutstanding.toFixed(2) + ').');
            return false;
        }
    }

    return confirm('Are you sure you want to execute this course migration? All pending installments will be rescheduled and this action will be logged.');
}
</script>

<?php include 'includes/admin_footer.php'; ?>
