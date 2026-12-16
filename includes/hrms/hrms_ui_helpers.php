<?php
/**
 * PEPP ERP — Shared HRMS UI Helpers
 *
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (!function_exists('hrms_e')) {
    function hrms_e($value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('hrms_json_attr')) {
    /**
     * Safely encode a structured payload for HTML `data-*` attributes without inline JS execution risk.
     */
    function hrms_json_attr($value): string {
        $json = json_encode($value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
        return hrms_e($json !== false ? $json : '{}');
    }
}

if (!function_exists('hrms_json_script')) {
    /**
     * Emit an inert `<script type="application/json">` payload safe against `</script>` breakout / stored XSS.
     */
    function hrms_json_script($value, string $id): string {
        $json = json_encode($value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
        return '<script type="application/json" id="' . hrms_e($id) . '">'
            . ($json !== false ? $json : '[]')
            . '</script>';
    }
}

if (!function_exists('hrms_set_flash')) {
    function hrms_set_flash(string $key, string $type, string $message): void {
        if (!isset($_SESSION['_hrms_flash']) || !is_array($_SESSION['_hrms_flash'])) {
            $_SESSION['_hrms_flash'] = [];
        }
        $_SESSION['_hrms_flash'][$key] = [
            'type'    => $type,
            'message' => $message,
        ];
    }
}

if (!function_exists('hrms_consume_flash')) {
    function hrms_consume_flash(string $key): array {
        $entry = $_SESSION['_hrms_flash'][$key] ?? null;
        unset($_SESSION['_hrms_flash'][$key]);
        if (!is_array($entry) || empty($entry['message'])) {
            return ['type' => '', 'message' => ''];
        }
        return [
            'type'    => (string)($entry['type'] ?? 'info'),
            'message' => (string)$entry['message'],
        ];
    }
}

if (!function_exists('hrms_redirect')) {
    function hrms_redirect(string $url): void {
        if (!headers_sent()) {
            header('Location: ' . $url);
        }
        exit();
    }
}

if (!function_exists('hrms_require_post_csrf')) {
    function hrms_require_post_csrf(): void {
        if (!function_exists('csrf_verify') || !csrf_verify()) {
            throw new RuntimeException('Invalid or expired CSRF security token. Please refresh and try again.', 403);
        }
    }
}

if (!function_exists('hrms_handle_ui_post_exception')) {
    /**
     * Handle UI POST exceptions safely: log technical PDO/system errors without exposing
     * raw SQL/SQLSTATE/path details, and propagate 4xx/5xx HTTP status codes (e.g. 403 CSRF).
     */
    function hrms_handle_ui_post_exception(Throwable $e): string {
        $code = (int)$e->getCode();
        $httpCode = 0;
        if ($e instanceof PDOException) {
            error_log('HRMS UI PDOException: ' . $e->getMessage());
            $httpCode = 500;
            $msg = 'A database error occurred while saving your changes. Please try again or contact an administrator.';
        } elseif (in_array($code, [403, 404, 409, 422, 429, 503], true)) {
            $httpCode = $code;
            $raw = $e->getMessage();
            if (stripos($raw, 'SQLSTATE') !== false || stripos($raw, 'PDOException') !== false) {
                error_log('HRMS UI exception DB leak guarded: ' . $raw);
                $msg = 'Unable to complete your request due to a server error. Please try again.';
            } else {
                $msg = $raw;
            }
        } else {
            $raw = $e->getMessage();
            if ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) {
                if (stripos($raw, 'SQLSTATE') !== false || stripos($raw, 'PDOException') !== false) {
                    error_log('HRMS UI runtime DB error: ' . $raw);
                    $httpCode = 500;
                    $msg = 'A database error occurred while saving your changes. Please try again.';
                } else {
                    $httpCode = ($code >= 400 && $code <= 599) ? $code : 422;
                    $msg = $raw;
                }
            } else {
                error_log('HRMS UI unexpected error (' . get_class($e) . '): ' . $raw);
                $httpCode = 500;
                $msg = 'An unexpected server error occurred while processing your request. Please try again.';
            }
        }
        if ($httpCode > 0 && !headers_sent()) {
            http_response_code($httpCode);
        }
        return $msg;
    }
}

if (!function_exists('hrms_render_flash_banner')) {
    function hrms_render_flash_banner(string $key, ?string $inlineError = null, ?string $inlineSuccess = null): void {
        $flash = hrms_consume_flash($key);
        $items = [];
        if (!empty($inlineError)) {
            $items[] = ['type' => 'err', 'message' => $inlineError];
        }
        if (!empty($inlineSuccess)) {
            $items[] = ['type' => 'ok', 'message' => $inlineSuccess];
        }
        if ($flash['message'] !== '') {
            $items[] = $flash;
        }
        foreach ($items as $it) {
            $t = $it['type'] ?? 'info';
            $cls = 'alert-info';
            $ico = 'fa-circle-info';
            if ($t === 'ok' || $t === 'success') {
                $cls = 'alert-success';
                $ico = 'fa-circle-check';
            } elseif ($t === 'err' || $t === 'error') {
                $cls = 'alert-error';
                $ico = 'fa-circle-exclamation';
            } elseif ($t === 'warn' || $t === 'warning') {
                $cls = 'alert-warn';
                $ico = 'fa-triangle-exclamation';
            }
            echo '<div class="alert ' . $cls . '" style="margin-bottom:14px;">'
               . '<i class="fas ' . $ico . '"></i>'
               . '<span>' . hrms_e($it['message']) . '</span>'
               . '</div>';
        }
    }
}

if (!function_exists('hrms_emp_status_badge')) {
    function hrms_emp_status_badge(string $status): string {
        $map = [
            'active'         => ['green',  'Active'],
            'probation'      => ['blue',   'Probation'],
            'contract'       => ['violet', 'Contract'],
            'notice_period'  => ['amber',  'Notice Period'],
            'on_leave'       => ['violet', 'On Leave'],
            'inactive'       => ['gray',   'Inactive'],
            'suspended'      => ['red',    'Suspended'],
            'terminated'     => ['red',    'Terminated'],
            'resigned'       => ['gray',   'Resigned'],
            'contract_ended' => ['amber',  'Contract Ended'],
            'completed'      => ['teal',   'Completed'],
        ];
        $meta = $map[$status] ?? ['gray', ucwords(str_replace('_', ' ', $status))];
        return '<span class="badge ' . $meta[0] . '">' . hrms_e($meta[1]) . '</span>';
    }
}

if (!function_exists('hrms_active_badge')) {
    function hrms_active_badge(string $status): string {
        if ($status === 'active') {
            return '<span class="badge green"><i class="fas fa-circle-check"></i> Active</span>';
        }
        return '<span class="badge gray"><i class="fas fa-circle-pause"></i> Inactive</span>';
    }
}

if (!function_exists('hrms_render_settings_subnav')) {
    function hrms_render_settings_subnav(string $active_page, PDO $pdo): void {
        static $cssEmitted = false;
        if (!$cssEmitted) {
            $cssEmitted = true;
            echo '<style>'
               . '.hrms-grid-2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;}'
               . '.hrms-grid-3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;}'
               . '.hrms-grid-4{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;}'
               . '.hrms-wo-rule-row{display:grid;grid-template-columns:1fr 1fr 1fr auto;gap:8px;align-items:end;margin-bottom:8px;}'
               . '.hrms-span-2{grid-column:span 2;}'
               . '.hrms-table-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch;}'
               . '@media (max-width:1024px){.hrms-grid-4,.hrms-grid-3{grid-template-columns:repeat(2,minmax(0,1fr));}}'
               . '@media (max-width:768px){.hrms-grid-4,.hrms-grid-3,.hrms-grid-2{grid-template-columns:1fr;}.hrms-wo-rule-row{grid-template-columns:1fr;}.hrms-span-2{grid-column:span 1;}}'
               . '</style>';
        }
        $catalog = function_exists('hrms_sidebar_catalog') ? hrms_sidebar_catalog() : [];
        $items = $catalog['attendance-settings']['items'] ?? [];
        if (empty($items)) {
            return;
        }
        echo '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;padding:10px 12px;background:var(--card);border:1px solid var(--border);border-radius:12px;">';
        foreach ($items as $key => $meta) {
            $perms = (array)($meta['perms'] ?? []);
            if (!empty($perms) && function_exists('can_hrms_any') && !can_hrms_any($perms, $pdo)) {
                continue;
            }
            $isActive = ($key === $active_page);
            $cls = $isActive ? 'btn btn-sm btn-primary' : 'btn btn-sm btn-outline';
            echo '<a href="' . hrms_e($meta['file']) . '" class="' . $cls . '">'
               . '<i class="' . hrms_e($meta['icon'] ?? 'fas fa-cog') . '"></i> '
               . hrms_e($meta['label'] ?? $key)
               . '</a>';
        }
        echo '</div>';
    }
}

if (!function_exists('hrms_format_minutes_hhmm')) {
    function hrms_format_minutes_hhmm(int $minutes): string {
        $minutes = max(0, $minutes);
        $hrs = (int)floor($minutes / 60);
        $mins = $minutes % 60;
        return sprintf('%dh %02dm', $hrs, $mins);
    }
}

if (!function_exists('hrms_attendance_status_badge')) {
    function hrms_attendance_status_badge(string $status, int $isLate = 0, int $isRegularized = 0): string {
        $map = [
            'present'     => ['green',  'Present'],
            'half_day'    => ['amber',  'Half Day'],
            'absent'      => ['red',    'Absent'],
            'on_leave'    => ['violet', 'On Leave'],
            'half_leave'  => ['violet', 'Half Leave'],
            'weekly_off'  => ['gray',   'Weekly Off'],
            'holiday'     => ['blue',   'Holiday'],
            'incomplete'  => ['amber',  'Incomplete'],
        ];
        $meta = $map[$status] ?? ['gray', ucwords(str_replace('_', ' ', $status))];
        $html = '<span class="badge ' . $meta[0] . '">' . hrms_e($meta[1]) . '</span>';
        if ($isLate === 1 && in_array($status, ['present', 'half_day', 'incomplete'], true)) {
            $html .= ' <span class="badge red" title="Arrived past shift grace period">Late</span>';
        }
        if ($isRegularized === 1) {
            $html .= ' <span class="badge teal" title="Updated via approved regularization">Regularized</span>';
        }
        return $html;
    }
}

if (!function_exists('hrms_render_phase3_not_migrated_notice')) {
    function hrms_render_phase3_not_migrated_notice(string $page_title, string $active_page): void {
        global $pdo, $admin_username, $admin_role, $admin_perms, $admin_row;
        if (!($pdo instanceof PDO)) {
            if (!headers_sent() && PHP_SAPI !== 'cli') {
                http_response_code(503);
            }
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . hrms_e($page_title) . '</title></head>'
               . '<body style="font-family:sans-serif;padding:24px;"><h2>HRMS Daily Attendance Schema (Migration #71) Not Installed Yet</h2>'
               . '<p>Database connection unavailable or Migration #71 has not been applied for <strong>' . hrms_e($page_title) . '</strong>.</p>'
               . '</body></html>';
            return;
        }
        $page_sub = 'Migration #71 Required';
        include dirname(__DIR__) . '/admin_nav.php';
        echo '<div class="alert alert-warn" style="margin-top:8px;">'
           . '<i class="fas fa-database"></i>'
           . '<div><strong>HRMS Daily Attendance Schema (Migration #71) Not Installed Yet</strong><br>'
           . 'Please review and run <code>database-update-71-hrms-daily-attendance.sql</code> manually via phpMyAdmin or MySQL CLI before opening <strong>' . hrms_e($page_title) . '</strong>.'
           . '</div></div>';
        include dirname(__DIR__) . '/admin_footer.php';
        if (PHP_SAPI !== 'cli') {
            exit();
        }
    }
}
