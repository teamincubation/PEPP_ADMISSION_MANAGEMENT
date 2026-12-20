<?php
/**
 * PEPP Learning Admin - shared authentication & authorization guard.
 * Include this at the top of every admin page BEFORE any output.
 *
 * Roles:
 *   super_admin - full control: every page, all deletions, admin management,
 *                 activity log, reports & exports. Session timeout: 2 hours.
 *   admin       - access only to the page keys granted in admins.permissions.
 *                 Cannot delete data. Auto-logout after 20 minutes idle.
 *
 * PAGE REGISTRY: add future pages here and they automatically appear in
 * Admin Management for the Super Admin to grant.
 */
if (session_status() === PHP_SESSION_NONE) {
    if (!session_save_path()) {
        $sessDir = sys_get_temp_dir() . '/php_sessions';
        if (!is_dir($sessDir)) @mkdir($sessDir, 0777, true);
        if (is_dir($sessDir)) session_save_path($sessDir);
    }
    // ── Session cookie hardening ─────────────────────────────────────
    // HttpOnly prevents JS access (XSS mitigation).
    // SameSite=Lax prevents CSRF on cross-origin navigations.
    // Secure is set automatically when running over HTTPS.
    $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
             || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isSecure,
        'httponly'  => true,
        'samesite'  => 'Lax',
    ]);
    session_start();
}

// ── Baseline security headers ────────────────────────────────────────
// Safe defaults that don't break existing integrations.
// Guard with headers_sent() for CLI/test compatibility.
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/activity_logger.php';
require_once __DIR__ . '/student_auth.php';
require_once __DIR__ . '/hrms/hrms_auth.php';

$GLOBALS['ADMIN_PAGES'] = [
    'dashboard'     => ['Dashboard',               'fa-gauge-high'],
    'approvals'     => ['Student Approvals',       'fa-user-check'],
    'add-student'   => ['Add Student',             'fa-user-plus'],
    'students'      => ['All Students & Profiles', 'fa-users'],
    'onboarding'    => ['Student Onboarding',      'fa-handshake'],
    'installments'  => ['Installment Payments',    'fa-money-bill-wave'],
    'whatsapp'      => ['Manual WP Log',           'fa-comment'],
    'whatsapp-inbox'=> ['WhatsApp Inbox',          'fa-whatsapp'],
    'whatsapp-marketing-templates' => ['WhatsApp Templates', 'fa-message'],
    'invoices'      => ['Invoices',                'fa-file-invoice'],
    'fee-reconciliation' => ['Fee Reconciliation', 'fa-scale-balanced'],
    'communication' => ['Communication Engine',    'fa-network-wired'],
    'email-campaigns' => ['Email Campaigns',       'fa-envelope-circle-check'],
    'email-reports' => ['Email Reports',           'fa-envelope-open-text'],
    'courses'       => ['Course Management',       'fa-book-open'],
    'faculties'     => ['Faculties',               'fa-chalkboard-user'],
    'sessions'      => ['Sessions',                'fa-video'],
    'accounts'      => ['Accounts & Expenses',     'fa-wallet'],
    'leads'         => ['Lead Management',         'fa-user-tag'],
    'marketing'     => ['Marketing',               'fa-bullhorn'],
    'alumni'        => ['Alumni Database',         'fa-user-graduate'],
    'peppkit'       => ['PEPPKIT Report',          'fa-box-open'],
    'cards'         => ['Generate Cards',          'fa-id-card'],
    'card-templates'=> ['Create Card Templates',   'fa-id-card'],
    'campaigns'     => ['Campaign Forms',          'fa-wpforms'],
    'campaign-form-edit' => ['Campaign Form Edit',     'fa-pen-to-square'],
    'studyplans'    => ['Study Plans',             'fa-calendar-days'],
    'task-tracker'  => ['Intern Task Tracker',     'fa-list-check'],
    'ld-work-report'=> ['L&D Work Report',         'fa-chart-simple'],
    'employee-management' => ['Employee Management', 'fa-id-badge'],
    'student-mentoring'   => ['Student Mentoring',   'fa-people-arrows'],
    'student-study-reports' => ['Student Reports',   'fa-chart-line'],
    'assessment-results'  => ['Mega Test Results',  'fa-chart-column'],
    'task-reminders'      => ['Task Reminders',      'fa-bell'],
    'student-birthdays'   => ['Student Birthdays',   'fa-cake-candles'],
    'settings'      => ['Settings',                'fa-gear'],
    'pepp-updates'             => ['PEPP Updates Dashboard',   'fa-newspaper'],
    'pepp-updates-posts'       => ['PEPP Updates Posts',       'fa-newspaper'],
    'pepp-updates-categories'  => ['PEPP Updates Categories',  'fa-folder-tree'],
    'pepp-updates-keywords'    => ['PEPP Updates Keywords',    'fa-tags'],
    'pepp-updates-subscribers' => ['PEPP Updates Subscribers', 'fa-users-viewfinder'],
    'pepp-updates-campaigns'   => ['PEPP Updates Campaigns',   'fa-paper-plane'],
    'pepp-updates-ads'         => ['PEPP Updates Ads',         'fa-rectangle-ad'],
    'pepp-updates-ad-leads'    => ['PEPP Updates Ad Leads',    'fa-bullhorn'],
    'pepp-updates-settings'    => ['PEPP Updates Settings',    'fa-sliders'],
];

/* ── Does the multi-admin system exist yet? (three-state fail-closed probe) ── */
if (!function_exists('admins_table_existence_state')) {
    function admins_table_existence_state($pdo): ?bool {
        if (!($pdo instanceof PDO)) {
            return null;
        }
        if (function_exists('pepp_probe_table_exists')) {
            return pepp_probe_table_exists($pdo, 'admins');
        }
        static $existsByConn = [];
        $oid = spl_object_id($pdo);
        if (array_key_exists($oid, $existsByConn)) {
            return $existsByConn[$oid];
        }
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $exists = (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='admins'")->fetchColumn();
            } else {
                $exists = (bool)$pdo->query("SHOW TABLES LIKE 'admins'")->fetchColumn();
            }
            $existsByConn[$oid] = $exists;
            return $exists;
        } catch (Throwable $e) {
            error_log('admins_table_existence_state failed: ' . $e->getMessage());
            return null;
        }
    }
}
if (!function_exists('admins_table_exists')) {
    function admins_table_exists($pdo) {
        return admins_table_existence_state($pdo) === true;
    }
}
function ensure_credential_visibility_column($pdo) {
    if (!admins_table_exists($pdo)) return;
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') return;
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;

    // Handled authoritatively by centralized schema migration (PEPP_DB_SCHEMA_VERSION in config/database.php)
    if (defined('PEPP_DB_SCHEMA_VERSION')) {
        return;
    }

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM admins LIKE 'credential_visibility'")->fetch();
        if (!$cols) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN `credential_visibility` ENUM('visible', 'hide', 'mask') NOT NULL DEFAULT 'visible'");
        }
        $cols_scopes = $pdo->query("SHOW COLUMNS FROM admins LIKE 'credential_visibility_scopes'")->fetch();
        if (!$cols_scopes) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN `credential_visibility_scopes` VARCHAR(255) NOT NULL DEFAULT ''");
        }
        $cols_edit = $pdo->query("SHOW COLUMNS FROM admins LIKE 'can_edit'")->fetch();
        if (!$cols_edit) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN `can_edit` TINYINT(1) NOT NULL DEFAULT 1");
        }
        $cols_delete = $pdo->query("SHOW COLUMNS FROM admins LIKE 'can_delete'")->fetch();
        if (!$cols_delete) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN `can_delete` TINYINT(1) NOT NULL DEFAULT 1");
        }
        $cols_export = $pdo->query("SHOW COLUMNS FROM admins LIKE 'can_export'")->fetch();
        if (!$cols_export) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN `can_export` TINYINT(1) NOT NULL DEFAULT 1");
        }
        $cols_copy_email = $pdo->query("SHOW COLUMNS FROM admins LIKE 'allow_copy_email'")->fetch();
        if (!$cols_copy_email) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN `allow_copy_email` TINYINT(1) NOT NULL DEFAULT 1");
        }
        $cols_wa_chat = $pdo->query("SHOW COLUMNS FROM admins LIKE 'allow_whatsapp_chat'")->fetch();
        if (!$cols_wa_chat) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN `allow_whatsapp_chat` TINYINT(1) NOT NULL DEFAULT 1");
        }
        $cols_phone_call = $pdo->query("SHOW COLUMNS FROM admins LIKE 'allow_phone_call'")->fetch();
        if (!$cols_phone_call) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN `allow_phone_call` TINYINT(1) NOT NULL DEFAULT 1");
        }
        $cols_view_bank = $pdo->query("SHOW COLUMNS FROM admins LIKE 'can_view_bank_credentials'")->fetch();
        if (!$cols_view_bank) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN `can_view_bank_credentials` TINYINT(1) NOT NULL DEFAULT 0");
            $pdo->exec("UPDATE admins SET can_view_bank_credentials = 1 WHERE role = 'super_admin'");
        }
        $cols_copy_bank = $pdo->query("SHOW COLUMNS FROM admins LIKE 'can_copy_bank_credentials'")->fetch();
        if (!$cols_copy_bank) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN `can_copy_bank_credentials` TINYINT(1) NOT NULL DEFAULT 0");
            $pdo->exec("UPDATE admins SET can_copy_bank_credentials = 1 WHERE role = 'super_admin'");
        }

        // Self-heal campaign_form_admin_access table
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS campaign_form_admin_access (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        form_id INTEGER NOT NULL,
                        admin_user_id INTEGER NOT NULL,
                        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                        updated_at TEXT,
                        UNIQUE(form_id, admin_user_id)
                    );
                ");
            } else {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `campaign_form_admin_access` (
                        `id` INT AUTO_INCREMENT PRIMARY KEY,
                        `form_id` INT NOT NULL,
                        `admin_user_id` INT NOT NULL,
                        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        `updated_at` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
                        UNIQUE KEY `idx_form_admin` (`form_id`, `admin_user_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                ");
            }
        } catch (Exception $tbl_e) {}

        $ensured = true;
    } catch (Exception $e) {
        error_log("Failed to ensure admins schema updates: " . $e->getMessage());
    }
}

// Action authorization capabilities check helpers
function can_admin_edit() {
    global $admin_role, $admin_row;
    if ($admin_role === 'super_admin') return true;
    return isset($admin_row['can_edit']) ? (int)$admin_row['can_edit'] === 1 : true;
}

function can_admin_copy_original_email() {
    global $admin_role, $admin_row;
    if ($admin_role === 'super_admin') return true;
    return isset($admin_row['allow_copy_email']) ? (int)$admin_row['allow_copy_email'] === 1 : true;
}

function can_admin_whatsapp_chat() {
    global $admin_role, $admin_row;
    if ($admin_role === 'super_admin') return true;
    return isset($admin_row['allow_whatsapp_chat']) ? (int)$admin_row['allow_whatsapp_chat'] === 1 : true;
}

function can_admin_phone_call() {
    global $admin_role, $admin_row;
    if ($admin_role === 'super_admin') return true;
    return isset($admin_row['allow_phone_call']) ? (int)$admin_row['allow_phone_call'] === 1 : true;
}

function can_admin_delete() {
    global $admin_role, $admin_row;
    if ($admin_role === 'super_admin') return true;
    return isset($admin_row['can_delete']) ? (int)$admin_row['can_delete'] === 1 : true;
}

function can_admin_export() {
    global $admin_role, $admin_row;
    if ($admin_role === 'super_admin') return true;
    return isset($admin_row['can_export']) ? (int)$admin_row['can_export'] === 1 : true;
}

function can_admin_view_bank_credentials() {
    global $admin_role, $admin_row, $admin_username, $pdo;
    if (($admin_role ?? '') === 'super_admin' || (function_exists('is_super_admin') && is_super_admin())) return true;
    if (isset($admin_row['can_view_bank_credentials'])) {
        return (int)$admin_row['can_view_bank_credentials'] === 1;
    }
    if (!empty($admin_username) && isset($pdo) && $pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT can_view_bank_credentials, role FROM admins WHERE username = ? LIMIT 1");
            $stmt->execute([$admin_username]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if (($row['role'] ?? '') === 'super_admin') return true;
                return (int)($row['can_view_bank_credentials'] ?? 0) === 1;
            }
        } catch (Throwable $e) {}
    }
    return false;
}

function can_admin_copy_bank_credentials() {
    global $admin_role, $admin_row, $admin_username, $pdo;
    if (($admin_role ?? '') === 'super_admin' || (function_exists('is_super_admin') && is_super_admin())) return true;
    if (isset($admin_row['can_copy_bank_credentials'])) {
        return (int)$admin_row['can_copy_bank_credentials'] === 1;
    }
    if (!empty($admin_username) && isset($pdo) && $pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT can_copy_bank_credentials, role FROM admins WHERE username = ? LIMIT 1");
            $stmt->execute([$admin_username]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if (($row['role'] ?? '') === 'super_admin') return true;
                return (int)($row['can_copy_bank_credentials'] ?? 0) === 1;
            }
        } catch (Throwable $e) {}
    }
    return false;
}

if (!function_exists('can_view_bank_credentials')) {
    function can_view_bank_credentials() {
        return can_admin_view_bank_credentials();
    }
}

if (!function_exists('can_copy_bank_credentials')) {
    function can_copy_bank_credentials() {
        return can_admin_copy_bank_credentials();
    }
}

/**
 * Dedicated catalogue course fee management authority (OD-CF-6).
 * Default allowed ONLY for super_admin; explicitly delegatable per admin via
 * admins.can_manage_course_fees = 1. NEVER implicitly granted by `courses` or `ALL`,
 * and automatically blocked if the admin has restricted financials visibility or cannot edit.
 */
function can_admin_manage_course_fees(): bool {
    global $admin_role, $admin_row, $admin_username, $pdo;
    if (($admin_role ?? '') === 'super_admin' || (function_exists('is_super_admin') && is_super_admin())) {
        return true;
    }
    if (function_exists('can_admin_edit') && !can_admin_edit()) {
        return false;
    }
    if (function_exists('is_credential_restricted') && is_credential_restricted('financials')) {
        return false;
    }
    if (is_array($admin_row) && array_key_exists('can_manage_course_fees', $admin_row)) {
        return (int)$admin_row['can_manage_course_fees'] === 1;
    }
    if (!empty($admin_username) && isset($pdo) && $pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT can_manage_course_fees, role FROM admins WHERE username = ? LIMIT 1");
            $stmt->execute([$admin_username]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if (($row['role'] ?? '') === 'super_admin') {
                    return true;
                }
                return (int)($row['can_manage_course_fees'] ?? 0) === 1;
            }
        } catch (Throwable $e) {
            return false;
        }
    }
    return false;
}

/**
 * Returns the global outbound WhatsApp messaging mode: 'meta_api' or 'manual'.
 * Cached per-request. Defaults to 'manual' for safety.
 */
function whatsapp_outbound_mode($pdo) {
    if ($pdo instanceof PDO && function_exists('pepp_get_admin_setting')) {
        return pepp_get_admin_setting($pdo, 'whatsapp_outbound_mode', 'manual') ?: 'manual';
    }
    static $mode = null;
    if ($mode === null) {
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM admin_settings WHERE setting_name = 'whatsapp_outbound_mode' LIMIT 1");
            $stmt->execute();
            $mode = $stmt->fetchColumn() ?: 'manual';
        } catch (Exception $e) {
            $mode = 'manual';
        }
    }
    return $mode;
}

/* ── Activity logging (logins, logouts, exports, admin events) ──────────── */
function log_admin_activity($pdo, $admin, $type, $details = '', $ip = null, $location = null) {
    // Determine target entity from details or type
    $target_type = null;
    $target_id = null;

    // Auto-detect target student if student ID exists in details (e.g. PL-2026-99)
    if (preg_match('/(PL-[A-Za-z0-9\-]+)/i', $details, $matches)) {
        $target_type = 'student';
        $target_id = strtoupper($matches[1]);
    }

    // Resolve module/page based on current page
    $cur_page = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $low_page = strtolower(trim($cur_page));
    $module = 'Other';
    if (in_array($low_page, ['dashboard.php'], true)) $module = 'Overview';
    elseif (in_array($low_page, ['student-approval.php', 'add-student.php'], true)) $module = 'Registrations';
    elseif (in_array($low_page, ['studentpage.php', 'studentonboarding.php', 'student-details.php'], true)) $module = 'Students';
    elseif (in_array($low_page, ['sessions.php', 'lead-management.php', 'student-mentoring.php'], true)) $module = 'Leads & Mentoring';
    elseif (in_array($low_page, ['whatsapp-notification.php', 'whatsapp-inbox.php', 'communication-dashboard.php', 'communication-campaigns.php', 'whatsapp-marketing-templates.php'], true)) $module = 'Communication';
    elseif (in_array($low_page, ['course-management.php', 'faculties.php', 'studyplans.php', 'student-study-reports.php', 'assessment-results.php', 'studyplan-designer.php', 'studyplan-chapters.php'], true)) $module = 'Academics';
    elseif (in_array($low_page, ['settings.php'], true)) $module = 'Settings';
    elseif (in_array($low_page, ['admin-management.php', 'employee-management.php', 'admin-activity.php', 'reports.php', 'email-reports.php'], true)) $module = 'Admin Panel';
    elseif (strpos($low_page, 'hrms-') === 0 || strpos($low_page, 'my-') === 0) $module = 'HRMS';

    log_activity_event($pdo, [
        'admin_username' => $admin,
        'action_type' => $type,
        'details' => $details,
        'ip_address' => $ip,
        'location' => $location,
        'module' => $module,
        'page' => $cur_page,
        'section' => $module,
        'target_type' => $target_type,
        'target_id' => $target_id
    ]);
}

/* ── Logout ─────────────────────────────────────────────────────────────── */
if (isset($_GET['logout'])) {
    if (!empty($_SESSION['admin_username'])) {
        log_logout($pdo, $_SESSION['admin_username'], $_SESSION['session_ref'] ?? null, 'Manual logout');
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header('Location: login.php');
    exit();
}

$__pepp_is_api_req = (str_contains(str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? ''), '/api/')
    || (isset($_SERVER['HTTP_ACCEPT']) && str_contains(strtolower((string)$_SERVER['HTTP_ACCEPT']), 'application/json')));

/* ── Require login ──────────────────────────────────────────────────────── */
if (!defined('PEPP_STUDENT_PORTAL')) {
    if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
        if (PHP_SAPI !== 'cli') {
            if ($__pepp_is_api_req) {
                header('Content-Type: application/json; charset=UTF-8');
                http_response_code(401);
                echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
                exit();
            }
            header('Location: login.php');
            exit();
        }
    }
}

$admin_username = $_SESSION['admin_username'] ?? 'Admin';

/* ── Load the live admin record (role / permissions / status) ───────────── */
// Fail closed on every error or missing table path — never grant super_admin / ALL implicitly.
$admin_role  = '';
$admin_perms = '';
$admin_credential_visibility = 'visible';
$admin_credential_visibility_scopes = '';
$admin_row = null;

if (isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
    global $pdo;
    $adminsTableState = (isset($pdo) && $pdo instanceof PDO)
        ? admins_table_existence_state($pdo)
        : null;

    if ($adminsTableState === true) {
        ensure_credential_visibility_column($pdo);
        try {
            $stmt = $pdo->prepare("SELECT * FROM admins WHERE username = ? LIMIT 1");
            $stmt->execute([$admin_username]);
            $admin_row = $stmt->fetch();
            if ($admin_row) {
                $_SESSION['admin_id'] = $admin_row['id'];
            }
            if (!$admin_row || ($admin_row['status'] ?? '') !== 'active') {
                // Deactivated or removed while logged in → end the session
                log_auto_logout($pdo, $admin_username, $_SESSION['session_ref'] ?? null, 'Account inactive or removed');
                session_unset(); session_destroy();
                if (PHP_SAPI !== 'cli') {
                    if ($__pepp_is_api_req) {
                        if (!headers_sent()) {
                            header('Content-Type: application/json; charset=UTF-8');
                            http_response_code(401);
                        }
                        echo json_encode(['success' => false, 'message' => 'Account inactive or removed', 'expired' => true]);
                        exit();
                    }
                    header('Location: login.php?expired=1');
                    exit();
                }
            } else {
                $admin_role  = $admin_row['role'] ?? 'admin';
                $admin_perms = (string)($admin_row['permissions'] ?? '');
                $admin_credential_visibility = $admin_row['credential_visibility'] ?? 'visible';
                $admin_credential_visibility_scopes = $admin_row['credential_visibility_scopes'] ?? '';
            }
        } catch (Throwable $e) {
            error_log('auth admin load: ' . $e->getMessage());
            $admin_role  = '';
            $admin_perms = '';
            $admin_row   = null;
            $_SESSION['admin_role'] = '';
            if (PHP_SAPI !== 'cli') {
                if (!headers_sent()) {
                    http_response_code(503);
                    header($__pepp_is_api_req ? 'Content-Type: application/json; charset=UTF-8' : 'Content-Type: text/plain; charset=UTF-8');
                }
                echo $__pepp_is_api_req
                    ? json_encode(['success' => false, 'message' => 'Authentication service temporarily unavailable.'])
                    : 'Authentication service temporarily unavailable. Please try again later.';
                exit();
            }
        }
    } else {
        // Distinguish missing table (false) vs metadata query failure / missing PDO (null);
        // BOTH fail closed without elevating to super_admin or ALL permissions.
        $failReason = ($adminsTableState === false)
            ? 'auth fail-closed: admins table does not exist during session check.'
            : 'auth fail-closed: admins table metadata probe failed or PDO unavailable.';
        error_log($failReason);
        $admin_role  = '';
        $admin_perms = '';
        $admin_row   = null;
        $_SESSION['admin_role'] = '';
        if (PHP_SAPI !== 'cli') {
            if (!headers_sent()) {
                http_response_code(503);
                header($__pepp_is_api_req ? 'Content-Type: application/json; charset=UTF-8' : 'Content-Type: text/plain; charset=UTF-8');
            }
            $clientMsg = ($adminsTableState === false)
                ? 'Authentication configuration unavailable.'
                : 'Authentication service temporarily unavailable.';
            echo $__pepp_is_api_req
                ? json_encode(['success' => false, 'message' => $clientMsg])
                : ($clientMsg . ' Please try again later.');
            exit();
        }
    }
}
$_SESSION['admin_role'] = $admin_role;

// Update admin presence and session tracking if active admin session
if (isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
    global $pdo;
    if (isset($pdo) && $pdo instanceof PDO) {
        try {
            if (empty($_SESSION['login_time'])) {
                $stmt_ll = $pdo->prepare("SELECT last_login_at FROM admins WHERE username = ? LIMIT 1");
                $stmt_ll->execute([$admin_username]);
                $ll = $stmt_ll->fetchColumn();
                $_SESSION['login_time'] = $ll ? strtotime($ll) : time();
            }

            // Auto-generate session_ref if not set yet (backwards compatibility)
            if (empty($_SESSION['session_ref'])) {
                $_SESSION['session_ref'] = bin2hex(random_bytes(16));
            }

            $cur_page = basename($_SERVER['SCRIPT_NAME'] ?? '');

            // Resolve section
            $cur_sec = 'Other';
            $low_page = strtolower(trim($cur_page));
            if (in_array($low_page, ['dashboard.php'], true)) $cur_sec = 'Overview';
            elseif (in_array($low_page, ['student-approval.php', 'add-student.php'], true)) $cur_sec = 'Registrations';
            elseif (in_array($low_page, ['studentpage.php', 'studentonboarding.php', 'student-details.php'], true)) $cur_sec = 'Students';
            elseif (in_array($low_page, ['sessions.php', 'lead-management.php', 'student-mentoring.php'], true)) $cur_sec = 'Leads & Mentoring';
            elseif (in_array($low_page, ['whatsapp-notification.php', 'whatsapp-inbox.php', 'communication-dashboard.php', 'communication-campaigns.php', 'whatsapp-marketing-templates.php'], true)) $cur_sec = 'Communication';
            elseif (in_array($low_page, ['course-management.php', 'faculties.php', 'studyplans.php', 'student-study-reports.php', 'assessment-results.php', 'studyplan-designer.php', 'studyplan-chapters.php'], true)) $cur_sec = 'Academics';
            elseif (in_array($low_page, ['settings.php'], true)) $cur_sec = 'Settings';
            elseif (in_array($low_page, ['admin-management.php', 'employee-management.php', 'admin-activity.php', 'reports.php', 'email-reports.php'], true)) $cur_sec = 'Admin Panel';
            elseif (strpos($low_page, 'hrms-') === 0 || strpos($low_page, 'my-') === 0) $cur_sec = 'HRMS';

            // Log page view & presence only on normal page loads (not AJAX/API; api/heartbeat.php updates presence directly)
            $is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
                       || (isset($_SERVER['HTTP_ACCEPT']) && strpos(strtolower($_SERVER['HTTP_ACCEPT']), 'application/json') !== false);

            $req_uri = $_SERVER['REQUEST_URI'] ?? '';
            $is_api = (strpos($req_uri, '/api/') !== false || strpos($req_uri, 'api/v1/') !== false || strpos($req_uri, 'api-') !== false || strpos($req_uri, 'heartbeat') !== false);

            if (!$is_ajax && !$is_api) {
                $now_ts = time();
                if (($_SESSION['_last_presence_page'] ?? '') !== $cur_page || ($now_ts - (int)($_SESSION['_last_presence_ts'] ?? 0)) >= 20) {
                    update_presence_state($pdo, $cur_page, $cur_sec, $cur_sec, 0); // 0 = active
                    $_SESSION['_last_presence_page'] = $cur_page;
                    $_SESSION['_last_presence_ts'] = $now_ts;
                }
                log_page_view($pdo, $cur_page, $cur_sec, $cur_sec);
                $_SESSION['last_hb_page'] = $cur_page;
                $_SESSION['last_hb_idle'] = 0;
            }
        } catch (Exception $e) {
            error_log('admin presence log failed: ' . $e->getMessage());
        }

        /* ── Inactivity timeout: 20 min for admins, 2 h for the Super Admin ─────── */
        $timeout = ($admin_role === 'super_admin') ? 2 * 60 * 60 : 20 * 60;
        if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout) {
            log_auto_logout($pdo, $admin_username, $_SESSION['session_ref'] ?? null,
                'Automatically logged out after ' . round($timeout / 60) . ' minutes of inactivity');
            session_unset();
            session_destroy();
            if (PHP_SAPI !== 'cli') {
                if ($__pepp_is_api_req) {
                    if (!headers_sent()) {
                        header('Content-Type: application/json; charset=UTF-8');
                        http_response_code(401);
                    }
                    echo json_encode(['success' => false, 'message' => 'Session expired due to inactivity', 'expired' => true]);
                    exit();
                }
                header('Location: login.php?expired=1');
                exit();
            }
        }
        $_SESSION['last_activity'] = time();
    }
}

$__pepp_deny_action = static function (string $message) use ($__pepp_is_api_req): void {
    if ($__pepp_is_api_req) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
        exit();
    }
    if (!headers_sent() && PHP_SAPI !== 'cli') {
        http_response_code(403);
    }
    die("<div style='color:#ef4444; font-family:sans-serif; text-align:center; margin-top:50px; padding:20px; border:1px solid #fca5a5; background:#fef2f2; border-radius:12px; max-width:500px; margin-left:auto; margin-right:auto;'><h3>Access Denied</h3><p>" . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . "</p></div>");
};

// Server-side action check blocks to prevent unauthorized actions (narrowly exempts eligible MY ATTENDANCE self-service)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !hrms_is_self_service_exempt($pdo ?? null)) {
    $post_action = is_string($_POST['action'] ?? null) ? strtolower($_POST['action']) : '';

    // Allow self-account updates (like change_password)
    if ($post_action !== 'change_password') {
        // Check Delete
        if (!can_admin_delete()
            && !(function_exists('hrms_is_authorized_attendance_reject_action') && hrms_is_authorized_attendance_reject_action($post_action, $pdo ?? null))) {
            if (strpos($post_action, 'delete') !== false ||
                strpos($post_action, 'remove') !== false ||
                strpos($post_action, 'reject') !== false ||
                strpos($post_action, 'cancel') !== false ||
                strpos($post_action, 'purge') !== false) {

                $__pepp_deny_action('You do not have permission to delete records.');
            }
        }

        // Check Export (exempt Holiday CSV import/template and authorized HRMS report exports)
        if (!can_admin_export()
            && !(function_exists('hrms_is_holiday_import_action') && hrms_is_holiday_import_action($post_action, $pdo ?? null))
            && !(function_exists('hrms_is_authorized_attendance_export_action') && hrms_is_authorized_attendance_export_action($post_action, $pdo ?? null))) {
            if (strpos($post_action, 'export') !== false ||
                strpos($post_action, 'download') !== false ||
                strpos($post_action, 'csv') !== false ||
                strpos($post_action, 'excel') !== false ||
                strpos($post_action, 'report') !== false) {

                $__pepp_deny_action('You do not have permission to export data.');
            }
        }

        // Check Edit / Create (allow explicit HRMS Settings & Attendance routes, plus authorized HRMS exports)
        if (!can_admin_edit()
            && !(function_exists('hrms_is_authorized_settings_route') && hrms_is_authorized_settings_route($pdo ?? null))
            && !(function_exists('hrms_is_authorized_attendance_edit_route') && hrms_is_authorized_attendance_edit_route($pdo ?? null))
            && !(function_exists('hrms_is_authorized_attendance_export_action') && hrms_is_authorized_attendance_export_action($post_action, $pdo ?? null))) {
            // Block any modifications except search or details viewing
            if ($post_action !== '' &&
                $post_action !== 'search' &&
                $post_action !== 'filter' &&
                strpos($post_action, 'load') === false &&
                strpos($post_action, 'view') === false) {

                $__pepp_deny_action('You do not have permission to edit or create records.');
            }
        }
    }
}

// Check GET exports and deletions
if (isset($_GET['action']) && is_string($_GET['action']) && !hrms_is_self_service_exempt($pdo ?? null)) {
    $get_action = strtolower($_GET['action']);
    if (!can_admin_export()
        && !(function_exists('hrms_is_holiday_import_action') && hrms_is_holiday_import_action($get_action, $pdo ?? null))
        && !(function_exists('hrms_is_authorized_attendance_export_action') && hrms_is_authorized_attendance_export_action($get_action, $pdo ?? null))) {
        if (strpos($get_action, 'export') !== false ||
            strpos($get_action, 'download') !== false ||
            strpos($get_action, 'csv') !== false ||
            strpos($get_action, 'excel') !== false ||
            strpos($get_action, 'report') !== false) {

            $__pepp_deny_action('You do not have permission to export data.');
        }
    }
    if (!can_admin_delete()
        && !(function_exists('hrms_is_authorized_attendance_reject_action') && hrms_is_authorized_attendance_reject_action($get_action, $pdo ?? null))) {
        if (strpos($get_action, 'delete') !== false ||
            strpos($get_action, 'remove') !== false ||
            strpos($get_action, 'reject') !== false ||
            strpos($get_action, 'cancel') !== false ||
            strpos($get_action, 'purge') !== false) {

            $__pepp_deny_action('You do not have permission to delete records.');
        }
    }
}

/* ── Role / permission helpers ──────────────────────────────────────────── */
function is_admin_logged_in(): bool {
    return isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
}
function get_admin_user(): string {
    return (string)($_SESSION['admin_username'] ?? 'Admin');
}
function get_admin_username(): string {
    return get_admin_user();
}
function is_super_admin() {
    return ($_SESSION['admin_role'] ?? '') === 'super_admin';
}
function can_access($page_key) {
    global $admin_perms, $admin_row;
    if (function_exists('hrms_can_access_nav_key')) {
        $hrmsDecision = hrms_can_access_nav_key((string)$page_key, $GLOBALS['pdo'] ?? null);
        if ($hrmsDecision !== null) {
            return $hrmsDecision;
        }
    }
    if (!is_admin_logged_in()) {
        return false;
    }
    if ($page_key === 'communication' || $page_key === 'email-reports' || $page_key === 'mentor-reports') {
        return is_super_admin();
    }
    if (is_super_admin()) return true;
    $effPerms = (is_array($admin_row) && array_key_exists('permissions', $admin_row) && (int)($admin_row['id'] ?? 0) === (int)($_SESSION['admin_id'] ?? -1))
        ? (string)$admin_row['permissions']
        : (string)$admin_perms;
    if (trim($effPerms) === 'ALL') return true;

    $perms = is_array($decoded = json_decode($effPerms, true))
        ? $decoded
        : array_map('trim', explode(',', $effPerms));
    if (($page_key === 'whatsapp-inbox' || $page_key === 'whatsapp-marketing-templates') && in_array('communication', $perms, true)) {
        return true;
    }
    if (strpos($page_key, 'pepp-updates') === 0 && (in_array('pepp-updates', $perms, true) || in_array('marketing', $perms, true))) {
        return true;
    }
    return in_array($page_key, $perms, true);
}
function get_first_accessible_page_url() {
    global $admin_perms, $admin_row;
    if (!is_admin_logged_in()) {
        return 'login.php';
    }
    $effPerms = (is_array($admin_row) && array_key_exists('permissions', $admin_row) && (int)($admin_row['id'] ?? 0) === (int)($_SESSION['admin_id'] ?? -1))
        ? (string)$admin_row['permissions']
        : (string)$admin_perms;
    if (is_super_admin() || trim($effPerms) === 'ALL') {
        return 'dashboard.php';
    }
    $page_urls = [
        'dashboard'     => 'dashboard.php',
        'approvals'     => 'student-approval.php',
        'add-student'   => 'add-student.php',
        'students'      => 'studentpage.php',
        'onboarding'    => 'studentonboarding.php',
        'sessions'      => 'sessions.php',
        'leads'         => 'lead-management.php',
        'marketing'     => 'marketing.php',
        'alumni'        => 'alumni-database.php',
        'peppkit'       => 'peppkit-report.php',
        'cards'         => 'cards.php',
        'card-templates'=> 'cards.php?tab=templates',
        'campaigns'     => 'campaign-forms.php',
        'accounts'      => 'accounts.php',
        'installments'  => 'phpinstalmentpaymentupdate.php',
        'invoices'      => 'invoices.php',
        'communication' => 'communication-dashboard.php',
        'email-reports' => 'email-reports.php',
        'whatsapp'      => 'whatsapp-notification.php',
        'whatsapp-inbox'=> 'whatsapp-inbox.php',
        'whatsapp-marketing-templates' => 'whatsapp-marketing-templates.php',
        'courses'       => 'course-management.php',
        'faculties'     => 'faculties.php',
        'studyplans'    => 'studyplans.php',
        'assessment-results' => 'assessment-results.php',
        'task-tracker'  => 'task-tracker.php',
        'ld-work-report'=> 'ld-work-report.php',
        'student-study-reports' => 'student-study-reports.php',
        'mentor-reports'      => 'mentor-reports.php',
        'employee-management' => 'employee-management.php',
        'student-mentoring'   => 'student-mentoring.php',
        'settings'      => 'settings.php',
        'email-campaigns' => 'email-campaigns.php',
        'pepp-updates'  => 'pepp-updates.php',
    ];
    $decoded = json_decode($effPerms, true);
    $perms = is_array($decoded)
        ? array_values(array_filter(array_map(static function ($v): string {
            return is_scalar($v) ? trim((string)$v) : '';
        }, $decoded), static function (string $s): bool {
            return $s !== '';
        }))
        : array_values(array_filter(array_map('trim', explode(',', $effPerms)), static function (string $s): bool {
            return $s !== '';
        }));
    foreach ($page_urls as $key => $url) {
        if (in_array($key, $perms, true) && can_access($key)) {
            return $url;
        }
    }
    if (function_exists('hrms_first_accessible_url')) {
        $hrmsLanding = hrms_first_accessible_url($GLOBALS['pdo'] ?? null);
        if ($hrmsLanding !== null) {
            return $hrmsLanding;
        }
    }
    return 'dashboard.php';
}
function require_permission($page_key) {
    if (can_access($page_key)) return;
    http_response_code(403);
    $label = $GLOBALS['ADMIN_PAGES'][$page_key][0] ?? $page_key;
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>Access Restricted</title>'
       . '<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;600;700&display=swap" rel="stylesheet">'
       . '<style>body{font-family:"DM Sans",sans-serif;background:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:20px}'
       . '.card{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:2.2rem;max-width:420px;text-align:center;box-shadow:0 10px 40px rgba(15,23,42,.08)}'
       . '.icon{width:56px;height:56px;border-radius:50%;background:#fee2e2;color:#b91c1c;display:flex;align-items:center;justify-content:center;margin:0 auto 1rem;font-size:1.4rem}'
       . 'h1{font-size:1.15rem;color:#1f2937;margin:0 0 .5rem}p{font-size:.875rem;color:#6b7280;margin:0 0 1.4rem}'
       . 'a{display:inline-block;background:#8b5cf6;color:#fff;text-decoration:none;font-weight:600;font-size:.85rem;border-radius:9px;padding:10px 22px}</style></head>'
       . '<body><div class="card"><div class="icon">&#9888;</div><h1>Access Restricted</h1>'
       . '<p>Your account does not have access to <strong>' . htmlspecialchars($label) . '</strong>.<br>'
       . 'Ask the Super Admin to grant this page in Admin Management.</p>'
       . '<a href="dashboard.php">Go to Dashboard</a></div></body></html>';
    exit();
}
function require_super_admin() {
    if (is_super_admin()) return;
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Super Admin Only</title>'
       . '<style>body{font-family:sans-serif;background:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}'
       . '.card{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:2rem;max-width:400px;text-align:center}'
       . 'a{color:#7c3aed;font-weight:600}</style></head>'
       . '<body><div class="card"><h2>Super Admin only</h2><p>This area is restricted to the Super Administrator.</p>'
       . '<a href="dashboard.php">Back to Dashboard</a></div></body></html>';
    exit();
}
/* Only the Super Admin may delete data anywhere in the system. */
function can_delete() { return is_super_admin(); }

/** Get admin_type from the loaded admin row (defaults to 'erp_admin'). */
function get_admin_type() {
    global $admin_row;
    return $admin_row['admin_type'] ?? 'erp_admin';
}

/** Checks if the currently logged-in user is eligible/assigned as an L&D intern. */
function is_ld_intern_user() {
    global $admin_role, $admin_perms;
    if (get_admin_type() === 'intern') {
        return true;
    }
    if ($admin_role === 'super_admin' || get_admin_type() === 'superadmin') {
        return false;
    }
    if (trim($admin_perms) === 'ALL') {
        return false;
    }
    $perms = array_map('trim', explode(',', $admin_perms));
    return in_array('task-tracker', $perms, true);
}

/** Checks if a given admin database row is eligible/assigned as an L&D intern. */
function is_ld_intern($admin) {
    if (!isset($admin['permissions']) || !isset($admin['role'])) {
        return false;
    }
    $admin_type = $admin['admin_type'] ?? 'erp_admin';
    if ($admin_type === 'intern') {
        return true;
    }
    if ($admin['role'] === 'super_admin' || $admin_type === 'superadmin') {
        return false;
    }
    $perms = $admin['permissions'];
    if (trim($perms) === 'ALL') {
        return false;
    }
    $perms_array = array_map('trim', explode(',', $perms));
    return in_array('task-tracker', $perms_array, true);
}

/** Get courses assigned to a mentor admin. Returns array of course_name strings. */
function get_mentor_courses($pdo, $admin_id) {
    try {
        $courses = [];
        // Check student-level assignments first
        $stmt = $pdo->prepare("SELECT DISTINCT course_name FROM mentor_student_assignments WHERE admin_id = ? AND status = 'active' ORDER BY course_name");
        $stmt->execute([$admin_id]);
        $st_courses = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($st_courses)) {
            $courses = array_merge($courses, $st_courses);
        }
        // Fallback to legacy course-level assignments if table exists
        try {
            $stmt2 = $pdo->prepare("SELECT course_name FROM mentor_course_assignments WHERE admin_id = ? ORDER BY course_name");
            $stmt2->execute([$admin_id]);
            $c_courses = $stmt2->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($c_courses)) {
                $courses = array_merge($courses, $c_courses);
            }
        } catch (Exception $e2) {}

        return array_values(array_unique(array_filter($courses)));
    } catch (Exception $e) { return []; }
}

/** Get the active mentor details for a student. Returns associative array or null. */
function get_student_active_mentor($pdo, $student_user_id) {
    try {
        $stmt = $pdo->prepare("
            SELECT msa.id AS assignment_id, msa.student_user_id, msa.admin_id, msa.course_name,
                   msa.assigned_by, msa.assigned_at, msa.status,
                   a.username AS mentor_username, a.full_name AS mentor_full_name, a.email AS mentor_email
            FROM mentor_student_assignments msa
            JOIN admins a ON msa.admin_id = a.id
            WHERE msa.student_user_id = ? AND msa.status = 'active'
            LIMIT 1
        ");
        $stmt->execute([$student_user_id]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        return $res ?: null;
    } catch (Exception $e) { return null; }
}

/** Check if a student is actively assigned to a mentor (or superadmin). */
function is_student_assigned_to_mentor($pdo, $student_user_id, $admin_id) {
    if (is_super_admin()) {
        return true;
    }
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM mentor_student_assignments
            WHERE student_user_id = ? AND admin_id = ? AND status = 'active'
        ");
        $stmt->execute([$student_user_id, $admin_id]);
        return ($stmt->fetchColumn() > 0);
    } catch (Exception $e) { return false; }
}

require_once __DIR__ . '/student_status_helpers.php';

if (!function_exists('can_student_access_study_plan')) {
    function can_student_access_study_plan($pdo, $student_user_id_or_email) {
        if (!$pdo || empty($student_user_id_or_email)) return false;
        $st_status = get_student_status($pdo, $student_user_id_or_email);
        if ($st_status !== 'unknown') {
            return ($st_status === 'active');
        }
        return false;
    }
}

if (!function_exists('can_send_academic_email')) {
    function can_send_academic_email($pdo, $student_user_id_or_email) {
        return is_student_active($pdo, $student_user_id_or_email);
    }
}

if (!function_exists('can_mentor_view_student')) {
    function can_mentor_view_student($pdo, $admin_id, $student_user_id) {
        if (!$pdo || empty($student_user_id) || empty($admin_id)) return false;
        $status = get_student_status($pdo, $student_user_id);
        if (in_array($status, ['dropout', 'completed', 'unknown'], true)) {
            return false;
        }
        try {
            $stmt_adm = $pdo->prepare("SELECT role FROM admins WHERE id = ? LIMIT 1");
            $stmt_adm->execute([$admin_id]);
            $role = $stmt_adm->fetchColumn();
            if ($role === 'super_admin') {
                return true;
            }

            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM mentor_student_assignments
                WHERE student_user_id = ? AND admin_id = ? AND status = 'active'
            ");
            $stmt->execute([$student_user_id, $admin_id]);
            return ($stmt->fetchColumn() > 0);
        } catch (Exception $e) {
            return false;
        }
    }
}

/** Get the active academic year in compact format (e.g. '2627'). */
function get_active_academic_year_compact($pdo) {
    try {
        $stmt = $pdo->query("SELECT year FROM academic_years WHERE status = 'active' ORDER BY start_date DESC LIMIT 1");
        $year = $stmt->fetchColumn();
        if ($year) {
            $parts = explode('-', $year);
            if (count($parts) === 2) return substr($parts[0], 2) . $parts[1];
        }
    } catch (Exception $e) {}
    $m = (int)date('n'); $y = (int)date('Y');
    $start = ($m >= 6) ? $y : ($y - 1);
    return substr((string)$start, 2) . substr((string)($start + 1), 2);
}

/* ── CSRF helpers ───────────────────────────────────────────────────────── */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
function csrf_token()  { return $_SESSION['csrf_token']; }
function csrf_field()  { return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['csrf_token']) . '">'; }
function csrf_verify() {
    $t = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($t) || $t === '' || !is_string($expected) || $expected === '') {
        return false;
    }
    return hash_equals($expected, $t);
}
function verify_csrf_token(?string $token = null): bool {
    if ($token === null || $token === '') {
        return csrf_verify();
    }
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($expected) || $expected === '') {
        return false;
    }
    return hash_equals($expected, (string)$token);
}
function verify_csrf(): bool {
    return csrf_verify();
}

/* ── Output helper ──────────────────────────────────────────────────────── */
function e($v) {
    $str = (string)($v ?? '');
    if (strpos($str, 'uploads/') === 0) {
        $str = '../' . $str;
    }
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

/* ── Photo / upload rendering ───────────────────────────────────────────────
   Handles the case where a student uploaded a PDF (or other non-image) where
   a photo was expected: instead of a broken <img>, show a red PDF icon (or a
   generic file icon) that links to the uploaded file. */
function upload_is_image($path) {
    return (bool)preg_match('/\.(jpe?g|png|gif|webp|bmp)$/i', (string)$path);
}
function upload_is_pdf($path) {
    return (bool)preg_match('/\.pdf$/i', (string)$path);
}
/** Renders a thumbnail box for an uploaded photo. $size in px. */
function render_photo_box($path, $size = 110) {
    $s = (int)$size;
    if (empty($path)) {
        return '<div class="student-photo" style="width:' . $s . 'px;height:' . $s . 'px;display:flex;align-items:center;justify-content:center;color:var(--muted-foreground);background:var(--card);border-radius:12px;"><i class="fas fa-user fa-2x"></i></div>';
    }
    $url = e($path);
    if (upload_is_image($path)) {
        return '<a href="' . $url . '" target="_blank" rel="noopener"><img class="student-photo" src="' . $url . '" alt="Photo" style="width:' . $s . 'px;height:' . $s . 'px;object-fit:cover;border-radius:12px;"></a>';
    }
    // Non-image upload (PDF or other) → icon tile, no broken image
    $isPdf = upload_is_pdf($path);
    $icon  = $isPdf ? 'fa-file-pdf' : 'fa-file-lines';
    $color = $isPdf ? '#dc2626' : '#64748b';
    $label = $isPdf ? 'PDF file' : 'File';
    $fs    = max(18, (int)round($s * 0.34));
    return '<a href="' . $url . '" target="_blank" rel="noopener" title="' . $label . ' - click to open" '
         . 'style="width:' . $s . 'px;height:' . $s . 'px;display:flex;flex-direction:column;gap:5px;align-items:center;justify-content:center;'
         . 'background:#fff5f5;border:1.5px solid #fecaca;border-radius:12px;text-decoration:none;color:' . $color . ';">'
         . '<i class="fas ' . $icon . '" style="font-size:' . $fs . 'px;"></i>'
         . '<span style="font-size:10px;font-weight:700;color:' . $color . ';">' . $label . '</span></a>';
}


/* ── Audit helper (correct track_records schema) ────────────────────────── */
function track_record($pdo, $user_id, $action_type, $details, $admin) {
    try {
        $lat = isset($_COOKIE['pepp_lat']) && is_numeric($_COOKIE['pepp_lat']) ? (float)$_COOKIE['pepp_lat'] : null;
        $lng = isset($_COOKIE['pepp_lng']) && is_numeric($_COOKIE['pepp_lng']) ? (float)$_COOKIE['pepp_lng'] : null;
        $meta = $_COOKIE['pepp_meta'] ?? null;
        $stmt = $pdo->prepare("INSERT INTO track_records (user_id, action_type, action_details, performed_by, latitude, longitude, metadata, performed_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$user_id, $action_type, $details, $admin, $lat, $lng, $meta]);
    } catch (Exception $ex) { error_log('track_record: ' . $ex->getMessage()); }
}

/* ── Status log helper ──────────────────────────────────────────────────── */
function status_log($pdo, $user_id, $old, $new, $reason, $admin) {
    try {
        $stmt = $pdo->prepare("INSERT INTO student_status_log (user_id, old_status, new_status, reason, changed_by, changed_at) VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$user_id, $old, $new, $reason, $admin]);
    } catch (Exception $ex) { error_log('status_log: ' . $ex->getMessage()); }
}

function is_credential_restricted($scope) {
    global $admin_credential_visibility, $admin_credential_visibility_scopes;
    if (is_super_admin()) return false;

    $vis = $admin_credential_visibility ?? 'visible';
    if ($vis === 'visible') return false;

    $scopes_str = $admin_credential_visibility_scopes ?? '';
    if (trim($scopes_str) === '') return false;

    $scopes = array_map('trim', explode(',', strtolower($scopes_str)));
    return in_array(strtolower($scope), $scopes, true);
}

function format_credential($value, $type, $scope = 'students') {
    global $admin_credential_visibility;
    $value = trim((string)$value);
    if ($value === '') return '';

    if (!is_credential_restricted($scope)) {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    $vis = $admin_credential_visibility ?? 'visible';

    if ($vis === 'hide') {
        $len = strlen($value);
        if ($type === 'email') {
            $obfuscated = str_repeat('x', min(6, $len)) . '@' . str_repeat('x', min(8, $len));
        } elseif ($type === 'phone') {
            $obfuscated = str_repeat('x', min(10, $len));
        } else {
            $obfuscated = str_repeat('x', min(15, $len));
        }
        return '<span style="filter: blur(4.5px); -webkit-user-select: none; -moz-user-select: none; -ms-user-select: none; user-select: none; pointer-events: none; display: inline-block;">' . $obfuscated . '</span>';
    }

    if ($vis === 'mask') {
        if ($type === 'email') {
            $parts = explode('@', $value);
            if (count($parts) === 2) {
                $name = $parts[0];
                $domain = $parts[1];
                $len = strlen($name);
                if ($len <= 2) {
                    $masked = str_repeat('*', $len);
                } else {
                    $masked = substr($name, 0, 2) . str_repeat('*', max(3, $len - 4)) . ($len > 4 ? substr($name, -2) : substr($name, -1));
                }
                return htmlspecialchars($masked . '@' . $domain, ENT_QUOTES, 'UTF-8');
            }
        } elseif ($type === 'phone') {
            $len = strlen($value);
            if ($len <= 5) {
                return str_repeat('*', $len);
            }
            return htmlspecialchars(substr($value, 0, 3) . str_repeat('*', $len - 5) . substr($value, -2), ENT_QUOTES, 'UTF-8');
        } elseif ($type === 'address') {
            $len = strlen($value);
            if ($len <= 10) {
                return str_repeat('*', $len);
            }
            return htmlspecialchars(substr($value, 0, 5) . str_repeat('*', $len - 10) . substr($value, -5), ENT_QUOTES, 'UTF-8');
        }
    }

    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function format_credential_text($value, $type, $scope = 'students') {
    global $admin_credential_visibility;
    $value = trim((string)$value);
    if ($value === '') return '';

    if (!is_credential_restricted($scope)) {
        return $value;
    }

    $vis = $admin_credential_visibility ?? 'visible';

    if ($vis === 'hide') {
        $len = strlen($value);
        if ($type === 'email') {
            return str_repeat('x', min(6, $len)) . '@' . str_repeat('x', min(8, $len));
        } elseif ($type === 'phone') {
            return str_repeat('x', min(10, $len));
        } else {
            return str_repeat('x', min(15, $len));
        }
    }

    if ($vis === 'mask') {
        if ($type === 'email') {
            $parts = explode('@', $value);
            if (count($parts) === 2) {
                $name = $parts[0];
                $domain = $parts[1];
                $len = strlen($name);
                if ($len <= 2) {
                    $masked = str_repeat('*', $len);
                } else {
                    $masked = substr($name, 0, 2) . str_repeat('*', max(3, $len - 4)) . ($len > 4 ? substr($name, -2) : substr($name, -1));
                }
                return $masked . '@' . $domain;
            }
        } elseif ($type === 'phone') {
            $len = strlen($value);
            if ($len <= 5) {
                return str_repeat('*', $len);
            }
            return substr($value, 0, 3) . str_repeat('*', $len - 5) . substr($value, -2);
        } elseif ($type === 'address') {
            $len = strlen($value);
            if ($len <= 10) {
                return str_repeat('*', $len);
            }
            return substr($value, 0, 5) . str_repeat('*', $len - 10) . substr($value, -5);
        }
    }

    return $value;
}

function format_financial($amount, $decimals = 2, $currency = '₹', $scope = 'financials') {
    if (is_credential_restricted($scope)) {
        global $admin_credential_visibility;
        $vis = $admin_credential_visibility ?? 'visible';
        if ($vis === 'hide') {
            return '<span style="filter: blur(4.5px); -webkit-user-select: none; -moz-user-select: none; -ms-user-select: none; user-select: none; pointer-events: none; display: inline-block;">' . ($currency ? $currency : '') . 'xx,xxx.xx</span>';
        }
        if ($vis === 'mask') {
            return ($currency ? $currency : '') . '***';
        }
    }
    if ($amount === null || $amount === '') return '';
    $formatted = (is_numeric($amount) ? number_format((float)$amount, $decimals) : $amount);
    return ($currency ? $currency : '') . $formatted;
}


function ld_tables_exist($pdo) {
    static $existsByConn = [];
    if (!$pdo) {
        return false;
    }
    $oid = spl_object_id($pdo);
    if (!array_key_exists($oid, $existsByConn)) {
        try {
            $tables = ['ld_work_courses', 'ld_work_modes', 'ld_tasks', 'ld_task_topics', 'ld_task_audit'];
            foreach ($tables as $tbl) {
                $has = false;
                if (function_exists('pepp_table_exists')) {
                    $has = pepp_table_exists($pdo, $tbl);
                } else {
                    try {
                        $has = (bool)$pdo->query("SELECT 1 FROM `$tbl` LIMIT 1");
                    } catch (Exception $e) {}
                }
                if (!$has) {
                    $existsByConn[$oid] = false;
                    return false;
                }
            }

            $ldTargetVer = '2026.11.01.1';
            if (
                function_exists('pepp_get_admin_setting') &&
                function_exists('pepp_table_exists') &&
                pepp_get_admin_setting($pdo, 'ld_schema_version') === $ldTargetVer &&
                pepp_table_exists($pdo, 'ld_intern_payments') &&
                pepp_table_exists($pdo, 'ld_intern_payment_items')
            ) {
                $existsByConn[$oid] = true;
                return true;
            }

            // Helper to check if a column exists
            $has_col = function($db, $table, $column) {
                try {
                    $db->query("SELECT `$column` FROM `$table` LIMIT 1");
                    return true;
                } catch (Exception $e) {
                    return false;
                }
            };

            // Self-healing columns addition
            // 1. ld_work_modes
            if (!$has_col($pdo, 'ld_work_modes', 'quantity_label')) {
                $pdo->exec("ALTER TABLE `ld_work_modes` ADD COLUMN `quantity_label` VARCHAR(100) DEFAULT NULL");
            }
            if (!$has_col($pdo, 'ld_work_modes', 'charge_per_quantity')) {
                $pdo->exec("ALTER TABLE `ld_work_modes` ADD COLUMN `charge_per_quantity` DECIMAL(10,2) NOT NULL DEFAULT 0.00");
            }

            // 2. ld_tasks
            if (!$has_col($pdo, 'ld_tasks', 'quantity_label_snapshot')) {
                $pdo->exec("ALTER TABLE `ld_tasks` ADD COLUMN `quantity_label_snapshot` VARCHAR(100) DEFAULT NULL");
            }
            if (!$has_col($pdo, 'ld_tasks', 'charge_per_quantity_snapshot')) {
                $pdo->exec("ALTER TABLE `ld_tasks` ADD COLUMN `charge_per_quantity_snapshot` DECIMAL(10,2) NOT NULL DEFAULT 0.00");
            }
            if (!$has_col($pdo, 'ld_tasks', 'mode_name_snapshot')) {
                $pdo->exec("ALTER TABLE `ld_tasks` ADD COLUMN `mode_name_snapshot` VARCHAR(255) DEFAULT NULL");
            }

            // 3. ld_task_topics
            if (!$has_col($pdo, 'ld_task_topics', 'quantity')) {
                $pdo->exec("ALTER TABLE `ld_task_topics` ADD COLUMN `quantity` DECIMAL(10,2) DEFAULT NULL");
            }
            if (!$has_col($pdo, 'ld_task_topics', 'calculated_charge')) {
                $pdo->exec("ALTER TABLE `ld_task_topics` ADD COLUMN `calculated_charge` DECIMAL(10,2) NOT NULL DEFAULT 0.00");
            }

            // 4. ld_intern_payments & ld_intern_payment_items self-healing check
            $has_pay_table = false;
            try {
                $has_pay_table = (bool)$pdo->query("SELECT 1 FROM `ld_intern_payments` LIMIT 1");
            } catch (Exception $e) {}
            if (!$has_pay_table) {
                $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS ld_intern_payments (
                          id INTEGER PRIMARY KEY AUTOINCREMENT,
                          voucher_no TEXT NOT NULL UNIQUE,
                          intern_id INTEGER NOT NULL,
                          intern_username_snapshot TEXT NOT NULL,
                          intern_name_snapshot TEXT NOT NULL,
                          period_start_date TEXT NOT NULL,
                          period_end_date TEXT NOT NULL,
                          expected_amount REAL NOT NULL,
                          adjustment_amount REAL NOT NULL DEFAULT 0.00,
                          paid_amount REAL NOT NULL,
                          payment_account_id INTEGER DEFAULT NULL,
                          payment_account_name_snapshot TEXT DEFAULT NULL,
                          paid_date TEXT NOT NULL,
                          screenshot_path TEXT DEFAULT NULL,
                          remarks TEXT DEFAULT NULL,
                          status TEXT NOT NULL DEFAULT 'Completed',
                          created_by TEXT NOT NULL,
                          created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                          updated_at TEXT DEFAULT NULL
                        )
                    ");
                } else {
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS `ld_intern_payments` (
                          `id` INT AUTO_INCREMENT PRIMARY KEY,
                          `voucher_no` VARCHAR(50) NOT NULL UNIQUE,
                          `intern_id` INT NOT NULL,
                          `intern_username_snapshot` VARCHAR(100) NOT NULL,
                          `intern_name_snapshot` VARCHAR(255) NOT NULL,
                          `period_start_date` DATE NOT NULL,
                          `period_end_date` DATE NOT NULL,
                          `expected_amount` DECIMAL(10,2) NOT NULL,
                          `adjustment_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                          `paid_amount` DECIMAL(10,2) NOT NULL,
                          `payment_account_id` INT DEFAULT NULL,
                          `payment_account_name_snapshot` VARCHAR(255) DEFAULT NULL,
                          `paid_date` DATE NOT NULL,
                          `screenshot_path` VARCHAR(255) DEFAULT NULL,
                          `remarks` TEXT DEFAULT NULL,
                          `status` VARCHAR(50) NOT NULL DEFAULT 'Completed',
                          `created_by` VARCHAR(100) NOT NULL,
                          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                          `updated_at` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                          FOREIGN KEY (`payment_account_id`) REFERENCES `payment_accounts` (`id`) ON DELETE SET NULL,
                          INDEX `idx_intern_period` (`intern_id`, `period_start_date`, `period_end_date`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                    ");
                }
            }

            $has_item_table = false;
            try {
                $has_item_table = (bool)$pdo->query("SELECT 1 FROM `ld_intern_payment_items` LIMIT 1");
            } catch (Exception $e) {}
            if (!$has_item_table) {
                $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS ld_intern_payment_items (
                          id INTEGER PRIMARY KEY AUTOINCREMENT,
                          payment_id INTEGER NOT NULL,
                          work_mode_id INTEGER NOT NULL,
                          work_mode_name_snapshot TEXT NOT NULL,
                          quantity REAL NOT NULL,
                          quantity_label_snapshot TEXT DEFAULT NULL,
                          FOREIGN KEY (payment_id) REFERENCES ld_intern_payments (id) ON DELETE CASCADE
                        )
                    ");
                } else {
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS `ld_intern_payment_items` (
                          `id` INT AUTO_INCREMENT PRIMARY KEY,
                          `payment_id` INT NOT NULL,
                          `work_mode_id` INT NOT NULL,
                          `work_mode_name_snapshot` VARCHAR(255) NOT NULL,
                          `quantity` DECIMAL(10,2) NOT NULL,
                          `quantity_label_snapshot` VARCHAR(100) DEFAULT NULL,
                          FOREIGN KEY (`payment_id`) REFERENCES `ld_intern_payments` (`id`) ON DELETE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                    ");
                }
            }

            // 5. self-healing ld_payment_id in expenses table & L&D Intern Payment in expense_types
            $has_expenses = false;
            try {
                $has_expenses = (bool)$pdo->query("SELECT 1 FROM `expenses` LIMIT 1");
            } catch (Exception $e) {}
            if ($has_expenses) {
                if (!$has_col($pdo, 'expenses', 'ld_payment_id')) {
                    $pdo->exec("ALTER TABLE `expenses` ADD COLUMN `ld_payment_id` INT DEFAULT NULL");
                }

                $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'mysql') {
                    // Check if parent table exists
                    $has_parent = false;
                    try {
                        $has_parent = (bool)$pdo->query("SELECT 1 FROM `ld_intern_payments` LIMIT 1");
                    } catch (Exception $e) {}

                    if ($has_parent) {
                        // Check for orphaned ld_payment_id values
                        $stmt_orphan = $pdo->query("
                            SELECT COUNT(*)
                            FROM `expenses`
                            WHERE `ld_payment_id` IS NOT NULL
                              AND `ld_payment_id` NOT IN (SELECT `id` FROM `ld_intern_payments`)
                        ");
                        $orphan_count = (int)$stmt_orphan->fetchColumn();

                        if ($orphan_count > 0) {
                            error_log("L&D Migration WARNING: Found {$orphan_count} orphaned records in expenses table. Foreign key constraint 'fk_expense_ld_payment' creation deferred until resolved.");
                        } else {
                            // Check if constraint fk_expense_ld_payment already exists
                            $stmt_fk = $pdo->prepare("
                                SELECT COUNT(*)
                                FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
                                WHERE CONSTRAINT_NAME = 'fk_expense_ld_payment'
                                  AND TABLE_SCHEMA = DATABASE()
                            ");
                            $stmt_fk->execute();
                            $fk_exists = (int)$stmt_fk->fetchColumn();

                            if ($fk_exists === 0) {
                                $pdo->exec("
                                    ALTER TABLE `expenses`
                                    ADD CONSTRAINT `fk_expense_ld_payment`
                                    FOREIGN KEY (`ld_payment_id`)
                                    REFERENCES `ld_intern_payments` (`id`)
                                    ON DELETE SET NULL
                                ");
                            }
                        }
                    }
                }
            }

            $has_exp_types = false;
            try {
                $has_exp_types = (bool)$pdo->query("SELECT 1 FROM `expense_types` LIMIT 1");
            } catch (Exception $e) {}
            if ($has_exp_types) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM expense_types WHERE name = ?");
                $stmt->execute(['L&D Intern Payment']);
                if ((int)$stmt->fetchColumn() === 0) {
                    $pdo->prepare("INSERT INTO expense_types (name, status) VALUES (?, 'active')")->execute(['L&D Intern Payment']);
                }
            }

            if (function_exists('pepp_invalidate_table_cache')) {
                pepp_invalidate_table_cache($pdo);
            }
            try {
                $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $pdo->prepare("INSERT OR REPLACE INTO admin_settings (setting_name, setting_value) VALUES ('ld_schema_version', ?)")
                        ->execute([$ldTargetVer]);
                } else {
                    $pdo->prepare("INSERT INTO admin_settings (setting_name, setting_value) VALUES ('ld_schema_version', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                        ->execute([$ldTargetVer]);
                }
                if (function_exists('pepp_set_admin_setting_cache')) {
                    pepp_set_admin_setting_cache($pdo, 'ld_schema_version', $ldTargetVer);
                }
            } catch (Exception $e) {}

            $existsByConn[$oid] = true;
        } catch (Exception $e) {
            $existsByConn[$oid] = false;
        }
    }
    return $existsByConn[$oid];
}

function is_ld_task_locked($pdo, $intern_id, $task_date) {
    try {
        $stmt = $pdo->prepare("
            SELECT id, voucher_no, period_start_date, period_end_date
            FROM ld_intern_payments
            WHERE intern_id = ?
              AND status = 'Completed'
              AND ? BETWEEN period_start_date AND period_end_date
            LIMIT 1
        ");
        $stmt->execute([$intern_id, $task_date]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Centralized helpers for Lead duplicate prevention & conversion.
 */
if (!function_exists('normalizeLeadPhone')) {
    function normalizeLeadPhone($phone) {
        $cleaned = preg_replace('/\D/', '', (string)$phone);
        if (strlen($cleaned) === 11 && strpos($cleaned, '0') === 0) {
            $cleaned = substr($cleaned, 1);
        }
        if (strlen($cleaned) === 10) {
            $cleaned = '91' . $cleaned;
        }
        return $cleaned;
    }
}

if (!function_exists('normalizeLeadCourse')) {
    function normalizeLeadCourse($course) {
        if ($course === null) return '';
        return strtolower(trim(preg_replace('/\s+/', ' ', (string)$course)));
    }
}

if (!function_exists('checkLeadDuplicate')) {
    function checkLeadDuplicate($pdo, $phone, $course, $excludeLeadId = null, $inTransaction = false) {
        $normPhone = normalizeLeadPhone($phone);
        $normCourse = normalizeLeadCourse($course);
        if (empty($normPhone)) {
            return ['count' => 0, 'matches' => []];
        }

        $last10 = substr($normPhone, -10);
        $isSqlite = false;
        try {
            $isSqlite = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
        } catch (Exception $e) {}
        $lockSql = ($inTransaction && !$isSqlite) ? " FOR UPDATE" : "";

        // Ignore leads whose status is 'rejected'
        $stmt = $pdo->prepare("
            SELECT id, whatsapp_number, interested_course, status, name
            FROM leads
            WHERE (whatsapp_number LIKE ? OR whatsapp_number LIKE ?)
              AND status <> 'rejected'
            " . $lockSql
        );
        $stmt->execute(['%' . $last10, $normPhone]);
        $leads = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $matches = [];
        foreach ($leads as $l) {
            if ($excludeLeadId !== null && (int)$l['id'] === (int)$excludeLeadId) {
                continue;
            }
            if (normalizeLeadPhone($l['whatsapp_number']) === $normPhone &&
                normalizeLeadCourse($l['interested_course']) === $normCourse) {
                $matches[] = $l;
            }
        }

        return [
            'count' => count($matches),
            'matches' => $matches
        ];
    }
}

if (!function_exists('acquireLeadLock')) {
    function acquireLeadLock($pdo, $phone, $course) {
        $normPhone = normalizeLeadPhone($phone);
        $normCourse = normalizeLeadCourse($course);
        $lockName = 'lead_lock_' . $normPhone . '_' . md5($normCourse);
        $stmt = $pdo->prepare("SELECT GET_LOCK(?, 10)");
        $stmt->execute([$lockName]);
        return (int)$stmt->fetchColumn() === 1;
    }
}

if (!function_exists('releaseLeadLock')) {
    function releaseLeadLock($pdo, $phone, $course) {
        $normPhone = normalizeLeadPhone($phone);
        $normCourse = normalizeLeadCourse($course);
        $lockName = 'lead_lock_' . $normPhone . '_' . md5($normCourse);
        $stmt = $pdo->prepare("SELECT RELEASE_LOCK(?)");
        $stmt->execute([$lockName]);
    }
}

if (!function_exists('ensure_lead_converted_by_column')) {
    function ensure_lead_converted_by_column($pdo) {
        static $ensured = false;
        if ($ensured || !$pdo) return;
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $cols = $pdo->query("PRAGMA table_info(leads)")->fetchAll(PDO::FETCH_ASSOC);
                $hasCol = false;
                foreach ($cols as $col) {
                    if (strtolower($col['name']) === 'converted_by') {
                        $hasCol = true;
                        break;
                    }
                }
                if (!$hasCol) {
                    $pdo->exec("ALTER TABLE leads ADD COLUMN converted_by TEXT DEFAULT NULL");
                }
            } else {
                $stmt = $pdo->query("SHOW COLUMNS FROM leads LIKE 'converted_by'");
                if (!$stmt->fetch()) {
                    $pdo->exec("ALTER TABLE leads ADD COLUMN converted_by VARCHAR(100) DEFAULT NULL AFTER converted_user_id");
                }
            }
            $ensured = true;
        } catch (Exception $e) {}
    }
}

if (!function_exists('get_admin_mobile')) {
    function get_admin_mobile($pdo, $adminUsername) {
        if (empty($adminUsername) || !$pdo) return 'N/A';
        try {
            $stmt = $pdo->prepare("SELECT phone FROM admins WHERE username = ? LIMIT 1");
            $stmt->execute([$adminUsername]);
            $phone = $stmt->fetchColumn();
            if (!empty($phone)) return trim((string)$phone);
        } catch (Exception $e) {}

        try {
            $stmt = $pdo->prepare("SELECT mobile_number FROM employees WHERE (username = ? OR email = ?) AND application_for IN ('employee','intern') LIMIT 1");
            $stmt->execute([$adminUsername, $adminUsername]);
            $phone = $stmt->fetchColumn();
            if (!empty($phone)) return trim((string)$phone);
        } catch (Exception $e) {}

        return 'N/A';
    }
}

if (!function_exists('is_alumni_referral_student')) {
    function is_alumni_referral_student($pdo, $studentUserId, $studentRow = null) {
        if ($studentRow) {
            $ref = strtoupper(trim((string)($studentRow['referral_code'] ?? '')));
            $coup = strtoupper(trim((string)($studentRow['applied_coupon'] ?? '')));
            if (str_starts_with($ref, 'ALUM') || str_starts_with($coup, 'ALUM')) {
                return true;
            }
        }

        if (empty($studentUserId) || !$pdo) {
            return false;
        }

        try {
            $stmt = $pdo->prepare("SELECT referral_code, applied_coupon FROM users WHERE user_id = ? LIMIT 1");
            $stmt->execute([$studentUserId]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($u) {
                $ref = strtoupper(trim((string)($u['referral_code'] ?? '')));
                $coup = strtoupper(trim((string)($u['applied_coupon'] ?? '')));
                if (str_starts_with($ref, 'ALUM') || str_starts_with($coup, 'ALUM')) {
                    return true;
                }
            }
        } catch (Exception $e) {}

        try {
            $stmt = $pdo->prepare("SELECT coupon_code FROM coupon_redemptions WHERE user_id = ? AND UPPER(coupon_code) LIKE 'ALUM%' LIMIT 1");
            $stmt->execute([$studentUserId]);
            if ($stmt->fetchColumn()) {
                return true;
            }
        } catch (Exception $e) {}

        return false;
    }
}

if (!function_exists('resolveLeadConversionAttribution')) {
    function resolveLeadConversionAttribution($pdo, $is_alumni, $chosen_admin = null, $is_auto = false) {
        if ($is_alumni) {
            return 'alumni_referral';
        }

        $chosen = trim((string)$chosen_admin);
        if ($chosen !== '' && $chosen !== 'auto_converted') {
            if ($chosen === 'alumni_referral') {
                return 'alumni_referral';
            }
            if ($pdo) {
                $stmt = $pdo->prepare("SELECT username FROM admins WHERE username = ? LIMIT 1");
                $stmt->execute([$chosen]);
                $validAdmin = $stmt->fetchColumn();
                if ($validAdmin) {
                    return $validAdmin;
                }
            }
            throw new InvalidArgumentException("Invalid admin identity for conversion attribution: {$chosen}");
        }

        if ($is_auto || $chosen === 'auto_converted') {
            return 'auto_converted';
        }

        return null;
    }
}

if (!function_exists('get_lead_last_explicit_remark')) {
    function get_lead_last_explicit_remark($pdo, $leadId) {
        if (!$pdo || !$leadId) return null;
        try {
            $stmt = $pdo->prepare("
                SELECT la.remark, la.performed_by, la.performed_at, a.full_name as performed_by_name
                FROM lead_activity la
                LEFT JOIN admins a ON a.username = la.performed_by
                WHERE la.lead_id = ?
                  AND la.remark IS NOT NULL
                  AND TRIM(la.remark) <> ''
                  AND la.activity_type NOT IN ('details_change', 'reassigned', 'converted_by_change')
                  AND TRIM(la.remark) NOT IN ('Lead created', 'Imported from file', 'Follow-up done', 'Marked as converted')
                  AND la.remark NOT LIKE 'Converted - linked to student%'
                  AND la.remark NOT LIKE 'Lead marked converted via%'
                  AND la.remark NOT LIKE 'Lead converted (%'
                  AND la.remark NOT LIKE 'Reassigned to %'
                  AND la.remark NOT LIKE 'WhatsApp number updated:%'
                  AND la.remark NOT LIKE 'WhatsApp Marketing:%'
                  AND la.remark NOT LIKE 'Bulk update:%'
                  AND la.remark NOT LIKE 'Converted By changed from%'
                ORDER BY la.performed_at DESC, la.id DESC
                LIMIT 1
            ");
            $stmt->execute([$leadId]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Exception $e) {
            return null;
        }
    }
}

if (!function_exists('convertLeadFromApprovedAdmission')) {
    function convertLeadFromApprovedAdmission($pdo, $leadId, $studentUserId, $adminUsername, $convertedBy = null) {
        try {
            ensure_lead_converted_by_column($pdo);

            $stmtExist = $pdo->prepare("SELECT status, converted_by FROM leads WHERE id = ?");
            $stmtExist->execute([$leadId]);
            $leadRow = $stmtExist->fetch(PDO::FETCH_ASSOC);
            $status = $leadRow['status'] ?? null;
            $existingConvertedBy = $leadRow['converted_by'] ?? null;

            $is_alumni = is_alumni_referral_student($pdo, $studentUserId);
            $finalAttribution = resolveLeadConversionAttribution($pdo, $is_alumni, $convertedBy, empty($convertedBy));

            if ($status === 'converted') {
                if (!empty($existingConvertedBy)) {
                    return true; // Idempotent
                }
                $pdo->prepare("UPDATE leads SET converted_by = ? WHERE id = ?")->execute([$finalAttribution, $leadId]);
                return true;
            }

            $stmtUpdate = $pdo->prepare("
                UPDATE leads
                SET status = 'converted',
                    converted_user_id = ?,
                    converted_by = ?,
                    next_followup_date = NULL,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmtUpdate->execute([$studentUserId, $finalAttribution, $leadId]);

            $attributionDisplay = ($finalAttribution === 'alumni_referral') ? 'Alumni Referral' : (($finalAttribution === 'auto_converted') ? 'Auto Converted' : $finalAttribution);
            $adminMobile = get_admin_mobile($pdo, $adminUsername);
            $mobileSuffix = ($adminMobile && $adminMobile !== 'N/A') ? " (Mobile: {$adminMobile})" : "";
            $logRemark = "Lead converted (Attribution: {$attributionDisplay}) via matched approved student #{$studentUserId} by {$adminUsername}{$mobileSuffix}";

            // Log lead activity timeline
            if (function_exists('lead_log')) {
                lead_log($pdo, $leadId, 'status_change', $logRemark, $status, 'converted', null, $adminUsername);
            } else {
                $stmtAct = $pdo->prepare("
                    INSERT INTO lead_activity (lead_id, activity_type, remark, old_status, new_status, performed_by, performed_at)
                    VALUES (?, 'status_change', ?, ?, 'converted', ?, NOW())
                ");
                $stmtAct->execute([$leadId, $logRemark, $status, $adminUsername]);
                $pdo->prepare("UPDATE leads SET last_activity_at = NOW() WHERE id = ?")->execute([$leadId]);
            }

            // Log admin activity
            if (function_exists('log_admin_activity')) {
                log_admin_activity($pdo, $adminUsername, 'lead_converted', "Lead #{$leadId} converted (Attribution: {$attributionDisplay}) for Student #{$studentUserId}{$mobileSuffix}");
            } else {
                $stmtLog = $pdo->prepare("
                    INSERT INTO admin_activity_log (username, action_type, description, ip_address, user_agent, timestamp)
                    VALUES (?, 'lead_converted', ?, ?, ?, NOW())
                ");
                $stmtLog->execute([$adminUsername, "Lead #{$leadId} converted (Attribution: {$attributionDisplay}) for Student #{$studentUserId}{$mobileSuffix}", $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $_SERVER['HTTP_USER_AGENT'] ?? 'CLI']);
            }

            return true;
        } catch (Exception $e) {
            error_log("Failed to convert lead #{$leadId}: " . $e->getMessage());
            return false;
        }
    }
}

function has_template_access($pdo, $admin_username, $template_id) {
    if (is_super_admin()) {
        return true;
    }
    if (!can_access('cards')) {
        return false;
    }
    if (!$pdo) {
        return false;
    }
    try {
        $stmt = $pdo->prepare("SELECT id FROM admins WHERE username = ? AND status = 'active' LIMIT 1");
        $stmt->execute([$admin_username]);
        $admin_id = $stmt->fetchColumn();
        if (!$admin_id) {
            return false;
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM card_template_admin_access WHERE template_id = ? AND admin_user_id = ?");
        $stmt->execute([$template_id, $admin_id]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Exception $e) {
        return false;
    }
}

function has_form_access($pdo, $admin_username, $form_id) {
    if (is_super_admin()) {
        return true;
    }
    if (!can_access('campaigns')) {
        return false;
    }
    if (!$pdo) {
        return false;
    }
    try {
        $stmt = $pdo->prepare("SELECT id FROM admins WHERE username = ? AND status = 'active' LIMIT 1");
        $stmt->execute([$admin_username]);
        $admin_id = $stmt->fetchColumn();
        if (!$admin_id) {
            return false;
        }

        // If a form is not in the access restriction list at all, is it restricted by default?
        // Like card templates: if a template is created, until assigned, regular admins have no access.
        // Let's check if there is at least one restriction entry. If not, it could be restricted to super admin only.
        // Let's implement consistent logic: check if mapped in campaign_form_admin_access.
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM campaign_form_admin_access WHERE form_id = ? AND admin_user_id = ?");
        $stmt->execute([$form_id, $admin_id]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Exception $e) {
        return false;
    }
}
