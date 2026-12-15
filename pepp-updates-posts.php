<?php
/**
 * PEPP Updates - Posts / Updates Management
 * 
 * Full CRUD, category-aware keyword tagging, Quill rich text editor,
 * banner upload, lifecycle management, preview modal, and server-side pagination.
 */

require_once 'includes/auth.php';
require_permission('pepp-updates');
require_once 'includes/pepp_updates_helper.php';

$page_title = 'PEPP Updates - Posts';
$page_sub = 'Manage career alerts, admission notifications, exam updates, and publication lifecycle';
$active_page = 'pepp-updates-posts';

$action = $_GET['action'] ?? 'list';
if ($action === 'new') {
    $action = 'create';
}
$flash_success = '';
$flash_error = '';

$new_duration = (int)pepp_updates_get_setting($pdo, 'new_label_duration_days', 7);

// Fetch categories for forms and filters
$all_categories = [];
$all_keywords = [];
if (pepp_updates_tables_exist($pdo)) {
    try {
        $stmt_cat = $pdo->query("SELECT id, name, slug FROM updates_categories WHERE is_active = 1 ORDER BY display_order ASC, name ASC");
        $all_categories = $stmt_cat->fetchAll(PDO::FETCH_ASSOC);

        $stmt_kw = $pdo->query("
            SELECT k.id, k.keyword, k.category_id, c.name AS category_name 
            FROM updates_keywords k
            JOIN updates_categories c ON c.id = k.category_id
            WHERE c.is_active = 1
            ORDER BY c.name ASC, k.keyword ASC
        ");
        $all_keywords = $stmt_kw->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Category/Keyword fetch error: ' . $e->getMessage());
    }
}

// ─────────────────────────────────────────────────────────────
// DOCUMENT ATTACHMENT DELETION (Dedicated Action with CSRF)
// ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['post_action']) && $_POST['post_action'] === 'delete_attachment')) {
    if (!csrf_verify()) {
        $flash_error = 'Invalid security token (CSRF). Please reload and try again.';
    } else {
        $del_att_id = !empty($_POST['attachment_id']) ? (int)$_POST['attachment_id'] : 0;
        $del_post_id = !empty($_POST['post_id']) ? (int)$_POST['post_id'] : null;
        if ($del_att_id > 0 && pepp_updates_delete_attachment($pdo, $del_att_id, $del_post_id)) {
            $flash_success = 'Document attachment deleted successfully.';
        } else {
            $flash_error = 'Failed to delete document attachment.';
        }
        if ($del_post_id) {
            header("Location: pepp-updates-posts.php?action=edit&id=" . $del_post_id);
            exit;
        }
    }
}

// ─────────────────────────────────────────────────────────────
// POST SUBMISSIONS (Create / Edit)
// ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['post_action_submit'])) {
    if (!csrf_verify()) {
        $flash_error = 'Invalid security token (CSRF). Please reload and try again.';
    } else {
        $post_id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
        $title = trim($_POST['title'] ?? '');
        $custom_slug = trim($_POST['slug'] ?? '');
        $short_desc = trim($_POST['short_description'] ?? '');
        $raw_full_desc = $_POST['full_description'] ?? '';
        
        // Custom Call To Action Button (Existing & Extended)
        $action_btn_text = trim($_POST['action_button_text'] ?? '');
        $action_btn_url = trim($_POST['action_button_url'] ?? '');
        $action_btn_bg_color = pepp_updates_sanitize_hex_color($_POST['action_button_bg_color'] ?? '#6D28D9', '#6D28D9');
        $action_btn_text_color = pepp_updates_sanitize_hex_color($_POST['action_button_text_color'] ?? '#FFFFFF', '#FFFFFF');
        $action_btn_style = pepp_updates_sanitize_btn_style($_POST['action_button_style'] ?? 'solid');
        $action_btn_shape = pepp_updates_sanitize_btn_shape($_POST['action_button_shape'] ?? 'rounded');
        $action_btn_icon = pepp_updates_sanitize_btn_icon($_POST['action_button_icon'] ?? 'external-link');

        // Phone / Call Button
        $call_btn_enabled = !empty($_POST['call_button_enabled']) ? 1 : 0;
        $call_btn_label = trim($_POST['call_button_label'] ?? 'Call Now');
        $call_btn_phone = trim($_POST['call_button_phone'] ?? '');
        $call_btn_bg_color = pepp_updates_sanitize_hex_color($_POST['call_button_bg_color'] ?? '#10B981', '#10B981');
        $call_btn_text_color = pepp_updates_sanitize_hex_color($_POST['call_button_text_color'] ?? '#FFFFFF', '#FFFFFF');
        $call_btn_style = pepp_updates_sanitize_btn_style($_POST['call_button_style'] ?? 'solid');
        $call_btn_shape = pepp_updates_sanitize_btn_shape($_POST['call_button_shape'] ?? 'rounded');
        $call_btn_icon = pepp_updates_sanitize_btn_icon($_POST['call_button_icon'] ?? 'phone');

        // Email Button
        $email_btn_enabled = !empty($_POST['email_button_enabled']) ? 1 : 0;
        $email_btn_label = trim($_POST['email_button_label'] ?? 'Email Us');
        $email_btn_address = trim($_POST['email_button_address'] ?? '');
        $email_btn_subject = trim($_POST['email_button_subject'] ?? '');
        $email_btn_bg_color = pepp_updates_sanitize_hex_color($_POST['email_button_bg_color'] ?? '#3B82F6', '#3B82F6');
        $email_btn_text_color = pepp_updates_sanitize_hex_color($_POST['email_button_text_color'] ?? '#FFFFFF', '#FFFFFF');
        $email_btn_style = pepp_updates_sanitize_btn_style($_POST['email_button_style'] ?? 'solid');
        $email_btn_shape = pepp_updates_sanitize_btn_shape($_POST['email_button_shape'] ?? 'rounded');
        $email_btn_icon = pepp_updates_sanitize_btn_icon($_POST['email_button_icon'] ?? 'envelope');

        $publish_at = !empty($_POST['publish_at']) ? date('Y-m-d H:i:s', strtotime($_POST['publish_at'])) : null;
        $expires_at = !empty($_POST['expires_at']) ? date('Y-m-d H:i:s', strtotime($_POST['expires_at'])) : null;
        $submit_type = $_POST['submit_type'] ?? 'draft'; // 'draft' or 'publish'
        
        $selected_categories = isset($_POST['categories']) && is_array($_POST['categories']) 
            ? array_map('intval', $_POST['categories']) 
            : [];
        $selected_keywords = isset($_POST['keywords']) && is_array($_POST['keywords']) 
            ? array_map('intval', $_POST['keywords']) 
            : [];

        // Determine intended status
        if ($submit_type === 'publish') {
            $status = 'published';
            if (empty($publish_at)) {
                $publish_at = date('Y-m-d H:i:s');
            } elseif (strtotime($publish_at) > time()) {
                $status = 'scheduled';
            }
        } else {
            // Saving as draft
            $status = 'draft';
        }

        // Validations
        if ($title === '') {
            $flash_error = 'Title is required.';
        } elseif (!empty($action_btn_url) && pepp_updates_get_safe_cta_url($action_btn_url) === null) {
            $flash_error = 'Action button URL must be a valid HTTP/HTTPS link or approved relative path.';
        } elseif ($call_btn_phone !== '' && pepp_updates_normalize_phone($call_btn_phone) === null) {
            $flash_error = 'Please enter a valid phone number with 5 to 20 digits (e.g. +91 98765 43210).';
        } elseif ($email_btn_address !== '' && !filter_var($email_btn_address, FILTER_VALIDATE_EMAIL)) {
            $flash_error = 'Please enter a valid email address.';
        } elseif ($publish_at && $expires_at && strtotime($expires_at) <= strtotime($publish_at)) {
            $flash_error = 'Expiry date must be after the publish date.';
        } else {
            // Sanitize full description HTML
            $clean_full_desc = pepp_updates_sanitize_html($raw_full_desc);

            // Banner upload handling
            $banner_path = null;
            if (!empty($_FILES['banner']['name']) && $_FILES['banner']['error'] === UPLOAD_ERR_OK) {
                $old_banner = $_POST['existing_banner'] ?? null;
                $upload_res = pepp_updates_upload_banner($_FILES['banner'], $old_banner);
                if ($upload_res['success']) {
                    $banner_path = $upload_res['path'];
                } else {
                    $flash_error = 'Banner upload failed: ' . $upload_res['error'];
                }
            } else {
                $banner_path = !empty($_POST['existing_banner']) ? trim($_POST['existing_banner']) : null;
            }

            if (empty($flash_error)) {
                // Tracking arrays for transactional file cleanup
                $orphans_to_cleanup = [];
                $old_files_to_delete = [];

                try {
                    $pdo->beginTransaction();

                    $has_action_cols = pepp_updates_column_exists($pdo, 'updates_posts', 'call_button_enabled');

                    if ($post_id) {
                        // Updating existing post
                        $stmt_curr = $pdo->prepare("SELECT slug FROM updates_posts WHERE id = ?");
                        $stmt_curr->execute([$post_id]);
                        $curr_slug = $stmt_curr->fetchColumn();

                        $slug_to_use = $curr_slug;
                        if ($custom_slug !== '' && $custom_slug !== $curr_slug) {
                            $slug_to_use = pepp_updates_generate_slug($pdo, 'updates_posts', $custom_slug, $post_id);
                        }

                        if ($has_action_cols) {
                            $stmt_up = $pdo->prepare("
                                UPDATE updates_posts SET
                                    title = ?,
                                    slug = ?,
                                    short_description = ?,
                                    full_description = ?,
                                    banner_image = ?,
                                    action_button_text = ?,
                                    action_button_url = ?,
                                    action_button_bg_color = ?,
                                    action_button_text_color = ?,
                                    action_button_style = ?,
                                    action_button_shape = ?,
                                    action_button_icon = ?,
                                    call_button_enabled = ?,
                                    call_button_label = ?,
                                    call_button_phone = ?,
                                    call_button_bg_color = ?,
                                    call_button_text_color = ?,
                                    call_button_style = ?,
                                    call_button_shape = ?,
                                    call_button_icon = ?,
                                    email_button_enabled = ?,
                                    email_button_label = ?,
                                    email_button_address = ?,
                                    email_button_subject = ?,
                                    email_button_bg_color = ?,
                                    email_button_text_color = ?,
                                    email_button_style = ?,
                                    email_button_shape = ?,
                                    email_button_icon = ?,
                                    status = ?,
                                    publish_at = ?,
                                    expires_at = ?,
                                    updated_by = ?,
                                    updated_at = NOW()
                                WHERE id = ?
                            ");
                            $stmt_up->execute([
                                $title,
                                $slug_to_use,
                                $short_desc ?: null,
                                $clean_full_desc,
                                $banner_path,
                                $action_btn_text ?: null,
                                $action_btn_url ?: null,
                                $action_btn_bg_color,
                                $action_btn_text_color,
                                $action_btn_style,
                                $action_btn_shape,
                                $action_btn_icon,
                                $call_btn_enabled,
                                $call_btn_label ?: 'Call Now',
                                $call_btn_phone ?: null,
                                $call_btn_bg_color,
                                $call_btn_text_color,
                                $call_btn_style,
                                $call_btn_shape,
                                $call_btn_icon,
                                $email_btn_enabled,
                                $email_btn_label ?: 'Email Us',
                                $email_btn_address ?: null,
                                $email_btn_subject ?: null,
                                $email_btn_bg_color,
                                $email_btn_text_color,
                                $email_btn_style,
                                $email_btn_shape,
                                $email_btn_icon,
                                $status,
                                $publish_at,
                                $expires_at,
                                $admin_username,
                                $post_id
                            ]);
                        } else {
                            // Fallback for environments prior to Migration 68
                            $stmt_up = $pdo->prepare("
                                UPDATE updates_posts SET
                                    title = ?,
                                    slug = ?,
                                    short_description = ?,
                                    full_description = ?,
                                    banner_image = ?,
                                    action_button_text = ?,
                                    action_button_url = ?,
                                    status = ?,
                                    publish_at = ?,
                                    expires_at = ?,
                                    updated_by = ?,
                                    updated_at = NOW()
                                WHERE id = ?
                            ");
                            $stmt_up->execute([
                                $title,
                                $slug_to_use,
                                $short_desc ?: null,
                                $clean_full_desc,
                                $banner_path,
                                $action_btn_text ?: null,
                                $action_btn_url ?: null,
                                $status,
                                $publish_at,
                                $expires_at,
                                $admin_username,
                                $post_id
                            ]);
                        }

                        $saved_post_id = $post_id;
                        $flash_success = 'Update post #' . $post_id . ' saved successfully.';
                    } else {
                        // Inserting new post
                        $slug_text = ($custom_slug !== '') ? $custom_slug : $title;
                        $new_slug = pepp_updates_generate_slug($pdo, 'updates_posts', $slug_text);

                        if ($has_action_cols) {
                            $stmt_ins = $pdo->prepare("
                                INSERT INTO updates_posts (
                                    title, slug, short_description, full_description,
                                    banner_image,
                                    action_button_text, action_button_url, action_button_bg_color,
                                    action_button_text_color, action_button_style, action_button_shape, action_button_icon,
                                    call_button_enabled, call_button_label, call_button_phone, call_button_bg_color,
                                    call_button_text_color, call_button_style, call_button_shape, call_button_icon,
                                    email_button_enabled, email_button_label, email_button_address, email_button_subject,
                                    email_button_bg_color, email_button_text_color, email_button_style, email_button_shape, email_button_icon,
                                    status, publish_at, expires_at, created_by, updated_by, created_at, updated_at
                                ) VALUES (
                                    ?, ?, ?, ?,
                                    ?,
                                    ?, ?, ?,
                                    ?, ?, ?, ?,
                                    ?, ?, ?, ?,
                                    ?, ?, ?, ?,
                                    ?, ?, ?, ?,
                                    ?, ?, ?, ?, ?,
                                    ?, ?, ?, ?, ?, NOW(), NOW()
                                )
                            ");
                            $stmt_ins->execute([
                                $title,
                                $new_slug,
                                $short_desc ?: null,
                                $clean_full_desc,
                                $banner_path,
                                $action_btn_text ?: null,
                                $action_btn_url ?: null,
                                $action_btn_bg_color,
                                $action_btn_text_color,
                                $action_btn_style,
                                $action_btn_shape,
                                $action_btn_icon,
                                $call_btn_enabled,
                                $call_btn_label ?: 'Call Now',
                                $call_btn_phone ?: null,
                                $call_btn_bg_color,
                                $call_btn_text_color,
                                $call_btn_style,
                                $call_btn_shape,
                                $call_btn_icon,
                                $email_btn_enabled,
                                $email_btn_label ?: 'Email Us',
                                $email_btn_address ?: null,
                                $email_btn_subject ?: null,
                                $email_btn_bg_color,
                                $email_btn_text_color,
                                $email_btn_style,
                                $email_btn_shape,
                                $email_btn_icon,
                                $status,
                                $publish_at,
                                $expires_at,
                                $admin_username,
                                $admin_username
                            ]);
                        } else {
                            // Fallback for environments prior to Migration 68
                            $stmt_ins = $pdo->prepare("
                                INSERT INTO updates_posts (
                                    title, slug, short_description, full_description,
                                    banner_image, action_button_text, action_button_url,
                                    status, publish_at, expires_at, created_by, updated_by, created_at, updated_at
                                ) VALUES (
                                    ?, ?, ?, ?,
                                    ?, ?, ?,
                                    ?, ?, ?, ?, ?, NOW(), NOW()
                                )
                            ");
                            $stmt_ins->execute([
                                $title,
                                $new_slug,
                                $short_desc ?: null,
                                $clean_full_desc,
                                $banner_path,
                                $action_btn_text ?: null,
                                $action_btn_url ?: null,
                                $status,
                                $publish_at,
                                $expires_at,
                                $admin_username,
                                $admin_username
                            ]);
                        }

                        $saved_post_id = (int)$pdo->lastInsertId();
                        $flash_success = 'New update post #' . $saved_post_id . ' created successfully (' . strtoupper($status) . ').';
                    }

                    // Sync Categories Junction (updates_post_categories)
                    $pdo->prepare("DELETE FROM updates_post_categories WHERE post_id = ?")->execute([$saved_post_id]);
                    if (!empty($selected_categories)) {
                        $stmt_cat_ins = $pdo->prepare("INSERT INTO updates_post_categories (post_id, category_id) VALUES (?, ?)");
                        foreach ($selected_categories as $cat_id) {
                            $stmt_cat_ins->execute([$saved_post_id, $cat_id]);
                        }
                    }

                    // Sync Keywords Junction (updates_post_keywords)
                    $pdo->prepare("DELETE FROM updates_post_keywords WHERE post_id = ?")->execute([$saved_post_id]);
                    if (!empty($selected_keywords) && !empty($selected_categories)) {
                        $placeholders = implode(',', array_fill(0, count($selected_categories), '?'));
                        $stmt_valid_kw = $pdo->prepare("
                            SELECT id FROM updates_keywords 
                            WHERE id = ? AND category_id IN ($placeholders)
                        ");

                        $stmt_kw_ins = $pdo->prepare("INSERT INTO updates_post_keywords (post_id, keyword_id) VALUES (?, ?)");
                        foreach ($selected_keywords as $kw_id) {
                            $check_params = array_merge([$kw_id], $selected_categories);
                            $stmt_valid_kw->execute($check_params);
                            if ($stmt_valid_kw->fetchColumn()) {
                                $stmt_kw_ins->execute([$saved_post_id, $kw_id]);
                            }
                        }
                    }

                    // Sync Document Attachments (Feature B)
                    if (pepp_updates_table_exists($pdo, 'updates_post_attachments')) {
                        // 1. Update existing attachments metadata and handle replacement uploads
                        if (!empty($_POST['attachments']) && is_array($_POST['attachments'])) {
                            foreach ($_POST['attachments'] as $att_id => $att_data) {
                                $att_id = (int)$att_id;
                                if ($att_id <= 0) continue;

                                $stmt_cur_att = $pdo->prepare("SELECT * FROM updates_post_attachments WHERE id = ? AND post_id = ?");
                                $stmt_cur_att->execute([$att_id, $saved_post_id]);
                                $current_att = $stmt_cur_att->fetch(PDO::FETCH_ASSOC);
                                if (!$current_att) continue;

                                $att_title = trim($att_data['title'] ?? '');
                                if ($att_title === '') {
                                    $att_title = $current_att['title'];
                                }
                                $att_desc = trim($att_data['description'] ?? '');
                                $att_download_label = trim($att_data['button_label'] ?? $att_data['download_label'] ?? 'Download');
                                $att_bg_color = pepp_updates_sanitize_hex_color($att_data['button_bg_color'] ?? '#4338CA', '#4338CA');
                                $att_text_color = pepp_updates_sanitize_hex_color($att_data['button_text_color'] ?? '#FFFFFF', '#FFFFFF');
                                $att_style = pepp_updates_sanitize_btn_style($att_data['button_style'] ?? 'solid');
                                $att_shape = pepp_updates_sanitize_btn_shape($att_data['button_shape'] ?? 'rounded');
                                $att_icon = pepp_updates_sanitize_btn_icon($att_data['button_icon'] ?? $att_data['icon'] ?? 'download');
                                $att_order = (int)($att_data['display_order'] ?? 0);
                                $att_active = !empty($att_data['is_active']) ? 1 : 0;

                                $new_file_path = $current_att['file_path'];
                                $new_orig_name = $current_att['original_filename'];
                                $new_storage_filename = $current_att['storage_filename'] ?? basename($current_att['file_path']);
                                $new_mime_type = $current_att['mime_type'];
                                $new_file_size = (int)$current_att['file_size'];
                                $new_file_ext = $current_att['file_ext'] ?? pathinfo($current_att['original_filename'], PATHINFO_EXTENSION);

                                if (!empty($_FILES['attachment_replace']['name'][$att_id]) && $_FILES['attachment_replace']['error'][$att_id] === UPLOAD_ERR_OK) {
                                    $file_item = [
                                        'name' => $_FILES['attachment_replace']['name'][$att_id],
                                        'type' => $_FILES['attachment_replace']['type'][$att_id],
                                        'tmp_name' => $_FILES['attachment_replace']['tmp_name'][$att_id],
                                        'error' => $_FILES['attachment_replace']['error'][$att_id],
                                        'size' => $_FILES['attachment_replace']['size'][$att_id],
                                    ];
                                    $upload_doc_res = pepp_updates_upload_document($file_item);
                                    if ($upload_doc_res['success']) {
                                        $new_file_path = $upload_doc_res['path'];
                                        $new_orig_name = $upload_doc_res['original_name'];
                                        $new_storage_filename = $upload_doc_res['storage_filename'];
                                        $new_mime_type = $upload_doc_res['mime_type'];
                                        $new_file_size = (int)$upload_doc_res['file_size'];
                                        $new_file_ext = $upload_doc_res['file_ext'];

                                        $orphans_to_cleanup[] = $new_file_path;
                                        if (!empty($current_att['file_path'])) {
                                            $old_files_to_delete[] = $current_att['file_path'];
                                        }
                                    } else {
                                        throw new Exception("Replacement file upload failed for '{$current_att['title']}': " . $upload_doc_res['error']);
                                    }
                                }

                                $stmt_att_up = $pdo->prepare("
                                    UPDATE updates_post_attachments SET
                                        title = ?,
                                        description = ?,
                                        original_filename = ?,
                                        storage_filename = ?,
                                        file_path = ?,
                                        mime_type = ?,
                                        file_size = ?,
                                        file_ext = ?,
                                        button_label = ?,
                                        button_bg_color = ?,
                                        button_text_color = ?,
                                        button_style = ?,
                                        button_shape = ?,
                                        button_icon = ?,
                                        display_order = ?,
                                        is_active = ?,
                                        updated_at = NOW()
                                    WHERE id = ? AND post_id = ?
                                ");
                                $stmt_att_up->execute([
                                    $att_title,
                                    $att_desc ?: null,
                                    $new_orig_name,
                                    $new_storage_filename,
                                    $new_file_path,
                                    $new_mime_type,
                                    $new_file_size,
                                    $new_file_ext,
                                    $att_download_label ?: 'Download',
                                    $att_bg_color,
                                    $att_text_color,
                                    $att_style,
                                    $att_shape,
                                    $att_icon,
                                    $att_order,
                                    $att_active,
                                    $att_id,
                                    $saved_post_id
                                ]);
                            }
                        }

                        // 2. Process new attachments
                        if (!empty($_FILES['new_attachments']['name']) && is_array($_FILES['new_attachments']['name'])) {
                            $meta_list = $_POST['new_attachment_meta'] ?? [];
                            foreach ($_FILES['new_attachments']['name'] as $idx => $orig_client_name) {
                                if (empty($orig_client_name) || $_FILES['new_attachments']['error'][$idx] !== UPLOAD_ERR_OK) {
                                    continue;
                                }

                                $file_item = [
                                    'name' => $_FILES['new_attachments']['name'][$idx],
                                    'type' => $_FILES['new_attachments']['type'][$idx],
                                    'tmp_name' => $_FILES['new_attachments']['tmp_name'][$idx],
                                    'error' => $_FILES['new_attachments']['error'][$idx],
                                    'size' => $_FILES['new_attachments']['size'][$idx],
                                ];

                                $upload_doc_res = pepp_updates_upload_document($file_item);
                                if (!$upload_doc_res['success']) {
                                    throw new Exception("Document upload failed ({$orig_client_name}): " . $upload_doc_res['error']);
                                }

                                $doc_path = $upload_doc_res['path'];
                                $orphans_to_cleanup[] = $doc_path;

                                $meta = $meta_list[$idx] ?? [];
                                $n_title = trim($meta['title'] ?? '');
                                if ($n_title === '') {
                                    $n_title = pathinfo($orig_client_name, PATHINFO_FILENAME);
                                }
                                $n_desc = trim($meta['description'] ?? '');
                                $n_dl_label = trim($meta['button_label'] ?? $meta['download_label'] ?? 'Download');
                                $n_bg_color = pepp_updates_sanitize_hex_color($meta['button_bg_color'] ?? '#4338CA', '#4338CA');
                                $n_text_color = pepp_updates_sanitize_hex_color($meta['button_text_color'] ?? '#FFFFFF', '#FFFFFF');
                                $n_style = pepp_updates_sanitize_btn_style($meta['button_style'] ?? 'solid');
                                $n_shape = pepp_updates_sanitize_btn_shape($meta['button_shape'] ?? 'rounded');
                                $n_icon = pepp_updates_sanitize_btn_icon($meta['button_icon'] ?? $meta['icon'] ?? 'download');
                                $n_order = (int)($meta['display_order'] ?? 0);
                                $n_active = isset($meta['is_active']) ? (int)$meta['is_active'] : 1;

                                $stmt_att_ins = $pdo->prepare("
                                    INSERT INTO updates_post_attachments (
                                        post_id, title, description, original_filename, storage_filename, file_path,
                                        mime_type, file_size, file_ext, button_label, button_bg_color,
                                        button_text_color, button_style, button_shape, button_icon,
                                        display_order, is_active, created_at, updated_at
                                    ) VALUES (
                                        ?, ?, ?, ?, ?, ?,
                                        ?, ?, ?, ?, ?,
                                        ?, ?, ?, ?,
                                        ?, ?, NOW(), NOW()
                                    )
                                ");
                                $stmt_att_ins->execute([
                                    $saved_post_id,
                                    $n_title,
                                    $n_desc ?: null,
                                    $upload_doc_res['original_name'],
                                    $upload_doc_res['storage_filename'],
                                    $doc_path,
                                    $upload_doc_res['mime_type'],
                                    (int)$upload_doc_res['file_size'],
                                    $upload_doc_res['file_ext'],
                                    $n_dl_label ?: 'Download',
                                    $n_bg_color,
                                    $n_text_color,
                                    $n_style,
                                    $n_shape,
                                    $n_icon,
                                    $n_order,
                                    $n_active
                                ]);
                            }
                        }
                    }

                    $pdo->commit();

                    // Safely remove superseded old files now that DB transaction succeeded
                    foreach ($old_files_to_delete as $oldFile) {
                        pepp_updates_remove_document_file($oldFile);
                    }

                    $action = 'list';
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    // Clean up newly uploaded orphan files
                    foreach ($orphans_to_cleanup as $orphan) {
                        pepp_updates_remove_document_file($orphan);
                    }
                    error_log('Post save error: ' . $e->getMessage());
                    $flash_error = 'Database error while saving post: ' . $e->getMessage();
                }
            }
        }
    }
}

// ─────────────────────────────────────────────────────────────
// STATE CHANGE: QUICK PUBLISH / DRAFT TOGGLE
// ─────────────────────────────────────────────────────────────
$is_toggle = ($action === 'toggle_publish' || (isset($_POST['action']) && $_POST['action'] === 'toggle_publish'));
$toggle_id = !empty($_POST['id']) ? (int)$_POST['id'] : (!empty($_GET['id']) ? (int)$_GET['id'] : 0);
if ($is_toggle && $toggle_id > 0) {
    $token = $_POST['csrf_token'] ?? $_GET['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!verify_csrf_token($token)) {
        $flash_error = 'Invalid security token.';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT status, publish_at FROM updates_posts WHERE id = ?");
            $stmt->execute([$toggle_id]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($current) {
                if ($current['status'] === 'published') {
                    $pdo->prepare("UPDATE updates_posts SET status = 'draft', updated_by = ?, updated_at = NOW() WHERE id = ?")
                        ->execute([$admin_username, $toggle_id]);
                    $flash_success = "Post #{$toggle_id} moved back to DRAFT.";
                } else {
                    $new_pub = empty($current['publish_at']) ? date('Y-m-d H:i:s') : $current['publish_at'];
                    $pdo->prepare("UPDATE updates_posts SET status = 'published', publish_at = ?, updated_by = ?, updated_at = NOW() WHERE id = ?")
                        ->execute([$new_pub, $admin_username, $toggle_id]);
                    $flash_success = "Post #{$toggle_id} is now PUBLISHED.";
                }
            }
        } catch (Throwable $e) {
            $flash_error = 'Error changing post status: ' . $e->getMessage();
        }
    }
    $action = 'list';
}

// ─────────────────────────────────────────────────────────────
// DELETE POST (Supports Secure POST and GET with CSRF validation)
// ─────────────────────────────────────────────────────────────
$is_delete = ($action === 'delete' || (isset($_POST['action']) && $_POST['action'] === 'delete'));
$del_id = !empty($_POST['id']) ? (int)$_POST['id'] : (!empty($_GET['id']) ? (int)$_GET['id'] : 0);
if ($is_delete && $del_id > 0) {
    $token = $_POST['csrf_token'] ?? $_GET['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!verify_csrf_token($token)) {
        $flash_error = 'Invalid security token.';
    } else {
        try {
            // Check if post is referenced in delivery campaigns (fk_udc_post ON DELETE RESTRICT)
            $stmt_check = $pdo->prepare("SELECT COUNT(*) FROM updates_delivery_campaigns WHERE post_id = ?");
            $stmt_check->execute([$del_id]);
            $camp_count = (int)$stmt_check->fetchColumn();

            if ($camp_count > 0) {
                $flash_error = "Cannot delete update post #{$del_id}: it is referenced by {$camp_count} delivery campaign(s). Remove or reassign the campaigns first.";
            } else {
                // Fetch banner to clean up file
                $stmt_b = $pdo->prepare("SELECT banner_image FROM updates_posts WHERE id = ?");
                $stmt_b->execute([$del_id]);
                $banner_file = $stmt_b->fetchColumn();

                $pdo->prepare("DELETE FROM updates_posts WHERE id = ?")->execute([$del_id]);

                if ($banner_file && strpos($banner_file, 'uploads/updates/banners/') === 0) {
                    $full_banner_path = dirname(__DIR__) . '/' . $banner_file;
                    if (file_exists($full_banner_path) && is_file($full_banner_path)) {
                        @unlink($full_banner_path);
                    }
                }
                $flash_success = "Post #{$del_id} deleted successfully.";
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $flash_error = "Cannot delete update post #{$del_id} because it is referenced by another record.";
            } else {
                $flash_error = 'Database error: ' . $e->getMessage();
            }
        }
    }
    $action = 'list';
}

// ─────────────────────────────────────────────────────────────
// AJAX VISITOR & CLICK ANALYTICS (Section D)
// ─────────────────────────────────────────────────────────────
if ($action === 'analytics_data') {
    header('Content-Type: application/json; charset=utf-8');
    $analytics_post_id = !empty($_GET['post_id']) ? (int)$_GET['post_id'] : null;
    try {
        $hasLoc = pepp_updates_column_exists($pdo, 'updates_visits', 'latitude');
        $hasIp = pepp_updates_column_exists($pdo, 'updates_visits', 'ip_address');
        $hasSess = pepp_updates_column_exists($pdo, 'updates_visits', 'session_id');
        $hasClicks = pepp_updates_table_exists($pdo, 'updates_clicks');

        $locCols = $hasLoc
            ? "v.location_status, v.latitude, v.longitude, v.accuracy"
            : "NULL AS location_status, NULL AS latitude, NULL AS longitude, NULL AS accuracy";
        $ipCol = $hasIp ? "v.ip_address" : "NULL AS ip_address";
        $sessCol = $hasSess ? "v.session_id" : "NULL AS session_id";

        $sql = "
            SELECT v.id, v.post_id, COALESCE(p.title, 'Homepage') AS post_title,
                   v.visit_date, v.created_at, v.user_agent, v.referer, v.ip_hash,
                   {$locCols}, {$ipCol}, {$sessCol}
            FROM updates_visits v
            LEFT JOIN updates_posts p ON p.id = v.post_id
            " . ($analytics_post_id ? "WHERE v.post_id = ?" : "") . "
            ORDER BY v.id DESC
            LIMIT 50
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($analytics_post_id ? [$analytics_post_id] : []);
        $visits = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $clicks = [];
        if ($hasClicks) {
            $sqlC = "
                SELECT c.*, COALESCE(p.title, 'General') AS post_title
                FROM updates_clicks c
                LEFT JOIN updates_posts p ON p.id = c.post_id
                " . ($analytics_post_id ? "WHERE c.post_id = ?" : "") . "
                ORDER BY c.id DESC
                LIMIT 50
            ";
            $stmtC = $pdo->prepare($sqlC);
            $stmtC->execute($analytics_post_id ? [$analytics_post_id] : []);
            $clicks = $stmtC->fetchAll(PDO::FETCH_ASSOC);
        }

        echo json_encode([
            'ok' => true,
            'visits' => $visits,
            'clicks' => $clicks
        ]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ─────────────────────────────────────────────────────────────
// AJAX AI FULL DESCRIPTION GENERATION (Requirement 4)
// ─────────────────────────────────────────────────────────────
if ($action === 'ai_generate_description') {
    if (function_exists('set_time_limit')) {
        @set_time_limit(90);
    }
    header('Content-Type: application/json; charset=utf-8');

    // 1. Verify CSRF
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!verify_csrf_token($token)) {
        echo json_encode(['ok' => false, 'error' => 'Invalid or expired CSRF security token. Please refresh the page.']);
        exit;
    }

    $title = trim($_POST['title'] ?? '');
    $short_desc = trim($_POST['short_description'] ?? '');
    $existing_banner = trim($_POST['existing_banner'] ?? '');

    if ($title === '') {
        echo json_encode(['ok' => false, 'error' => 'Update title is required to generate description.']);
        exit;
    }
    if ($short_desc === '') {
        echo json_encode(['ok' => false, 'error' => 'Short description is required to generate description.']);
        exit;
    }

    // 2. Resolve Banner Image (either uploaded in $_FILES or existing attached banner)
    $bannerBytes = null;
    $bannerMime = null;

    if (!empty($_FILES['banner']['name']) && $_FILES['banner']['error'] === UPLOAD_ERR_OK) {
        $tmpFile = $_FILES['banner']['tmp_name'];
        $fileSize = (int)$_FILES['banner']['size'];
        if ($fileSize > 5 * 1024 * 1024) {
            echo json_encode(['ok' => false, 'error' => 'Uploaded banner image exceeds maximum allowed size of 5 MB.']);
            exit;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = finfo_file($finfo, $tmpFile);
        finfo_close($finfo);

        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($detectedMime, $allowedMimes, true)) {
            echo json_encode(['ok' => false, 'error' => 'Uploaded file is not a supported image format (JPG, PNG, WebP).']);
            exit;
        }

        $bannerBytes = file_get_contents($tmpFile);
        $bannerMime = $detectedMime;
    } elseif ($existing_banner !== '') {
        // Prevent path traversal
        if (strpos($existing_banner, '..') !== false || strpos($existing_banner, "\0") !== false) {
            echo json_encode(['ok' => false, 'error' => 'Invalid banner image path.']);
            exit;
        }

        $safePath = false;
        $resolvedFile = null;

        $candidates = [
            __DIR__ . '/' . ltrim($existing_banner, '/'),
            dirname(__DIR__) . '/' . ltrim($existing_banner, '/'),
            dirname(__DIR__) . '/admissions/' . ltrim($existing_banner, '/')
        ];

        foreach ($candidates as $cand) {
            if (file_exists($cand) && is_file($cand)) {
                $real = realpath($cand);
                $rootReal = realpath(dirname(__DIR__));
                if ($real && ($rootReal && strpos($real, $rootReal) === 0)) {
                    $resolvedFile = $real;
                    $safePath = true;
                    break;
                }
            }
        }

        if (!$safePath || !$resolvedFile) {
            echo json_encode(['ok' => false, 'error' => 'Attached banner image file could not be found on server. Please re-upload the banner.']);
            exit;
        }

        $fileSize = filesize($resolvedFile);
        if ($fileSize > 5 * 1024 * 1024) {
            echo json_encode(['ok' => false, 'error' => 'Banner image file exceeds maximum allowed size of 5 MB.']);
            exit;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = finfo_file($finfo, $resolvedFile);
        finfo_close($finfo);

        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($detectedMime, $allowedMimes, true)) {
            echo json_encode(['ok' => false, 'error' => 'Existing banner is not a valid image format.']);
            exit;
        }

        $bannerBytes = file_get_contents($resolvedFile);
        $bannerMime = $detectedMime;
    } else {
        echo json_encode(['ok' => false, 'error' => 'A banner image is required. Please upload or attach a banner image before generating with AI.']);
        exit;
    }

    if (empty($bannerBytes)) {
        echo json_encode(['ok' => false, 'error' => 'Failed to read banner image data.']);
        exit;
    }

    // 3. Invoke PeppUpdatesAiService
    require_once __DIR__ . '/includes/ai/PeppUpdatesAiService.php';
    try {
        $aiService = new PeppUpdatesAiService($pdo);
        if (!$aiService->isConfigured()) {
            echo json_encode([
                'ok' => false,
                'error' => 'Gemini AI API key is not configured. Please set the GEMINI_API_KEY environment variable or configure gemini_api_key in admin settings.'
            ]);
            exit;
        }

        $res = $aiService->generateDescription($title, $short_desc, $bannerMime, $bannerBytes);
        if ($res['success']) {
            echo json_encode([
                'ok' => true,
                'full_description' => $res['full_description'],
                'model' => $res['model'] ?? ''
            ]);
        } else {
            echo json_encode([
                'ok' => false,
                'error' => $res['error']
            ]);
        }
    } catch (Throwable $e) {
        error_log('AI description error: ' . $e->getMessage());
        echo json_encode([
            'ok' => false,
            'error' => 'AI generation failed: ' . htmlspecialchars($e->getMessage())
        ]);
    }
    exit;
}

// ─────────────────────────────────────────────────────────────
// LOAD DATA FOR EDIT FORM
// ─────────────────────────────────────────────────────────────
$edit_post = null;
$edit_category_ids = [];
$edit_keyword_ids = [];
$edit_attachments = [];

if ($action === 'edit' && !empty($_GET['id'])) {
    $edit_id = (int)$_GET['id'];
    try {
        $stmt_e = $pdo->prepare("SELECT * FROM updates_posts WHERE id = ?");
        $stmt_e->execute([$edit_id]);
        $edit_post = $stmt_e->fetch(PDO::FETCH_ASSOC);

        if ($edit_post) {
            $stmt_ec = $pdo->prepare("SELECT category_id FROM updates_post_categories WHERE post_id = ?");
            $stmt_ec->execute([$edit_id]);
            $edit_category_ids = $stmt_ec->fetchAll(PDO::FETCH_COLUMN);

            $stmt_ek = $pdo->prepare("SELECT keyword_id FROM updates_post_keywords WHERE post_id = ?");
            $stmt_ek->execute([$edit_id]);
            $edit_keyword_ids = $stmt_ek->fetchAll(PDO::FETCH_COLUMN);

            if (pepp_updates_table_exists($pdo, 'updates_post_attachments')) {
                $edit_attachments = pepp_updates_get_post_attachments($pdo, $edit_id, false);
            }
        } else {
            $flash_error = 'Post not found.';
            $action = 'list';
        }
    } catch (Throwable $e) {
        $flash_error = 'Error loading post: ' . $e->getMessage();
        $action = 'list';
    }
}

// ─────────────────────────────────────────────────────────────
// LIST VIEW WITH PAGINATION, SEARCH, AND FILTERS
// ─────────────────────────────────────────────────────────────
$posts_list = [];
$total_posts_count = 0;
$limit = 15;
$page = max(1, (int)($_GET['p'] ?? 1));
$offset = ($page - 1) * $limit;

$filter_search = trim($_GET['search'] ?? '');
$filter_status = trim($_GET['status'] ?? '');
$filter_category = !empty($_GET['category']) ? (int)$_GET['category'] : 0;

if ($action === 'list' && pepp_updates_tables_exist($pdo)) {
    try {
        $where_clauses = ['1=1'];
        $params = [];

        if ($filter_search !== '') {
            $where_clauses[] = "(p.title LIKE ? OR p.short_description LIKE ?)";
            $params[] = "%{$filter_search}%";
            $params[] = "%{$filter_search}%";
        }

        if ($filter_status !== '') {
            if ($filter_status === 'draft') {
                $where_clauses[] = "p.status = 'draft'";
            } elseif ($filter_status === 'archived') {
                $where_clauses[] = "p.status = 'archived'";
            } elseif ($filter_status === 'expired') {
                $where_clauses[] = "(p.status = 'expired' OR (p.status = 'published' AND p.expires_at IS NOT NULL AND p.expires_at <= NOW()))";
            } elseif ($filter_status === 'scheduled') {
                $where_clauses[] = "(p.status = 'scheduled' OR (p.status = 'published' AND p.publish_at IS NOT NULL AND p.publish_at > NOW()))";
            } elseif ($filter_status === 'published') {
                $where_clauses[] = "(p.status = 'published' AND (p.publish_at IS NULL OR p.publish_at <= NOW()) AND (p.expires_at IS NULL OR p.expires_at > NOW()))";
            }
        }

        if ($filter_category > 0) {
            $where_clauses[] = "p.id IN (SELECT post_id FROM updates_post_categories WHERE category_id = ?)";
            $params[] = $filter_category;
        }

        $where_sql = implode(' AND ', $where_clauses);

        // Count total
        $stmt_cnt = $pdo->prepare("SELECT COUNT(*) FROM updates_posts p WHERE {$where_sql}");
        $stmt_cnt->execute($params);
        $total_posts_count = (int)$stmt_cnt->fetchColumn();

        // Fetch paginated rows with category names and view count
        $catConcat = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite')
            ? "GROUP_CONCAT(DISTINCT c.name) AS categories_list,"
            : "GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR ', ') AS categories_list,";
        $sql = "
            SELECT p.*,
                   {$catConcat}
                   COUNT(DISTINCT v.id) AS visit_count
            FROM updates_posts p
            LEFT JOIN updates_post_categories upc ON upc.post_id = p.id
            LEFT JOIN updates_categories c ON c.id = upc.category_id
            LEFT JOIN updates_visits v ON v.post_id = p.id
            WHERE {$where_sql}
            GROUP BY p.id
            ORDER BY p.id DESC
            LIMIT {$limit} OFFSET {$offset}
        ";
        $stmt_p = $pdo->prepare($sql);
        $stmt_p->execute($params);
        $posts_list = $stmt_p->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('List posts query error: ' . $e->getMessage());
    }
}

$total_pages = ceil($total_posts_count / $limit);

// Include Quill CSS/JS in extra_head for form view
$extra_head = '';
if ($action === 'create' || $action === 'edit') {
    $extra_head = '
    <link href="https://cdn.jsdelivr.net/npm/quill@2.0.2/dist/quill.snow.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/npm/quill@2.0.2/dist/quill.js"></script>
    <style>
        /* Panel containing editor must allow dropdown options to overflow without clipping */
        .panel:has(.quill-editor-container),
        .panel:has(#quillEditor) {
            overflow: visible !important;
        }
        .panel-body:has(.quill-editor-container),
        .panel-body:has(#quillEditor) {
            overflow: visible !important;
        }

        .quill-editor-container { min-height: 320px; background: #fff; border-radius: 0 0 9px 9px; font-size: 0.95rem; font-family: inherit; line-height: 1.6; }
        .ql-toolbar.ql-snow {
            border-radius: 9px 9px 0 0;
            background: var(--card, #ffffff);
            border-color: var(--border, #cbd5e1);
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
            padding: 10px;
            z-index: 20;
            position: relative;
            overflow: visible !important;
        }
        .ql-container.ql-snow { border-color: var(--border, #cbd5e1); border-bottom-left-radius: 9px; border-bottom-right-radius: 9px; font-size: 0.95rem; }

        /* Hide all raw select elements in Quill toolbar so admin-theme.css form select rule does not leak */
        .ql-toolbar select,
        .ql-toolbar.ql-snow select,
        .quill-editor-container select,
        #quillEditor select,
        .ql-snow .ql-toolbar select {
            display: none !important;
            visibility: hidden !important;
            height: 0 !important;
            width: 0 !important;
            padding: 0 !important;
            margin: 0 !important;
            border: none !important;
            position: absolute !important;
            pointer-events: none !important;
            appearance: none !important;
            -webkit-appearance: none !important;
            background: none !important;
        }

        /* Ensure pickers (dropdowns) have high contrast, visible labels, and top z-index */
        .ql-snow .ql-picker {
            display: inline-block !important;
            position: relative;
            vertical-align: middle;
            height: 28px;
        }
        .ql-snow .ql-picker.ql-expanded .ql-picker-options {
            display: block !important;
            top: 100% !important;
            margin-top: 2px !important;
        }
        .ql-snow .ql-picker-label {
            display: inline-flex;
            align-items: center;
            color: var(--foreground, #1e293b);
            border: 1px solid transparent;
            border-radius: 6px;
            padding: 3px 6px;
            background: transparent;
            cursor: pointer;
            font-size: 0.85rem;
        }
        .ql-snow .ql-picker-label:hover,
        .ql-snow .ql-picker.ql-expanded .ql-picker-label {
            background: var(--surface, #f1f5f9);
            border-color: var(--border, #cbd5e1);
            color: var(--primary, #0f172a);
        }
        .ql-snow .ql-picker-options {
            background: #ffffff !important;
            border: 1px solid var(--border, #cbd5e1) !important;
            border-radius: 8px !important;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.18), 0 8px 10px -6px rgba(0, 0, 0, 0.12) !important;
            z-index: 9999 !important;
            position: absolute !important;
        }

        /* ── Text Pickers (Font, Size, Header) ── */
        .ql-snow .ql-picker:not(.ql-icon-picker):not(.ql-color-picker) .ql-picker-options {
            min-width: 140px !important;
            padding: 6px !important;
        }
        .ql-snow .ql-picker:not(.ql-icon-picker):not(.ql-color-picker) .ql-picker-item {
            color: #1e293b !important;
            font-size: 0.86rem !important;
            padding: 6px 12px !important;
            border-radius: 4px !important;
            cursor: pointer !important;
            display: block !important;
            line-height: 1.4 !important;
            min-height: 28px !important;
            box-sizing: border-box !important;
        }
        .ql-snow .ql-picker:not(.ql-icon-picker):not(.ql-color-picker) .ql-picker-item:hover,
        .ql-snow .ql-picker:not(.ql-icon-picker):not(.ql-color-picker) .ql-picker-item.ql-selected {
            background-color: #f1f5f9 !important;
            color: #2563eb !important;
            font-weight: 600 !important;
        }
        .ql-snow .ql-picker:not(.ql-icon-picker):not(.ql-color-picker) .ql-picker-item::before {
            display: inline-block !important;
            line-height: 1.4 !important;
            color: inherit !important;
            vertical-align: middle !important;
        }

        /* Header Picker text labels */
        .ql-snow .ql-picker.ql-header .ql-picker-label::before,
        .ql-snow .ql-picker.ql-header .ql-picker-item:not([data-value])::before,
        .ql-snow .ql-picker.ql-header .ql-picker-item[data-value=""]::before {
            content: "Normal Text" !important;
        }
        .ql-snow .ql-picker.ql-header .ql-picker-label[data-value="1"]::before,
        .ql-snow .ql-picker.ql-header .ql-picker-item[data-value="1"]::before {
            content: "Heading 1" !important;
            font-size: 1.25rem !important;
            font-weight: 700 !important;
        }
        .ql-snow .ql-picker.ql-header .ql-picker-label[data-value="2"]::before,
        .ql-snow .ql-picker.ql-header .ql-picker-item[data-value="2"]::before {
            content: "Heading 2" !important;
            font-size: 1.1rem !important;
            font-weight: 700 !important;
        }
        .ql-snow .ql-picker.ql-header .ql-picker-label[data-value="3"]::before,
        .ql-snow .ql-picker.ql-header .ql-picker-item[data-value="3"]::before {
            content: "Heading 3" !important;
            font-size: 0.95rem !important;
            font-weight: 600 !important;
        }

        /* Font Size Picker text labels */
        .ql-snow .ql-picker.ql-size .ql-picker-label::before,
        .ql-snow .ql-picker.ql-size .ql-picker-item:not([data-value])::before,
        .ql-snow .ql-picker.ql-size .ql-picker-item[data-value=""]::before {
            content: "Normal Size" !important;
        }
        .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="small"]::before,
        .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="small"]::before,
        .ql-snow .ql-picker.ql-size .ql-picker-label[data-value=small]::before,
        .ql-snow .ql-picker.ql-size .ql-picker-item[data-value=small]::before {
            content: "Small" !important;
        }
        .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="large"]::before,
        .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="large"]::before,
        .ql-snow .ql-picker.ql-size .ql-picker-label[data-value=large]::before,
        .ql-snow .ql-picker.ql-size .ql-picker-item[data-value=large]::before {
            content: "Large" !important;
        }
        .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="huge"]::before,
        .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="huge"]::before,
        .ql-snow .ql-picker.ql-size .ql-picker-label[data-value=huge]::before,
        .ql-snow .ql-picker.ql-size .ql-picker-item[data-value=huge]::before {
            content: "Huge" !important;
        }

        /* Font Family Picker text labels */
        .ql-snow .ql-picker.ql-font .ql-picker-label::before,
        .ql-snow .ql-picker.ql-font .ql-picker-item:not([data-value])::before,
        .ql-snow .ql-picker.ql-font .ql-picker-item[data-value=""]::before {
            content: "Sans Serif" !important;
            font-family: sans-serif;
        }
        .ql-snow .ql-picker.ql-font .ql-picker-label[data-value="serif"]::before,
        .ql-snow .ql-picker.ql-font .ql-picker-item[data-value="serif"]::before,
        .ql-snow .ql-picker.ql-font .ql-picker-label[data-value=serif]::before,
        .ql-snow .ql-picker.ql-font .ql-picker-item[data-value=serif]::before {
            content: "Serif" !important;
            font-family: Georgia, serif;
        }
        .ql-snow .ql-picker.ql-font .ql-picker-label[data-value="monospace"]::before,
        .ql-snow .ql-picker.ql-font .ql-picker-item[data-value="monospace"]::before,
        .ql-snow .ql-picker.ql-font .ql-picker-label[data-value=monospace]::before,
        .ql-snow .ql-picker.ql-font .ql-picker-item[data-value=monospace]::before {
            content: "Monospace" !important;
            font-family: monospace;
        }

        /* ── Alignment Icon Picker styling ── */
        .ql-snow .ql-picker.ql-align .ql-picker-options {
            width: auto !important;
            min-width: unset !important;
            padding: 4px !important;
            display: none;
            white-space: nowrap !important;
        }
        .ql-snow .ql-picker.ql-align.ql-expanded .ql-picker-options {
            display: flex !important;
            flex-direction: row !important;
            gap: 4px !important;
        }
        .ql-snow .ql-picker.ql-align .ql-picker-item {
            width: 28px !important;
            height: 28px !important;
            padding: 4px !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            border-radius: 4px !important;
            cursor: pointer !important;
            background: transparent !important;
            box-sizing: border-box !important;
        }
        .ql-snow .ql-picker.ql-align .ql-picker-item:hover,
        .ql-snow .ql-picker.ql-align .ql-picker-item.ql-selected {
            background-color: #f1f5f9 !important;
        }
        .ql-snow .ql-picker.ql-align .ql-picker-item svg {
            width: 18px !important;
            height: 18px !important;
            display: block !important;
        }
        .ql-snow .ql-picker.ql-align .ql-picker-item .ql-stroke {
            stroke: #334155 !important;
        }
        .ql-snow .ql-picker.ql-align .ql-picker-item:hover .ql-stroke,
        .ql-snow .ql-picker.ql-align .ql-picker-item.ql-selected .ql-stroke {
            stroke: #2563eb !important;
        }

        /* ── Color Picker styling ── */
        .ql-snow .ql-color-picker .ql-picker-options {
            width: 180px !important;
            padding: 8px !important;
        }
        .ql-snow .ql-color-picker .ql-picker-item {
            border: 1px solid rgba(0,0,0,0.18) !important;
            border-radius: 4px !important;
            width: 20px !important;
            height: 20px !important;
            margin: 2px !important;
            padding: 0 !important;
            transition: transform .12s ease;
        }
        .ql-snow .ql-color-picker .ql-picker-item:hover {
            transform: scale(1.22);
            border-color: #000 !important;
            z-index: 2;
        }

        /* Toolbar button states */
        .ql-snow .ql-toolbar button {
            border-radius: 6px;
            padding: 4px;
            transition: all .15s ease;
        }
        .ql-snow .ql-toolbar button:hover,
        .ql-snow .ql-toolbar button:focus {
            background: var(--surface, #f1f5f9);
            color: var(--primary, #0f172a);
        }
        .ql-snow .ql-toolbar button.ql-active {
            background: var(--accent-soft, #ede9fe);
            color: var(--accent, #7c3aed);
        }

        .category-chip-label { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 8px; border: 1.5px solid var(--border); background: var(--surface); cursor: pointer; user-select: none; font-size: 0.84rem; font-weight: 500; transition: all .15s ease; }
        .category-chip-label:has(input:checked) { border-color: var(--accent); background: var(--accent-soft); color: var(--accent-dark); font-weight: 600; }
        .keyword-tag-label { display: inline-flex; align-items: center; gap: 5px; padding: 4px 9px; border-radius: 6px; border: 1px solid var(--border); background: var(--surface); cursor: pointer; user-select: none; font-size: 0.78rem; transition: all .15s ease; }
        .keyword-tag-label:has(input:checked) { border-color: var(--teal); background: var(--teal-soft); color: var(--teal-ink); font-weight: 600; }
    </style>
    ';
}

include 'includes/admin_nav.php';
?>

<?php if ($flash_success): ?>
    <div class="alert alert-success">
        <i class="fas fa-circle-check"></i>
        <span><?php echo htmlspecialchars($flash_success); ?></span>
    </div>
<?php endif; ?>

<?php if ($flash_error): ?>
    <div class="alert alert-danger">
        <i class="fas fa-circle-exclamation"></i>
        <span><?php echo htmlspecialchars($flash_error); ?></span>
    </div>
<?php endif; ?>

<?php if ($action === 'create' || $action === 'edit'): ?>
    <!-- ─────────────────────────────────────────────────────────────
         CREATE / EDIT UPDATE POST FORM
         ───────────────────────────────────────────────────────────── -->
    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 20px;">
        <div>
            <h2 style="font-size: 1.25rem; font-weight: 700; margin-bottom: 4px;">
                <?php echo ($action === 'edit') ? 'Edit Update Post #' . (int)$edit_post['id'] : 'Create New Update Post'; ?>
            </h2>
            <div style="font-size: 0.8rem; color: var(--muted-foreground);">
                All newly created posts default safely to <strong>DRAFT</strong>. You can publish whenever ready.
            </div>
        </div>
        <div>
            <a href="pepp-updates-posts.php" class="btn btn-outline">
                <i class="fas fa-arrow-left"></i> Back to Updates
            </a>
        </div>
    </div>

    <form method="POST" action="pepp-updates-posts.php" enctype="multipart/form-data" id="postForm" onsubmit="prepareQuillSubmit()">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="post_action_submit" value="1">
        <input type="hidden" name="id" value="<?php echo $edit_post['id'] ?? ''; ?>">
        <input type="hidden" name="existing_banner" id="existingBannerInput" value="<?php echo htmlspecialchars($edit_post['banner_image'] ?? ''); ?>">
        <input type="hidden" name="full_description" id="full_description_input">
        <input type="hidden" name="submit_type" id="submit_type_input" value="draft">

        <div style="display: grid; grid-template-columns: 2.2fr 1fr; gap: 20px;">
            <!-- Left Column: Content Fields -->
            <div style="display: flex; flex-direction: column; gap: 18px;">
                
                <!-- Title & Slug -->
                <div class="panel">
                    <div class="panel-head">
                        <div class="head-icon"><i class="fas fa-heading"></i></div>
                        <h2>Title &amp; URL Slug</h2>
                    </div>
                    <div class="panel-body">
                        <div class="field" style="margin-bottom: 14px;">
                            <label>Update Title <span class="req">*</span></label>
                            <input type="text" name="title" id="postTitle" required 
                                   value="<?php echo htmlspecialchars($edit_post['title'] ?? ''); ?>" 
                                   placeholder="e.g. CUET PG 2027 Registration Officially Opened" 
                                   style="font-size: 1rem; font-weight: 600;">
                        </div>
                        <div class="field">
                            <label>URL Slug (Optional / Auto-Generated)</label>
                            <input type="text" name="slug" id="postSlug" 
                                   value="<?php echo htmlspecialchars($edit_post['slug'] ?? ''); ?>" 
                                   placeholder="cuet-pg-2027-registration-officially-opened" 
                                   style="font-family: monospace; font-size: 0.85rem;">
                            <div class="help">Leave empty on creation to generate cleanly from title. Existing slug remains stable on edit unless changed.</div>
                        </div>
                    </div>
                </div>

                <!-- Short Description -->
                <div class="panel">
                    <div class="panel-head">
                        <div class="head-icon"><i class="fas fa-align-left"></i></div>
                        <h2>Short Summary / Excerpt</h2>
                    </div>
                    <div class="panel-body">
                        <div class="field">
                            <label>Short Description (Used in cards, listings &amp; WhatsApp broadcasts)</label>
                            <textarea name="short_description" id="postShortDesc" rows="3" maxlength="500"
                                      placeholder="Brief 1-2 sentence overview of this notification or career alert..."><?php echo htmlspecialchars($edit_post['short_description'] ?? ''); ?></textarea>
                            <div class="help">Plain text summary. Maximum 500 characters.</div>
                        </div>
                    </div>
                </div>

                <!-- Full Description with Quill Rich Text Editor -->
                <div class="panel">
                    <div class="panel-head" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <div class="head-icon"><i class="fas fa-file-lines"></i></div>
                            <h2>Full Details (Rich Text)</h2>
                        </div>
                        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                            <span class="ai-warning-badge" id="aiWarningBadge" style="font-size: 0.72rem; color: #b45309; background: #fef3c7; border: 1px solid #fde68a; padding: 5px 10px; border-radius: 6px; display: inline-flex; align-items: center; gap: 6px; font-weight: 500;">
                                <i class="fas fa-triangle-exclamation" style="color: #d97706;"></i>
                                <span>AI can make mistakes. Check important details before saving or publishing.</span>
                            </span>
                            <button type="button" id="btnAiGenerate" class="btn btn-sm btn-outline" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600; border-color: #7c3aed; color: #7c3aed; padding: 6px 12px; transition: all .15s ease;" disabled onclick="generateAiDescription()" title="Fill in Title, Short Description, and Banner image to enable AI generation">
                                <i class="fas fa-wand-magic-sparkles"></i>
                                <span id="btnAiGenerateText">Generate with AI</span>
                            </button>
                        </div>
                    </div>
                    <div class="panel-body">
                        <div class="field">
                            <label>Full Content (Career / Exam / Notification Details)</label>
                            <div id="quillEditor" class="quill-editor-container"><?php echo $edit_post['full_description'] ?? ''; ?></div>
                            <div class="help" style="margin-top: 8px;">
                                Supported: Font Family, Font Size, Headings, Bold, Italic, Underline, Strike, Text Color, Lists, Quote, Link, and Text Alignment. Content is strictly sanitized on server.
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ─────────────────────────────────────────────────────────────
                     FEATURE A: THREE INDEPENDENT ACTION BUTTONS (OPTIONAL)
                     ───────────────────────────────────────────────────────────── -->
                <div class="panel">
                    <div class="panel-head" style="justify-content: space-between;">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <div class="head-icon"><i class="fas fa-bullhorn"></i></div>
                            <div>
                                <h2 style="margin: 0; font-size: 1.05rem;">Action Buttons (Optional)</h2>
                                <div style="font-size: 0.78rem; color: var(--secondary); margin-top: 2px;">
                                    Configure up to three independent action buttons (Call, Email, and Custom CTA). Public page displays only fully valid, enabled buttons.
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="panel-body">
                        <!-- Live Buttons Preview Bar -->
                        <div style="background: var(--card, #ffffff); border: 1.5px dashed var(--border, #cbd5e1); border-radius: 10px; padding: 14px 18px; margin-bottom: 20px;">
                            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px;">
                                <span style="font-size: 0.76rem; font-weight: 700; text-transform: uppercase; color: var(--secondary); display: flex; align-items: center; gap: 6px;">
                                    <i class="fas fa-eye"></i> Live Action Buttons Preview (Public Appearance)
                                </span>
                                <span style="font-size: 0.72rem; color: var(--muted-foreground);">Simulates desktop &amp; mobile responsive layout</span>
                            </div>
                            <div id="liveButtonsPreviewBar" style="display: flex; flex-wrap: wrap; gap: 10px; align-items: center; min-height: 40px; padding: 4px 0;">
                                <!-- Dynamically populated by JS updateLiveButtonsPreview() -->
                            </div>
                        </div>

                        <!-- 1. Phone / Call Button Subcard -->
                        <div class="action-btn-subcard" style="border: 1px solid var(--border); border-radius: 10px; padding: 16px 18px; margin-bottom: 16px; background: var(--card);">
                            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; border-bottom: 1px solid var(--border); padding-bottom: 10px;">
                                <div style="display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: 0.95rem; color: var(--foreground);">
                                    <span style="color: #10B981;"><i class="fas fa-phone"></i></span>
                                    <span>1. Phone / Call Button</span>
                                    <span class="badge green" style="font-size: 0.7rem;">tel: URL</span>
                                </div>
                                <label style="display: inline-flex; align-items: center; gap: 6px; cursor: pointer; font-size: 0.85rem; font-weight: 600; color: var(--foreground);">
                                    <input type="checkbox" name="call_button_enabled" id="call_button_enabled" value="1" 
                                           <?php echo !empty($edit_post['call_button_enabled']) ? 'checked' : ''; ?> 
                                           onchange="updateLiveButtonsPreview()">
                                    <span>Enable Call Button</span>
                                </label>
                            </div>
                            <div class="form-grid" style="grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px;">
                                <div class="field">
                                    <label>Button Label</label>
                                    <input type="text" name="call_button_label" id="call_button_label" 
                                           value="<?php echo htmlspecialchars($edit_post['call_button_label'] ?? 'Call Now'); ?>" 
                                           placeholder="Call Now" oninput="updateLiveButtonsPreview()">
                                </div>
                                <div class="field">
                                    <label>Phone Number (with Country Code)</label>
                                    <input type="text" name="call_button_phone" id="call_button_phone" 
                                           value="<?php echo htmlspecialchars($edit_post['call_button_phone'] ?? ''); ?>" 
                                           placeholder="+91 98765 43210" oninput="updateLiveButtonsPreview()">
                                    <div class="help">Safe tel: link. Normalized automatically without corrupting international format.</div>
                                </div>
                            </div>
                            <div class="form-grid" style="grid-template-columns: 1fr 1fr 1fr 1fr 1fr; gap: 10px;">
                                <div class="field">
                                    <label>Background Color</label>
                                    <div style="display: flex; align-items: center; gap: 6px;">
                                        <input type="color" value="<?php echo htmlspecialchars($edit_post['call_button_bg_color'] ?? '#10B981'); ?>" 
                                               onchange="syncColorInput(this, 'call_btn_bg_input')" 
                                               style="width: 36px; height: 36px; padding: 2px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; background: transparent;">
                                        <input type="text" id="call_btn_bg_input" name="call_button_bg_color" 
                                               value="<?php echo htmlspecialchars($edit_post['call_button_bg_color'] ?? '#10B981'); ?>" 
                                               maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" 
                                               oninput="syncColorPicker(this); updateLiveButtonsPreview();" 
                                               style="font-family: monospace; font-size: 0.82rem; padding: 6px 8px;">
                                    </div>
                                </div>
                                <div class="field">
                                    <label>Text Color</label>
                                    <div style="display: flex; align-items: center; gap: 6px;">
                                        <input type="color" value="<?php echo htmlspecialchars($edit_post['call_button_text_color'] ?? '#FFFFFF'); ?>" 
                                               onchange="syncColorInput(this, 'call_btn_text_input')" 
                                               style="width: 36px; height: 36px; padding: 2px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; background: transparent;">
                                        <input type="text" id="call_btn_text_input" name="call_button_text_color" 
                                               value="<?php echo htmlspecialchars($edit_post['call_button_text_color'] ?? '#FFFFFF'); ?>" 
                                               maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" 
                                               oninput="syncColorPicker(this); updateLiveButtonsPreview();" 
                                               style="font-family: monospace; font-size: 0.82rem; padding: 6px 8px;">
                                    </div>
                                </div>
                                <div class="field">
                                    <label>Button Style</label>
                                    <select name="call_button_style" id="call_button_style" onchange="updateLiveButtonsPreview()" style="font-size: 0.85rem; padding: 7px 10px;">
                                        <?php $cb_style = $edit_post['call_button_style'] ?? 'solid'; ?>
                                        <option value="solid" <?php echo $cb_style === 'solid' ? 'selected' : ''; ?>>Solid</option>
                                        <option value="outline" <?php echo $cb_style === 'outline' ? 'selected' : ''; ?>>Outline</option>
                                        <option value="soft" <?php echo $cb_style === 'soft' ? 'selected' : ''; ?>>Soft</option>
                                        <option value="glass" <?php echo $cb_style === 'glass' ? 'selected' : ''; ?>>Glass</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label>Button Shape</label>
                                    <select name="call_button_shape" id="call_button_shape" onchange="updateLiveButtonsPreview()" style="font-size: 0.85rem; padding: 7px 10px;">
                                        <?php $cb_shape = $edit_post['call_button_shape'] ?? 'rounded'; ?>
                                        <option value="rounded" <?php echo $cb_shape === 'rounded' ? 'selected' : ''; ?>>Rounded</option>
                                        <option value="pill" <?php echo $cb_shape === 'pill' ? 'selected' : ''; ?>>Pill</option>
                                        <option value="square" <?php echo $cb_shape === 'square' ? 'selected' : ''; ?>>Square</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label>Icon</label>
                                    <select name="call_button_icon" id="call_button_icon" onchange="updateLiveButtonsPreview()" style="font-size: 0.85rem; padding: 7px 10px;">
                                        <?php $cb_icon = $edit_post['call_button_icon'] ?? 'phone'; ?>
                                        <option value="phone" <?php echo $cb_icon === 'phone' ? 'selected' : ''; ?>>Phone</option>
                                        <option value="phone-call" <?php echo $cb_icon === 'phone-call' ? 'selected' : ''; ?>>Phone Call</option>
                                        <option value="headset" <?php echo $cb_icon === 'headset' ? 'selected' : ''; ?>>Headset</option>
                                        <option value="none" <?php echo $cb_icon === 'none' ? 'selected' : ''; ?>>None</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <!-- 2. Email Button Subcard -->
                        <div class="action-btn-subcard" style="border: 1px solid var(--border); border-radius: 10px; padding: 16px 18px; margin-bottom: 16px; background: var(--card);">
                            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; border-bottom: 1px solid var(--border); padding-bottom: 10px;">
                                <div style="display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: 0.95rem; color: var(--foreground);">
                                    <span style="color: #3B82F6;"><i class="fas fa-envelope"></i></span>
                                    <span>2. Email Button</span>
                                    <span class="badge blue" style="font-size: 0.7rem;">mailto: URL</span>
                                </div>
                                <label style="display: inline-flex; align-items: center; gap: 6px; cursor: pointer; font-size: 0.85rem; font-weight: 600; color: var(--foreground);">
                                    <input type="checkbox" name="email_button_enabled" id="email_button_enabled" value="1" 
                                           <?php echo !empty($edit_post['email_button_enabled']) ? 'checked' : ''; ?> 
                                           onchange="updateLiveButtonsPreview()">
                                    <span>Enable Email Button</span>
                                </label>
                            </div>
                            <div class="form-grid" style="grid-template-columns: 1fr 1.2fr 1fr; gap: 14px; margin-bottom: 14px;">
                                <div class="field">
                                    <label>Button Label</label>
                                    <input type="text" name="email_button_label" id="email_button_label" 
                                           value="<?php echo htmlspecialchars($edit_post['email_button_label'] ?? 'Email Us'); ?>" 
                                           placeholder="Email Us" oninput="updateLiveButtonsPreview()">
                                </div>
                                <div class="field">
                                    <label>Email Address</label>
                                    <input type="email" name="email_button_address" id="email_button_address" 
                                           value="<?php echo htmlspecialchars($edit_post['email_button_address'] ?? ''); ?>" 
                                           placeholder="admissions@pepplearning.in" oninput="updateLiveButtonsPreview()">
                                </div>
                                <div class="field">
                                    <label>Default Subject (Optional)</label>
                                    <input type="text" name="email_button_subject" id="email_button_subject" 
                                           value="<?php echo htmlspecialchars($edit_post['email_button_subject'] ?? ''); ?>" 
                                           placeholder="Inquiry regarding update" oninput="updateLiveButtonsPreview()">
                                    <div class="help">Safely URL-encoded with header-injection protection.</div>
                                </div>
                            </div>
                            <div class="form-grid" style="grid-template-columns: 1fr 1fr 1fr 1fr 1fr; gap: 10px;">
                                <div class="field">
                                    <label>Background Color</label>
                                    <div style="display: flex; align-items: center; gap: 6px;">
                                        <input type="color" value="<?php echo htmlspecialchars($edit_post['email_button_bg_color'] ?? '#3B82F6'); ?>" 
                                               onchange="syncColorInput(this, 'email_btn_bg_input')" 
                                               style="width: 36px; height: 36px; padding: 2px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; background: transparent;">
                                        <input type="text" id="email_btn_bg_input" name="email_button_bg_color" 
                                               value="<?php echo htmlspecialchars($edit_post['email_button_bg_color'] ?? '#3B82F6'); ?>" 
                                               maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" 
                                               oninput="syncColorPicker(this); updateLiveButtonsPreview();" 
                                               style="font-family: monospace; font-size: 0.82rem; padding: 6px 8px;">
                                    </div>
                                </div>
                                <div class="field">
                                    <label>Text Color</label>
                                    <div style="display: flex; align-items: center; gap: 6px;">
                                        <input type="color" value="<?php echo htmlspecialchars($edit_post['email_button_text_color'] ?? '#FFFFFF'); ?>" 
                                               onchange="syncColorInput(this, 'email_btn_text_input')" 
                                               style="width: 36px; height: 36px; padding: 2px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; background: transparent;">
                                        <input type="text" id="email_btn_text_input" name="email_button_text_color" 
                                               value="<?php echo htmlspecialchars($edit_post['email_button_text_color'] ?? '#FFFFFF'); ?>" 
                                               maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" 
                                               oninput="syncColorPicker(this); updateLiveButtonsPreview();" 
                                               style="font-family: monospace; font-size: 0.82rem; padding: 6px 8px;">
                                    </div>
                                </div>
                                <div class="field">
                                    <label>Button Style</label>
                                    <select name="email_button_style" id="email_button_style" onchange="updateLiveButtonsPreview()" style="font-size: 0.85rem; padding: 7px 10px;">
                                        <?php $eb_style = $edit_post['email_button_style'] ?? 'solid'; ?>
                                        <option value="solid" <?php echo $eb_style === 'solid' ? 'selected' : ''; ?>>Solid</option>
                                        <option value="outline" <?php echo $eb_style === 'outline' ? 'selected' : ''; ?>>Outline</option>
                                        <option value="soft" <?php echo $eb_style === 'soft' ? 'selected' : ''; ?>>Soft</option>
                                        <option value="glass" <?php echo $eb_style === 'glass' ? 'selected' : ''; ?>>Glass</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label>Button Shape</label>
                                    <select name="email_button_shape" id="email_button_shape" onchange="updateLiveButtonsPreview()" style="font-size: 0.85rem; padding: 7px 10px;">
                                        <?php $eb_shape = $edit_post['email_button_shape'] ?? 'rounded'; ?>
                                        <option value="rounded" <?php echo $eb_shape === 'rounded' ? 'selected' : ''; ?>>Rounded</option>
                                        <option value="pill" <?php echo $eb_shape === 'pill' ? 'selected' : ''; ?>>Pill</option>
                                        <option value="square" <?php echo $eb_shape === 'square' ? 'selected' : ''; ?>>Square</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label>Icon</label>
                                    <select name="email_button_icon" id="email_button_icon" onchange="updateLiveButtonsPreview()" style="font-size: 0.85rem; padding: 7px 10px;">
                                        <?php $eb_icon = $edit_post['email_button_icon'] ?? 'envelope'; ?>
                                        <option value="envelope" <?php echo $eb_icon === 'envelope' ? 'selected' : ''; ?>>Envelope</option>
                                        <option value="paper-plane" <?php echo $eb_icon === 'paper-plane' ? 'selected' : ''; ?>>Paper Plane</option>
                                        <option value="none" <?php echo $eb_icon === 'none' ? 'selected' : ''; ?>>None</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <!-- 3. Custom Call To Action Button (Existing & Extended) -->
                        <div class="action-btn-subcard" style="border: 1px solid var(--border); border-radius: 10px; padding: 16px 18px; background: var(--card);">
                            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; border-bottom: 1px solid var(--border); padding-bottom: 10px;">
                                <div style="display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: 0.95rem; color: var(--foreground);">
                                    <span style="color: #6D28D9;"><i class="fas fa-hand-pointer"></i></span>
                                    <span>3. Custom Call To Action Button</span>
                                    <span class="badge purple" style="font-size: 0.7rem;">Existing &amp; Extended</span>
                                </div>
                                <span style="font-size: 0.75rem; color: var(--secondary);">Web URL / External Portal</span>
                            </div>
                            <div class="form-grid" style="grid-template-columns: 1fr 1.5fr; gap: 14px; margin-bottom: 14px;">
                                <div class="field">
                                    <label>Action Button Text</label>
                                    <input type="text" name="action_button_text" id="action_button_text" 
                                           value="<?php echo htmlspecialchars($edit_post['action_button_text'] ?? ''); ?>" 
                                           placeholder="e.g. Apply Online / Official Portal" 
                                           oninput="updateLiveButtonsPreview()">
                                </div>
                                <div class="field">
                                    <label>Action Button URL</label>
                                    <input type="text" name="action_button_url" id="action_button_url" 
                                           value="<?php echo htmlspecialchars($edit_post['action_button_url'] ?? ''); ?>" 
                                           placeholder="https://example.com/apply" 
                                           oninput="updateLiveButtonsPreview()">
                                    <div class="help">External link (https://) or internal relative path. Unsafe protocols (javascript:, data:) are strictly rejected.</div>
                                </div>
                            </div>
                            <div class="form-grid" style="grid-template-columns: 1fr 1fr 1fr 1fr 1fr; gap: 10px;">
                                <div class="field">
                                    <label>Background Color</label>
                                    <div style="display: flex; align-items: center; gap: 6px;">
                                        <input type="color" value="<?php echo htmlspecialchars($edit_post['action_button_bg_color'] ?? '#6D28D9'); ?>" 
                                               onchange="syncColorInput(this, 'action_btn_bg_input')" 
                                               style="width: 36px; height: 36px; padding: 2px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; background: transparent;">
                                        <input type="text" id="action_btn_bg_input" name="action_button_bg_color" 
                                               value="<?php echo htmlspecialchars($edit_post['action_button_bg_color'] ?? '#6D28D9'); ?>" 
                                               maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" 
                                               oninput="syncColorPicker(this); updateLiveButtonsPreview();" 
                                               style="font-family: monospace; font-size: 0.82rem; padding: 6px 8px;">
                                    </div>
                                </div>
                                <div class="field">
                                    <label>Text Color</label>
                                    <div style="display: flex; align-items: center; gap: 6px;">
                                        <input type="color" value="<?php echo htmlspecialchars($edit_post['action_button_text_color'] ?? '#FFFFFF'); ?>" 
                                               onchange="syncColorInput(this, 'action_btn_text_input')" 
                                               style="width: 36px; height: 36px; padding: 2px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; background: transparent;">
                                        <input type="text" id="action_btn_text_input" name="action_button_text_color" 
                                               value="<?php echo htmlspecialchars($edit_post['action_button_text_color'] ?? '#FFFFFF'); ?>" 
                                               maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" 
                                               oninput="syncColorPicker(this); updateLiveButtonsPreview();" 
                                               style="font-family: monospace; font-size: 0.82rem; padding: 6px 8px;">
                                    </div>
                                </div>
                                <div class="field">
                                    <label>Button Style</label>
                                    <select name="action_button_style" id="action_button_style" onchange="updateLiveButtonsPreview()" style="font-size: 0.85rem; padding: 7px 10px;">
                                        <?php $ab_style = $edit_post['action_button_style'] ?? 'solid'; ?>
                                        <option value="solid" <?php echo $ab_style === 'solid' ? 'selected' : ''; ?>>Solid</option>
                                        <option value="outline" <?php echo $ab_style === 'outline' ? 'selected' : ''; ?>>Outline</option>
                                        <option value="soft" <?php echo $ab_style === 'soft' ? 'selected' : ''; ?>>Soft</option>
                                        <option value="glass" <?php echo $ab_style === 'glass' ? 'selected' : ''; ?>>Glass</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label>Button Shape</label>
                                    <select name="action_button_shape" id="action_button_shape" onchange="updateLiveButtonsPreview()" style="font-size: 0.85rem; padding: 7px 10px;">
                                        <?php $ab_shape = $edit_post['action_button_shape'] ?? 'rounded'; ?>
                                        <option value="rounded" <?php echo $ab_shape === 'rounded' ? 'selected' : ''; ?>>Rounded</option>
                                        <option value="pill" <?php echo $ab_shape === 'pill' ? 'selected' : ''; ?>>Pill</option>
                                        <option value="square" <?php echo $ab_shape === 'square' ? 'selected' : ''; ?>>Square</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label>Icon</label>
                                    <select name="action_button_icon" id="action_button_icon" onchange="updateLiveButtonsPreview()" style="font-size: 0.85rem; padding: 7px 10px;">
                                        <?php $ab_icon = $edit_post['action_button_icon'] ?? 'external-link'; ?>
                                        <option value="external-link" <?php echo $ab_icon === 'external-link' ? 'selected' : ''; ?>>External Link</option>
                                        <option value="arrow-right" <?php echo $ab_icon === 'arrow-right' ? 'selected' : ''; ?>>Arrow Right</option>
                                        <option value="globe" <?php echo $ab_icon === 'globe' ? 'selected' : ''; ?>>Globe</option>
                                        <option value="hand-pointer" <?php echo $ab_icon === 'hand-pointer' ? 'selected' : ''; ?>>Hand Pointer</option>
                                        <option value="none" <?php echo $ab_icon === 'none' ? 'selected' : ''; ?>>None</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ─────────────────────────────────────────────────────────────
                     FEATURE B: DOCUMENTS & DOWNLOAD ATTACHMENTS (OPTIONAL)
                     ───────────────────────────────────────────────────────────── -->
                <div class="panel">
                    <div class="panel-head" style="justify-content: space-between;">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <div class="head-icon"><i class="fas fa-file-arrow-down"></i></div>
                            <div>
                                <h2 style="margin: 0; font-size: 1.05rem;">Documents &amp; Downloads (Optional)</h2>
                                <div style="font-size: 0.78rem; color: var(--secondary); margin-top: 2px;">
                                    Attach supporting documents (Prospectus, Syllabus, Official Circulars, Application Forms) for visitors.
                                </div>
                            </div>
                        </div>
                        <span class="badge <?php echo !empty($edit_attachments) ? 'green' : 'gray'; ?>">
                            <?php echo count($edit_attachments); ?> Attached
                        </span>
                    </div>
                    <div class="panel-body">
                        <div class="help" style="margin-bottom: 16px; background: var(--surface); padding: 10px 14px; border-radius: 8px; border-left: 3px solid var(--accent); font-size: 0.82rem; line-height: 1.5;">
                            <i class="fas fa-shield-halved" style="color: var(--accent); margin-right: 4px;"></i>
                            <strong>Secure Document Handling:</strong> Allowed formats: <code>PDF, DOC, DOCX, XLS, XLSX, PPT, PPTX</code> (Max 10 MB per file). All files undergo server-side MIME type inspection, randomized storage keys, path traversal rejection, and streaming downloads with <code>nosniff</code> protection.
                        </div>

                        <!-- Existing Attachments List -->
                        <?php if (!empty($edit_attachments)): ?>
                            <div style="margin-bottom: 20px;">
                                <h3 style="font-size: 0.9rem; font-weight: 700; text-transform: uppercase; color: var(--secondary); margin-bottom: 12px; letter-spacing: 0.5px;">
                                    Existing Attached Documents (<?php echo count($edit_attachments); ?>)
                                </h3>
                                <div style="display: flex; flex-direction: column; gap: 16px;">
                                    <?php foreach ($edit_attachments as $att): ?>
                                        <div class="doc-attachment-card" style="border: 1px solid var(--border); border-radius: 10px; padding: 16px; background: var(--card);">
                                            <!-- Attachment Header -->
                                            <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 14px; border-bottom: 1px solid var(--border); padding-bottom: 10px;">
                                                <div style="display: flex; align-items: center; gap: 10px;">
                                                    <div style="width: 36px; height: 36px; border-radius: 8px; background: var(--surface); display: inline-flex; align-items: center; justify-content: center;">
                                                        <?php 
                                                        $ext = strtolower(pathinfo($att['original_filename'], PATHINFO_EXTENSION));
                                                        echo pepp_updates_get_file_icon_svg($ext); 
                                                        ?>
                                                    </div>
                                                    <div>
                                                        <div style="font-weight: 600; font-size: 0.92rem; color: var(--foreground);">
                                                            <?php echo htmlspecialchars($att['original_filename']); ?>
                                                        </div>
                                                        <div style="font-size: 0.75rem; color: var(--muted-foreground); display: flex; gap: 10px; align-items: center;">
                                                            <span>Size: <strong><?php echo pepp_updates_format_filesize((int)$att['file_size']); ?></strong></span>
                                                            <span>&bull;</span>
                                                            <span>Type: <strong><?php echo strtoupper($ext); ?></strong></span>
                                                            <span>&bull;</span>
                                                            <span>Uploaded: <?php echo date('M j, Y', strtotime($att['created_at'])); ?></span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div style="display: flex; align-items: center; gap: 8px;">
                                                    <a href="download-document.php?id=<?php echo (int)$att['id']; ?>" target="_blank" class="btn btn-xs btn-outline" style="display: inline-flex; align-items: center; gap: 5px;" title="Test secure streaming download">
                                                        <i class="fas fa-download"></i> Test Download
                                                    </a>
                                                    <button type="button" class="btn btn-xs btn-danger" 
                                                            onclick="confirmDeleteAttachment(<?php echo (int)$att['id']; ?>, <?php echo (int)($edit_post['id'] ?? 0); ?>, '<?php echo htmlspecialchars(addslashes($att['title']), ENT_QUOTES); ?>')" 
                                                            style="display: inline-flex; align-items: center; gap: 5px;">
                                                        <i class="fas fa-trash"></i> Remove
                                                    </button>
                                                </div>
                                            </div>

                                            <!-- Metadata Edit Grid -->
                                            <div class="form-grid" style="grid-template-columns: 1.5fr 2fr 1fr; gap: 12px; margin-bottom: 12px;">
                                                <div class="field">
                                                    <label>Document Title <span class="req">*</span></label>
                                                    <input type="text" name="attachments[<?php echo $att['id']; ?>][title]" 
                                                           value="<?php echo htmlspecialchars($att['title']); ?>" required 
                                                           placeholder="e.g. Download Prospectus">
                                                </div>
                                                <div class="field">
                                                    <label>Short Description (Optional)</label>
                                                    <input type="text" name="attachments[<?php echo $att['id']; ?>][description]" 
                                                           value="<?php echo htmlspecialchars($att['description'] ?? ''); ?>" 
                                                           placeholder="Brief context e.g. Official syllabus and eligibility rules">
                                                </div>
                                                <div class="field">
                                                    <label>Download Button Label</label>
                                                    <input type="text" name="attachments[<?php echo $att['id']; ?>][button_label]" 
                                                           value="<?php echo htmlspecialchars($att['button_label'] ?? $att['download_label'] ?? 'Download'); ?>" 
                                                           placeholder="Download">
                                                </div>
                                            </div>

                                            <div class="form-grid" style="grid-template-columns: 1fr 1fr 1fr 1fr 1fr 0.8fr 0.8fr; gap: 10px; margin-bottom: 12px;">
                                                <div class="field">
                                                    <label>Button BG</label>
                                                    <div style="display: flex; align-items: center; gap: 4px;">
                                                        <input type="color" value="<?php echo htmlspecialchars($att['button_bg_color'] ?? '#4338CA'); ?>" 
                                                               onchange="syncColorInput(this, 'att_bg_<?php echo $att['id']; ?>')" 
                                                               style="width: 32px; height: 32px; padding: 2px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; background: transparent;">
                                                        <input type="text" id="att_bg_<?php echo $att['id']; ?>" name="attachments[<?php echo $att['id']; ?>][button_bg_color]" 
                                                               value="<?php echo htmlspecialchars($att['button_bg_color'] ?? '#4338CA'); ?>" 
                                                               maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" 
                                                               oninput="syncColorPicker(this)" 
                                                               style="font-family: monospace; font-size: 0.78rem; padding: 5px 6px;">
                                                    </div>
                                                </div>
                                                <div class="field">
                                                    <label>Button Text</label>
                                                    <div style="display: flex; align-items: center; gap: 4px;">
                                                        <input type="color" value="<?php echo htmlspecialchars($att['button_text_color'] ?? '#FFFFFF'); ?>" 
                                                               onchange="syncColorInput(this, 'att_txt_<?php echo $att['id']; ?>')" 
                                                               style="width: 32px; height: 32px; padding: 2px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; background: transparent;">
                                                        <input type="text" id="att_txt_<?php echo $att['id']; ?>" name="attachments[<?php echo $att['id']; ?>][button_text_color]" 
                                                               value="<?php echo htmlspecialchars($att['button_text_color'] ?? '#FFFFFF'); ?>" 
                                                               maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" 
                                                               oninput="syncColorPicker(this)" 
                                                               style="font-family: monospace; font-size: 0.78rem; padding: 5px 6px;">
                                                    </div>
                                                </div>
                                                <div class="field">
                                                    <label>Style</label>
                                                    <select name="attachments[<?php echo $att['id']; ?>][button_style]" style="font-size: 0.82rem; padding: 6px 8px;">
                                                        <?php $as = $att['button_style'] ?? 'solid'; ?>
                                                        <option value="solid" <?php echo $as === 'solid' ? 'selected' : ''; ?>>Solid</option>
                                                        <option value="outline" <?php echo $as === 'outline' ? 'selected' : ''; ?>>Outline</option>
                                                        <option value="soft" <?php echo $as === 'soft' ? 'selected' : ''; ?>>Soft</option>
                                                        <option value="glass" <?php echo $as === 'glass' ? 'selected' : ''; ?>>Glass</option>
                                                    </select>
                                                </div>
                                                <div class="field">
                                                    <label>Shape</label>
                                                    <select name="attachments[<?php echo $att['id']; ?>][button_shape]" style="font-size: 0.82rem; padding: 6px 8px;">
                                                        <?php $ash = $att['button_shape'] ?? 'rounded'; ?>
                                                        <option value="rounded" <?php echo $ash === 'rounded' ? 'selected' : ''; ?>>Rounded</option>
                                                        <option value="pill" <?php echo $ash === 'pill' ? 'selected' : ''; ?>>Pill</option>
                                                        <option value="square" <?php echo $ash === 'square' ? 'selected' : ''; ?>>Square</option>
                                                    </select>
                                                </div>
                                                <div class="field">
                                                    <label>Icon</label>
                                                    <select name="attachments[<?php echo $att['id']; ?>][button_icon]" style="font-size: 0.82rem; padding: 6px 8px;">
                                                        <?php $ai = $att['button_icon'] ?? $att['icon'] ?? 'download'; ?>
                                                        <option value="download" <?php echo $ai === 'download' ? 'selected' : ''; ?>>Download</option>
                                                        <option value="file-pdf" <?php echo $ai === 'file-pdf' ? 'selected' : ''; ?>>PDF</option>
                                                        <option value="file-alt" <?php echo $ai === 'file-alt' ? 'selected' : ''; ?>>Document</option>
                                                        <option value="cloud-arrow-down" <?php echo $ai === 'cloud-arrow-down' ? 'selected' : ''; ?>>Cloud</option>
                                                        <option value="none" <?php echo $ai === 'none' ? 'selected' : ''; ?>>None</option>
                                                    </select>
                                                </div>
                                                <div class="field">
                                                    <label>Order</label>
                                                    <input type="number" name="attachments[<?php echo $att['id']; ?>][display_order]" 
                                                           value="<?php echo (int)($att['display_order'] ?? 0); ?>" 
                                                           style="font-size: 0.82rem; padding: 6px 8px;">
                                                </div>
                                                <div class="field">
                                                    <label>Active</label>
                                                    <div style="padding-top: 6px;">
                                                        <label style="display: inline-flex; align-items: center; gap: 5px; cursor: pointer; font-size: 0.8rem;">
                                                            <input type="checkbox" name="attachments[<?php echo $att['id']; ?>][is_active]" value="1" 
                                                                   <?php echo !empty($att['is_active']) ? 'checked' : ''; ?>>
                                                            <span>Active</span>
                                                        </label>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Replace File Option -->
                                            <div style="background: var(--surface); padding: 8px 12px; border-radius: 6px; display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: 0.82rem;">
                                                <div style="color: var(--secondary);">
                                                    <i class="fas fa-rotate" style="margin-right: 4px;"></i>
                                                    Replace file: <input type="file" name="attachment_replace[<?php echo $att['id']; ?>]" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx" style="font-size: 0.8rem; margin-left: 6px;">
                                                </div>
                                                <div style="font-size: 0.74rem; color: var(--muted-foreground);">
                                                    Leave empty to keep current file
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- New Attachments Upload Section -->
                        <div>
                            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px;">
                                <h3 style="font-size: 0.9rem; font-weight: 700; text-transform: uppercase; color: var(--secondary); margin: 0; letter-spacing: 0.5px;">
                                    Add New Supporting Documents
                                </h3>
                                <button type="button" class="btn btn-sm btn-outline" onclick="addNewAttachmentCard()" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600;">
                                    <i class="fas fa-plus"></i> Add Another Document
                                </button>
                            </div>

                            <div id="newAttachmentsContainer" style="display: flex; flex-direction: column; gap: 14px;">
                                <!-- Dynamically added attachment cards via addNewAttachmentCard() -->
                            </div>

                            <div id="noNewAttachmentsPrompt" style="border: 1.5px dashed var(--border); border-radius: 10px; padding: 22px; text-align: center; color: var(--secondary); background: var(--surface);">
                                <i class="fas fa-cloud-arrow-up" style="font-size: 1.6rem; color: var(--accent); margin-bottom: 8px; display: block;"></i>
                                <div style="font-weight: 600; font-size: 0.92rem; margin-bottom: 4px;">Need to attach brochures, circulars, or forms?</div>
                                <div style="font-size: 0.8rem; color: var(--muted-foreground); margin-bottom: 12px;">You can upload one or multiple PDF, Word, Excel, or PowerPoint documents.</div>
                                <button type="button" class="btn btn-sm btn-primary" onclick="addNewAttachmentCard()" style="display: inline-flex; align-items: center; gap: 6px;">
                                    <i class="fas fa-plus"></i> Add Document Attachment
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

            </div>

            <!-- Right Column: Meta, Categories, Keywords, Banner, Lifecycle -->
            <div style="display: flex; flex-direction: column; gap: 18px;">

                <!-- Publishing Actions Box -->
                <div class="panel" style="border: 1.5px solid var(--accent-soft);">
                    <div class="panel-head" style="background: var(--card);">
                        <div class="head-icon" style="background: var(--surface);"><i class="fas fa-flag"></i></div>
                        <h2>Publishing Status</h2>
                    </div>
                    <div class="panel-body">
                        <div style="font-size: 0.85rem; margin-bottom: 14px;">
                            Current Status: 
                            <span class="badge <?php echo ($edit_post['status'] ?? 'draft') === 'published' ? 'green' : 'amber'; ?>">
                                <?php echo strtoupper($edit_post['status'] ?? 'draft'); ?>
                            </span>
                        </div>

                        <div class="field" style="margin-bottom: 14px;">
                            <label>Publish Date / Time</label>
                            <input type="datetime-local" name="publish_at" 
                                   value="<?php echo !empty($edit_post['publish_at']) ? date('Y-m-d\TH:i', strtotime($edit_post['publish_at'])) : ''; ?>">
                            <div class="help">Leave empty to use current time on publish. Set future date to schedule.</div>
                        </div>

                        <div class="field" style="margin-bottom: 18px;">
                            <label>Expiry Date / Time</label>
                            <input type="datetime-local" name="expires_at" 
                                   value="<?php echo !empty($edit_post['expires_at']) ? date('Y-m-d\TH:i', strtotime($edit_post['expires_at'])) : ''; ?>">
                            <div class="help">Optional. After this timestamp, update automatically enters EXPIRED state.</div>
                        </div>

                        <div style="display: flex; flex-direction: column; gap: 8px;">
                            <button type="button" class="btn btn-primary btn-block" onclick="submitFormWithAction('publish')">
                                <i class="fas fa-paper-plane"></i> <?php echo ($edit_post && $edit_post['status'] === 'published') ? 'Update &amp; Keep Published' : 'Publish Update'; ?>
                            </button>
                            <button type="button" class="btn btn-outline btn-block" onclick="submitFormWithAction('draft')">
                                <i class="fas fa-floppy-disk"></i> Save as Draft
                            </button>
                            <button type="button" class="btn btn-secondary btn-block" onclick="previewCurrentForm()" style="background: rgba(124, 58, 237, 0.1); color: #6d28d9; border: 1px solid rgba(124, 58, 237, 0.25);">
                                <i class="fas fa-eye"></i> Preview Draft
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Banner Image Upload -->
                <div class="panel">
                    <div class="panel-head">
                        <div class="head-icon"><i class="fas fa-image"></i></div>
                        <h2>Banner Image</h2>
                    </div>
                    <div class="panel-body">
                        <?php if (!empty($edit_post['banner_image'])): ?>
                            <div style="margin-bottom: 12px; text-align: center;">
                                <img src="<?php echo htmlspecialchars($edit_post['banner_image']); ?>" alt="Current Banner" 
                                     style="max-width: 100%; max-height: 160px; border-radius: 8px; border: 1px solid var(--border); object-fit: cover;">
                                <div style="font-size: 0.72rem; color: var(--muted-foreground); margin-top: 4px;">Current Banner Image</div>
                            </div>
                        <?php endif; ?>

                        <div class="field">
                            <label><?php echo !empty($edit_post['banner_image']) ? 'Replace Banner Image' : 'Upload Banner Image'; ?></label>
                            <input type="file" name="banner" id="bannerFileInput" accept="image/jpeg,image/png,image/webp">
                            <div class="help">JPG, PNG, or WebP. Maximum size: 5 MB. Stored in <code>/uploads/updates/banners/</code>.</div>
                        </div>
                    </div>
                </div>

                <!-- Categories Junction Selection -->
                <div class="panel">
                    <div class="panel-head">
                        <div class="head-icon"><i class="fas fa-folder-tree"></i></div>
                        <h2>Categories</h2>
                    </div>
                    <div class="panel-body">
                        <?php if (empty($all_categories)): ?>
                            <div style="color: var(--muted-foreground); font-size: 0.85rem;">
                                No active categories found. <a href="pepp-updates-categories.php">Create a category first &rarr;</a>
                            </div>
                        <?php else: ?>
                            <div style="display: flex; flex-direction: column; gap: 8px;">
                                <?php foreach ($all_categories as $cat): ?>
                                    <?php $checked = in_array((int)$cat['id'], $edit_category_ids, true); ?>
                                    <label class="category-chip-label">
                                        <input type="checkbox" name="categories[]" value="<?php echo (int)$cat['id']; ?>" <?php echo $checked ? 'checked' : ''; ?> onchange="filterKeywordsByCategory()">
                                        <span><?php echo htmlspecialchars($cat['name']); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Category-Aware Keywords Selection -->
                <div class="panel">
                    <div class="panel-head">
                        <div class="head-icon"><i class="fas fa-tags"></i></div>
                        <h2>Keywords</h2>
                    </div>
                    <div class="panel-body">
                        <?php if (empty($all_keywords)): ?>
                            <div style="color: var(--muted-foreground); font-size: 0.85rem;">
                                No keywords found. <a href="pepp-updates-keywords.php">Manage keywords &rarr;</a>
                            </div>
                        <?php else: ?>
                            <div style="font-size: 0.76rem; color: var(--muted-foreground); margin-bottom: 8px;">
                                Keywords belong to categories. Selecting categories above highlights matching keywords:
                            </div>
                            <div id="keywordsContainer" style="display: flex; flex-wrap: wrap; gap: 6px;">
                                <?php foreach ($all_keywords as $kw): ?>
                                    <?php 
                                    $kw_checked = in_array((int)$kw['id'], $edit_keyword_ids, true); 
                                    ?>
                                    <label class="keyword-tag-label" data-category-id="<?php echo (int)$kw['category_id']; ?>">
                                        <input type="checkbox" name="keywords[]" value="<?php echo (int)$kw['id']; ?>" <?php echo $kw_checked ? 'checked' : ''; ?>>
                                        <span><?php echo htmlspecialchars($kw['keyword']); ?></span>
                                        <small style="opacity: 0.6; font-size: 0.68rem;">(<?php echo htmlspecialchars($kw['category_name']); ?>)</small>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </div>
    </form>

    <script>
    var quill = new Quill('#quillEditor', {
        theme: 'snow',
        placeholder: 'Write the complete career / admission / exam update content...',
        modules: {
            toolbar: [
                [{ 'font': [] }],
                [{ 'size': ['small', false, 'large', 'huge'] }],
                [{ 'header': [1, 2, 3, false] }],
                ['bold', 'italic', 'underline', 'strike'],
                [{ 'color': [
                    '#000000', '#1e293b', '#475569', '#64748b',
                    '#2563eb', '#0284c7', '#0d9488', '#059669',
                    '#16a34a', '#ca8a04', '#d97706', '#ea580c',
                    '#dc2626', '#e11d48', '#7c3aed', '#9333ea',
                    '#ffffff'
                ] }, { 'background': [
                    '#000000', '#1e293b', '#475569', '#64748b',
                    '#2563eb', '#0284c7', '#0d9488', '#059669',
                    '#16a34a', '#ca8a04', '#d97706', '#ea580c',
                    '#dc2626', '#e11d48', '#7c3aed', '#9333ea',
                    '#ffffff'
                ] }],
                [{ 'align': [] }],
                [{ 'list': 'ordered'}, { 'list': 'bullet' }],
                ['blockquote', 'link'],
                ['clean']
            ]
        }
    });

    // Explicitly populate data-label attributes on items for native CSS attr(data-label) and ARIA accessibility
    document.querySelectorAll('.ql-picker.ql-header .ql-picker-item').forEach(function(el) {
        var v = el.getAttribute('data-value');
        if (v === '1') el.setAttribute('data-label', 'Heading 1');
        else if (v === '2') el.setAttribute('data-label', 'Heading 2');
        else if (v === '3') el.setAttribute('data-label', 'Heading 3');
        else el.setAttribute('data-label', 'Normal Text');
    });
    document.querySelectorAll('.ql-picker.ql-size .ql-picker-item').forEach(function(el) {
        var v = el.getAttribute('data-value');
        if (v === 'small') el.setAttribute('data-label', 'Small');
        else if (v === 'large') el.setAttribute('data-label', 'Large');
        else if (v === 'huge') el.setAttribute('data-label', 'Huge');
        else el.setAttribute('data-label', 'Normal Size');
    });
    document.querySelectorAll('.ql-picker.ql-font .ql-picker-item').forEach(function(el) {
        var v = el.getAttribute('data-value');
        if (v === 'serif') el.setAttribute('data-label', 'Serif');
        else if (v === 'monospace') el.setAttribute('data-label', 'Monospace');
        else el.setAttribute('data-label', 'Sans Serif');
    });

    // Populate fallback labels on underlying toolbar selects
    document.querySelectorAll('.ql-toolbar select.ql-font option').forEach(function(opt) {
        var v = opt.value;
        if (v === 'serif') opt.textContent = 'Serif';
        else if (v === 'monospace') opt.textContent = 'Monospace';
        else opt.textContent = 'Sans Serif';
    });
    document.querySelectorAll('.ql-toolbar select.ql-size option').forEach(function(opt) {
        var v = opt.value;
        if (v === 'small') opt.textContent = 'Small';
        else if (v === 'large') opt.textContent = 'Large';
        else if (v === 'huge') opt.textContent = 'Huge';
        else opt.textContent = 'Normal Size';
    });
    document.querySelectorAll('.ql-toolbar select.ql-header option').forEach(function(opt) {
        var v = opt.value;
        if (v === '1') opt.textContent = 'Heading 1';
        else if (v === '2') opt.textContent = 'Heading 2';
        else if (v === '3') opt.textContent = 'Heading 3';
        else opt.textContent = 'Normal Text';
    });

    // Dynamic Enabling for 'Generate with AI' Button
    function updateAiButtonState() {
        var btn = document.getElementById('btnAiGenerate');
        if (!btn) return;

        var titleVal = (document.getElementById('postTitle') ? document.getElementById('postTitle').value : '').trim();
        var shortDescVal = (document.getElementById('postShortDesc') ? document.getElementById('postShortDesc').value : '').trim();

        var bannerInput = document.getElementById('bannerFileInput');
        var hasUploadedFile = bannerInput && bannerInput.files && bannerInput.files.length > 0;

        var existingBannerInput = document.getElementById('existingBannerInput');
        var hasExistingBanner = existingBannerInput && existingBannerInput.value.trim().length > 0;

        var isReady = (titleVal.length > 0) && (shortDescVal.length > 0) && (hasUploadedFile || hasExistingBanner);

        btn.disabled = !isReady;
        if (isReady) {
            btn.title = "Generate full description using AI analysis of title, short description, and banner image";
            btn.style.opacity = '1';
            btn.style.cursor = 'pointer';
        } else {
            var missing = [];
            if (!titleVal.length) missing.push("Title");
            if (!shortDescVal.length) missing.push("Short Description");
            if (!hasUploadedFile && !hasExistingBanner) missing.push("Banner Image");
            btn.title = "To enable AI generation, please provide: " + missing.join(", ");
            btn.style.opacity = '0.55';
            btn.style.cursor = 'not-allowed';
        }
    }

    // Attach listeners for dynamic enabling
    var postTitleEl = document.getElementById('postTitle');
    if (postTitleEl) postTitleEl.addEventListener('input', updateAiButtonState);

    var postShortDescEl = document.getElementById('postShortDesc');
    if (postShortDescEl) postShortDescEl.addEventListener('input', updateAiButtonState);

    var bannerFileEl = document.getElementById('bannerFileInput');
    if (bannerFileEl) bannerFileEl.addEventListener('change', updateAiButtonState);

    // Initial check on page load
    updateAiButtonState();

    // AI Generation Execution Handler
    function generateAiDescription() {
        var btn = document.getElementById('btnAiGenerate');
        if (!btn || btn.disabled) return;

        var title = (document.getElementById('postTitle') ? document.getElementById('postTitle').value : '').trim();
        var shortDesc = (document.getElementById('postShortDesc') ? document.getElementById('postShortDesc').value : '').trim();
        var bannerInput = document.getElementById('bannerFileInput');
        var existingBanner = (document.getElementById('existingBannerInput') ? document.getElementById('existingBannerInput').value : '').trim();

        if (!title || !shortDesc || (!existingBanner && (!bannerInput || !bannerInput.files.length))) {
            alert('Please provide Title, Short Description, and upload or attach a Banner Image first.');
            updateAiButtonState();
            return;
        }

        // Check if editor already has existing content
        var existingText = quill.getText().trim();
        var insertMode = 'replace';
        if (existingText.length > 0) {
            var choice = confirm(
                "The Full Details editor already has content.\n\n" +
                "Click OK to REPLACE the existing content with the AI-generated description.\n" +
                "Click CANCEL to APPEND the AI-generated description to your existing content."
            );
            insertMode = choice ? 'replace' : 'append';
        }

        // Set loading state
        btn.disabled = true;
        var originalBtnHtml = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Analyzing &amp; Generating...</span>';

        var formData = new FormData();
        formData.append('title', title);
        formData.append('short_description', shortDesc);
        formData.append('csrf_token', document.querySelector('input[name="csrf_token"]').value);
        if (existingBanner) {
            formData.append('existing_banner', existingBanner);
        }
        if (bannerInput && bannerInput.files && bannerInput.files.length > 0) {
            formData.append('banner', bannerInput.files[0]);
        }

        var controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        var fetchTimeout = controller ? setTimeout(function() { controller.abort(); }, 65000) : null;

        fetch('pepp-updates-posts.php?action=ai_generate_description', {
            method: 'POST',
            body: formData,
            signal: controller ? controller.signal : undefined
        })
        .then(function(res) {
            if (fetchTimeout) clearTimeout(fetchTimeout);
            if (!res.ok) {
                return res.text().then(function(text) {
                    var safeMsg = 'Server responded with HTTP ' + res.status;
                    try {
                        var parsed = JSON.parse(text);
                        if (parsed && parsed.error) safeMsg = parsed.error;
                    } catch (e) {
                        if (res.status === 504) safeMsg = 'Gateway Timeout: The AI generation request took too long. Please try with a smaller banner image or retry shortly.';
                    }
                    throw new Error(safeMsg);
                });
            }
            return res.json();
        })
        .then(function(data) {
            btn.innerHTML = originalBtnHtml;
            updateAiButtonState();

            if (data.ok && data.full_description) {
                if (insertMode === 'replace') {
                    quill.clipboard.dangerouslyPasteHTML(0, data.full_description);
                } else {
                    var length = quill.getLength();
                    quill.clipboard.dangerouslyPasteHTML(length, '<br>' + data.full_description);
                }

                // Scroll editor into view
                var editorEl = document.getElementById('quillEditor');
                if (editorEl) {
                    editorEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }

                setTimeout(function() {
                    alert('AI Full Description generated successfully!\n\nPlease review and verify all details before saving or publishing.');
                }, 50);
            } else {
                setTimeout(function() {
                    alert('AI Generation Error: ' + (data.error || 'Failed to generate description.'));
                }, 50);
            }
        })
        .catch(function(err) {
            if (fetchTimeout) clearTimeout(fetchTimeout);
            btn.innerHTML = originalBtnHtml;
            updateAiButtonState();
            var errMsg = (err.name === 'AbortError')
                ? 'AI request timed out after 65 seconds without a response. Please check your connection or try again.'
                : (err.message || 'Unable to reach the server.');
            setTimeout(function() {
                alert('AI Generation Error: ' + errMsg);
            }, 50);
        });
    }

    function submitFormWithAction(type) {
        document.getElementById('submit_type_input').value = type;
        document.getElementById('full_description_input').value = quill.root.innerHTML;
        document.getElementById('postForm').submit();
    }

    function prepareQuillSubmit() {
        document.getElementById('full_description_input').value = quill.root.innerHTML;
    }

    function filterKeywordsByCategory() {
        var selectedCats = [];
        document.querySelectorAll('input[name="categories[]"]:checked').forEach(function(cb) {
            selectedCats.push(parseInt(cb.value));
        });

        document.querySelectorAll('#keywordsContainer .keyword-tag-label').forEach(function(tag) {
            var catId = parseInt(tag.getAttribute('data-category-id'));
            if (selectedCats.length === 0 || selectedCats.includes(catId)) {
                tag.style.display = 'inline-flex';
            } else {
                tag.style.display = 'none';
                tag.querySelector('input').checked = false;
            }
        });
    }

    // ── Action Buttons Color Sync & Preview ──
    function syncColorInput(colorPicker, textInputId) {
        var txt = document.getElementById(textInputId);
        if (txt) {
            txt.value = colorPicker.value.toUpperCase();
        }
        updateLiveButtonsPreview();
    }

    function syncColorPicker(textInput) {
        var val = textInput.value.trim();
        if (/^#[0-9A-Fa-f]{6}$/.test(val)) {
            var picker = textInput.previousElementSibling;
            if (picker && picker.type === 'color') {
                picker.value = val;
            }
        }
        updateLiveButtonsPreview();
    }

    function getSvgIconJs(iconName) {
        switch (iconName) {
            case 'phone':
                return '<svg style="width:16px;height:16px;flex-shrink:0;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>';
            case 'phone-call':
                return '<svg style="width:16px;height:16px;flex-shrink:0;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 7a4 4 0 014 4m-4-8a8 8 0 018 8"/></svg>';
            case 'headset':
                return '<svg style="width:16px;height:16px;flex-shrink:0;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 18v-6a9 9 0 0118 0v6"/><path stroke-linecap="round" stroke-linejoin="round" d="M21 19a2 2 0 01-2 2h-1a2 2 0 01-2-2v-3a2 2 0 012-2h3v5zM3 19a2 2 0 002 2h1a2 2 0 002-2v-3a2 2 0 00-2-2H3v5z"/></svg>';
            case 'envelope':
                return '<svg style="width:16px;height:16px;flex-shrink:0;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>';
            case 'paper-plane':
                return '<svg style="width:16px;height:16px;flex-shrink:0;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/></svg>';
            case 'external-link':
                return '<svg style="width:16px;height:16px;flex-shrink:0;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>';
            case 'arrow-right':
                return '<svg style="width:16px;height:16px;flex-shrink:0;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>';
            case 'globe':
                return '<svg style="width:16px;height:16px;flex-shrink:0;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10 15.3 15.3 0 014-10z"/></svg>';
            case 'hand-pointer':
                return '<svg style="width:16px;height:16px;flex-shrink:0;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 15l-2 5L9 9l11 4-5 2zm0 0l5 5M7.188 2.239l.777 2.897M5.136 7.965l-2.898-.777M13.95 4.05l-2.122 2.122m-5.657 5.656l-2.12 2.122"/></svg>';
            case 'download':
                return '<svg style="width:16px;height:16px;flex-shrink:0;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>';
            default:
                return '';
        }
    }

    function buildButtonCssJs(bgColor, textColor, style, shape) {
        var css = 'font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:8px; padding:10px 20px; font-size:0.92rem; transition:all 0.15s ease; cursor:pointer;';
        
        if (shape === 'pill') {
            css += ' border-radius:9999px;';
        } else if (shape === 'square') {
            css += ' border-radius:2px;';
        } else {
            css += ' border-radius:8px;';
        }

        if (style === 'outline') {
            css += ' background:transparent; color:' + bgColor + '; border:2px solid ' + bgColor + ';';
        } else if (style === 'soft') {
            css += ' background:' + bgColor + '22; color:' + bgColor + '; border:1.5px solid ' + bgColor + '44;';
        } else if (style === 'glass') {
            css += ' background:' + bgColor + 'cc; color:' + textColor + '; backdrop-filter:blur(8px); -webkit-backdrop-filter:blur(8px); border:1px solid rgba(255,255,255,0.25); box-shadow:0 4px 12px ' + bgColor + '33;';
        } else {
            // solid
            css += ' background:' + bgColor + '; color:' + textColor + '; border:1.5px solid ' + bgColor + '; box-shadow:0 2px 8px ' + bgColor + '44;';
        }
        return css;
    }

    function updateLiveButtonsPreview() {
        var bar = document.getElementById('liveButtonsPreviewBar');
        if (!bar) return;

        bar.innerHTML = '';
        var buttonsCount = 0;

        // 1. Call Button
        var callCb = document.getElementById('call_button_enabled');
        var callPhone = document.getElementById('call_button_phone') ? document.getElementById('call_button_phone').value.trim() : '';
        var callLabel = document.getElementById('call_button_label') ? document.getElementById('call_button_label').value.trim() : 'Call Now';
        var callBg = document.getElementById('call_btn_bg_input') ? document.getElementById('call_btn_bg_input').value.trim() : '#10B981';
        var callTxt = document.getElementById('call_btn_text_input') ? document.getElementById('call_btn_text_input').value.trim() : '#FFFFFF';
        var callStyle = document.getElementById('call_button_style') ? document.getElementById('call_button_style').value : 'solid';
        var callShape = document.getElementById('call_button_shape') ? document.getElementById('call_button_shape').value : 'rounded';
        var callIcon = document.getElementById('call_button_icon') ? document.getElementById('call_button_icon').value : 'phone';

        if (callCb && callCb.checked && callPhone && callLabel) {
            buttonsCount++;
            var a = document.createElement('a');
            a.href = 'javascript:void(0);';
            a.style.cssText = buildButtonCssJs(callBg, callTxt, callStyle, callShape);
            a.innerHTML = getSvgIconJs(callIcon) + '<span>' + callLabel + '</span>';
            a.title = 'Call: ' + callPhone;
            bar.appendChild(a);
        }

        // 2. Email Button
        var emailCb = document.getElementById('email_button_enabled');
        var emailAddr = document.getElementById('email_button_address') ? document.getElementById('email_button_address').value.trim() : '';
        var emailLabel = document.getElementById('email_button_label') ? document.getElementById('email_button_label').value.trim() : 'Email Us';
        var emailBg = document.getElementById('email_btn_bg_input') ? document.getElementById('email_btn_bg_input').value.trim() : '#3B82F6';
        var emailTxt = document.getElementById('email_btn_text_input') ? document.getElementById('email_btn_text_input').value.trim() : '#FFFFFF';
        var emailStyle = document.getElementById('email_button_style') ? document.getElementById('email_button_style').value : 'solid';
        var emailShape = document.getElementById('email_button_shape') ? document.getElementById('email_button_shape').value : 'rounded';
        var emailIcon = document.getElementById('email_button_icon') ? document.getElementById('email_button_icon').value : 'envelope';

        if (emailCb && emailCb.checked && emailAddr && emailLabel) {
            buttonsCount++;
            var a = document.createElement('a');
            a.href = 'javascript:void(0);';
            a.style.cssText = buildButtonCssJs(emailBg, emailTxt, emailStyle, emailShape);
            a.innerHTML = getSvgIconJs(emailIcon) + '<span>' + emailLabel + '</span>';
            a.title = 'Email: ' + emailAddr;
            bar.appendChild(a);
        }

        // 3. Custom Call To Action Button
        var ctaText = document.getElementById('action_button_text') ? document.getElementById('action_button_text').value.trim() : '';
        var ctaUrl = document.getElementById('action_button_url') ? document.getElementById('action_button_url').value.trim() : '';
        var ctaBg = document.getElementById('action_btn_bg_input') ? document.getElementById('action_btn_bg_input').value.trim() : '#6D28D9';
        var ctaTxt = document.getElementById('action_btn_text_input') ? document.getElementById('action_btn_text_input').value.trim() : '#FFFFFF';
        var ctaStyle = document.getElementById('action_button_style') ? document.getElementById('action_button_style').value : 'solid';
        var ctaShape = document.getElementById('action_button_shape') ? document.getElementById('action_button_shape').value : 'rounded';
        var ctaIcon = document.getElementById('action_button_icon') ? document.getElementById('action_button_icon').value : 'external-link';

        if (ctaText && ctaUrl) {
            buttonsCount++;
            var a = document.createElement('a');
            a.href = 'javascript:void(0);';
            a.style.cssText = buildButtonCssJs(ctaBg, ctaTxt, ctaStyle, ctaShape);
            a.innerHTML = getSvgIconJs(ctaIcon) + '<span>' + ctaText + '</span>';
            a.title = 'CTA: ' + ctaUrl;
            bar.appendChild(a);
        }

        if (buttonsCount === 0) {
            bar.innerHTML = '<span style="font-size: 0.82rem; color: var(--muted-foreground); font-style: italic;"><i class="fas fa-info-circle"></i> No action buttons active currently. Complete phone, email, or CTA fields to display buttons.</span>';
        }
    }

    // ── Dynamic New Attachment Cards ──
    var newAttachmentIdx = 0;
    function addNewAttachmentCard() {
        var container = document.getElementById('newAttachmentsContainer');
        var prompt = document.getElementById('noNewAttachmentsPrompt');
        if (!container) return;

        if (prompt) prompt.style.display = 'none';

        var idx = newAttachmentIdx++;
        var card = document.createElement('div');
        card.className = 'new-attachment-card';
        card.id = 'newAttCard_' + idx;
        card.style.cssText = 'border: 1.5px dashed var(--accent, #7c3aed); border-radius: 10px; padding: 16px; background: var(--card); position: relative;';

        card.innerHTML = `
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; border-bottom: 1px solid var(--border); padding-bottom: 10px;">
                <div style="display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: 0.92rem; color: var(--foreground);">
                    <i class="fas fa-paperclip" style="color: var(--accent);"></i>
                    <span>New Document #` + (idx + 1) + `</span>
                    <span class="badge blue" style="font-size: 0.7rem;">Pending Upload</span>
                </div>
                <button type="button" class="btn btn-xs btn-outline" onclick="removeNewAttachmentCard(` + idx + `)" style="color: var(--red); border-color: var(--red);">
                    <i class="fas fa-times"></i> Cancel
                </button>
            </div>

            <div class="field" style="margin-bottom: 12px;">
                <label style="font-size: 0.82rem; font-weight: 700;">Select Document File <span class="req">*</span></label>
                <input type="file" name="new_attachments[` + idx + `]" required 
                       accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx" 
                       onchange="autoFillAttachmentTitle(this, ` + idx + `)"
                       style="font-size: 0.84rem; padding: 6px;">
                <div class="help">Allowed: PDF, DOC, DOCX, XLS, XLSX, PPT, PPTX (Max 10 MB).</div>
            </div>

            <div class="form-grid" style="grid-template-columns: 1.5fr 2fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div class="field">
                    <label style="font-size: 0.82rem; font-weight: 700;">Document Title <span class="req">*</span></label>
                    <input type="text" id="new_att_title_` + idx + `" name="new_attachment_meta[` + idx + `][title]" required 
                           placeholder="e.g. Download Prospectus">
                </div>
                <div class="field">
                    <label style="font-size: 0.82rem; font-weight: 700;">Short Description (Optional)</label>
                    <input type="text" name="new_attachment_meta[` + idx + `][description]" 
                           placeholder="Brief context e.g. Official syllabus and eligibility rules">
                </div>
                <div class="field">
                    <label style="font-size: 0.82rem; font-weight: 700;">Download Button Label</label>
                    <input type="text" name="new_attachment_meta[` + idx + `][button_label]" value="Download" placeholder="Download">
                </div>
            </div>

            <div class="form-grid" style="grid-template-columns: 1fr 1fr 1fr 1fr 1fr 0.8fr 0.8fr; gap: 10px;">
                <div class="field">
                    <label style="font-size: 0.78rem;">Button BG</label>
                    <div style="display: flex; align-items: center; gap: 4px;">
                        <input type="color" value="#4338CA" onchange="syncColorInput(this, 'new_att_bg_` + idx + `')" style="width: 32px; height: 32px; padding: 2px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; background: transparent;">
                        <input type="text" id="new_att_bg_` + idx + `" name="new_attachment_meta[` + idx + `][button_bg_color]" value="#4338CA" maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" oninput="syncColorPicker(this)" style="font-family: monospace; font-size: 0.78rem; padding: 5px 6px;">
                    </div>
                </div>
                <div class="field">
                    <label style="font-size: 0.78rem;">Button Text</label>
                    <div style="display: flex; align-items: center; gap: 4px;">
                        <input type="color" value="#FFFFFF" onchange="syncColorInput(this, 'new_att_txt_` + idx + `')" style="width: 32px; height: 32px; padding: 2px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; background: transparent;">
                        <input type="text" id="new_att_txt_` + idx + `" name="new_attachment_meta[` + idx + `][button_text_color]" value="#FFFFFF" maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" oninput="syncColorPicker(this)" style="font-family: monospace; font-size: 0.78rem; padding: 5px 6px;">
                    </div>
                </div>
                <div class="field">
                    <label style="font-size: 0.78rem;">Style</label>
                    <select name="new_attachment_meta[` + idx + `][button_style]" style="font-size: 0.82rem; padding: 6px 8px;">
                        <option value="solid" selected>Solid</option>
                        <option value="outline">Outline</option>
                        <option value="soft">Soft</option>
                        <option value="glass">Glass</option>
                    </select>
                </div>
                <div class="field">
                    <label style="font-size: 0.78rem;">Shape</label>
                    <select name="new_attachment_meta[` + idx + `][button_shape]" style="font-size: 0.82rem; padding: 6px 8px;">
                        <option value="rounded" selected>Rounded</option>
                        <option value="pill">Pill</option>
                        <option value="square">Square</option>
                    </select>
                </div>
                <div class="field">
                    <label style="font-size: 0.78rem;">Icon</label>
                    <select name="new_attachment_meta[` + idx + `][button_icon]" style="font-size: 0.82rem; padding: 6px 8px;">
                        <option value="download" selected>Download</option>
                        <option value="file-pdf">PDF</option>
                        <option value="file-alt">Document</option>
                        <option value="cloud-arrow-down">Cloud</option>
                        <option value="none">None</option>
                    </select>
                </div>
                <div class="field">
                    <label style="font-size: 0.78rem;">Order</label>
                    <input type="number" name="new_attachment_meta[` + idx + `][display_order]" value="` + idx + `" style="font-size: 0.82rem; padding: 6px 8px;">
                </div>
                <div class="field">
                    <label style="font-size: 0.78rem;">Active</label>
                    <div style="padding-top: 6px;">
                        <label style="display: inline-flex; align-items: center; gap: 5px; cursor: pointer; font-size: 0.8rem;">
                            <input type="checkbox" name="new_attachment_meta[` + idx + `][is_active]" value="1" checked>
                            <span>Active</span>
                        </label>
                    </div>
                </div>
            </div>
        `;

        container.appendChild(card);
    }

    function removeNewAttachmentCard(idx) {
        var card = document.getElementById('newAttCard_' + idx);
        if (card) {
            card.remove();
        }
        var container = document.getElementById('newAttachmentsContainer');
        var prompt = document.getElementById('noNewAttachmentsPrompt');
        if (container && container.children.length === 0 && prompt) {
            prompt.style.display = 'block';
        }
    }

    function autoFillAttachmentTitle(fileInput, idx) {
        if (!fileInput.files || fileInput.files.length === 0) return;
        var fileName = fileInput.files[0].name;
        var titleInput = document.getElementById('new_att_title_' + idx);
        if (titleInput && (!titleInput.value || titleInput.value.trim() === '')) {
            var cleanTitle = fileName.replace(/\.[^/.]+$/, '').replace(/[-_]+/g, ' ');
            cleanTitle = cleanTitle.charAt(0).toUpperCase() + cleanTitle.slice(1);
            titleInput.value = cleanTitle;
        }
    }

    function previewCurrentForm() {
        var title = document.querySelector('input[name="title"]') ? document.querySelector('input[name="title"]').value : '';
        var shortDesc = document.querySelector('textarea[name="short_description"]') ? document.querySelector('textarea[name="short_description"]').value : '';
        var fullDesc = (typeof quill !== 'undefined' && quill) ? quill.root.innerHTML : '';
        var pubAt = document.querySelector('input[name="publish_at"]') ? document.querySelector('input[name="publish_at"]').value : '';
        var expAt = document.querySelector('input[name="expires_at"]') ? document.querySelector('input[name="expires_at"]').value : '';
        var banner = document.querySelector('input[name="existing_banner"]') ? document.querySelector('input[name="existing_banner"]').value : '';

        var catNames = [];
        document.querySelectorAll('input[name="categories[]"]:checked').forEach(function(cb) {
            var label = cb.closest('label');
            if (label) {
                var span = label.querySelector('span');
                if (span) catNames.push(span.textContent.trim());
            }
        });

        // Collect configured action buttons for preview
        var previewButtons = [];

        var callCb = document.getElementById('call_button_enabled');
        var callPhone = document.getElementById('call_button_phone') ? document.getElementById('call_button_phone').value.trim() : '';
        var callLabel = document.getElementById('call_button_label') ? document.getElementById('call_button_label').value.trim() : 'Call Now';
        var callBg = document.getElementById('call_btn_bg_input') ? document.getElementById('call_btn_bg_input').value.trim() : '#10B981';
        var callTxt = document.getElementById('call_btn_text_input') ? document.getElementById('call_btn_text_input').value.trim() : '#FFFFFF';
        var callStyle = document.getElementById('call_button_style') ? document.getElementById('call_button_style').value : 'solid';
        var callShape = document.getElementById('call_button_shape') ? document.getElementById('call_button_shape').value : 'rounded';
        var callIcon = document.getElementById('call_button_icon') ? document.getElementById('call_button_icon').value : 'phone';

        if (callCb && callCb.checked && callPhone && callLabel) {
            previewButtons.push({
                label: callLabel,
                url: 'tel:' + callPhone.replace(/[^0-9+]/g, ''),
                styleCss: buildButtonCssJs(callBg, callTxt, callStyle, callShape),
                shape: callShape,
                iconHtml: getSvgIconJs(callIcon)
            });
        }

        var emailCb = document.getElementById('email_button_enabled');
        var emailAddr = document.getElementById('email_button_address') ? document.getElementById('email_button_address').value.trim() : '';
        var emailSub = document.getElementById('email_button_subject') ? document.getElementById('email_button_subject').value.trim() : '';
        var emailLabel = document.getElementById('email_button_label') ? document.getElementById('email_button_label').value.trim() : 'Email Us';
        var emailBg = document.getElementById('email_btn_bg_input') ? document.getElementById('email_btn_bg_input').value.trim() : '#3B82F6';
        var emailTxt = document.getElementById('email_btn_text_input') ? document.getElementById('email_btn_text_input').value.trim() : '#FFFFFF';
        var emailStyle = document.getElementById('email_button_style') ? document.getElementById('email_button_style').value : 'solid';
        var emailShape = document.getElementById('email_button_shape') ? document.getElementById('email_button_shape').value : 'rounded';
        var emailIcon = document.getElementById('email_button_icon') ? document.getElementById('email_button_icon').value : 'envelope';

        if (emailCb && emailCb.checked && emailAddr && emailLabel) {
            var mailtoUrl = 'mailto:' + encodeURIComponent(emailAddr);
            if (emailSub) mailtoUrl += '?subject=' + encodeURIComponent(emailSub);
            previewButtons.push({
                label: emailLabel,
                url: mailtoUrl,
                styleCss: buildButtonCssJs(emailBg, emailTxt, emailStyle, emailShape),
                shape: emailShape,
                iconHtml: getSvgIconJs(emailIcon)
            });
        }

        var ctaText = document.getElementById('action_button_text') ? document.getElementById('action_button_text').value.trim() : '';
        var ctaUrl = document.getElementById('action_button_url') ? document.getElementById('action_button_url').value.trim() : '';
        var ctaBg = document.getElementById('action_btn_bg_input') ? document.getElementById('action_btn_bg_input').value.trim() : '#6D28D9';
        var ctaTxt = document.getElementById('action_btn_text_input') ? document.getElementById('action_btn_text_input').value.trim() : '#FFFFFF';
        var ctaStyle = document.getElementById('action_button_style') ? document.getElementById('action_button_style').value : 'solid';
        var ctaShape = document.getElementById('action_button_shape') ? document.getElementById('action_button_shape').value : 'rounded';
        var ctaIcon = document.getElementById('action_button_icon') ? document.getElementById('action_button_icon').value : 'external-link';

        if (ctaText && ctaUrl) {
            previewButtons.push({
                label: ctaText,
                url: ctaUrl,
                styleCss: buildButtonCssJs(ctaBg, ctaTxt, ctaStyle, ctaShape),
                shape: ctaShape,
                iconHtml: getSvgIconJs(ctaIcon),
                target: '_blank'
            });
        }

        openPostPreview({
            title: title || 'Draft Update Preview',
            short_desc: shortDesc,
            full_desc: fullDesc,
            btn_text: ctaText,
            btn_url: ctaUrl,
            buttons: previewButtons,
            publish_at: pubAt,
            expires_at: expAt,
            banner: banner,
            status: 'draft',
            categories: catNames.join(', ')
        });
    }

    // Run keyword filter and live button preview on page load
    document.addEventListener('DOMContentLoaded', function() {
        filterKeywordsByCategory();
        updateLiveButtonsPreview();
    });
    </script>

<?php else: ?>
    <!-- ─────────────────────────────────────────────────────────────
         LIST VIEW WITH SEARCH, FILTERS, PAGINATION, AND ACTIONS
         ───────────────────────────────────────────────────────────── -->
    <div style="display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; margin-bottom: 20px;">
        <div>
            <h2 style="font-size: 1.25rem; font-weight: 700; margin-bottom: 4px;">All Updates &amp; Notifications</h2>
            <div style="font-size: 0.8rem; color: var(--muted-foreground);">
                Total: <strong><?php echo number_format($total_posts_count); ?></strong> update posts
            </div>
        </div>
        <div>
            <a href="pepp-updates-posts.php?action=create" class="btn btn-primary">
                <i class="fas fa-plus"></i> Add New Update
            </a>
        </div>
    </div>

    <!-- Search & Filter Bar -->
    <div class="panel" style="margin-bottom: 20px;">
        <div class="panel-body" style="padding: 14px 18px;">
            <form method="GET" action="pepp-updates-posts.php" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
                <div style="flex: 2; min-width: 220px;">
                    <label style="font-size: 0.72rem; font-weight: 700; text-transform: uppercase; color: var(--secondary); margin-bottom: 4px; display: block;">Search</label>
                    <input type="text" name="search" value="<?php echo htmlspecialchars($filter_search); ?>" placeholder="Search by title or summary..." style="padding: 7px 12px; font-size: 0.86rem;">
                </div>

                <div style="flex: 1; min-width: 140px;">
                    <label style="font-size: 0.72rem; font-weight: 700; text-transform: uppercase; color: var(--secondary); margin-bottom: 4px; display: block;">Status</label>
                    <select name="status" style="padding: 7px 12px; font-size: 0.86rem;">
                        <option value="">All Statuses</option>
                        <option value="published" <?php echo $filter_status === 'published' ? 'selected' : ''; ?>>Published</option>
                        <option value="draft" <?php echo $filter_status === 'draft' ? 'selected' : ''; ?>>Draft</option>
                        <option value="scheduled" <?php echo $filter_status === 'scheduled' ? 'selected' : ''; ?>>Scheduled</option>
                        <option value="expired" <?php echo $filter_status === 'expired' ? 'selected' : ''; ?>>Expired</option>
                        <option value="archived" <?php echo $filter_status === 'archived' ? 'selected' : ''; ?>>Archived</option>
                    </select>
                </div>

                <div style="flex: 1.2; min-width: 160px;">
                    <label style="font-size: 0.72rem; font-weight: 700; text-transform: uppercase; color: var(--secondary); margin-bottom: 4px; display: block;">Category</label>
                    <select name="category" style="padding: 7px 12px; font-size: 0.86rem;">
                        <option value="0">All Categories</option>
                        <?php foreach ($all_categories as $cat): ?>
                            <option value="<?php echo (int)$cat['id']; ?>" <?php echo $filter_category === (int)$cat['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($cat['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="display: flex; gap: 8px;">
                    <button type="submit" class="btn btn-outline" style="padding: 8px 16px;">
                        <i class="fas fa-filter"></i> Filter
                    </button>
                    <?php if ($filter_search !== '' || $filter_status !== '' || $filter_category > 0): ?>
                        <a href="pepp-updates-posts.php" class="btn btn-outline" title="Reset Filters" style="padding: 8px 12px;">
                            <i class="fas fa-rotate-left"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- Posts Table -->
    <div class="panel">
        <div class="panel-body flush">
            <?php if (empty($posts_list)): ?>
                <div class="empty-state">
                    <i class="fas fa-newspaper"></i>
                    <p>No update posts match your criteria.</p>
                    <a href="pepp-updates-posts.php?action=create" class="btn btn-sm btn-primary" style="margin-top: 10px;">
                        <i class="fas fa-plus"></i> Create New Update
                    </a>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Update</th>
                                <th>Category</th>
                                <th>Status</th>
                                <th>Publish Date</th>
                                <th>Expiry Date</th>
                                <th>Views</th>
                                <th>Author</th>
                                <th style="text-align: right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($posts_list as $p): ?>
                                <?php
                                $eff = pepp_updates_effective_status($p['status'], $p['publish_at'], $p['expires_at']);
                                $is_new = pepp_updates_is_new($p['publish_at'], $p['expires_at'], $new_duration);
                                
                                $badge_style = 'gray';
                                if ($eff === 'published') $badge_style = 'green';
                                elseif ($eff === 'draft') $badge_style = 'amber';
                                elseif ($eff === 'scheduled') $badge_style = 'blue';
                                elseif ($eff === 'expired') $badge_style = 'red';
                                elseif ($eff === 'archived') $badge_style = 'gray';
                                ?>
                                <tr>
                                    <td>
                                        <div style="display: flex; align-items: center; gap: 12px;">
                                            <?php if (!empty($p['banner_image'])): ?>
                                                <img src="<?php echo htmlspecialchars($p['banner_image']); ?>" alt="" 
                                                     style="width: 44px; height: 44px; object-fit: cover; border-radius: 8px; border: 1px solid var(--border); flex-shrink: 0;">
                                            <?php else: ?>
                                                <div style="width: 44px; height: 44px; border-radius: 8px; background: var(--card); border: 1px solid var(--border); display: flex; align-items: center; justify-content: center; color: var(--muted-foreground); font-size: 1rem; flex-shrink: 0;">
                                                    <i class="fas fa-image"></i>
                                                </div>
                                            <?php endif; ?>
                                            <div>
                                                <div class="cell-main" style="max-width: 260px;">
                                                    <?php echo htmlspecialchars($p['title']); ?>
                                                </div>
                                                <div class="cell-sub" style="margin-top: 2px;">
                                                    <?php if ($is_new): ?>
                                                        <span class="badge violet" style="font-size: 0.6rem; padding: 1px 5px; margin-right: 4px;">NEW</span>
                                                    <?php endif; ?>
                                                    <code>/<?php echo htmlspecialchars($p['slug']); ?></code>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="cell-sub">
                                            <?php echo !empty($p['categories_list']) ? htmlspecialchars($p['categories_list']) : '<em>Uncategorized</em>'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="badge <?php echo $badge_style; ?>">
                                            <?php echo strtoupper($eff); ?>
                                        </span>
                                        <?php if ($eff === 'expired'): ?>
                                            <div style="font-size: 0.68rem; color: var(--red-ink); margin-top: 2px;">Ended</div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="cell-sub">
                                            <?php echo !empty($p['publish_at']) ? date('d M Y, h:i A', strtotime($p['publish_at'])) : '-'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="cell-sub">
                                            <?php echo !empty($p['expires_at']) ? date('d M Y, h:i A', strtotime($p['expires_at'])) : 'Never'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <button type="button" class="btn btn-sm btn-outline" style="font-size: 0.76rem; padding: 2px 7px; border-radius: 6px; display: inline-flex; align-items: center; gap: 4px;"
                                                onclick="openViewAnalytics(<?php echo (int)$p['id']; ?>, <?php echo htmlspecialchars(json_encode($p['title']), ENT_QUOTES, 'UTF-8'); ?>)"
                                                title="Click to view detailed visitor analytics">
                                            <i class="fas fa-chart-line" style="font-size: 0.7rem; color: var(--accent);"></i>
                                            <span><?php echo number_format((int)($p['visit_count'] ?? 0)); ?></span>
                                        </button>
                                    </td>
                                    <td>
                                        <span class="cell-sub">
                                            <?php echo !empty($p['created_by']) ? htmlspecialchars($p['created_by']) : 'Admin'; ?>
                                        </span>
                                    </td>
                                    <td style="text-align: right;">
                                        <div style="display: inline-flex; gap: 6px; align-items: center;">
                                            <!-- Read-only Preview Modal Button -->
                                            <button type="button" class="btn btn-sm btn-outline" title="Preview Update"
                                                    onclick="openPostPreview(<?php echo htmlspecialchars(json_encode([
                                                        'id' => $p['id'],
                                                        'slug' => $p['slug'],
                                                        'title' => $p['title'],
                                                        'banner' => $p['banner_image'],
                                                        'short_desc' => $p['short_description'],
                                                        'full_desc' => $p['full_description'],
                                                        'categories' => $p['categories_list'],
                                                        'status' => $eff,
                                                        'publish_at' => $p['publish_at'] ? date('d M Y, h:i A', strtotime($p['publish_at'])) : 'N/A',
                                                        'expires_at' => $p['expires_at'] ? date('d M Y, h:i A', strtotime($p['expires_at'])) : 'None',
                                                        'btn_text' => $p['action_button_text'],
                                                        'btn_url' => $p['action_button_url']
                                                    ]), ENT_QUOTES, 'UTF-8'); ?>)">
                                                <i class="fas fa-eye"></i>
                                            </button>

                                            <!-- Edit Post -->
                                            <a href="pepp-updates-posts.php?action=edit&id=<?php echo (int)$p['id']; ?>" class="btn btn-sm btn-outline" title="Edit Post">
                                                <i class="fas fa-pen"></i>
                                            </a>

                                            <!-- Publish / Draft Quick Toggle -->
                                            <?php if ($p['status'] === 'published'): ?>
                                                <a href="pepp-updates-posts.php?action=toggle_publish&id=<?php echo (int)$p['id']; ?>&csrf_token=<?php echo csrf_token(); ?>" 
                                                   class="btn btn-sm btn-soft-amber" title="Revert to Draft" 
                                                   onclick="return confirm('Revert post #<?php echo (int)$p['id']; ?> back to DRAFT?');">
                                                    <i class="fas fa-pause"></i>
                                                </a>
                                            <?php else: ?>
                                                <a href="pepp-updates-posts.php?action=toggle_publish&id=<?php echo (int)$p['id']; ?>&csrf_token=<?php echo csrf_token(); ?>" 
                                                   class="btn btn-sm btn-soft-green" title="Publish Post Now" 
                                                   onclick="return confirm('Publish post #<?php echo (int)$p['id']; ?> immediately?');">
                                                    <i class="fas fa-check"></i>
                                                </a>
                                            <?php endif; ?>

                                            <!-- Delete Post (Secure POST Form) -->
                                            <button type="button" class="btn btn-sm btn-soft-red" title="Delete Post"
                                                    onclick="confirmDeletePost(<?php echo (int)$p['id']; ?>, <?php echo htmlspecialchars(json_encode($p['title']), ENT_QUOTES, 'UTF-8'); ?>)">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination Footer -->
                <?php if ($total_pages > 1): ?>
                    <div style="padding: 14px 20px; display: flex; align-items: center; justify-content: space-between; border-top: 1px solid var(--border);">
                        <div style="font-size: 0.8rem; color: var(--secondary);">
                            Showing page <strong><?php echo $page; ?></strong> of <strong><?php echo $total_pages; ?></strong>
                        </div>
                        <div style="display: flex; gap: 4px;">
                            <?php if ($page > 1): ?>
                                <a href="pepp-updates-posts.php?p=<?php echo $page - 1; ?>&search=<?php echo urlencode($filter_search); ?>&status=<?php echo urlencode($filter_status); ?>&category=<?php echo $filter_category; ?>" class="btn btn-sm btn-outline">
                                    &larr; Prev
                                </a>
                            <?php endif; ?>
                            <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
                                <a href="pepp-updates-posts.php?p=<?php echo $i; ?>&search=<?php echo urlencode($filter_search); ?>&status=<?php echo urlencode($filter_status); ?>&category=<?php echo $filter_category; ?>" 
                                   class="btn btn-sm <?php echo $i === $page ? 'btn-primary' : 'btn-outline'; ?>">
                                    <?php echo $i; ?>
                                </a>
                            <?php endfor; ?>
                            <?php if ($page < $total_pages): ?>
                                <a href="pepp-updates-posts.php?p=<?php echo $page + 1; ?>&search=<?php echo urlencode($filter_search); ?>&status=<?php echo urlencode($filter_status); ?>&category=<?php echo $filter_category; ?>" class="btn btn-sm btn-outline">
                                    Next &rarr;
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

<?php endif; ?>

<!-- ─────────────────────────────────────────────────────────────
     READ-ONLY PREVIEW MODAL
     ───────────────────────────────────────────────────────────── -->
<div class="modal-backdrop" id="previewModal" style="display: none; position: fixed; inset: 0; background: rgba(15,23,42,0.6); z-index: 999; align-items: center; justify-content: center; padding: 20px;">
    <div class="modal-box" style="background: var(--surface); border-radius: 14px; max-width: 680px; width: 100%; max-height: 88vh; overflow-y: auto; box-shadow: 0 20px 45px rgba(0,0,0,0.2); border: 1px solid var(--border);">
        <div class="modal-head" style="display: flex; align-items: center; justify-content: space-between; padding: 16px 22px; border-bottom: 1px solid var(--border);">
            <div style="display: flex; align-items: center; gap: 8px;">
                <div class="head-icon"><i class="fas fa-eye"></i></div>
                <h3 style="margin: 0; font-size: 1.05rem; font-weight: 700;">Update Post Preview</h3>
            </div>
            <button type="button" class="btn btn-sm btn-outline" onclick="closePostPreview()" style="font-size: 1rem; padding: 4px 10px;">&times;</button>
        </div>
        <div class="modal-body" style="padding: 22px;">
            <div id="pvBannerWrap" style="margin-bottom: 16px; display: none; text-align: center;">
                <img id="pvBanner" src="" alt="Banner" style="max-width: 100%; max-height: 240px; border-radius: 10px; object-fit: cover; border: 1px solid var(--border);">
            </div>

            <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 10px;">
                <span id="pvStatusBadge" class="badge gray">DRAFT</span>
                <span id="pvCategories" style="font-size: 0.78rem; color: var(--secondary);"></span>
            </div>

            <h1 id="pvTitle" style="font-size: 1.35rem; font-weight: 700; line-height: 1.35; margin-bottom: 12px; color: var(--foreground);"></h1>

            <div id="pvShortDesc" style="font-size: 0.92rem; color: var(--secondary); margin-bottom: 16px; padding: 10px 14px; background: var(--card); border-radius: 8px; border-left: 3px solid var(--accent); line-height: 1.5;"></div>

            <div id="pvFullDesc" style="font-size: 0.9rem; line-height: 1.65; color: var(--foreground); margin-bottom: 20px;"></div>

            <div id="pvActionWrap" style="margin-bottom: 20px; display: none; flex-wrap: wrap; gap: 10px; align-items: center;">
                <a id="pvActionBtn" href="#" target="_blank" class="btn btn-primary" style="padding: 10px 22px;"></a>
            </div>

            <div style="border-top: 1px solid var(--border); padding-top: 12px; font-size: 0.75rem; color: var(--muted-foreground); display: flex; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
                <div>Publish Date: <span id="pvPublishAt"></span></div>
                <div>Expiry: <span id="pvExpiresAt"></span></div>
            </div>
        </div>
        <div class="modal-foot" style="padding: 12px 22px; border-top: 1px solid var(--border); text-align: right; background: var(--card);">
            <button type="button" class="btn btn-outline" onclick="closePostPreview()">Close Preview</button>
        </div>
    </div>
</div>

<!-- Hidden Delete Form (Enforces Secure POST + CSRF) -->
<form id="deletePostForm" method="POST" action="pepp-updates-posts.php" style="display: none;">
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="id" id="deletePostId" value="">
    <?php echo csrf_field(); ?>
</form>

<!-- Hidden Delete Attachment Form (Enforces Secure POST + CSRF) -->
<form id="deleteAttachmentForm" method="POST" action="pepp-updates-posts.php" style="display: none;">
    <input type="hidden" name="post_action" value="delete_attachment">
    <input type="hidden" name="post_id" id="deleteAttachmentPostId" value="">
    <input type="hidden" name="attachment_id" id="deleteAttachmentId" value="">
    <?php echo csrf_field(); ?>
</form>

<!-- ─────────────────────────────────────────────────────────────
     VISITOR & VIEW ANALYTICS MODAL (Section D)
     ───────────────────────────────────────────────────────────── -->
<div class="modal-backdrop" id="analyticsModal" style="display: none; position: fixed; inset: 0; background: rgba(15,23,42,0.6); z-index: 999; align-items: center; justify-content: center; padding: 20px;">
    <div class="modal-box" style="background: var(--surface); border-radius: 14px; max-width: 900px; width: 100%; max-height: 88vh; overflow-y: auto; box-shadow: 0 20px 45px rgba(0,0,0,0.2); border: 1px solid var(--border);">
        <div class="modal-head" style="display: flex; align-items: center; justify-content: space-between; padding: 16px 22px; border-bottom: 1px solid var(--border);">
            <div style="display: flex; align-items: center; gap: 8px;">
                <div class="head-icon" style="color: var(--accent);"><i class="fas fa-chart-line"></i></div>
                <div>
                    <h3 style="margin: 0; font-size: 1.05rem; font-weight: 700;">Visitor & View Analytics</h3>
                    <div id="analyticsModalSubtitle" style="font-size: 0.8rem; color: var(--secondary);">Loading analytics...</div>
                </div>
            </div>
            <button type="button" class="btn btn-sm btn-outline" onclick="closeViewAnalytics()" style="font-size: 1rem; padding: 4px 10px;">&times;</button>
        </div>
        <div class="modal-body" style="padding: 22px;">
            <!-- Tabs: Visits vs Clicks -->
            <div style="display: flex; gap: 10px; margin-bottom: 16px; border-bottom: 1px solid var(--border); padding-bottom: 10px;">
                <button type="button" id="tabVisitsBtn" class="btn btn-sm btn-primary" onclick="switchAnalyticsTab('visits')">
                    <i class="fas fa-eye"></i> Page Visits (<span id="analyticsVisitsCount">0</span>)
                </button>
                <button type="button" id="tabClicksBtn" class="btn btn-sm btn-outline" onclick="switchAnalyticsTab('clicks')">
                    <i class="fas fa-hand-pointer"></i> Tracked Button Clicks (<span id="analyticsClicksCount">0</span>)
                </button>
            </div>

            <!-- Visits Tab Content -->
            <div id="analyticsVisitsTab">
                <div id="analyticsLoading" style="text-align: center; padding: 30px; color: var(--secondary);">
                    <i class="fas fa-circle-notch fa-spin"></i> Loading visitor activity...
                </div>
                <div id="analyticsVisitsEmpty" style="display: none; text-align: center; padding: 30px; color: var(--secondary);">
                    No visitor records found for this update.
                </div>
                <div class="table-wrap" id="analyticsVisitsTableWrap" style="display: none;">
                    <table class="data-table" style="font-size: 0.82rem;">
                        <thead>
                            <tr>
                                <th>Date & Time</th>
                                <th>IP Address</th>
                                <th>Location Access</th>
                                <th>Coordinates / Map</th>
                                <th>Session ID</th>
                                <th>Referer / Device</th>
                            </tr>
                        </thead>
                        <tbody id="analyticsVisitsTbody"></tbody>
                    </table>
                </div>
            </div>

            <!-- Clicks Tab Content -->
            <div id="analyticsClicksTab" style="display: none;">
                <div id="analyticsClicksEmpty" style="display: none; text-align: center; padding: 30px; color: var(--secondary);">
                    No button interaction clicks recorded yet.
                </div>
                <div class="table-wrap" id="analyticsClicksTableWrap" style="display: none;">
                    <table class="data-table" style="font-size: 0.82rem;">
                        <thead>
                            <tr>
                                <th>Timestamp</th>
                                <th>Action / Button</th>
                                <th>Target / Context</th>
                                <th>Session ID</th>
                            </tr>
                        </thead>
                        <tbody id="analyticsClicksTbody"></tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="modal-foot" style="padding: 12px 22px; border-top: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; background: var(--card);">
            <div style="font-size: 0.75rem; color: var(--secondary);">
                <i class="fas fa-shield-halved"></i> Privacy-conscious analytics. Raw coordinates shown only with voluntary user consent.
            </div>
            <button type="button" class="btn btn-outline" onclick="closeViewAnalytics()">Close</button>
        </div>
    </div>
</div>

<script>
function confirmDeletePost(id, title) {
    if (confirm('Are you sure you want to permanently delete "' + title + '" (Post #' + id + ')? This action cannot be undone.')) {
        document.getElementById('deletePostId').value = id;
        document.getElementById('deletePostForm').submit();
    }
    return false;
}

function confirmDeleteAttachment(attId, postId, title) {
    if (confirm('Are you sure you want to permanently delete the document "' + title + '"? This will remove the file from storage and cannot be undone.')) {
        document.getElementById('deleteAttachmentPostId').value = postId;
        document.getElementById('deleteAttachmentId').value = attId;
        document.getElementById('deleteAttachmentForm').submit();
    }
    return false;
}

function openPostPreview(data) {
    document.getElementById('pvTitle').textContent = data.title || '';
    
    var bannerWrap = document.getElementById('pvBannerWrap');
    var bannerImg = document.getElementById('pvBanner');
    if (data.banner) {
        bannerImg.src = data.banner;
        bannerWrap.style.display = 'block';
    } else {
        bannerWrap.style.display = 'none';
    }

    var stBadge = document.getElementById('pvStatusBadge');
    stBadge.textContent = (data.status || 'draft').toUpperCase();
    stBadge.className = 'badge ' + (data.status === 'published' ? 'green' : (data.status === 'scheduled' ? 'blue' : (data.status === 'expired' ? 'red' : 'amber')));

    document.getElementById('pvCategories').textContent = data.categories ? ('in ' + data.categories) : '';

    var sDesc = document.getElementById('pvShortDesc');
    if (data.short_desc) {
        sDesc.textContent = data.short_desc;
        sDesc.style.display = 'block';
    } else {
        sDesc.style.display = 'none';
    }

    document.getElementById('pvFullDesc').innerHTML = data.full_desc || '';

    // Action buttons in preview
    var actWrap = document.getElementById('pvActionWrap');
    actWrap.innerHTML = '';
    var hasAnyBtn = false;

    if (data.buttons && Array.isArray(data.buttons) && data.buttons.length > 0) {
        data.buttons.forEach(function(btn) {
            hasAnyBtn = true;
            var a = document.createElement('a');
            a.href = btn.url || '#';
            a.style.cssText = btn.styleCss || 'padding: 10px 20px; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; font-size: 0.92rem;';
            if (btn.target) a.target = btn.target;
            a.innerHTML = (btn.iconHtml || '') + '<span>' + (btn.label || 'Action') + '</span>';
            actWrap.appendChild(a);
        });
    } else if (data.btn_text && data.btn_url) {
        hasAnyBtn = true;
        var a = document.createElement('a');
        a.href = data.btn_url;
        a.target = '_blank';
        a.className = 'btn btn-primary';
        a.style.padding = '10px 22px';
        a.textContent = data.btn_text;
        actWrap.appendChild(a);
    }

    if (hasAnyBtn) {
        actWrap.style.display = 'flex';
    } else {
        actWrap.style.display = 'none';
    }

    document.getElementById('pvPublishAt').textContent = data.publish_at || 'N/A';
    document.getElementById('pvExpiresAt').textContent = data.expires_at || 'Never';

    var modal = document.getElementById('previewModal');
    modal.style.display = 'flex';
}

function closePostPreview() {
    document.getElementById('previewModal').style.display = 'none';
}

function openViewAnalytics(postId, postTitle) {
    var modal = document.getElementById('analyticsModal');
    var subtitle = document.getElementById('analyticsModalSubtitle');
    var loading = document.getElementById('analyticsLoading');
    var emptyV = document.getElementById('analyticsVisitsEmpty');
    var wrapV = document.getElementById('analyticsVisitsTableWrap');
    var tbodyV = document.getElementById('analyticsVisitsTbody');
    var countV = document.getElementById('analyticsVisitsCount');
    var emptyC = document.getElementById('analyticsClicksEmpty');
    var wrapC = document.getElementById('analyticsClicksTableWrap');
    var tbodyC = document.getElementById('analyticsClicksTbody');
    var countC = document.getElementById('analyticsClicksCount');

    subtitle.textContent = postTitle ? ('Post: ' + postTitle + ' (#' + postId + ')') : 'All Updates Overview';
    loading.style.display = 'block';
    emptyV.style.display = 'none';
    wrapV.style.display = 'none';
    emptyC.style.display = 'none';
    wrapC.style.display = 'none';
    tbodyV.innerHTML = '';
    tbodyC.innerHTML = '';
    countV.textContent = '0';
    countC.textContent = '0';
    switchAnalyticsTab('visits');

    modal.style.display = 'flex';

    fetch('pepp-updates-posts.php?action=analytics_data' + (postId ? ('&post_id=' + postId) : ''))
        .then(function(res) { return res.json(); })
        .then(function(data) {
            loading.style.display = 'none';
            if (!data.ok || !data.visits) {
                emptyV.style.display = 'block';
                return;
            }

            var visits = data.visits || [];
            var clicks = data.clicks || [];
            countV.textContent = visits.length;
            countC.textContent = clicks.length;

            if (visits.length === 0) {
                emptyV.style.display = 'block';
            } else {
                wrapV.style.display = 'block';
                visits.forEach(function(v) {
                    var tr = document.createElement('tr');

                    // Location status badge & map link
                    var locHtml = '<span class="badge gray">Not Shared</span>';
                    var mapHtml = '<span style="color:var(--secondary);font-size:0.75rem;">-</span>';
                    if (v.location_status === 'granted') {
                        locHtml = '<span class="badge green"><i class="fas fa-location-dot"></i> Granted</span>';
                        if (v.latitude !== null && v.longitude !== null && v.latitude !== '' && v.longitude !== '') {
                            var lat = parseFloat(v.latitude).toFixed(4);
                            var lng = parseFloat(v.longitude).toFixed(4);
                            var mapsUrl = 'https://www.google.com/maps?q=' + encodeURIComponent(v.latitude) + ',' + encodeURIComponent(v.longitude);
                            mapHtml = '<a href="' + mapsUrl + '" target="_blank" class="btn btn-sm btn-outline" style="font-size:0.72rem;padding:2px 7px;display:inline-flex;align-items:center;gap:4px;" title="Open in Google Maps">' +
                                      '<i class="fas fa-map-location-dot" style="color:#ea4335;"></i> ' + lat + ', ' + lng + '</a>';
                        }
                    } else if (v.location_status === 'denied') {
                        locHtml = '<span class="badge red"><i class="fas fa-ban"></i> Denied</span>';
                    }

                    var ipDisplay = v.ip_address || (v.ip_hash ? ('Hash: ' + v.ip_hash.substring(0, 10) + '...') : 'Unknown');
                    var sessDisplay = v.session_id ? ('<code>' + v.session_id.substring(0, 8) + '...</code>') : '<span style="color:var(--secondary);">-</span>';
                    var refDisplay = v.referer ? ('<div style="max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="' + v.referer + '">' + v.referer + '</div>') : '<span style="color:var(--secondary);">Direct / None</span>';

                    tr.innerHTML = '<td>' + (v.created_at || v.visit_date) + '</td>' +
                                   '<td><code>' + ipDisplay + '</code></td>' +
                                   '<td>' + locHtml + '</td>' +
                                   '<td>' + mapHtml + '</td>' +
                                   '<td>' + sessDisplay + '</td>' +
                                   '<td>' + refDisplay + '</td>';
                    tbodyV.appendChild(tr);
                });
            }

            if (clicks.length === 0) {
                emptyC.style.display = 'block';
            } else {
                wrapC.style.display = 'block';
                clicks.forEach(function(c) {
                    var tr = document.createElement('tr');
                    var sessDisplay = c.session_id ? ('<code>' + c.session_id.substring(0, 8) + '...</code>') : '-';
                    var targetDisplay = c.target_url ? ('<a href="' + c.target_url + '" target="_blank" style="font-size:0.75rem;color:var(--accent);">' + c.target_url.substring(0, 35) + '...</a>') : '-';
                    tr.innerHTML = '<td>' + c.created_at + '</td>' +
                                   '<td><span class="badge blue">' + (c.action_name || c.button_name || 'click') + '</span></td>' +
                                   '<td>' + targetDisplay + '</td>' +
                                   '<td>' + sessDisplay + '</td>';
                    tbodyC.appendChild(tr);
                });
            }
        })
        .catch(function(err) {
            loading.style.display = 'none';
            emptyV.textContent = 'Error loading analytics: ' + err.message;
            emptyV.style.display = 'block';
        });
}

function closeViewAnalytics() {
    document.getElementById('analyticsModal').style.display = 'none';
}

function switchAnalyticsTab(tab) {
    var vTab = document.getElementById('analyticsVisitsTab');
    var cTab = document.getElementById('analyticsClicksTab');
    var vBtn = document.getElementById('tabVisitsBtn');
    var cBtn = document.getElementById('tabClicksBtn');

    if (tab === 'visits') {
        vTab.style.display = 'block';
        cTab.style.display = 'none';
        vBtn.className = 'btn btn-sm btn-primary';
        cBtn.className = 'btn btn-sm btn-outline';
    } else {
        vTab.style.display = 'none';
        cTab.style.display = 'block';
        vBtn.className = 'btn btn-sm btn-outline';
        cBtn.className = 'btn btn-sm btn-primary';
    }
}
</script>

<?php
include 'includes/admin_footer.php';
?>
