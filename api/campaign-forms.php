<?php
header('Content-Type: application/json');
@ini_set('display_errors', '0');

require_once '../config/database.php';
require_once '../includes/auth.php';
require_once __DIR__ . '/../includes/campaign_form_url_helper.php';

// Check if user is logged in (auth.php configures session cookie params, starts session,
// and returns 401 JSON for HTTP API calls; this explicit check also guards CLI invocations)
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit();
}

if (!can_access('campaigns')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden access']);
    exit();
}

function campaign_forms_require_post_and_csrf(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method not allowed. Use POST.']);
        exit();
    }
    if (!csrf_verify()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid or expired security token. Please refresh and try again.']);
        exit();
    }
}

function campaign_forms_is_valid_https_url(string $url): bool {
    return campaign_form_is_valid_https_url($url, false);
}

function campaign_forms_is_valid_banner_image(string $url): bool {
    return campaign_form_is_valid_banner_image($url);
}

$action = $_REQUEST['action'] ?? '';

try {
    if ($action === 'check_slug') {
        $slug = trim($_POST['slug'] ?? '');
        $form_id = (int)($_POST['form_id'] ?? 0);

        if (empty($slug)) {
            echo json_encode(['success' => false, 'message' => 'Slug is required']);
            exit();
        }

        // Clean slug: lowercase, hyphens, alphanumeric
        $slug = str_replace(['–', '—'], '-', $slug);
        $slug = preg_replace('/[^a-z0-9\-]/', '', strtolower($slug));

        $sql = "SELECT COUNT(*) FROM campaign_forms WHERE slug = ?";
        $params = [$slug];
        if ($form_id > 0) {
            $sql .= " AND id != ?";
            $params[] = $form_id;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $exists = $stmt->fetchColumn() > 0;

        echo json_encode([
            'success' => true,
            'unique' => !$exists,
            'slug' => $slug
        ]);
        exit();
    }

    if ($action === 'save_form_access') {
        if (!is_super_admin()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Only superadmin can modify access.']);
            exit();
        }
        campaign_forms_require_post_and_csrf();

        $form_id = (int)($_POST['form_id'] ?? 0);
        $admin_ids = (array)($_POST['admin_ids'] ?? []);

        if (!$form_id) {
            echo json_encode(['success' => false, 'message' => 'Invalid form ID.']);
            exit();
        }

        $pdo->beginTransaction();

        // Clear existing access records
        $stmt_del = $pdo->prepare("DELETE FROM campaign_form_admin_access WHERE form_id = ?");
        $stmt_del->execute([$form_id]);

        // Insert new access records
        $stmt_ins = $pdo->prepare("INSERT INTO campaign_form_admin_access (form_id, admin_user_id) VALUES (?, ?)");

        $added_names = [];
        foreach ($admin_ids as $adm_id) {
            $adm_id = (int)$adm_id;
            $stmt_ins->execute([$form_id, $adm_id]);

            $stmt_u = $pdo->prepare("SELECT username FROM admins WHERE id = ?");
            $stmt_u->execute([$adm_id]);
            $u = $stmt_u->fetchColumn();
            if ($u) {
                $added_names[] = $u;
            }
        }

        $pdo->commit();

        // Log to Admin Activity Log
        $added_str = empty($added_names) ? 'None' : implode(', ', $added_names);
        log_admin_activity($pdo, $admin_username, 'form_access_changed', "Superadmin updated access list for Form ID #{$form_id} to: {$added_str}");

        echo json_encode(['success' => true, 'message' => 'Form access saved successfully.']);
        exit();
    }

    if ($action === 'save_form') {
        if (!can_access('campaign-form-edit')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. You do not have permission to modify forms.']);
            exit();
        }
        campaign_forms_require_post_and_csrf();
        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data) {
            // fallback to $_POST if json_decode fails
            $data = $_POST;
        }

        $form_id = (int)($data['id'] ?? 0);
        if ($form_id > 0 && !has_form_access($pdo, $admin_username, $form_id)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. You do not have permission to modify this form.']);
            exit();
        }
        $title = trim($data['title'] ?? 'Untitled Form');
        $description = trim($data['description'] ?? '');
        $slug = trim($data['slug'] ?? '');
        $status = $data['status'] ?? 'draft';
        $publish_start = !empty($data['publish_schedule_start']) ? $data['publish_schedule_start'] : null;
        $publish_end = !empty($data['publish_schedule_end']) ? $data['publish_schedule_end'] : null;
        $is_public = isset($data['is_public']) ? (int)$data['is_public'] : 1;
        $allowed_emails = trim($data['allowed_emails'] ?? '');
        $limit_per_user = (int)($data['limit_per_user'] ?? 0);
        $submission_limit = (int)($data['submission_limit'] ?? 0);
        $password = null;
        if (array_key_exists('password', $data) && $data['password'] !== null && !is_string($data['password'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid password value.']);
            exit();
        }
        $new_pw = isset($data['password']) && is_string($data['password']) ? $data['password'] : '';
        $has_pw_mode = array_key_exists('password_protection', $data);
        $pw_mode = $has_pw_mode ? $data['password_protection'] : null; // 'on' | 'off' | null (legacy absent/null only)
        if ($pw_mode !== null && (!is_string($pw_mode) || ($pw_mode !== 'on' && $pw_mode !== 'off'))) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid password protection setting. Expected "on" or "off".']);
            exit();
        }
        if ($pw_mode === 'off') {
            // Explicit OFF: remove protection regardless of any password value sent
            $password = null;
        } else {
            if ($new_pw !== '') {
                $password = password_hash($new_pw, PASSWORD_DEFAULT);
            } elseif ($form_id > 0 && ($pw_mode === 'on' || (isset($data['password_kept']) && $data['password_kept'] === true))) {
                // Keep existing hash (blank field = keep, never remove)
                $stmt = $pdo->prepare("SELECT password FROM campaign_forms WHERE id = ?");
                $stmt->execute([$form_id]);
                $existing_pw = $stmt->fetchColumn();
                $password = ($existing_pw !== false && $existing_pw !== '') ? $existing_pw : null;
            }
            if ($pw_mode === 'on' && empty($password)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Password protection is ON: please enter a password.']);
                exit();
            }
        }
        
        $theme = trim($data['theme'] ?? 'default');
        $thank_you_title = trim($data['thank_you_title'] ?? 'Thank You!');
        $thank_you_text = trim($data['thank_you_text'] ?? '');
        $webhook_url = trim($data['webhook_url'] ?? '');
        $enable_captcha = isset($data['enable_captcha']) ? (int)$data['enable_captcha'] : 0;
        $notify_emails = trim($data['notify_emails'] ?? '');
        $confirmation_email_subject = trim($data['confirmation_email_subject'] ?? '');
        $confirmation_email_body = trim($data['confirmation_email_body'] ?? '');
        $auto_redirect_whatsapp = isset($data['auto_redirect_whatsapp']) ? (int)$data['auto_redirect_whatsapp'] : 0;
        $whatsapp_group_link = trim((string)($data['whatsapp_group_link'] ?? ''));
        $banner_image = trim((string)($data['banner_image'] ?? ''));

        if ($whatsapp_group_link !== '' && !campaign_forms_is_valid_https_url($whatsapp_group_link)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid WhatsApp group link. Only valid https:// URLs are permitted.']);
            exit();
        }
        if ($banner_image !== '' && !campaign_forms_is_valid_banner_image($banner_image)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid banner image path or URL. Use an uploaded banner under uploads/banners/ or a valid https:// URL.']);
            exit();
        }
        
        $fields = $data['fields'] ?? [];

        $slug = str_replace(['–', '—'], '-', $slug);
        if (empty($slug)) {
            $slug = str_replace(['–', '—'], '-', $title);
            $slug = preg_replace('/[^a-z0-9\-]/', '', strtolower(str_replace(' ', '-', $slug)));
        } else {
            $slug = preg_replace('/[^a-z0-9\-]/', '', strtolower($slug));
        }

        // Verify slug uniqueness again
        $sql = "SELECT COUNT(*) FROM campaign_forms WHERE slug = ?";
        $params = [$slug];
        if ($form_id > 0) {
            $sql .= " AND id != ?";
            $params[] = $form_id;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if ($stmt->fetchColumn() > 0) {
            echo json_encode(['success' => false, 'message' => 'Slug already exists. Please pick a unique slug/URL.']);
            exit();
        }

        $pdo->beginTransaction();

        if ($form_id > 0) {
            // Update
            $stmt = $pdo->prepare("
                UPDATE campaign_forms SET
                    title = ?, description = ?, slug = ?, status = ?,
                    publish_schedule_start = ?, publish_schedule_end = ?,
                    is_public = ?, allowed_emails = ?, limit_per_user = ?,
                    submission_limit = ?, password = ?, theme = ?,
                    thank_you_title = ?, thank_you_text = ?, webhook_url = ?,
                    enable_captcha = ?, notify_emails = ?,
                    confirmation_email_subject = ?, confirmation_email_body = ?,
                    auto_redirect_whatsapp = ?, whatsapp_group_link = ?,
                    banner_image = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $title, $description, $slug, $status,
                $publish_start, $publish_end,
                $is_public, $allowed_emails, $limit_per_user,
                $submission_limit, $password, $theme,
                $thank_you_title, $thank_you_text, $webhook_url,
                $enable_captcha, $notify_emails,
                $confirmation_email_subject, $confirmation_email_body,
                $auto_redirect_whatsapp, $whatsapp_group_link,
                $banner_image,
                $form_id
            ]);
        } else {
            // Insert
            $stmt = $pdo->prepare("
                INSERT INTO campaign_forms (
                    title, description, slug, status,
                    publish_schedule_start, publish_schedule_end,
                    is_public, allowed_emails, limit_per_user,
                    submission_limit, password, theme,
                    thank_you_title, thank_you_text, webhook_url,
                    enable_captcha, notify_emails,
                    confirmation_email_subject, confirmation_email_body,
                    auto_redirect_whatsapp, whatsapp_group_link,
                    banner_image,
                    created_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $title, $description, $slug, $status,
                $publish_start, $publish_end,
                $is_public, $allowed_emails, $limit_per_user,
                $submission_limit, $password, $theme,
                $thank_you_title, $thank_you_text, $webhook_url,
                $enable_captcha, $notify_emails,
                $confirmation_email_subject, $confirmation_email_body,
                $auto_redirect_whatsapp, $whatsapp_group_link,
                $banner_image,
                $admin_username
            ]);
            $form_id = $pdo->lastInsertId();
        }

        // Soft delete all fields first, then update or insert active fields
        $stmt_soft_del = $pdo->prepare("UPDATE campaign_form_fields SET is_deleted = 1 WHERE form_id = ?");
        $stmt_soft_del->execute([$form_id]);

        $stmt_ins = $pdo->prepare("
            INSERT INTO campaign_form_fields (
                form_id, type, label, placeholder, default_value, field_name,
                is_required, sort_order, validation_rules, choices, conditional_logic, error_message, is_deleted
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
        ");

        $stmt_upd = $pdo->prepare("
            UPDATE campaign_form_fields SET
                type = ?, label = ?, placeholder = ?, default_value = ?,
                is_required = ?, sort_order = ?, validation_rules = ?, choices = ?,
                conditional_logic = ?, error_message = ?, is_deleted = 0
            WHERE id = ? AND form_id = ?
        ");

        $index = 0;
        foreach ($fields as $field) {
            $field_id = isset($field['id']) ? (int)$field['id'] : 0;
            $field_type = $field['type'] ?? 'short_text';
            $field_label = $field['label'] ?? 'Field label';
            $field_placeholder = $field['placeholder'] ?? '';
            $field_default = $field['default_value'] ?? '';
            
            // Generate distinct, clean field_name
            $field_name = $field['field_name'] ?? '';
            if (empty($field_name)) {
                $field_name = 'field_' . preg_replace('/[^a-z0-9_]/', '', strtolower(str_replace(' ', '_', $field_label))) . '_' . uniqid();
            }

            $is_required = isset($field['is_required']) ? (int)$field['is_required'] : 0;
            $validation = isset($field['validation_rules']) ? json_encode($field['validation_rules']) : null;
            $choices = isset($field['choices']) ? json_encode($field['choices']) : null;
            $cond_logic = isset($field['conditional_logic']) ? json_encode($field['conditional_logic']) : null;
            $err_msg = $field['error_message'] ?? '';

            if ($field_id > 0) {
                $stmt_upd->execute([
                    $field_type, $field_label, $field_placeholder, $field_default,
                    $is_required, $index++, $validation, $choices,
                    $cond_logic, $err_msg, $field_id, $form_id
                ]);
            } else {
                $stmt_ins->execute([
                    $form_id, $field_type, $field_label, $field_placeholder, $field_default,
                    $field_name, $is_required, $index++, $validation, $choices, $cond_logic, $err_msg
                ]);
            }
        }

        $pdo->commit();

        $act_type = ($data['id'] ?? 0) > 0 ? 'campaign_form_updated' : 'campaign_form_created';
        $act_msg = (($data['id'] ?? 0) > 0 ? 'Updated' : 'Created') . " campaign form #{$form_id} '{$title}' (Status: {$status}, Fields: " . count($fields) . ")";
        log_admin_activity($pdo, $admin_username, $act_type, $act_msg);

        echo json_encode([
            'success' => true,
            'message' => 'Form saved successfully',
            'id' => $form_id,
            'slug' => $slug
        ]);
        exit();
    }

    if ($action === 'duplicate') {
        if (!can_access('campaign-form-edit')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. You do not have permission to duplicate forms.']);
            exit();
        }
        campaign_forms_require_post_and_csrf();
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid Form ID']);
            exit();
        }

        // Fetch original
        $stmt = $pdo->prepare("SELECT * FROM campaign_forms WHERE id = ?");
        $stmt->execute([$id]);
        $form = $stmt->fetch();

        if (!$form) {
            echo json_encode(['success' => false, 'message' => 'Original form not found']);
            exit();
        }

        if (!has_form_access($pdo, $admin_username, $id)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. You do not have permission to duplicate this form.']);
            exit();
        }

        // Duplicate metadata
        $title = $form['title'] . ' (Copy)';
        $slug = $form['slug'] . '-copy-' . rand(100, 999);
        
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO campaign_forms (
                title, description, slug, status,
                publish_schedule_start, publish_schedule_end,
                is_public, allowed_emails, limit_per_user,
                submission_limit, password, theme,
                thank_you_title, thank_you_text, webhook_url,
                enable_captcha, notify_emails,
                confirmation_email_subject, confirmation_email_body,
                auto_redirect_whatsapp, whatsapp_group_link,
                banner_image,
                created_by
            ) VALUES (?, ?, ?, 'draft', NULL, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $title, $form['description'], $slug,
            $form['is_public'], $form['allowed_emails'], $form['limit_per_user'],
            $form['submission_limit'], $form['password'], $form['theme'],
            $form['thank_you_title'], $form['thank_you_text'], $form['webhook_url'],
            $form['enable_captcha'], $form['notify_emails'],
            $form['confirmation_email_subject'], $form['confirmation_email_body'],
            $form['auto_redirect_whatsapp'], $form['whatsapp_group_link'],
            $form['banner_image'],
            $admin_username
        ]);
        $new_id = $pdo->lastInsertId();

        // Duplicate fields
        $stmt = $pdo->prepare("SELECT * FROM campaign_form_fields WHERE form_id = ? AND is_deleted = 0 ORDER BY sort_order ASC");
        $stmt->execute([$id]);
        $fields = $stmt->fetchAll();

        $stmt_ins = $pdo->prepare("
            INSERT INTO campaign_form_fields (
                form_id, type, label, placeholder, default_value, field_name,
                is_required, sort_order, validation_rules, choices, conditional_logic, error_message
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        foreach ($fields as $field) {
            $stmt_ins->execute([
                $new_id, $field['type'], $field['label'], $field['placeholder'], $field['default_value'],
                $field['field_name'] . '_' . rand(10, 99), // guarantee uniqueness
                $field['is_required'], $field['sort_order'], $field['validation_rules'],
                $field['choices'], $field['conditional_logic'], $field['error_message']
            ]);
        }

        $pdo->commit();

        log_admin_activity($pdo, $admin_username, 'campaign_form_duplicated', "Duplicated campaign form #{$id} into new form #{$new_id} '{$title}'");

        echo json_encode([
            'success' => true,
            'message' => 'Form duplicated successfully',
            'id' => $new_id
        ]);
        exit();
    }

    if ($action === 'delete') {
        if (!can_access('campaign-form-edit')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. You do not have permission to delete forms.']);
            exit();
        }
        campaign_forms_require_post_and_csrf();
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid Form ID']);
            exit();
        }

        if (!has_form_access($pdo, $admin_username, $id)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. You do not have permission to delete this form.']);
            exit();
        }

        $stmt_f = $pdo->prepare("SELECT title FROM campaign_forms WHERE id = ?");
        $stmt_f->execute([$id]);
        $f_title = $stmt_f->fetchColumn() ?: "Form #{$id}";

        // Delete form (will cascade to fields, submissions, answers, analytics via foreign keys)
        $stmt = $pdo->prepare("DELETE FROM campaign_forms WHERE id = ?");
        $stmt->execute([$id]);

        log_admin_activity($pdo, $admin_username, 'campaign_form_deleted', "Permanently deleted campaign form #{$id} '{$f_title}' with all fields and submissions");

        echo json_encode([
            'success' => true,
            'message' => 'Form deleted successfully'
        ]);
        exit();
    }

    if ($action === 'archive') {
        if (!can_access('campaign-form-edit')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. You do not have permission to archive/restore forms.']);
            exit();
        }
        campaign_forms_require_post_and_csrf();
        $id = (int)($_POST['id'] ?? 0);
        $archive = isset($_POST['archive']) ? (int)$_POST['archive'] : 1;

        if ($id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid Form ID']);
            exit();
        }

        if (!has_form_access($pdo, $admin_username, $id)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. You do not have permission to archive this form.']);
            exit();
        }

        $stmt_f = $pdo->prepare("SELECT title FROM campaign_forms WHERE id = ?");
        $stmt_f->execute([$id]);
        $f_title = $stmt_f->fetchColumn() ?: "Form #{$id}";

        $status = $archive ? 'archived' : 'draft';
        $stmt = $pdo->prepare("UPDATE campaign_forms SET status = ? WHERE id = ?");
        $stmt->execute([$status, $id]);

        log_admin_activity($pdo, $admin_username, $archive ? 'campaign_form_archived' : 'campaign_form_restored', ($archive ? "Archived" : "Restored as draft") . " campaign form #{$id} '{$f_title}'");

        echo json_encode([
            'success' => true,
            'message' => $archive ? 'Form archived successfully' : 'Form restored as draft'
        ]);
        exit();
    }

    if ($action === 'convert_to_leads') {
        if (!can_access('leads')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. Both Campaigns and Leads permissions are required to convert submissions to leads.']);
            exit();
        }
        if (function_exists('can_admin_edit') && !can_admin_edit()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. Edit permission is required to convert submissions to leads.']);
            exit();
        }
        campaign_forms_require_post_and_csrf();
        $course_name = trim((string)($_POST['course_name'] ?? ''));
        $sub_ids_raw = $_POST['sub_ids'] ?? [];
        if (is_string($sub_ids_raw)) {
            $sub_ids_raw = explode(',', $sub_ids_raw);
        }
        $sub_ids = array_map('intval', array_filter((array)$sub_ids_raw));

        $req_form_id = (int)($_POST['form_id'] ?? 0);
        if ($req_form_id > 0 && !has_form_access($pdo, $admin_username, $req_form_id)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'converted' => 0,
                'skipped' => count($sub_ids),
                'message' => 'Access denied. You do not have permission to access this form.',
                'errors' => ['Access Denied to Form.']
            ]);
            exit();
        }

        if (empty($course_name)) {
            echo json_encode(['success' => false, 'message' => 'Please select a course to assign leads to.']);
            exit();
        }
        if (empty($sub_ids)) {
            echo json_encode(['success' => false, 'message' => 'No registration submissions selected for conversion.']);
            exit();
        }

        $converted_count = 0;
        $skipped_count = 0;
        $access_denied_count = 0;
        $errors = [];

        foreach ($sub_ids as $sub_id) {
            // Reset per-iteration respondent state so no data can carry over between submissions
            $name = 'Respondent';
            $email = '';
            $phone = '';
            $whatsapp = '';
            $location = '';

            // Fetch submission
            $stmt = $pdo->prepare("SELECT * FROM campaign_form_submissions WHERE id = ?");
            $stmt->execute([$sub_id]);
            $sub = $stmt->fetch();
            if (!$sub) {
                $skipped_count++;
                $errors[] = "Submission #{$sub_id} not found.";
                continue;
            }

            if (!has_form_access($pdo, $admin_username, $sub['form_id'])) {
                $skipped_count++;
                $access_denied_count++;
                $errors[] = "Submission #{$sub_id}: Access Denied to Form.";
                continue;
            }

            // Fetch answers for current submission before already-converted check so $name belongs strictly to this row
            $stmt = $pdo->prepare("
                SELECT a.answer_text, f.label, f.type, f.field_name 
                FROM campaign_form_answers a
                JOIN campaign_form_fields f ON a.field_id = f.id
                WHERE a.submission_id = ?
            ");
            $stmt->execute([$sub_id]);
            $answers = $stmt->fetchAll();

            $resolved_name = '';
            foreach ($answers as $ans) {
                $txt = trim((string)($ans['answer_text'] ?? ''));
                $lbl = strtolower(trim((string)($ans['label'] ?? '')));
                $ftype = (string)($ans['type'] ?? '');

                if ($ftype === 'whatsapp' || strpos($lbl, 'whatsapp') !== false) {
                    if ($whatsapp === '') $whatsapp = $txt;
                } elseif ($ftype === 'phone' || strpos($lbl, 'phone') !== false || strpos($lbl, 'mobile') !== false || strpos($lbl, 'contact') !== false) {
                    if ($phone === '') $phone = $txt;
                } elseif ($ftype === 'email' || strpos($lbl, 'email') !== false) {
                    if ($email === '') $email = $txt;
                } elseif ($ftype === 'location' || strpos($lbl, 'place') !== false || strpos($lbl, 'address') !== false || strpos($lbl, 'city') !== false || strpos($lbl, 'location') !== false) {
                    if ($location === '') $location = $txt;
                } elseif ($ftype === 'short_text' || strpos($lbl, 'name') !== false) {
                    if ($resolved_name === '' && strpos($lbl, 'name') !== false) $resolved_name = $txt;
                }
            }

            $ident = trim((string)($sub['respondent_identifier'] ?? ''));
            $name = $resolved_name !== '' ? $resolved_name : ($ident !== '' ? $ident : 'Respondent');

            // Check if submission is already converted
            if (!empty($sub['is_converted_lead'])) {
                $skipped_count++;
                $errors[] = "Submission #{$sub_id} ({$name}) skipped: Already converted to Lead previously.";
                continue;
            }

            // Fallback: Use Phone number if WhatsApp number is missing
            $target_wa = !empty($whatsapp) ? $whatsapp : $phone;
            
            // Clean phone digits for WhatsApp
            $clean_number = preg_replace('/\D/', '', $target_wa);
            if (strlen($clean_number) === 10) {
                $clean_number = '91' . $clean_number;
            }

            // Validation: Prevent conversion if neither phone nor whatsapp number is included
            if (empty($clean_number) || strlen($clean_number) < 10) {
                $skipped_count++;
                $errors[] = "Submission #{$sub_id} ({$name}) skipped: Missing both Phone and WhatsApp number.";
                continue;
            }

            // Check if already exists in leads (course-specific check with named locking)
            $pdo->beginTransaction();
            acquireLeadLock($pdo, $clean_number, $course_name);
            try {
                $dupRes = checkLeadDuplicate($pdo, $clean_number, $course_name, null, true);
                if ($dupRes['count'] > 0) {
                    $existing_lead_id = $dupRes['matches'][0]['id'];
                    // Mark submission as converted pointing to existing lead
                    $pdo->prepare("UPDATE campaign_form_submissions SET is_converted_lead = 1, converted_lead_id = ? WHERE id = ?")->execute([$existing_lead_id, $sub_id]);
                    $skipped_count++;
                    $errors[] = "Submission #{$sub_id} ({$name}) marked: Lead with number +{$clean_number} already exists in CRM for course '{$course_name}'.";
                    $pdo->commit();
                    continue;
                }

                // Insert into leads
                $normPhone = normalizeLeadPhone($clean_number);
                $stmt = $pdo->prepare("
                    INSERT INTO leads (whatsapp_number, name, interested_course, status, next_followup_date, assigned_to, source, created_by, created_at, last_activity_at)
                    VALUES (?, ?, ?, 'new', CURDATE(), '__ALL__', 'campaign_form', ?, NOW(), NOW())
                ");
                $stmt->execute([$normPhone, $name, $course_name, $admin_username]);
                $new_lead_id = $pdo->lastInsertId();

                // Update submission status to converted
                $pdo->prepare("UPDATE campaign_form_submissions SET is_converted_lead = 1, converted_lead_id = ? WHERE id = ?")->execute([$new_lead_id, $sub_id]);

                $converted_count++;
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("campaign-forms convert_to_leads error for submission #{$sub_id}: " . $e->getMessage());
                $skipped_count++;
                $errors[] = "Submission #{$sub_id} could not be converted due to a server error.";
            } finally {
                releaseLeadLock($pdo, $clean_number, $course_name);
            }
        }

        if ($converted_count === 0 && $access_denied_count > 0 && $access_denied_count === count($sub_ids)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'converted' => 0,
                'skipped' => $skipped_count,
                'message' => 'Access denied. You do not have permission to access the selected form submission(s).',
                'errors' => $errors
            ]);
            exit();
        }

        log_admin_activity($pdo, $admin_username, 'registrations_converted_to_leads', "Converted {$converted_count} registration submission(s) to leads for course '{$course_name}' (Skipped/Duplicate: {$skipped_count})");

        echo json_encode([
            'success' => true,
            'converted' => $converted_count,
            'skipped' => $skipped_count,
            'errors' => $errors
        ]);
        exit();
    }

    if ($action === 'upload_banner') {
        if (!can_access('campaign-form-edit')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. You do not have permission to upload banner images.']);
            exit();
        }
        campaign_forms_require_post_and_csrf();

        if (!isset($_FILES['banner_file']) || !is_array($_FILES['banner_file']) || is_array($_FILES['banner_file']['name'] ?? null)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'No image file uploaded or upload error occurred.']);
            exit();
        }

        $file = $_FILES['banner_file'];
        $uploadErr = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($uploadErr === UPLOAD_ERR_INI_SIZE || $uploadErr === UPLOAD_ERR_FORM_SIZE) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Image file size exceeds 5MB limit.']);
            exit();
        }
        if ($uploadErr !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'No image file uploaded or upload error occurred.']);
            exit();
        }

        $origName = (string)($file['name'] ?? '');
        $origFullPath = (string)($file['full_path'] ?? '');
        $hasBadName = (
            $origName === ''
            || strpos($origName, "\0") !== false
            || strpos($origName, '/') !== false
            || strpos($origName, '\\') !== false
            || strpos($origName, '..') !== false
            || $origName[0] === '.'
        );
        $hasBadFullPath = (
            $origFullPath !== ''
            && (
                strpos($origFullPath, "\0") !== false
                || strpos($origFullPath, '/') !== false
                || strpos($origFullPath, '\\') !== false
                || strpos($origFullPath, '..') !== false
                || $origFullPath[0] === '.'
            )
        );
        if ($hasBadName || $hasBadFullPath) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid filename.']);
            exit();
        }

        // Reject executable / script / dangerous extensions anywhere in the filename
        if (preg_match('/\.(php\d*|phtml|phar|cgi|pl|py|sh|exe|bat|cmd|js|mjs|svg|html?|xhtml|htaccess)(\.|$)/i', $origName)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Executable or unsupported file types are not permitted.']);
            exit();
        }

        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowedMimes = [
            'image/jpeg' => ['exts' => ['jpg', 'jpeg'], 'imagetype' => IMAGETYPE_JPEG, 'canonical' => 'jpg'],
            'image/png'  => ['exts' => ['png'],         'imagetype' => IMAGETYPE_PNG,  'canonical' => 'png'],
            'image/webp' => ['exts' => ['webp'],        'imagetype' => IMAGETYPE_WEBP, 'canonical' => 'webp'],
            'image/gif'  => ['exts' => ['gif'],         'imagetype' => IMAGETYPE_GIF,  'canonical' => 'gif'],
        ];
        $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

        if (!in_array($ext, $allowedExts, true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid image format. Allowed: JPG, PNG, WEBP, GIF.']);
            exit();
        }

        $tmpPath = (string)($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid file upload source.']);
            exit();
        }

        $maxSize = 5 * 1024 * 1024;
        $actualSize = @filesize($tmpPath);
        if ($actualSize === false || $actualSize <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Uploaded image file is empty.']);
            exit();
        }
        if ($actualSize > $maxSize || ((int)($file['size'] ?? 0)) > $maxSize) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Image file size exceeds 5MB limit.']);
            exit();
        }

        // Server-side MIME inspection (fail closed if fileinfo unavailable)
        if (!function_exists('finfo_open')) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Image validation service unavailable.']);
            exit();
        }
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo ? @finfo_file($finfo, $tmpPath) : false;
        if ($finfo) {
            @finfo_close($finfo);
        }
        if (!is_string($detectedMime) || !isset($allowedMimes[$detectedMime])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Unsupported or invalid image MIME type.']);
            exit();
        }

        $mimeMeta = $allowedMimes[$detectedMime];
        if (!in_array($ext, $mimeMeta['exts'], true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'File extension does not match actual image content.']);
            exit();
        }

        // Verify real image headers & dimensions match detected MIME
        $imgInfo = @getimagesize($tmpPath);
        if (
            $imgInfo === false
            || empty($imgInfo[0])
            || empty($imgInfo[1])
            || (int)($imgInfo[2] ?? 0) !== $mimeMeta['imagetype']
        ) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Uploaded file is not a valid image.']);
            exit();
        }

        // Enforce maximum image dimensions and total pixel count before further processing
        $imgWidth = (int)$imgInfo[0];
        $imgHeight = (int)$imgInfo[1];
        $maxImgWidth = 8000;
        $maxImgHeight = 8000;
        $maxImgPixels = 40000000; // 40 megapixels
        if ($imgWidth > $maxImgWidth || $imgHeight > $maxImgHeight || ($imgWidth * $imgHeight) > $maxImgPixels) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Image dimensions exceed maximum allowed limits (8000x8000, 40MP).']);
            exit();
        }

        // Reject polyglot files containing embedded PHP tags
        $rawBytes = @file_get_contents($tmpPath);
        if ($rawBytes === false || preg_match('/<\?(?:php|=)/i', $rawBytes)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Disallowed active script content detected in uploaded file.']);
            exit();
        }

        // Resolve upload directory strictly under admissions/uploads/banners without symlink escape
        $admissionsRoot = realpath(__DIR__ . '/..');
        if ($admissionsRoot === false) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Failed to resolve upload storage directory.']);
            exit();
        }
        $uploadsRoot = $admissionsRoot . DIRECTORY_SEPARATOR . 'uploads';
        if (is_link($uploadsRoot) || (!is_dir($uploadsRoot) && !@mkdir($uploadsRoot, 0755, false))) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Failed to initialize upload storage directory.']);
            exit();
        }
        $realUploads = realpath($uploadsRoot);
        if ($realUploads === false || $realUploads !== $admissionsRoot . DIRECTORY_SEPARATOR . 'uploads') {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Invalid upload storage directory configuration.']);
            exit();
        }

        $bannersDir = $realUploads . DIRECTORY_SEPARATOR . 'banners';
        if (is_link($bannersDir) || (!is_dir($bannersDir) && !@mkdir($bannersDir, 0755, false))) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Failed to initialize banner storage directory.']);
            exit();
        }
        $realBannersDir = realpath($bannersDir);
        if ($realBannersDir === false || $realBannersDir !== $realUploads . DIRECTORY_SEPARATOR . 'banners') {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Invalid banner storage directory configuration.']);
            exit();
        }

        // Defensive .htaccess in banners directory to prevent script execution and MIME sniffing
        $bannersHtaccess = $realBannersDir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!file_exists($bannersHtaccess)) {
            @file_put_contents(
                $bannersHtaccess,
                "Options -Indexes\n<IfModule mod_headers.c>\n    Header set X-Content-Type-Options \"nosniff\"\n</IfModule>\n<FilesMatch \"(?i)\\.(php\\d*|phtml|phar|pl|py|jsp|asp|sh|cgi)$\">\n    Require all denied\n</FilesMatch>\n"
            );
        }

        // Safe cryptographically random filename using canonical extension from validated MIME
        $filename = 'banner_' . bin2hex(random_bytes(16)) . '.' . $mimeMeta['canonical'];
        $target = $realBannersDir . DIRECTORY_SEPARATOR . $filename;
        if (dirname($target) !== $realBannersDir || file_exists($target) || is_link($target)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Failed to allocate safe banner destination.']);
            exit();
        }

        if (move_uploaded_file($tmpPath, $target)) {
            @chmod($target, 0644);
            $public_url = 'uploads/banners/' . $filename;

            log_admin_activity($pdo, $admin_username, 'campaign_banner_uploaded', "Uploaded new campaign banner image: {$public_url}");

            echo json_encode([
                'success' => true,
                'url' => $public_url,
                'message' => 'Banner image uploaded successfully!'
            ]);
        } else {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Failed to save uploaded banner file.']);
        }
        exit();
    }

    echo json_encode(['success' => false, 'message' => 'Unknown action']);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("campaign-forms API error (action={$action}): " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'An unexpected server error occurred. Please try again.']);
}
