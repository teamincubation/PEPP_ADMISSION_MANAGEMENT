<?php
/**
 * PEPP ERP — HRMS Wave 2A Leave Workflow, Validation, Attachment & Approval Service
 *
 * Implements Owner Policy Decisions:
 *  - OD-W2A-1: Retain pending_reserved & active day reservations on `returned`; atomic delta on resubmit;
 *              immediate release on cancel/reject; duplicate reservation/release/consumption blocked.
 *  - OD-W2A-2: Sandwich Rule OFF — excludes employee's configured weekly offs & active holidays;
 *              zero hardcoded weekends; rejects 0.00-day requests.
 *  - OD-W2A-3: Server-calculated Paid + LWP split with mandatory explicit employee consent & in-TX
 *              concurrent drift revalidation; preserves exact day-level Paid vs LWP split.
 *  - OD-W2A-4: Strict self-approval, self-return, self-rejection, and self-revocation prevention
 *              for EVERY account including Super Admin; surfaces missing independent approver safely.
 *
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

require_once __DIR__ . '/hrms_auth.php';
require_once __DIR__ . '/hrms_attendance_service.php';
require_once __DIR__ . '/hrms_leave_balance_service.php';
require_once __DIR__ . '/hrms_notification_service.php';

if (!function_exists('hrms_leave_status_catalog')) {
    function hrms_leave_status_catalog(): array {
        return [
            'pending'   => ['label' => 'Pending Approval',       'badge' => 'amber'],
            'returned'  => ['label' => 'Returned for Correction', 'badge' => 'blue'],
            'approved'  => ['label' => 'Approved',               'badge' => 'green'],
            'rejected'  => ['label' => 'Rejected',               'badge' => 'red'],
            'cancelled' => ['label' => 'Cancelled',              'badge' => 'gray'],
            'revoked'   => ['label' => 'Revoked',                'badge' => 'gray'],
        ];
    }
}

if (!function_exists('hrms_leave_day_portion_catalog')) {
    function hrms_leave_day_portion_catalog(): array {
        return [
            'full'        => 'Full Day',
            'first_half'  => 'First Half (Morning)',
            'second_half' => 'Second Half (Afternoon)',
        ];
    }
}

if (!function_exists('hrms_leave_attachment_storage_dir')) {
    /**
     * Resolve supporting attachment directory (prefers optional off-webroot constant PEPP_HRMS_LEAVE_DOCS_DIR,
     * defaulting to protected `uploads/hrms_leave_docs/` guarded by .htaccess deny-all).
     */
    function hrms_leave_attachment_storage_dir(): string {
        if (defined('PEPP_HRMS_LEAVE_DOCS_DIR') && is_string(PEPP_HRMS_LEAVE_DOCS_DIR) && trim(PEPP_HRMS_LEAVE_DOCS_DIR) !== '') {
            return rtrim(PEPP_HRMS_LEAVE_DOCS_DIR, "/\\");
        }
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'hrms_leave_docs';
    }
}

if (!function_exists('hrms_leave_max_attachment_bytes')) {
    function hrms_leave_max_attachment_bytes(): int {
        return 5 * 1024 * 1024; // 5 MB
    }
}

if (!function_exists('hrms_leave_validate_and_store_attachment')) {
    /**
     * Validate supporting document upload strictly (size, double-extension check, extension allowlist,
     * finfo MIME sniffing, magic-byte file signature match) and store under an opaque randomized name.
     * Returns metadata array or null when no file was uploaded.
     */
    function hrms_leave_validate_and_store_attachment(?array $file, int $employee_id): ?array {
        if (empty($file) || !isset($file['error']) || (int)$file['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        $err = (int)$file['error'];
        if ($err !== UPLOAD_ERR_OK) {
            if (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new InvalidArgumentException('Supporting document exceeds maximum permitted size (5 MB).', 422);
            }
            throw new InvalidArgumentException('Supporting document upload failed. Please try again.', 422);
        }

        $tmpPath = (string)($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath) || !is_readable($tmpPath)) {
            throw new InvalidArgumentException('Uploaded supporting document is missing or unreadable.', 422);
        }
        // In web SAPI enforce is_uploaded_file(); allow local temp files strictly during CLI automated tests
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmpPath)) {
            throw new InvalidArgumentException('Invalid upload source detected.', 422);
        }

        $actualSize = (int)@filesize($tmpPath);
        $maxBytes = hrms_leave_max_attachment_bytes();
        if ($actualSize <= 0 || $actualSize > $maxBytes) {
            throw new InvalidArgumentException('Supporting document must be between 1 byte and 5 MB.', 422);
        }

        $rawOrig = (string)($file['name'] ?? '');
        if (strpos($rawOrig, "\0") !== false || preg_match('/[\x00-\x1F\x7F]/', $rawOrig) === 1) {
            throw new InvalidArgumentException('Supporting document filename contains invalid control characters.', 422);
        }
        $origBase = basename(str_replace('\\', '/', $rawOrig));
        $origBase = trim($origBase);
        if ($origBase === '' || $origBase === '.' || $origBase === '..') {
            throw new InvalidArgumentException('Invalid supporting document filename.', 422);
        }

        // Reject double-extension / embedded executable filename patterns (e.g. shell.php.pdf, x.phtml.jpg)
        if (preg_match('/\.(php[0-9]?|phtml|phar|cgi|pl|py|sh|exe|dll|bat|cmd|vbs|js|mjs|html?|xhtml|svg|asp|aspx|jsp|htaccess)\b/i', $origBase) === 1) {
            throw new InvalidArgumentException('Supporting document filename contains a prohibited extension.', 422);
        }

        $ext = strtolower(pathinfo($origBase, PATHINFO_EXTENSION));
        $allowedExtMap = [
            'pdf'  => ['mime' => 'application/pdf', 'canon' => 'pdf'],
            'jpg'  => ['mime' => 'image/jpeg',      'canon' => 'jpg'],
            'jpeg' => ['mime' => 'image/jpeg',      'canon' => 'jpg'],
            'png'  => ['mime' => 'image/png',       'canon' => 'png'],
            'webp' => ['mime' => 'image/webp',      'canon' => 'webp'],
        ];
        if (!isset($allowedExtMap[$ext])) {
            throw new InvalidArgumentException('Unsupported file type. Allowed supporting documents: PDF, JPG, JPEG, PNG, WEBP.', 422);
        }
        $expectedMime = $allowedExtMap[$ext]['mime'];
        $canonExt = $allowedExtMap[$ext]['canon'];

        // Magic-byte signature check
        $fh = @fopen($tmpPath, 'rb');
        if (!$fh) {
            throw new RuntimeException('Unable to inspect uploaded supporting document.', 500);
        }
        $head = (string)fread($fh, 16);
        fclose($fh);

        $sigType = null;
        if (strncmp($head, '%PDF-', 5) === 0) {
            $sigType = 'pdf';
        } elseif (strlen($head) >= 3 && strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
            $sigType = 'jpg';
        } elseif (strlen($head) >= 8 && strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) {
            $sigType = 'png';
        } elseif (strlen($head) >= 12 && strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') {
            $sigType = 'webp';
        }
        if ($sigType === null || $sigType !== $canonExt) {
            throw new InvalidArgumentException('Uploaded file signature does not match its declared file extension.', 422);
        }

        // finfo MIME verification
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            $detectedMime = $finfo ? (string)@finfo_file($finfo, $tmpPath) : '';
            if ($finfo) {
                finfo_close($finfo);
            }
            if ($detectedMime !== '' && $detectedMime !== $expectedMime) {
                throw new InvalidArgumentException("Uploaded document content type ({$detectedMime}) does not match allowed format.", 422);
            }
        }

        $storageDir = hrms_leave_attachment_storage_dir();
        if (!is_dir($storageDir) && !@mkdir($storageDir, 0750, true) && !is_dir($storageDir)) {
            throw new RuntimeException('Supporting document storage directory is unavailable.', 500);
        }

        try {
            $randHex = bin2hex(random_bytes(16));
        } catch (Throwable $e) {
            $randHex = hash('sha256', uniqid('', true) . microtime(true));
            $randHex = substr($randHex, 0, 32);
        }
        $storedName = sprintf('leave_%d_%s_%s.%s', $employee_id, gmdate('Ymd'), $randHex, $canonExt);
        $destPath = $storageDir . DIRECTORY_SEPARATOR . $storedName;

        $moved = (PHP_SAPI === 'cli')
            ? @copy($tmpPath, $destPath)
            : @move_uploaded_file($tmpPath, $destPath);
        if (!$moved || !is_file($destPath)) {
            throw new RuntimeException('Failed to persist uploaded supporting document safely.', 500);
        }
        @chmod($destPath, 0640);

        $sha256 = hash_file('sha256', $destPath) ?: null;
        $safeOrigName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $origBase);
        $safeOrigName = substr(trim((string)$safeOrigName), 0, 200);
        if ($safeOrigName === '') {
            $safeOrigName = 'supporting_document.' . $canonExt;
        }

        return [
            'stored_name'   => $storedName,
            'full_path'     => $destPath,
            'original_name' => $safeOrigName,
            'mime_type'     => $expectedMime,
            'size_bytes'    => $actualSize,
            'sha256'        => $sha256,
        ];
    }
}

if (!function_exists('hrms_leave_cleanup_temp_stored_attachment')) {
    /**
     * Safely remove ONLY a freshly created attachment file when a DB transaction fails/rolls back.
     * Never used to delete historical evidence on cancelled/rejected/revoked requests.
     */
    function hrms_leave_cleanup_temp_stored_attachment(?array $meta): void {
        if (!is_array($meta) || empty($meta['stored_name'])) {
            return;
        }
        $base = basename((string)$meta['stored_name']);
        if (preg_match('/^leave_\d+_\d{8}_[a-f0-9]{32}\.(pdf|jpg|png|webp)\z/', $base) !== 1) {
            return;
        }
        $full = hrms_leave_attachment_storage_dir() . DIRECTORY_SEPARATOR . $base;
        if (is_file($full)) {
            @unlink($full);
        }
    }
}

if (!function_exists('hrms_leave_resolve_attachment_for_download')) {
    /**
     * Authorize and resolve a stored leave attachment path safely (strict IDOR & traversal prevention).
     */
    function hrms_leave_resolve_attachment_for_download(PDO $pdo, int $request_id, int $actor_admin_id): array {
        if ($request_id <= 0 || $actor_admin_id <= 0) {
            throw new InvalidArgumentException('Invalid leave request ID.', 422);
        }
        $st = $pdo->prepare(
            "SELECT lr.id, lr.employee_id, lr.document_path, lr.document_original_name,
                    lr.document_mime_type, lr.document_size_bytes, e.admin_id AS owner_admin_id
             FROM hrms_leave_requests lr
             INNER JOIN employees e ON e.id = lr.employee_id
             WHERE lr.id = ? LIMIT 1"
        );
        $st->execute([$request_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Leave request not found.', 404);
        }

        $isOwner = !empty($row['owner_admin_id'])
            && (int)$row['owner_admin_id'] === $actor_admin_id
            && is_attendance_eligible_staff($pdo, $actor_admin_id);
        $isAuthorizedAdmin = can_hrms_any(['can_approve_leave', 'can_view_attendance'], $pdo, $actor_admin_id);
        if (!$isOwner && !$isAuthorizedAdmin) {
            throw new RuntimeException('Access denied. You are not authorized to access this leave attachment.', 403);
        }

        $stored = trim((string)($row['document_path'] ?? ''));
        if ($stored === '') {
            throw new RuntimeException('No supporting document is attached to this leave request.', 404);
        }
        $base = basename(str_replace('\\', '/', $stored));
        if ($base !== $stored || preg_match('/^leave_\d+_\d{8}_[a-f0-9]{32}\.(pdf|jpg|png|webp)\z/', $base) !== 1) {
            throw new RuntimeException('Attachment reference failed security validation.', 403);
        }

        $storageDir = realpath(hrms_leave_attachment_storage_dir());
        if ($storageDir === false) {
            throw new RuntimeException('Attachment storage directory is unavailable.', 404);
        }
        $targetReal = realpath($storageDir . DIRECTORY_SEPARATOR . $base);
        $prefix = rtrim($storageDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($targetReal === false || strpos($targetReal, $prefix) !== 0 || !is_file($targetReal) || !is_readable($targetReal)) {
            throw new RuntimeException('Attachment file could not be found.', 404);
        }

        $mime = (string)($row['document_mime_type'] ?? 'application/octet-stream');
        $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mime, $allowedMimes, true)) {
            $mime = 'application/octet-stream';
        }
        $dlName = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string)($row['document_original_name'] ?: $base));
        $dlName = trim((string)$dlName);
        if ($dlName === '') {
            $dlName = $base;
        }

        return [
            'request_id'    => (int)$row['id'],
            'employee_id'   => (int)$row['employee_id'],
            'file_path'     => $targetReal,
            'mime_type'     => $mime,
            'download_name' => $dlName,
            'size_bytes'    => (int)@filesize($targetReal),
        ];
    }
}

if (!function_exists('hrms_assert_not_self_leave_action')) {
    /**
     * OD-W2A-4: Strictly prohibit self-approval, self-return, self-rejection, and self-revocation
     * for EVERY account including Super Admin using authoritative `employees.admin_id`.
     */
    function hrms_assert_not_self_leave_action(PDO $pdo, int $employee_id, int $actor_admin_id, string $action_label): void {
        if ($actor_admin_id <= 0) {
            throw new RuntimeException('Authenticated reviewer identity is required.', 403);
        }
        $st = $pdo->prepare("SELECT admin_id FROM employees WHERE id = ? LIMIT 1");
        $st->execute([$employee_id]);
        $empAdminId = $st->fetchColumn();
        if ($empAdminId !== false && $empAdminId !== null && (int)$empAdminId === $actor_admin_id) {
            throw new RuntimeException(
                "Self-{$action_label} is strictly prohibited for all accounts, including Super Admin. An independent authorized approver must process this request.",
                403
            );
        }
    }
}

if (!function_exists('hrms_count_independent_leave_approvers')) {
    /**
     * Count active admins (excluding applicant) who hold `can_approve_leave` or `super_admin` role.
     */
    function hrms_count_independent_leave_approvers(PDO $pdo, ?int $exclude_admin_id): int {
        if ($exclude_admin_id !== null && $exclude_admin_id > 0) {
            $st = $pdo->prepare(
                "SELECT COUNT(DISTINCT a.id)
                 FROM admins a
                 LEFT JOIN hrms_admin_permissions hap
                   ON hap.admin_id = a.id AND hap.permission_key = 'can_approve_leave'
                 WHERE a.status = 'active'
                   AND a.id != ?
                   AND (a.role = 'super_admin' OR hap.admin_id IS NOT NULL)"
            );
            $st->execute([$exclude_admin_id]);
            return (int)$st->fetchColumn();
        }
        $st = $pdo->query(
            "SELECT COUNT(DISTINCT a.id)
             FROM admins a
             LEFT JOIN hrms_admin_permissions hap
               ON hap.admin_id = a.id AND hap.permission_key = 'can_approve_leave'
             WHERE a.status = 'active'
               AND (a.role = 'super_admin' OR hap.admin_id IS NOT NULL)"
        );
        return $st ? (int)$st->fetchColumn() : 0;
    }
}

if (!function_exists('hrms_leave_calculate_preview')) {
    /**
     * Authoritative server-side leave calculation implementing:
     *  - OD-W2A-2 (Sandwich Rule OFF; employee's configured weekly offs & active holidays excluded; 0-day rejected)
     *  - OD-W2A-3 (Exact Paid vs LWP split in centi-days + day-level allocation)
     *  - Policy enforcement (active rule, half-day allowance, min_notice_days, document requirement)
     */
    function hrms_leave_calculate_preview(
        PDO $pdo,
        array $profile,
        string $leave_type,
        string $start_date,
        string $end_date,
        string $day_portion = 'full',
        ?array $resubmit_existing_req = null,
        ?DateTimeImmutable $overrideNowUtc = null
    ): array {
        $employeeId = (int)$profile['employee_id'];
        $lt = strtoupper(trim($leave_type));
        if (!array_key_exists($lt, hrms_leave_all_types())) {
            throw new InvalidArgumentException('Invalid leave type. Choose L, CL, SL, or LWP.', 422);
        }
        $portion = strtolower(trim($day_portion));
        if (!array_key_exists($portion, hrms_leave_day_portion_catalog())) {
            throw new InvalidArgumentException('Invalid day portion. Choose full, first_half, or second_half.', 422);
        }

        $startStr = hrms_normalize_date($start_date, true, 'Start Date');
        $endStr = hrms_normalize_date($end_date, true, 'End Date');
        if ($endStr < $startStr) {
            throw new InvalidArgumentException('End Date cannot precede Start Date.', 422);
        }

        $tz = new DateTimeZone('Asia/Kolkata');
        $startDt = DateTimeImmutable::createFromFormat('!Y-m-d', $startStr, $tz);
        $endDt = DateTimeImmutable::createFromFormat('!Y-m-d', $endStr, $tz);
        $calSpanDays = (int)$startDt->diff($endDt)->days + 1;
        if ($calSpanDays > 90) {
            throw new InvalidArgumentException('A single leave application cannot span more than 90 calendar days.', 422);
        }

        if ($portion !== 'full' && $startStr !== $endStr) {
            throw new InvalidArgumentException('Half-day leave (First Half / Second Half) is only allowed for a single date (Start Date = End Date).', 422);
        }

        // Resolve policy, anchor, and ensure start/end lie inside one anniversary cycle
        $policy = hrms_resolve_employee_leave_policy($pdo, $profile);
        $anchorDate = hrms_resolve_employee_leave_anchor_date($profile);
        $startCycle = hrms_compute_anniversary_cycle($anchorDate, $startStr);
        $endCycle = hrms_compute_anniversary_cycle($anchorDate, $endStr);
        if ($startCycle['cycle_start_date'] !== $endCycle['cycle_start_date']) {
            throw new InvalidArgumentException(
                "Leave dates ({$startStr} to {$endStr}) cross your anniversary leave cycle boundary ({$startCycle['cycle_end_date']} / {$endCycle['cycle_start_date']}). Submit two separate requests, one per cycle.",
                422
            );
        }

        $rule = ($lt !== 'LWP') ? ($policy['rules'][$lt] ?? null) : null;
        if ($lt !== 'LWP') {
            if (!is_array($rule) || ($rule['status'] ?? 'inactive') !== 'active') {
                throw new InvalidArgumentException("Leave type '{$lt}' is not active under your assigned leave policy ({$policy['policy_name']}).", 422);
            }
            if ($portion !== 'full' && empty($rule['allow_half_day'])) {
                throw new InvalidArgumentException("Half-day leave is not permitted for {$lt} under your leave policy.", 422);
            }
        }

        // Notice period validation against business-local today
        $todayLocal = hrms_leave_business_today($pdo, $employeeId, $overrideNowUtc);
        $minNoticeDays = ($lt !== 'LWP') ? max(0, (int)($rule['min_notice_days'] ?? 0)) : 0;
        if ($minNoticeDays > 0) {
            $todayDt = DateTimeImmutable::createFromFormat('!Y-m-d', $todayLocal, $tz);
            $diffDays = (int)$todayDt->diff($startDt)->format('%r%a');
            if ($diffDays < $minNoticeDays) {
                $minStart = $todayDt->modify('+' . $minNoticeDays . ' days')->format('Y-m-d');
                throw new InvalidArgumentException(
                    "{$lt} requires at least {$minNoticeDays} day(s) advance notice under your policy (earliest eligible start date: {$minStart}).",
                    422
                );
            }
        }

        // OD-W2A-2: Expand calendar dates using employee's actual holiday & weekly-off config (Sandwich Rule OFF)
        $chargeableDays = [];
        $excludedDays = [];
        $totalUnits = 0;

        for ($cur = $startDt; $cur <= $endDt; $cur = $cur->modify('+1 day')) {
            $d = $cur->format('Y-m-d');
            $hol = hrms_is_holiday_for_employee($pdo, $profile, $d);
            if ($hol !== null) {
                $excludedDays[] = [
                    'date'   => $d,
                    'reason' => 'holiday',
                    'label'  => (string)($hol['holiday_name'] ?? 'Holiday'),
                ];
                continue;
            }
            $wo = hrms_is_weekly_off_for_employee($pdo, $profile, $d);
            if ($wo === 'full') {
                $excludedDays[] = [
                    'date'   => $d,
                    'reason' => 'weekly_off',
                    'label'  => 'Configured Weekly Off',
                ];
                continue;
            }
            if ($wo === 'half') {
                // Configurable half weekly off: only 0.50 working day is chargeable
                $segPortion = ($portion === 'second_half') ? 'second_half' : 'first_half';
                $chargeableDays[] = [
                    'leave_date'  => $d,
                    'day_portion' => $segPortion,
                    'units'       => 50,
                    'half_wo'     => true,
                ];
                $totalUnits += 50;
                continue;
            }
            $wUnits = ($portion === 'full') ? 100 : 50;
            $chargeableDays[] = [
                'leave_date'  => $d,
                'day_portion' => $portion,
                'units'       => $wUnits,
                'half_wo'     => false,
            ];
            $totalUnits += $wUnits;
        }

        if ($totalUnits <= 0 || empty($chargeableDays)) {
            throw new InvalidArgumentException(
                'Selected date range contains 0.00 chargeable working days because all dates are configured weekly offs or holidays.',
                422
            );
        }

        // Ensure cycle & balances exist for this cycle's start date
        $ensured = hrms_ensure_leave_cycle_for_date($pdo, $employeeId, $startStr, $overrideNowUtc);
        $cycle = $ensured['cycle'];
        $cycleId = (int)$cycle['id'];

        // Calculate Paid vs LWP split (OD-W2A-3)
        $availPaidUnits = 0;
        $paidUnits = 0;
        $lwpUnits = 0;
        $allowHalfSplit = ($lt !== 'LWP') ? !empty($rule['allow_half_day']) : true;

        if ($lt === 'LWP') {
            $paidUnits = 0;
            $lwpUnits = $totalUnits;
        } else {
            $balRow = $ensured['balances'][$lt];
            $availPaidUnits = max(0, hrms_leave_compute_available_units($balRow));
            // On resubmit of a `returned` request on the SAME cycle & leave type, include already-held reservation
            if (is_array($resubmit_existing_req)
                && (int)($resubmit_existing_req['cycle_id'] ?? 0) === $cycleId
                && (string)($resubmit_existing_req['leave_type'] ?? '') === $lt
            ) {
                $availPaidUnits += max(0, hrms_leave_to_units($resubmit_existing_req['paid_days'] ?? 0));
            }

            if ($availPaidUnits >= $totalUnits) {
                $paidUnits = $totalUnits;
                $lwpUnits = 0;
            } else {
                // Quantize usable paid balance cleanly so day-level rows sum exactly to paid_days and lwp_days
                $step = $allowHalfSplit ? 50 : 100;
                $usablePaid = (int)(floor($availPaidUnits / $step) * $step);
                if ($usablePaid > $totalUnits) {
                    $usablePaid = $totalUnits;
                }
                $paidUnits = $usablePaid;
                $lwpUnits = $totalUnits - $paidUnits;
            }
        }

        // Materialize exact day-level Paid vs LWP segments (preserving day-level split for Wave 2B Payroll)
        $dayRows = [];
        $remPaid = $paidUnits;
        foreach ($chargeableDays as $cd) {
            $u = $cd['units'];
            if ($remPaid >= $u) {
                $dayRows[] = [
                    'leave_date'  => $cd['leave_date'],
                    'day_portion' => $cd['day_portion'],
                    'day_weight'  => hrms_leave_units_to_decimal($u),
                    'units'       => $u,
                    'is_lwp'      => 0,
                ];
                $remPaid -= $u;
            } elseif ($remPaid === 50 && $u === 100) {
                // Split full day cleanly into 0.50 Paid (first_half) + 0.50 LWP (second_half)
                $dayRows[] = [
                    'leave_date'  => $cd['leave_date'],
                    'day_portion' => 'first_half',
                    'day_weight'  => '0.50',
                    'units'       => 50,
                    'is_lwp'      => 0,
                ];
                $dayRows[] = [
                    'leave_date'  => $cd['leave_date'],
                    'day_portion' => 'second_half',
                    'day_weight'  => '0.50',
                    'units'       => 50,
                    'is_lwp'      => 1,
                ];
                $remPaid = 0;
            } else {
                $dayRows[] = [
                    'leave_date'  => $cd['leave_date'],
                    'day_portion' => $cd['day_portion'],
                    'day_weight'  => hrms_leave_units_to_decimal($u),
                    'units'       => $u,
                    'is_lwp'      => 1,
                ];
            }
        }

        // Supporting document requirement check
        $docRequired = false;
        $docReasonHint = '';
        if ($lt !== 'LWP' && !empty($rule['require_document'])) {
            $afterDays = max(0, (int)($rule['document_required_after_days'] ?? 0));
            if ($afterDays === 0 || $totalUnits > ($afterDays * 100)) {
                $docRequired = true;
                $docReasonHint = $afterDays === 0
                    ? "Supporting document is mandatory for all {$lt} applications under your policy."
                    : "Supporting document is mandatory for {$lt} applications exceeding {$afterDays} chargeable day(s).";
            }
        }

        return [
            'cycle_id'                   => $cycleId,
            'cycle_start_date'           => $cycle['cycle_start_date'],
            'cycle_end_date'             => $cycle['cycle_end_date'],
            'policy_code'                => $policy['policy_code'],
            'policy_name'                => $policy['policy_name'],
            'leave_type'                 => $lt,
            'start_date'                 => $startStr,
            'end_date'                   => $endStr,
            'day_portion'                => $portion,
            'calendar_days'              => $calSpanDays,
            'total_units'                => $totalUnits,
            'paid_units'                 => $paidUnits,
            'lwp_units'                  => $lwpUnits,
            'total_days'                 => hrms_leave_units_to_decimal($totalUnits),
            'paid_days'                  => hrms_leave_units_to_decimal($paidUnits),
            'lwp_days'                   => hrms_leave_units_to_decimal($lwpUnits),
            'available_balance_before'   => hrms_leave_units_to_decimal($availPaidUnits),
            'requires_lwp_consent'       => ($lwpUnits > 0),
            'document_required'          => $docRequired,
            'document_requirement_note'  => $docReasonHint,
            'chargeable_days'            => $dayRows,
            'excluded_days'              => $excludedDays,
            'excluded_holidays_count'    => count(array_filter($excludedDays, static function (array $x): bool { return $x['reason'] === 'holiday'; })),
            'excluded_weekly_offs_count' => count(array_filter($excludedDays, static function (array $x): bool { return $x['reason'] === 'weekly_off'; })),
        ];
    }
}

if (!function_exists('hrms_leave_assert_no_conflicts_in_tx')) {
    /**
     * Inside an active TX (after Lock 1 hrms_staff_profiles), validate:
     *  1. No overlapping active leave request days (`is_active = 1`, covers pending, returned, and approved)
     *  2. No payroll-locked attendance records on any target leave date
     *  3. No explicit attendance punch or pending regularization conflicts
     */
    function hrms_leave_assert_no_conflicts_in_tx(
        PDO $pdo,
        int $employee_id,
        array $dayRows,
        ?int $exclude_request_id = null
    ): void {
        // Aggregate requested segments per unique date
        $byDate = [];
        foreach ($dayRows as $dr) {
            $d = (string)$dr['leave_date'];
            if (!isset($byDate[$d])) {
                $byDate[$d] = ['portions' => [], 'total_units' => 0];
            }
            $byDate[$d]['portions'][] = (string)$dr['day_portion'];
            $byDate[$d]['total_units'] += (int)$dr['units'];
        }
        $dates = array_keys($byDate);
        sort($dates);
        if (empty($dates)) {
            return;
        }
        $ph = implode(',', array_fill(0, count($dates), '?'));

        // 1. Overlap lock on hrms_leave_request_days (is_active = 1 includes pending, returned, approved!)
        $sqlOv = "SELECT d.leave_date, d.day_portion, d.leave_request_id, r.status, r.leave_type
                  FROM hrms_leave_request_days d
                  INNER JOIN hrms_leave_requests r ON r.id = d.leave_request_id
                  WHERE d.employee_id = ?
                    AND d.is_active = 1
                    AND d.leave_date IN ({$ph})";
        $paramsOv = array_merge([$employee_id], $dates);
        if ($exclude_request_id !== null && $exclude_request_id > 0) {
            $sqlOv .= " AND d.leave_request_id != ?";
            $paramsOv[] = $exclude_request_id;
        }
        $sqlOv .= " ORDER BY d.leave_date ASC, d.id ASC" . hrms_for_update_clause($pdo);
        $ovSt = $pdo->prepare($sqlOv);
        $ovSt->execute($paramsOv);

        foreach ($ovSt->fetchAll(PDO::FETCH_ASSOC) as $ex) {
            $d = (string)$ex['leave_date'];
            $exPortion = (string)$ex['day_portion'];
            $reqInfo = $byDate[$d];
            $reqIsFull = ($reqInfo['total_units'] >= 100) || in_array('full', $reqInfo['portions'], true);
            $conflicts = $reqIsFull
                || $exPortion === 'full'
                || in_array($exPortion, $reqInfo['portions'], true);
            if ($conflicts) {
                throw new RuntimeException(
                    "Leave date conflict on {$d}: overlaps with existing {$ex['leave_type']} request #{$ex['leave_request_id']} ({$ex['status']}, {$exPortion}).",
                    409
                );
            }
        }

        // 2. Payroll-lock & recorded-attendance conflict checks on hrms_attendance_records
        $attSt = $pdo->prepare(
            "SELECT id, attendance_date, attendance_status, check_in_at, check_out_at, payroll_locked
             FROM hrms_attendance_records
             WHERE employee_id = ? AND attendance_date IN ({$ph})
             ORDER BY attendance_date ASC, id ASC" . hrms_for_update_clause($pdo)
        );
        $attSt->execute(array_merge([$employee_id], $dates));
        foreach ($attSt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
            $d = (string)$ar['attendance_date'];
            if ((int)($ar['payroll_locked'] ?? 0) === 1) {
                throw new RuntimeException(
                    "Leave cannot be requested or approved for {$d} because attendance for that date is payroll-locked.",
                    409
                );
            }
            $reqIsFull = ($byDate[$d]['total_units'] >= 100) || in_array('full', $byDate[$d]['portions'], true);
            if ($reqIsFull && !empty($ar['check_in_at'])) {
                throw new RuntimeException(
                    "Cannot apply/approve full-day leave on {$d}: recorded attendance check-in ({$ar['check_in_at']}) already exists.",
                    409
                );
            }
            if (!$reqIsFull && !empty($ar['check_in_at']) && !empty($ar['check_out_at']) && (string)$ar['attendance_status'] === 'present') {
                throw new RuntimeException(
                    "Cannot apply/approve half-day leave on {$d}: full-day present attendance is already recorded.",
                    409
                );
            }
        }

        // 3. Pending regularization conflict check on full-day leave dates
        $fullDates = [];
        foreach ($byDate as $d => $info) {
            if ($info['total_units'] >= 100 || in_array('full', $info['portions'], true)) {
                $fullDates[] = $d;
            }
        }
        if (!empty($fullDates)) {
            $phFull = implode(',', array_fill(0, count($fullDates), '?'));
            $regSt = $pdo->prepare(
                "SELECT id, attendance_date FROM hrms_regularization_requests
                 WHERE employee_id = ? AND status = 'pending' AND attendance_date IN ({$phFull})
                 LIMIT 1"
            );
            $regSt->execute(array_merge([$employee_id], $fullDates));
            $regRow = $regSt->fetch(PDO::FETCH_ASSOC);
            if ($regRow) {
                throw new RuntimeException(
                    "Cannot apply/approve full-day leave on {$regRow['attendance_date']}: pending regularization request #{$regRow['id']} exists for that date.",
                    409
                );
            }
        }
    }
}

if (!function_exists('hrms_leave_validate_lwp_consent')) {
    /**
     * OD-W2A-3: Require explicit employee consent whenever lwp_units > 0, and revalidate
     * client-accepted split against live locked calculation inside the transaction.
     */
    function hrms_leave_validate_lwp_consent(array $preview, array $input, int $actor_admin_id): array {
        if ($preview['lwp_units'] <= 0) {
            return [
                'lwp_consent_given'         => 0,
                'lwp_consent_at'            => null,
                'lwp_consent_snapshot_json' => null,
            ];
        }

        $consentFlag = filter_var($input['lwp_consent_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (!$consentFlag) {
            $ex = new InvalidArgumentException(
                "Explicit employee consent is required because this request includes {$preview['lwp_days']} day(s) of Leave Without Pay (Paid: {$preview['paid_days']}, LWP: {$preview['lwp_days']}).",
                422
            );
            throw $ex;
        }

        // Require client to echo exact previewed split so concurrent balance changes force re-confirmation
        $hasExpectedPaid = array_key_exists('expected_paid_days', $input) && $input['expected_paid_days'] !== '' && $input['expected_paid_days'] !== null;
        $hasExpectedLwp = array_key_exists('expected_lwp_days', $input) && $input['expected_lwp_days'] !== '' && $input['expected_lwp_days'] !== null;
        if (!$hasExpectedPaid || !$hasExpectedLwp || !is_numeric((string)$input['expected_paid_days']) || !is_numeric((string)$input['expected_lwp_days'])) {
            throw new InvalidArgumentException(
                "LWP consent must include the server-previewed Paid/LWP split ({$preview['paid_days']} Paid / {$preview['lwp_days']} LWP). Refresh preview and confirm again.",
                422
            );
        }

        $expPaidUnits = hrms_leave_to_units($input['expected_paid_days']);
        $expLwpUnits = hrms_leave_to_units($input['expected_lwp_days']);
        if ($expPaidUnits !== $preview['paid_units'] || $expLwpUnits !== $preview['lwp_units']) {
            throw new RuntimeException(
                "Leave balance changed concurrently before submission. Updated split is Paid: {$preview['paid_days']} day(s) + LWP: {$preview['lwp_days']} day(s) (you confirmed Paid: "
                . hrms_leave_units_to_decimal($expPaidUnits) . " + LWP: " . hrms_leave_units_to_decimal($expLwpUnits)
                . "). Please review the updated split and confirm again.",
                409
            );
        }

        $now = date('Y-m-d H:i:s');
        $snapshot = [
            'leave_type'               => $preview['leave_type'],
            'start_date'               => $preview['start_date'],
            'end_date'                 => $preview['end_date'],
            'total_days'               => $preview['total_days'],
            'paid_days'                => $preview['paid_days'],
            'lwp_days'                 => $preview['lwp_days'],
            'available_balance_before' => $preview['available_balance_before'],
            'consented_by_admin_id'    => $actor_admin_id,
            'consented_at'             => $now,
            'days'                     => array_map(static function (array $d): array {
                return [
                    'date'    => $d['leave_date'],
                    'portion' => $d['day_portion'],
                    'weight'  => $d['day_weight'],
                    'is_lwp'  => (int)$d['is_lwp'],
                ];
            }, $preview['chargeable_days']),
        ];

        return [
            'lwp_consent_given'         => 1,
            'lwp_consent_at'            => $now,
            'lwp_consent_snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
        ];
    }
}

if (!function_exists('hrms_submit_leave_request')) {
    /**
     * Employee self-service leave submission (`new -> pending`).
     */
    function hrms_submit_leave_request(
        PDO $pdo,
        int $admin_id,
        array $input,
        ?array $uploadedFile = null,
        ?DateTimeImmutable $overrideNowUtc = null
    ): array {
        if (!hrms_wave2a_schema_ready($pdo)) {
            throw new RuntimeException('Leave Management schema Migration #72 is not installed.', 503);
        }
        foreach (['leave_type', 'start_date', 'end_date', 'day_portion', 'reason', 'idempotency_key', 'expected_paid_days', 'expected_lwp_days'] as $sk) {
            if (array_key_exists($sk, $input) && $input[$sk] !== null && !is_scalar($input[$sk])) {
                throw new InvalidArgumentException("Invalid non-scalar input for {$sk}.", 422);
            }
        }

        $nowUtc = hrms_now_utc($overrideNowUtc);
        $preTz = function_exists('hrms_resolve_admin_business_timezone') ? hrms_resolve_admin_business_timezone($pdo, $admin_id) : 'Asia/Kolkata';
        $todayCheck = $nowUtc->setTimezone(hrms_safe_timezone($preTz))->format('Y-m-d');
        $profilePre = get_attendance_staff_profile($pdo, $admin_id, $todayCheck);
        if (!$profilePre) {
            throw new RuntimeException('Only active HRMS-eligible staff can apply for leave.', 403);
        }
        $employeeId = (int)$profilePre['employee_id'];

        // Rate limit outside TX so rejected abuse attempts consume quota
        hrms_check_and_increment_rate_limit($pdo, 'adm:' . $admin_id, 'my-leaves', 20, 60, $nowUtc);

        $reason = trim((string)($input['reason'] ?? ''));
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 2000) {
            throw new InvalidArgumentException('Please enter a clear leave reason (5 to 2000 characters).', 422);
        }

        $rawIdem = trim((string)($input['idempotency_key'] ?? ''));
        $idemKey = $rawIdem !== '' ? substr($rawIdem, 0, 80) : null;

        // Validate & store attachment before TX; clean up automatically if TX fails
        $storedDoc = hrms_leave_validate_and_store_attachment($uploadedFile, $employeeId);

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles BEFORE any snapshot reads
            $profile = hrms_load_employee_leave_profile($pdo, $employeeId, true);
            if (!$profile || (int)($profile['attendance_eligible'] ?? 0) !== 1) {
                throw new RuntimeException('Only active HRMS-eligible staff can apply for leave.', 403);
            }

            // Idempotency replay check inside lock
            if ($idemKey !== null) {
                $idSt = $pdo->prepare(
                    "SELECT * FROM hrms_leave_requests
                     WHERE employee_id = ? AND idempotency_key = ?
                     LIMIT 1"
                );
                $idSt->execute([$employeeId, $idemKey]);
                $existingIdem = $idSt->fetch(PDO::FETCH_ASSOC);
                if ($existingIdem) {
                    if ($storedDoc !== null) {
                        hrms_leave_cleanup_temp_stored_attachment($storedDoc);
                    }
                    if ($ownTx) {
                        $pdo->commit();
                    }
                    return [
                        'idempotent_replay' => true,
                        'request'           => $existingIdem,
                        'message'           => 'Leave application #' . $existingIdem['id'] . ' was already submitted.',
                    ];
                }
            }

            // Recompute full preview & balance split inside TX (locks cycle & balances)
            $preview = hrms_leave_calculate_preview(
                $pdo,
                $profile,
                (string)($input['leave_type'] ?? ''),
                (string)($input['start_date'] ?? ''),
                (string)($input['end_date'] ?? ''),
                (string)($input['day_portion'] ?? 'full'),
                null,
                $overrideNowUtc
            );

            // Mandatory attachment policy enforcement
            if ($preview['document_required'] && $storedDoc === null) {
                throw new InvalidArgumentException($preview['document_requirement_note'], 422);
            }

            // OD-W2A-3: Validate explicit LWP consent & concurrent drift check
            $consentData = hrms_leave_validate_lwp_consent($preview, $input, $admin_id);

            // Lock balances & check overlaps, payroll locks, attendance conflicts
            hrms_leave_assert_no_conflicts_in_tx($pdo, $employeeId, $preview['chargeable_days'], null);

            // Reserve paid days atomically
            if ($preview['paid_units'] > 0 && $preview['leave_type'] !== 'LWP') {
                hrms_leave_balance_reserve($pdo, (int)$preview['cycle_id'], $preview['leave_type'], (int)$preview['paid_units']);
            }

            $now = date('Y-m-d H:i:s');
            $pdo->prepare(
                "INSERT INTO hrms_leave_requests (
                    employee_id, cycle_id, leave_type, start_date, end_date, day_portion,
                    total_days, paid_days, lwp_days,
                    lwp_consent_given, lwp_consent_at, lwp_consent_snapshot_json,
                    reason,
                    document_path, document_original_name, document_mime_type, document_size_bytes, document_sha256,
                    status, revision_count, idempotency_key, created_at, updated_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?, ?)"
            )->execute([
                $employeeId,
                (int)$preview['cycle_id'],
                $preview['leave_type'],
                $preview['start_date'],
                $preview['end_date'],
                $preview['day_portion'],
                $preview['total_days'],
                $preview['paid_days'],
                $preview['lwp_days'],
                $consentData['lwp_consent_given'],
                $consentData['lwp_consent_at'],
                $consentData['lwp_consent_snapshot_json'],
                $reason,
                $storedDoc ? $storedDoc['stored_name'] : null,
                $storedDoc ? $storedDoc['original_name'] : null,
                $storedDoc ? $storedDoc['mime_type'] : null,
                $storedDoc ? $storedDoc['size_bytes'] : null,
                $storedDoc ? $storedDoc['sha256'] : null,
                $idemKey,
                $now,
                $now,
            ]);
            $reqId = (int)$pdo->lastInsertId();

            $insDay = $pdo->prepare(
                "INSERT INTO hrms_leave_request_days (
                    leave_request_id, employee_id, leave_date, day_portion, day_weight, is_lwp, is_active
                 ) VALUES (?, ?, ?, ?, ?, ?, 1)"
            );
            foreach ($preview['chargeable_days'] as $dr) {
                $insDay->execute([
                    $reqId,
                    $employeeId,
                    $dr['leave_date'],
                    $dr['day_portion'],
                    $dr['day_weight'],
                    (int)$dr['is_lwp'],
                ]);
            }

            // OD-W2A-4: Check whether an independent authorized approver exists
            $independentApprovers = hrms_count_independent_leave_approvers($pdo, $admin_id);
            $approverWarning = null;
            if ($independentApprovers === 0) {
                $approverWarning = 'Configuration notice: No independent active administrator with Approve Leave permission is currently configured. Your request is safely retained in Pending status until an independent approver is assigned.';
                if (function_exists('hrms_log_audit')) {
                    hrms_log_audit($pdo, [
                        'entity_type' => 'hrms_leave_requests',
                        'entity_id'   => $reqId,
                        'employee_id' => $employeeId,
                        'action_type' => 'leave_no_independent_approver',
                        'after'       => ['request_id' => $reqId, 'applicant_admin_id' => $admin_id, 'independent_approvers' => 0],
                        'summary'     => "Leave #{$reqId} retained pending: no independent leave approver configured",
                    ]);
                }
            }

            if (function_exists('hrms_log_audit')) {
                hrms_log_audit($pdo, [
                    'entity_type' => 'hrms_leave_requests',
                    'entity_id'   => $reqId,
                    'employee_id' => $employeeId,
                    'action_type' => 'leave_submitted',
                    'after'       => [
                        'leave_type'        => $preview['leave_type'],
                        'start_date'        => $preview['start_date'],
                        'end_date'          => $preview['end_date'],
                        'day_portion'       => $preview['day_portion'],
                        'total_days'        => $preview['total_days'],
                        'paid_days'         => $preview['paid_days'],
                        'lwp_days'          => $preview['lwp_days'],
                        'lwp_consent_given' => $consentData['lwp_consent_given'],
                        'has_document'      => $storedDoc !== null,
                    ],
                    'reason'      => $reason,
                    'summary'     => "{$profile['full_name']} submitted {$preview['leave_type']} request #{$reqId} ({$preview['start_date']}..{$preview['end_date']}, {$preview['total_days']}d)",
                ]);
            }

            // Notify active independent approvers (excludes applicant per OD-W2A-4)
            hrms_notify_authorized_admins(
                $pdo,
                ['can_approve_leave'],
                'leave',
                'leave_submitted',
                "New Leave Request #{$reqId} ({$preview['leave_type']})",
                "{$profile['full_name']} ({$profile['emp_code']}) requested {$preview['total_days']} day(s) of {$preview['leave_type']} ({$preview['start_date']} to {$preview['end_date']}; Paid: {$preview['paid_days']}, LWP: {$preview['lwp_days']}).",
                'hrms_leave_requests',
                $reqId,
                'hrms-leave-management.php?status=pending',
                'leave_sub:' . $reqId,
                $admin_id
            );

            $saved = hrms_get_leave_request_details($pdo, $reqId);
            if ($ownTx) {
                $pdo->commit();
            }

            return [
                'idempotent_replay'             => false,
                'request'                       => $saved,
                'preview'                       => $preview,
                'independent_approvers_count'   => $independentApprovers,
                'independent_approver_warning'  => $approverWarning,
                'message'                       => "Leave request #{$reqId} submitted for approval.",
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($storedDoc !== null) {
                hrms_leave_cleanup_temp_stored_attachment($storedDoc);
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_resubmit_leave_request')) {
    /**
     * Employee edits and resubmits a `returned` leave request (`returned -> pending`).
     * OD-W2A-1: Atomically reconciles pending_reserved delta & replaces active day rows.
     */
    function hrms_resubmit_leave_request(
        PDO $pdo,
        int $request_id,
        int $admin_id,
        array $input,
        ?array $uploadedFile = null,
        ?DateTimeImmutable $overrideNowUtc = null
    ): array {
        if (!hrms_wave2a_schema_ready($pdo)) {
            throw new RuntimeException('Leave Management schema Migration #72 is not installed.', 503);
        }
        foreach (['leave_type', 'start_date', 'end_date', 'day_portion', 'reason', 'expected_paid_days', 'expected_lwp_days'] as $sk) {
            if (array_key_exists($sk, $input) && $input[$sk] !== null && !is_scalar($input[$sk])) {
                throw new InvalidArgumentException("Invalid non-scalar input for {$sk}.", 422);
            }
        }
        $nowUtc = hrms_now_utc($overrideNowUtc);
        $preTz = function_exists('hrms_resolve_admin_business_timezone') ? hrms_resolve_admin_business_timezone($pdo, $admin_id) : 'Asia/Kolkata';
        $profilePre = get_attendance_staff_profile($pdo, $admin_id, $nowUtc->setTimezone(hrms_safe_timezone($preTz))->format('Y-m-d'));
        if (!$profilePre) {
            throw new RuntimeException('Only active HRMS-eligible staff can resubmit leave requests.', 403);
        }
        $employeeId = (int)$profilePre['employee_id'];

        $reason = trim((string)($input['reason'] ?? ''));
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 2000) {
            throw new InvalidArgumentException('Please enter a clear leave reason (5 to 2000 characters).', 422);
        }

        $storedDoc = hrms_leave_validate_and_store_attachment($uploadedFile, $employeeId);

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles
            $profile = hrms_load_employee_leave_profile($pdo, $employeeId, true);
            if (!$profile || (int)($profile['attendance_eligible'] ?? 0) !== 1) {
                throw new RuntimeException('Only active HRMS-eligible staff can resubmit leave requests.', 403);
            }

            // Lock target request
            $reqSt = $pdo->prepare("SELECT * FROM hrms_leave_requests WHERE id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $reqSt->execute([$request_id]);
            $existing = $reqSt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                throw new RuntimeException('Leave request not found.', 404);
            }
            if ((int)$existing['employee_id'] !== $employeeId) {
                throw new RuntimeException('Access denied. You can only edit your own leave requests.', 403);
            }
            if ((string)$existing['status'] !== 'returned') {
                throw new RuntimeException('Only leave requests with status "Returned for Correction" can be edited and resubmitted.', 409);
            }

            $preview = hrms_leave_calculate_preview(
                $pdo,
                $profile,
                (string)($input['leave_type'] ?? $existing['leave_type']),
                (string)($input['start_date'] ?? $existing['start_date']),
                (string)($input['end_date'] ?? $existing['end_date']),
                (string)($input['day_portion'] ?? $existing['day_portion']),
                $existing,
                $overrideNowUtc
            );

            $hasDocAfter = ($storedDoc !== null) || !empty($existing['document_path']);
            if ($preview['document_required'] && !$hasDocAfter) {
                throw new InvalidArgumentException($preview['document_requirement_note'], 422);
            }

            $consentData = hrms_leave_validate_lwp_consent($preview, $input, $admin_id);
            hrms_leave_assert_no_conflicts_in_tx($pdo, $employeeId, $preview['chargeable_days'], $request_id);

            // OD-W2A-1: Atomic reservation delta reconciliation
            hrms_leave_balance_reconcile_reservation(
                $pdo,
                (int)$existing['cycle_id'],
                (string)$existing['leave_type'],
                hrms_leave_to_units($existing['paid_days']),
                (int)$preview['cycle_id'],
                $preview['leave_type'],
                (int)$preview['paid_units']
            );

            $now = date('Y-m-d H:i:s');
            $newRev = (int)($existing['revision_count'] ?? 0) + 1;

            $docPath = $storedDoc ? $storedDoc['stored_name'] : $existing['document_path'];
            $docOrig = $storedDoc ? $storedDoc['original_name'] : $existing['document_original_name'];
            $docMime = $storedDoc ? $storedDoc['mime_type'] : $existing['document_mime_type'];
            $docSize = $storedDoc ? $storedDoc['size_bytes'] : $existing['document_size_bytes'];
            $docSha  = $storedDoc ? $storedDoc['sha256'] : $existing['document_sha256'];

            $pdo->prepare(
                "UPDATE hrms_leave_requests SET
                    cycle_id = ?, leave_type = ?, start_date = ?, end_date = ?, day_portion = ?,
                    total_days = ?, paid_days = ?, lwp_days = ?,
                    lwp_consent_given = ?, lwp_consent_at = ?, lwp_consent_snapshot_json = ?,
                    reason = ?,
                    document_path = ?, document_original_name = ?, document_mime_type = ?, document_size_bytes = ?, document_sha256 = ?,
                    status = 'pending', resubmitted_at = ?, revision_count = ?, updated_at = ?
                 WHERE id = ?"
            )->execute([
                (int)$preview['cycle_id'],
                $preview['leave_type'],
                $preview['start_date'],
                $preview['end_date'],
                $preview['day_portion'],
                $preview['total_days'],
                $preview['paid_days'],
                $preview['lwp_days'],
                $consentData['lwp_consent_given'],
                $consentData['lwp_consent_at'],
                $consentData['lwp_consent_snapshot_json'],
                $reason,
                $docPath,
                $docOrig,
                $docMime,
                $docSize,
                $docSha,
                $now,
                $newRev,
                $now,
                $request_id,
            ]);

            $pdo->prepare("DELETE FROM hrms_leave_request_days WHERE leave_request_id = ?")->execute([$request_id]);
            $insDay = $pdo->prepare(
                "INSERT INTO hrms_leave_request_days (
                    leave_request_id, employee_id, leave_date, day_portion, day_weight, is_lwp, is_active
                 ) VALUES (?, ?, ?, ?, ?, ?, 1)"
            );
            foreach ($preview['chargeable_days'] as $dr) {
                $insDay->execute([
                    $request_id,
                    $employeeId,
                    $dr['leave_date'],
                    $dr['day_portion'],
                    $dr['day_weight'],
                    (int)$dr['is_lwp'],
                ]);
            }

            if (function_exists('hrms_log_audit')) {
                hrms_log_audit($pdo, [
                    'entity_type' => 'hrms_leave_requests',
                    'entity_id'   => $request_id,
                    'employee_id' => $employeeId,
                    'action_type' => 'leave_resubmitted',
                    'before'      => [
                        'leave_type' => $existing['leave_type'],
                        'start_date' => $existing['start_date'],
                        'end_date'   => $existing['end_date'],
                        'paid_days'  => $existing['paid_days'],
                        'lwp_days'   => $existing['lwp_days'],
                        'status'     => 'returned',
                    ],
                    'after'       => [
                        'leave_type'     => $preview['leave_type'],
                        'start_date'     => $preview['start_date'],
                        'end_date'       => $preview['end_date'],
                        'paid_days'      => $preview['paid_days'],
                        'lwp_days'       => $preview['lwp_days'],
                        'revision_count' => $newRev,
                        'status'         => 'pending',
                    ],
                    'reason'      => $reason,
                    'summary'     => "{$profile['full_name']} resubmitted leave request #{$request_id} (rev {$newRev})",
                ]);
            }

            hrms_notify_authorized_admins(
                $pdo,
                ['can_approve_leave'],
                'leave',
                'leave_resubmitted',
                "Leave Request #{$request_id} Resubmitted (Rev {$newRev})",
                "{$profile['full_name']} corrected and resubmitted {$preview['leave_type']} request #{$request_id} ({$preview['start_date']}..{$preview['end_date']}, {$preview['total_days']}d).",
                'hrms_leave_requests',
                $request_id,
                'hrms-leave-management.php?status=pending',
                "leave_resub:{$request_id}:r{$newRev}",
                $admin_id
            );

            $saved = hrms_get_leave_request_details($pdo, $request_id);
            if ($ownTx) {
                $pdo->commit();
            }
            return [
                'request' => $saved,
                'preview' => $preview,
                'message' => "Leave request #{$request_id} corrected and resubmitted for approval.",
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($storedDoc !== null) {
                hrms_leave_cleanup_temp_stored_attachment($storedDoc);
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_cancel_leave_request')) {
    /**
     * Employee self-service cancellation (`pending | returned -> cancelled`).
     * Immediately releases pending_reserved and deactivates day rows while preserving historical attachment evidence.
     */
    function hrms_cancel_leave_request(PDO $pdo, int $request_id, int $admin_id, string $cancel_note = ''): array {
        if (!hrms_wave2a_schema_ready($pdo)) {
            throw new RuntimeException('Leave Management schema Migration #72 is not installed.', 503);
        }
        $profilePre = get_attendance_staff_profile($pdo, $admin_id);
        if (!$profilePre) {
            throw new RuntimeException('Only active HRMS-eligible staff can cancel leave requests.', 403);
        }
        $employeeId = (int)$profilePre['employee_id'];
        $note = trim(substr($cancel_note, 0, 500));

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles
            $profile = hrms_load_employee_leave_profile($pdo, $employeeId, true);
            if (!$profile) {
                throw new RuntimeException('Staff HRMS profile not found.', 403);
            }

            $reqSt = $pdo->prepare("SELECT * FROM hrms_leave_requests WHERE id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $reqSt->execute([$request_id]);
            $req = $reqSt->fetch(PDO::FETCH_ASSOC);
            if (!$req) {
                throw new RuntimeException('Leave request not found.', 404);
            }
            if ((int)$req['employee_id'] !== $employeeId) {
                throw new RuntimeException('Access denied. You can only cancel your own leave requests.', 403);
            }
            if (!in_array((string)$req['status'], ['pending', 'returned'], true)) {
                throw new RuntimeException('Only Pending or Returned leave requests can be cancelled by the employee.', 409);
            }

            $paidUnits = hrms_leave_to_units($req['paid_days']);
            if ($paidUnits > 0 && (string)$req['leave_type'] !== 'LWP') {
                hrms_leave_balance_release_reservation($pdo, (int)$req['cycle_id'], (string)$req['leave_type'], $paidUnits);
            }

            $now = date('Y-m-d H:i:s');
            $pdo->prepare(
                "UPDATE hrms_leave_requests
                 SET status = 'cancelled', cancelled_by_admin_id = ?, cancelled_at = ?, updated_at = ?
                 WHERE id = ?"
            )->execute([$admin_id, $now, $now, $request_id]);

            $pdo->prepare("UPDATE hrms_leave_request_days SET is_active = 0 WHERE leave_request_id = ?")
                ->execute([$request_id]);

            if (function_exists('hrms_log_audit')) {
                hrms_log_audit($pdo, [
                    'entity_type' => 'hrms_leave_requests',
                    'entity_id'   => $request_id,
                    'employee_id' => $employeeId,
                    'action_type' => 'leave_cancelled',
                    'before'      => ['status' => $req['status'], 'paid_days' => $req['paid_days'], 'lwp_days' => $req['lwp_days']],
                    'after'       => ['status' => 'cancelled', 'attachment_preserved' => !empty($req['document_path'])],
                    'reason'      => $note !== '' ? $note : 'Cancelled by employee',
                    'summary'     => "{$profile['full_name']} cancelled leave request #{$request_id}",
                ]);
            }

            $saved = hrms_get_leave_request_details($pdo, $request_id);
            if ($ownTx) {
                $pdo->commit();
            }
            return $saved;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_review_leave_request')) {
    /**
     * Admin workflow transitions (`approve`, `return_for_correction`, `reject`, `revoke_approved`).
     * Enforces:
     *  - Explicit `can_approve_leave` permission (never granted by ERP 'ALL')
     *  - OD-W2A-4 strict self-action prohibition for ALL roles including Super Admin
     *  - OD-W2A-1 reservation retention on return, immediate release on reject
     *  - Atomic balance consumption/reversal, immutable ledger writes, payroll-lock protection & attendance sync
     */
    function hrms_review_leave_request(
        PDO $pdo,
        int $request_id,
        string $action,
        string $remarks = ''
    ): array {
        if (!can_hrms('can_approve_leave', $pdo)) {
            throw new RuntimeException('Access denied. Requires Approve / Reject Leave permission.', 403);
        }
        if (!hrms_wave2a_schema_ready($pdo)) {
            throw new RuntimeException('Leave Management schema Migration #72 is not installed.', 503);
        }

        $act = strtolower(trim($action));
        $allowedActions = ['approve', 'return_for_correction', 'reject', 'revoke_approved'];
        if (!in_array($act, $allowedActions, true)) {
            throw new InvalidArgumentException('Unsupported leave review action.', 422);
        }
        $cleanRemarks = trim($remarks);
        if (in_array($act, ['return_for_correction', 'reject', 'revoke_approved'], true)) {
            if (mb_strlen($cleanRemarks) < 5 || mb_strlen($cleanRemarks) > 1000) {
                $labelMap = [
                    'return_for_correction' => 'Correction instructions',
                    'reject'                => 'Rejection reason',
                    'revoke_approved'       => 'Revocation reason',
                ];
                throw new InvalidArgumentException($labelMap[$act] . ' are mandatory (5 to 1000 characters).', 422);
            }
        } elseif (mb_strlen($cleanRemarks) > 1000) {
            throw new InvalidArgumentException('Remarks cannot exceed 1000 characters.', 422);
        }

        $actor = hrms_current_actor();
        $actorAdminId = (int)($actor['admin_id'] ?? 0);
        if ($actorAdminId <= 0) {
            throw new RuntimeException('Authenticated reviewer identity is required.', 403);
        }

        // Pre-fetch employee_id to acquire Canonical Lock 1 (hrms_staff_profiles) FIRST!
        $hintSt = $pdo->prepare("SELECT employee_id FROM hrms_leave_requests WHERE id = ? LIMIT 1");
        $hintSt->execute([$request_id]);
        $hintEmpId = (int)$hintSt->fetchColumn();
        if ($hintEmpId <= 0) {
            throw new RuntimeException('Leave request not found.', 404);
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Canonical Lock 1: hrms_staff_profiles
            $profile = hrms_load_employee_leave_profile($pdo, $hintEmpId, true);
            if (!$profile) {
                throw new RuntimeException('Employee HRMS profile not found.', 404);
            }

            // Lock request row
            $reqSt = $pdo->prepare("SELECT * FROM hrms_leave_requests WHERE id = ? LIMIT 1" . hrms_for_update_clause($pdo));
            $reqSt->execute([$request_id]);
            $req = $reqSt->fetch(PDO::FETCH_ASSOC);
            if (!$req || (int)$req['employee_id'] !== $hintEmpId) {
                throw new RuntimeException('Leave request not found.', 404);
            }

            $empId = (int)$req['employee_id'];
            $curStatus = (string)$req['status'];

            // OD-W2A-4: Strict self-action prohibition across all 4 admin transitions (including Super Admin)
            $actionWord = [
                'approve'               => 'approval',
                'return_for_correction' => 'return',
                'reject'                => 'rejection',
                'revoke_approved'       => 'revocation',
            ][$act];
            hrms_assert_not_self_leave_action($pdo, $empId, $actorAdminId, $actionWord);

            // Load request days
            $dSt = $pdo->prepare(
                "SELECT * FROM hrms_leave_request_days
                 WHERE leave_request_id = ?
                 ORDER BY leave_date ASC, id ASC" . hrms_for_update_clause($pdo)
            );
            $dSt->execute([$request_id]);
            $dayRows = $dSt->fetchAll(PDO::FETCH_ASSOC);
            $dayDates = array_values(array_unique(array_map(static function (array $r): string {
                return (string)$r['leave_date'];
            }, $dayRows)));

            $now = date('Y-m-d H:i:s');
            $paidUnits = hrms_leave_to_units($req['paid_days']);
            $lwpUnits = hrms_leave_to_units($req['lwp_days']);
            $cycleId = (int)$req['cycle_id'];
            $lt = (string)$req['leave_type'];

            if ($act === 'approve') {
                if ($curStatus !== 'pending') {
                    throw new RuntimeException("Only Pending leave requests can be approved (current status: {$curStatus}).", 409);
                }

                // Revalidate overlaps, payroll locks, and attendance punch conflicts before approving
                $normalizedDays = array_map(static function (array $r): array {
                    return [
                        'leave_date'  => (string)$r['leave_date'],
                        'day_portion' => (string)$r['day_portion'],
                        'units'       => hrms_leave_to_units($r['day_weight']),
                    ];
                }, $dayRows);
                hrms_leave_assert_no_conflicts_in_tx($pdo, $empId, $normalizedDays, $request_id);

                // Consume reservation & write immutable ledger entries
                hrms_leave_balance_consume_reservation(
                    $pdo,
                    $cycleId,
                    $empId,
                    $lt,
                    $paidUnits,
                    $lwpUnits,
                    $request_id,
                    $actorAdminId,
                    "Approved {$lt} Leave Request #{$request_id} ({$req['start_date']}..{$req['end_date']})"
                    . ($cleanRemarks !== '' ? " — {$cleanRemarks}" : '')
                );

                $pdo->prepare(
                    "UPDATE hrms_leave_requests
                     SET status = 'approved', reviewed_by_admin_id = ?, reviewed_at = ?, reviewer_remarks = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([$actorAdminId, $now, $cleanRemarks !== '' ? $cleanRemarks : null, $now, $request_id]);

                // Sync approved leave days into derived attendance records cleanly (respects payroll_locked & punches)
                if (function_exists('hrms_sync_approved_leave_to_attendance')) {
                    hrms_sync_approved_leave_to_attendance($pdo, $request_id);
                }

                if (function_exists('hrms_log_audit')) {
                    hrms_log_audit($pdo, [
                        'entity_type' => 'hrms_leave_requests',
                        'entity_id'   => $request_id,
                        'employee_id' => $empId,
                        'action_type' => 'leave_approved',
                        'before'      => ['status' => $curStatus],
                        'after'       => ['status' => 'approved', 'paid_days' => $req['paid_days'], 'lwp_days' => $req['lwp_days']],
                        'reason'      => $cleanRemarks ?: 'Approved',
                        'summary'     => "Approved {$lt} leave request #{$request_id} for {$profile['full_name']} ({$req['total_days']}d)",
                    ]);
                }

                hrms_notify_staff(
                    $pdo,
                    $empId,
                    'leave',
                    'leave_approved',
                    "Leave Request #{$request_id} Approved ({$lt})",
                    "Your {$lt} request ({$req['start_date']} to {$req['end_date']}, {$req['total_days']} day(s); Paid: {$req['paid_days']}, LWP: {$req['lwp_days']}) has been approved."
                    . ($cleanRemarks !== '' ? " Note: {$cleanRemarks}" : ''),
                    'hrms_leave_requests',
                    $request_id,
                    'my-leaves.php',
                    'leave_app:' . $request_id
                );
            } elseif ($act === 'return_for_correction') {
                if ($curStatus !== 'pending') {
                    throw new RuntimeException("Only Pending leave requests can be returned for correction (current status: {$curStatus}).", 409);
                }

                // OD-W2A-1: Retain pending_reserved AND hrms_leave_request_days.is_active = 1
                $pdo->prepare(
                    "UPDATE hrms_leave_requests
                     SET status = 'returned', returned_by_admin_id = ?, returned_at = ?, return_remarks = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([$actorAdminId, $now, $cleanRemarks, $now, $request_id]);

                if (function_exists('hrms_log_audit')) {
                    hrms_log_audit($pdo, [
                        'entity_type' => 'hrms_leave_requests',
                        'entity_id'   => $request_id,
                        'employee_id' => $empId,
                        'action_type' => 'leave_returned',
                        'before'      => ['status' => $curStatus],
                        'after'       => ['status' => 'returned', 'reservation_retained' => true],
                        'reason'      => $cleanRemarks,
                        'summary'     => "Returned leave request #{$request_id} to {$profile['full_name']} for correction",
                    ]);
                }

                $revNum = (int)($req['revision_count'] ?? 0);
                hrms_notify_staff(
                    $pdo,
                    $empId,
                    'leave',
                    'leave_returned',
                    "Leave Request #{$request_id} Returned for Correction",
                    "Your {$lt} request ({$req['start_date']} to {$req['end_date']}) was returned for correction. Your balance reservation remains held while you edit or cancel. Remarks: {$cleanRemarks}",
                    'hrms_leave_requests',
                    $request_id,
                    'my-leaves.php',
                    "leave_ret:{$request_id}:r{$revNum}"
                );
            } elseif ($act === 'reject') {
                if (!in_array($curStatus, ['pending', 'returned'], true)) {
                    throw new RuntimeException("Only Pending or Returned leave requests can be rejected (current status: {$curStatus}).", 409);
                }

                if ($paidUnits > 0 && $lt !== 'LWP') {
                    hrms_leave_balance_release_reservation($pdo, $cycleId, $lt, $paidUnits);
                }

                $pdo->prepare(
                    "UPDATE hrms_leave_requests
                     SET status = 'rejected', reviewed_by_admin_id = ?, reviewed_at = ?, reviewer_remarks = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([$actorAdminId, $now, $cleanRemarks, $now, $request_id]);

                $pdo->prepare("UPDATE hrms_leave_request_days SET is_active = 0 WHERE leave_request_id = ?")
                    ->execute([$request_id]);

                if (function_exists('hrms_log_audit')) {
                    hrms_log_audit($pdo, [
                        'entity_type' => 'hrms_leave_requests',
                        'entity_id'   => $request_id,
                        'employee_id' => $empId,
                        'action_type' => 'leave_rejected',
                        'before'      => ['status' => $curStatus],
                        'after'       => ['status' => 'rejected', 'reservation_released' => true],
                        'reason'      => $cleanRemarks,
                        'summary'     => "Rejected leave request #{$request_id} for {$profile['full_name']}",
                    ]);
                }

                hrms_notify_staff(
                    $pdo,
                    $empId,
                    'leave',
                    'leave_rejected',
                    "Leave Request #{$request_id} Rejected",
                    "Your {$lt} request ({$req['start_date']} to {$req['end_date']}) was rejected. Reason: {$cleanRemarks}",
                    'hrms_leave_requests',
                    $request_id,
                    'my-leaves.php',
                    'leave_rej:' . $request_id
                );
            } elseif ($act === 'revoke_approved') {
                if ($curStatus !== 'approved') {
                    throw new RuntimeException("Only Approved leave requests can be revoked (current status: {$curStatus}).", 409);
                }

                // Enforce payroll-lock guard across every affected date BEFORE mutating balances or attendance
                if (!empty($dayDates)) {
                    $ph = implode(',', array_fill(0, count($dayDates), '?'));
                    $lkSt = $pdo->prepare(
                        "SELECT attendance_date FROM hrms_attendance_records
                         WHERE employee_id = ? AND attendance_date IN ({$ph}) AND payroll_locked = 1
                         LIMIT 1" . hrms_for_update_clause($pdo)
                    );
                    $lkSt->execute(array_merge([$empId], $dayDates));
                    $lockedDate = $lkSt->fetchColumn();
                    if ($lockedDate) {
                        throw new RuntimeException(
                            "Cannot revoke approved leave #{$request_id}: attendance on {$lockedDate} is payroll-locked.",
                            409
                        );
                    }
                }

                // Reverse consumed paid/LWP ledger entries atomically
                hrms_leave_balance_reverse_consumption(
                    $pdo,
                    $cycleId,
                    $empId,
                    $lt,
                    $paidUnits,
                    $lwpUnits,
                    $request_id,
                    $actorAdminId,
                    $cleanRemarks
                );

                $pdo->prepare(
                    "UPDATE hrms_leave_requests
                     SET status = 'revoked', revoked_by_admin_id = ?, revoked_at = ?, revoke_reason = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([$actorAdminId, $now, $cleanRemarks, $now, $request_id]);

                $pdo->prepare("UPDATE hrms_leave_request_days SET is_active = 0 WHERE leave_request_id = ?")
                    ->execute([$request_id]);

                if (function_exists('hrms_revert_revoked_leave_attendance')) {
                    hrms_revert_revoked_leave_attendance($pdo, $request_id, $dayDates, $empId);
                }

                if (function_exists('hrms_log_audit')) {
                    hrms_log_audit($pdo, [
                        'entity_type' => 'hrms_leave_requests',
                        'entity_id'   => $request_id,
                        'employee_id' => $empId,
                        'action_type' => 'leave_revoked',
                        'before'      => ['status' => 'approved', 'paid_days' => $req['paid_days'], 'lwp_days' => $req['lwp_days']],
                        'after'       => ['status' => 'revoked', 'balance_restored' => true],
                        'reason'      => $cleanRemarks,
                        'summary'     => "Revoked approved {$lt} leave request #{$request_id} for {$profile['full_name']}",
                    ]);
                }

                hrms_notify_staff(
                    $pdo,
                    $empId,
                    'leave',
                    'leave_revoked',
                    "Approved Leave Request #{$request_id} Revoked",
                    "Your previously approved {$lt} request ({$req['start_date']} to {$req['end_date']}) was revoked and eligible balance restored. Reason: {$cleanRemarks}",
                    'hrms_leave_requests',
                    $request_id,
                    'my-leaves.php',
                    'leave_rev:' . $request_id
                );
            }

            $saved = hrms_get_leave_request_details($pdo, $request_id);
            if ($ownTx) {
                $pdo->commit();
            }
            return $saved;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_get_leave_request_details')) {
    function hrms_get_leave_request_details(PDO $pdo, int $request_id): ?array {
        $st = $pdo->prepare(
            "SELECT lr.*,
                    e.employee_id AS emp_code, e.full_name, e.department, e.designation, e.admin_id AS owner_admin_id,
                    lc.cycle_start_date, lc.cycle_end_date,
                    rev.username AS reviewer_username,
                    ret.username AS returned_by_username,
                    rvk.username AS revoked_by_username,
                    can.username AS cancelled_by_username
             FROM hrms_leave_requests lr
             INNER JOIN employees e ON e.id = lr.employee_id
             INNER JOIN hrms_leave_cycles lc ON lc.id = lr.cycle_id
             LEFT JOIN admins rev ON rev.id = lr.reviewed_by_admin_id
             LEFT JOIN admins ret ON ret.id = lr.returned_by_admin_id
             LEFT JOIN admins rvk ON rvk.id = lr.revoked_by_admin_id
             LEFT JOIN admins can ON can.id = lr.cancelled_by_admin_id
             WHERE lr.id = ? LIMIT 1"
        );
        $st->execute([$request_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $dSt = $pdo->prepare(
            "SELECT id, leave_date, day_portion, day_weight, is_lwp, is_active
             FROM hrms_leave_request_days
             WHERE leave_request_id = ?
             ORDER BY leave_date ASC, id ASC"
        );
        $dSt->execute([$request_id]);
        $row['days'] = $dSt->fetchAll(PDO::FETCH_ASSOC);
        $row['has_document'] = !empty($row['document_path']);
        // Never expose filesystem paths in API payloads
        unset($row['document_path']);
        return $row;
    }
}

if (!function_exists('hrms_list_leave_requests')) {
    function hrms_list_leave_requests(PDO $pdo, array $filters = [], int $page = 1, int $per_page = 20, bool $all_rows = false): array {
        $page = max(1, $page);
        $per_page = max(5, min(100, $per_page));
        $w = ['1=1'];
        $p = [];

        if (!empty($filters['employee_id'])) {
            $w[] = 'lr.employee_id = ?';
            $p[] = (int)$filters['employee_id'];
        }
        if (!empty($filters['cycle_id'])) {
            $w[] = 'lr.cycle_id = ?';
            $p[] = (int)$filters['cycle_id'];
        }
        $status = strtolower(trim((string)($filters['status'] ?? '')));
        if ($status !== '' && $status !== 'all') {
            if (!array_key_exists($status, hrms_leave_status_catalog())) {
                throw new InvalidArgumentException('Invalid status filter.', 422);
            }
            $w[] = 'lr.status = ?';
            $p[] = $status;
        }
        $lt = strtoupper(trim((string)($filters['leave_type'] ?? '')));
        if ($lt !== '' && $lt !== 'ALL') {
            if (!array_key_exists($lt, hrms_leave_all_types())) {
                throw new InvalidArgumentException('Invalid leave type filter.', 422);
            }
            $w[] = 'lr.leave_type = ?';
            $p[] = $lt;
        }
        if (!empty($filters['department'])) {
            $w[] = 'e.department = ?';
            $p[] = trim((string)$filters['department']);
        }
        if (!empty($filters['from_date'])) {
            $from = hrms_normalize_date((string)$filters['from_date'], false, 'From Date');
            if ($from) {
                $w[] = 'lr.end_date >= ?';
                $p[] = $from;
            }
        }
        if (!empty($filters['to_date'])) {
            $to = hrms_normalize_date((string)$filters['to_date'], false, 'To Date');
            if ($to) {
                $w[] = 'lr.start_date <= ?';
                $p[] = $to;
            }
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $w[] = '(e.employee_id LIKE ? OR e.full_name LIKE ? OR COALESCE(e.department, \'\') LIKE ? OR lr.reason LIKE ?)';
            array_push($p, $like, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $w);
        $cntSt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM hrms_leave_requests lr
             INNER JOIN employees e ON e.id = lr.employee_id
             WHERE {$whereSql}"
        );
        $cntSt->execute($p);
        $total = (int)$cntSt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $per_page));
        $limitSql = $all_rows ? 'LIMIT 10000' : '';
        if (!$all_rows) {
            if ($page > $totalPages) {
                $page = $totalPages;
            }
            $offset = ($page - 1) * $per_page;
            $limitSql = "LIMIT {$per_page} OFFSET {$offset}";
        }

        $st = $pdo->prepare(
            "SELECT lr.id, lr.employee_id, lr.cycle_id, lr.leave_type, lr.start_date, lr.end_date, lr.day_portion,
                    lr.total_days, lr.paid_days, lr.lwp_days,
                    lr.lwp_consent_given, lr.lwp_consent_at,
                    lr.reason,
                    (CASE WHEN lr.document_path IS NOT NULL AND lr.document_path <> '' THEN 1 ELSE 0 END) AS has_document,
                    lr.document_original_name, lr.document_mime_type, lr.document_size_bytes,
                    lr.status, lr.reviewed_by_admin_id, lr.reviewed_at, lr.reviewer_remarks,
                    lr.returned_by_admin_id, lr.returned_at, lr.return_remarks, lr.resubmitted_at, lr.revision_count,
                    lr.revoked_by_admin_id, lr.revoked_at, lr.revoke_reason,
                    lr.cancelled_by_admin_id, lr.cancelled_at,
                    lr.created_at, lr.updated_at,
                    e.employee_id AS emp_code, e.full_name, COALESCE(e.department, '') AS department,
                    COALESCE(e.designation, '') AS designation, e.admin_id AS owner_admin_id,
                    lc.cycle_start_date, lc.cycle_end_date,
                    COALESCE(rev.username, '') AS reviewer_username,
                    COALESCE(ret.username, '') AS returned_by_username,
                    COALESCE(rvk.username, '') AS revoked_by_username
             FROM hrms_leave_requests lr
             INNER JOIN employees e ON e.id = lr.employee_id
             INNER JOIN hrms_leave_cycles lc ON lc.id = lr.cycle_id
             LEFT JOIN admins rev ON rev.id = lr.reviewed_by_admin_id
             LEFT JOIN admins ret ON ret.id = lr.returned_by_admin_id
             LEFT JOIN admins rvk ON rvk.id = lr.revoked_by_admin_id
             WHERE {$whereSql}
             ORDER BY CASE lr.status WHEN 'pending' THEN 1 WHEN 'returned' THEN 2 ELSE 3 END ASC, lr.id DESC
             {$limitSql}"
        );
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return [
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $all_rows ? 1 : $page,
            'per_page'    => $per_page,
            'total_pages' => $all_rows ? 1 : $totalPages,
        ];
    }
}

if (!function_exists('hrms_get_admin_leave_kpis')) {
    function hrms_get_admin_leave_kpis(PDO $pdo, ?string $todayDate = null): array {
        $today = $todayDate ?: date('Y-m-d');
        $monthStart = substr($today, 0, 7) . '-01';
        $monthEnd = date('Y-m-t', strtotime($monthStart));

        $st = $pdo->prepare(
            "SELECT
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN status = 'returned' THEN 1 ELSE 0 END) AS returned_count,
                SUM(CASE WHEN status = 'approved' AND start_date <= ? AND end_date >= ? THEN 1 ELSE 0 END) AS approved_this_month
             FROM hrms_leave_requests"
        );
        $st->execute([$monthEnd, $monthStart]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];

        $onLeaveSt = $pdo->prepare(
            "SELECT COUNT(DISTINCT d.employee_id)
             FROM hrms_leave_request_days d
             INNER JOIN hrms_leave_requests r ON r.id = d.leave_request_id
             WHERE d.leave_date = ? AND d.is_active = 1 AND r.status = 'approved'"
        );
        $onLeaveSt->execute([$today]);

        return [
            'pending_count'       => (int)($row['pending_count'] ?? 0),
            'returned_count'      => (int)($row['returned_count'] ?? 0),
            'approved_this_month' => (int)($row['approved_this_month'] ?? 0),
            'on_leave_today'      => (int)$onLeaveSt->fetchColumn(),
        ];
    }
}

if (!function_exists('hrms_build_leave_csv_string')) {
    /**
     * Formula-safe CSV export for Admin Leave Management (strictly gated by `can_export_attendance`).
     */
    function hrms_build_leave_csv_string(PDO $pdo, array $filters = []): string {
        if (!can_hrms('can_export_attendance', $pdo)) {
            throw new RuntimeException('Access denied. Requires Export Attendance Reports permission.', 403);
        }
        require_once __DIR__ . '/hrms_report_service.php';
        $data = hrms_list_leave_requests($pdo, $filters, 1, 10000, true);
        $cols = [
            'Request ID', 'Emp Code', 'Employee Name', 'Department', 'Leave Type',
            'Start Date', 'End Date', 'Portion', 'Total Days', 'Paid Days', 'LWP Days',
            'LWP Consent', 'Status', 'Revisions', 'Reason', 'Reviewer', 'Remarks', 'Created At',
        ];
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array_map('hrms_csv_escape_cell', $cols), ',', '"', '');
        foreach ($data['rows'] as $r) {
            $effRemarks = $r['reviewer_remarks'] ?: ($r['return_remarks'] ?: ($r['revoke_reason'] ?: ''));
            $effActor = $r['reviewer_username'] ?: ($r['returned_by_username'] ?: ($r['revoked_by_username'] ?: ''));
            $line = [
                $r['id'],
                $r['emp_code'],
                $r['full_name'],
                $r['department'],
                $r['leave_type'],
                $r['start_date'],
                $r['end_date'],
                $r['day_portion'],
                $r['total_days'],
                $r['paid_days'],
                $r['lwp_days'],
                (int)$r['lwp_consent_given'] === 1 ? 'Yes' : 'No',
                $r['status'],
                $r['revision_count'],
                $r['reason'],
                $effActor,
                $effRemarks,
                $r['created_at'],
            ];
            fputcsv($fh, array_map('hrms_csv_escape_cell', $line), ',', '"', '');
        }
        rewind($fh);
        $csv = (string)stream_get_contents($fh);
        fclose($fh);

        if (function_exists('hrms_log_audit')) {
            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_leave_requests',
                'entity_id'   => null,
                'action_type' => 'leave_csv_exported',
                'after'       => ['filters' => $filters, 'row_count' => count($data['rows'])],
                'summary'     => 'Exported leave management CSV (' . count($data['rows']) . ' rows)',
            ]);
        }
        return $csv;
    }
}
