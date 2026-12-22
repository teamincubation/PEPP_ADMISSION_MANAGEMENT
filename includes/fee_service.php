<?php
/**
 * PEPP Learning ERP — Centralized Course Fee Locking, Historical Price Protection
 * & Installment Integrity Service (Migration #74 / OD-CF-1 through OD-CF-10).
 *
 * PHP 8.0.30+ compatible. Zero runtime DDL. Integer paise arithmetic throughout.
 *
 * Core Rules Enforced:
 *   - NULL on course_fee_snapshot strictly means unknown / unresolved historical fee.
 *   - 0.00 is a valid monetary fee (free course or 100% scholarship); NEVER use NULLIF(..., 0).
 *   - Catalogue fee changes never alter existing users, installments, or invoices.
 *   - Historical paid installments and issued invoices are immutable (zero hard deletes).
 */

if (!defined('PEPP_FEE_QUOTE_TTL_SECONDS')) {
    define('PEPP_FEE_QUOTE_TTL_SECONDS', 1800); // 30 minutes (OD-CF-2)
}

/* ============================================================================
 * 1. INTEGER PAISE ARITHMETIC (EXACT DECIMAL-SAFE MONEY HELPERS)
 * ============================================================================ */

/**
 * Convert a rupee value (string|int|float|null) to exact integer paise.
 * Avoids float binary drift by parsing decimal strings directly when possible.
 */
function pepp_rupees_to_paise($amount): int {
    if ($amount === null || $amount === '') {
        return 0;
    }
    if (is_int($amount)) {
        return $amount * 100;
    }
    $raw = trim((string)$amount);
    if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $raw, $m)) {
        $sign = ($m[1] === '-') ? -1 : 1;
        $whole = (int)$m[2];
        $fracStr = $m[3] ?? '';
        $fracPadded = str_pad(substr($fracStr, 0, 2), 2, '0', STR_PAD_RIGHT);
        $paise = ($whole * 100) + (int)$fracPadded;
        if (strlen($fracStr) > 2 && (int)$fracStr[2] >= 5) {
            $paise += 1;
        }
        return $sign * $paise;
    }
    if (!is_numeric($amount) || !is_finite((float)$amount)) {
        throw new InvalidArgumentException('Invalid monetary amount.');
    }
    return (int)round((float)$amount * 100);
}

/**
 * Validate and parse a non-negative monetary input to exact integer paise.
 */
function pepp_parse_non_negative_paise($raw, string $fieldLabel = 'Amount', int $maxPaise = 999999999): int {
    if ($raw === null || trim((string)$raw) === '') {
        return 0;
    }
    $str = trim((string)$raw);
    if (!is_numeric($str) || !is_finite((float)$str)) {
        throw new InvalidArgumentException("{$fieldLabel} must be a valid number.");
    }
    $paise = pepp_rupees_to_paise($str);
    if ($paise < 0) {
        throw new InvalidArgumentException("{$fieldLabel} cannot be negative.");
    }
    if ($paise > $maxPaise) {
        throw new InvalidArgumentException("{$fieldLabel} exceeds the allowed limit.");
    }
    return $paise;
}

function pepp_paise_to_rupees(int $paise): float {
    return round($paise / 100, 2);
}

function pepp_paise_to_decimal_str(int $paise): string {
    $sign = $paise < 0 ? '-' : '';
    $abs = abs($paise);
    return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
}

function pepp_format_paise_inr(int $paise, bool $alwaysDecimals = false): string {
    $sign = $paise < 0 ? '-' : '';
    $abs = abs($paise);
    $decimals = ($alwaysDecimals || ($abs % 100 !== 0)) ? 2 : 0;
    return $sign . '₹' . number_format($abs / 100, $decimals);
}

/**
 * Deterministic integer-paise installment splitter (OD-CF-5).
 * Eliminates the +₹1.00 Math.round() over-schedule defect permanently.
 * When remaining_paise is an exact whole-rupee amount, splits cleanly into
 * whole rupees with the remainder assigned to the final installment.
 *
 * @return int[] array of exact paise amounts summing strictly to $remaining_paise
 */
function pepp_distribute_paise(int $remaining_paise, int $slots): array {
    if ($slots <= 0) {
        return [];
    }
    if ($remaining_paise <= 0) {
        return array_fill(0, $slots, 0);
    }
    if ($slots === 1) {
        return [$remaining_paise];
    }

    if ($remaining_paise % 100 === 0) {
        $totalRupees = intdiv($remaining_paise, 100);
        $baseRupees  = intdiv($totalRupees, $slots);
        $remRupees   = $totalRupees - ($baseRupees * $slots);
        $parts = array_fill(0, $slots, $baseRupees * 100);
        $parts[$slots - 1] += ($remRupees * 100);
        return $parts;
    }

    $basePaise = intdiv($remaining_paise, $slots);
    $remPaise  = $remaining_paise - ($basePaise * $slots);
    $parts = array_fill(0, $slots, $basePaise);
    $parts[$slots - 1] += $remPaise;
    return $parts;
}

/* ============================================================================
 * 2. SCHEMA FEATURE DETECTION (ZERO RUNTIME DDL — SAFE PRE/POST MIGRATION 74)
 * ============================================================================ */

function pepp_fee_column_exists(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = spl_object_id($pdo) . ':' . $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $cols = $pdo->query("PRAGMA table_info(`{$table}`)")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cols as $c) {
                if (strcasecmp((string)$c['name'], $column) === 0) {
                    return $cache[$key] = true;
                }
            }
            return $cache[$key] = false;
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $stmt->execute([$table, $column]);
        return $cache[$key] = ((int)$stmt->fetchColumn() > 0);
    } catch (Throwable $e) {
        return false;
    }
}

function pepp_fee_table_exists(PDO $pdo, string $table): bool {
    if (function_exists('pepp_probe_table_exists')) {
        return pepp_probe_table_exists($pdo, $table) === true;
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
            $stmt->execute([$table]);
            return (bool)$stmt->fetchColumn();
        }
        return (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($table))->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function pepp_fee_protection_ui_enabled(PDO $pdo): bool {
    if (!pepp_fee_column_exists($pdo, 'users', 'course_fee_snapshot')) {
        return false;
    }
    try {
        if (function_exists('pepp_get_admin_setting')) {
            return pepp_get_admin_setting($pdo, 'course_fee_protection_ui_enabled', '0') === '1';
        }
        $stmt = $pdo->prepare("SELECT setting_value FROM admin_settings WHERE setting_name = 'course_fee_protection_ui_enabled' LIMIT 1");
        $stmt->execute();
        return ((string)$stmt->fetchColumn()) === '1';
    } catch (Throwable $e) {
        return false;
    }
}

function pepp_fee_now_sql(PDO $pdo): string {
    return ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : 'NOW()';
}

function pepp_fee_for_update(PDO $pdo): string {
    return ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') ? ' FOR UPDATE' : '';
}

function pepp_fee_for_share(PDO $pdo): string {
    return ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') ? ' LOCK IN SHARE MODE' : '';
}

/* ============================================================================
 * 3. SERVER-SIGNED HMAC REGISTRATION FEE QUOTES (OD-CF-2)
 * ============================================================================ */

/**
 * Validate an HMAC signing secret (BLK-P3-4): must be a trimmed string of at least
 * 32 characters (64 hex chars recommended) and must never contain a placeholder marker.
 */
function pepp_fee_quote_is_valid_secret($secret): bool {
    if (!is_string($secret)) {
        return false;
    }
    if (strlen($secret) < 32 || trim($secret) !== $secret) {
        return false;
    }
    if (stripos($secret, 'CHANGE_ME') !== false) {
        return false;
    }
    return true;
}

/**
 * Log a non-secret operational warning at most once per unique code per request.
 */
function pepp_fee_quote_log_secret_warning(string $code, string $message): void {
    static $logged = [];
    if (isset($logged[$code])) {
        return;
    }
    $logged[$code] = true;
    error_log('[PEPP-FEE-QUOTE] ' . $message);
}

/**
 * Inspect configured HMAC secret status without ever returning or exposing secret material.
 * Used for safe deployment readiness verification and key-rotation diagnostics.
 */
function pepp_fee_quote_secret_status(): array {
    $hasPrev = false;
    $prevRaw = defined('PEPP_FEE_QUOTE_HMAC_SECRET_PREVIOUS')
        ? PEPP_FEE_QUOTE_HMAC_SECRET_PREVIOUS
        : getenv('PEPP_FEE_QUOTE_HMAC_SECRET_PREVIOUS');
    if (is_string($prevRaw) && $prevRaw !== '') {
        $hasPrev = pepp_fee_quote_is_valid_secret($prevRaw);
    }

    if (defined('PEPP_FEE_QUOTE_HMAC_SECRET')) {
        $val = PEPP_FEE_QUOTE_HMAC_SECRET;
        $ok = pepp_fee_quote_is_valid_secret($val);
        return [
            'configured'   => true,
            'valid'        => $ok,
            'source'       => 'PEPP_FEE_QUOTE_HMAC_SECRET',
            'length'       => is_string($val) ? strlen($val) : 0,
            'is_64_hex'    => is_string($val) && preg_match('/^[0-9a-f]{64}$/i', $val) === 1,
            'has_previous' => $hasPrev,
        ];
    }

    $envPrimary = getenv('PEPP_FEE_QUOTE_HMAC_SECRET');
    if (is_string($envPrimary) && $envPrimary !== '') {
        $ok = pepp_fee_quote_is_valid_secret($envPrimary);
        return [
            'configured'   => true,
            'valid'        => $ok,
            'source'       => 'ENV_PEPP_FEE_QUOTE_HMAC_SECRET',
            'length'       => strlen($envPrimary),
            'is_64_hex'    => preg_match('/^[0-9a-f]{64}$/i', $envPrimary) === 1,
            'has_previous' => $hasPrev,
        ];
    }

    if (defined('FEE_QUOTE_HMAC_SECRET') && FEE_QUOTE_HMAC_SECRET !== 'CHANGE_ME_FEE_QUOTE') {
        $val = FEE_QUOTE_HMAC_SECRET;
        $ok = pepp_fee_quote_is_valid_secret($val);
        return [
            'configured'   => true,
            'valid'        => $ok,
            'source'       => 'FEE_QUOTE_HMAC_SECRET',
            'length'       => is_string($val) ? strlen($val) : 0,
            'is_64_hex'    => is_string($val) && preg_match('/^[0-9a-f]{64}$/i', $val) === 1,
            'has_previous' => $hasPrev,
        ];
    }

    $envLegacy = getenv('FEE_QUOTE_HMAC_SECRET');
    if (is_string($envLegacy) && $envLegacy !== '') {
        $ok = pepp_fee_quote_is_valid_secret($envLegacy);
        return [
            'configured'   => true,
            'valid'        => $ok,
            'source'       => 'ENV_FEE_QUOTE_HMAC_SECRET',
            'length'       => strlen($envLegacy),
            'is_64_hex'    => preg_match('/^[0-9a-f]{64}$/i', $envLegacy) === 1,
            'has_previous' => $hasPrev,
        ];
    }

    if (defined('INVOICE_HMAC_SECRET') && pepp_fee_quote_is_valid_secret(INVOICE_HMAC_SECRET)) {
        return [
            'configured'   => false,
            'valid'        => true,
            'source'       => 'INVOICE_HMAC_SECRET_DERIVED',
            'length'       => 64,
            'is_64_hex'    => true,
            'has_previous' => $hasPrev,
        ];
    }

    if (defined('DB_PASS') && is_string(DB_PASS) && strlen(DB_PASS) >= 8) {
        return [
            'configured'   => false,
            'valid'        => true,
            'source'       => 'DB_CREDENTIAL_DERIVED_FALLBACK',
            'length'       => 64,
            'is_64_hex'    => true,
            'has_previous' => $hasPrev,
        ];
    }

    return [
        'configured'   => false,
        'valid'        => false,
        'source'       => 'MISSING',
        'length'       => 0,
        'is_64_hex'    => false,
        'has_previous' => $hasPrev,
    ];
}

/**
 * Resolve the active HMAC-SHA256 signing key.
 * Fails safely (returns null) if an explicitly configured secret is invalid/weak/placeholder
 * or if no strong secret/fallback exists. Never signs with a weak or hardcoded placeholder.
 */
function pepp_fee_quote_signing_key(): ?string {
    if (defined('PEPP_FEE_QUOTE_HMAC_SECRET')) {
        if (pepp_fee_quote_is_valid_secret(PEPP_FEE_QUOTE_HMAC_SECRET)) {
            return (string)PEPP_FEE_QUOTE_HMAC_SECRET;
        }
        pepp_fee_quote_log_secret_warning(
            'invalid_primary',
            'Configured PEPP_FEE_QUOTE_HMAC_SECRET is invalid, placeholder, or shorter than 32 chars; failing closed.'
        );
        return null;
    }

    $envPrimary = getenv('PEPP_FEE_QUOTE_HMAC_SECRET');
    if (is_string($envPrimary) && $envPrimary !== '') {
        if (pepp_fee_quote_is_valid_secret($envPrimary)) {
            return $envPrimary;
        }
        pepp_fee_quote_log_secret_warning(
            'invalid_env_primary',
            'Environment PEPP_FEE_QUOTE_HMAC_SECRET is invalid, placeholder, or shorter than 32 chars; failing closed.'
        );
        return null;
    }

    if (defined('FEE_QUOTE_HMAC_SECRET') && FEE_QUOTE_HMAC_SECRET !== 'CHANGE_ME_FEE_QUOTE') {
        if (pepp_fee_quote_is_valid_secret(FEE_QUOTE_HMAC_SECRET)) {
            return (string)FEE_QUOTE_HMAC_SECRET;
        }
        pepp_fee_quote_log_secret_warning(
            'invalid_alias',
            'Configured FEE_QUOTE_HMAC_SECRET is invalid, placeholder, or shorter than 32 chars; failing closed.'
        );
        return null;
    }

    $envLegacy = getenv('FEE_QUOTE_HMAC_SECRET');
    if (is_string($envLegacy) && $envLegacy !== '') {
        if (pepp_fee_quote_is_valid_secret($envLegacy)) {
            return $envLegacy;
        }
        pepp_fee_quote_log_secret_warning(
            'invalid_env_alias',
            'Environment FEE_QUOTE_HMAC_SECRET is invalid, placeholder, or shorter than 32 chars; failing closed.'
        );
        return null;
    }

    if (defined('INVOICE_HMAC_SECRET') && pepp_fee_quote_is_valid_secret(INVOICE_HMAC_SECRET)) {
        pepp_fee_quote_log_secret_warning(
            'derived_invoice_fallback',
            'Dedicated PEPP_FEE_QUOTE_HMAC_SECRET not configured; using domain-separated INVOICE_HMAC_SECRET fallback.'
        );
        return hash('sha256', 'pepp_fee_quote_v1|' . INVOICE_HMAC_SECRET);
    }

    $envInv = getenv('INVOICE_HMAC_SECRET');
    if (is_string($envInv) && pepp_fee_quote_is_valid_secret($envInv)) {
        pepp_fee_quote_log_secret_warning(
            'derived_env_invoice_fallback',
            'Dedicated PEPP_FEE_QUOTE_HMAC_SECRET not configured; using domain-separated env INVOICE_HMAC_SECRET fallback.'
        );
        return hash('sha256', 'pepp_fee_quote_v1|' . $envInv);
    }

    // Production safety fallback only when a strong non-empty DB_PASS exists; never derive from an empty password
    if (defined('DB_PASS') && is_string(DB_PASS) && strlen(DB_PASS) >= 8) {
        pepp_fee_quote_log_secret_warning(
            'derived_db_fallback',
            'Dedicated PEPP_FEE_QUOTE_HMAC_SECRET not configured; using domain-separated DB-credential fallback.'
        );
        $dbSalt = DB_PASS . '|' . (defined('DB_NAME') ? (string)DB_NAME : '') . '|' . __FILE__;
        return hash('sha256', 'pepp_fee_quote_fallback_v1|' . $dbSalt);
    }

    pepp_fee_quote_log_secret_warning(
        'missing_secret',
        'No valid PEPP_FEE_QUOTE_HMAC_SECRET or strong fallback available; fee quote signing failed closed.'
    );
    return null;
}

/**
 * Return active + optional previous (verify-only) HMAC keys for zero-downtime key rotation.
 * During a 35-minute rotation grace window, define PEPP_FEE_QUOTE_HMAC_SECRET_PREVIOUS
 * alongside the new PEPP_FEE_QUOTE_HMAC_SECRET so outstanding 30-minute quotes remain valid.
 */
function pepp_fee_quote_verification_keys(): array {
    $keys = [];
    $primary = pepp_fee_quote_signing_key();
    if ($primary !== null) {
        $keys[] = $primary;
    }
    $prevRaw = defined('PEPP_FEE_QUOTE_HMAC_SECRET_PREVIOUS')
        ? PEPP_FEE_QUOTE_HMAC_SECRET_PREVIOUS
        : getenv('PEPP_FEE_QUOTE_HMAC_SECRET_PREVIOUS');
    if (is_string($prevRaw) && $prevRaw !== '') {
        if (pepp_fee_quote_is_valid_secret($prevRaw)) {
            if ($primary === null || !hash_equals($primary, $prevRaw)) {
                $keys[] = $prevRaw;
            }
        } else {
            pepp_fee_quote_log_secret_warning(
                'invalid_previous',
                'Configured PEPP_FEE_QUOTE_HMAC_SECRET_PREVIOUS is invalid or too short; ignoring previous rotation key.'
            );
        }
    }
    return $keys;
}

function pepp_b64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function pepp_b64url_decode(string $data): ?string {
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return ($decoded === false) ? null : $decoded;
}

function pepp_fee_quote_context_hash(?string $context = null): string {
    if ($context === null) {
        $sid = (session_status() === PHP_SESSION_ACTIVE) ? session_id() : '';
        $context = $sid !== '' ? ('sess:' . $sid) : 'public';
    }
    return substr(hash('sha256', 'ctx|' . $context), 0, 24);
}

/**
 * Issue an HMAC-SHA256 signed 30-minute fee quote bound to canonical course_id,
 * course_name, academic_year, exact quoted paise, issuance/expiry timestamps,
 * and registration session context.
 */
function pepp_issue_registration_fee_quote(
    array $courseRow,
    string $academicYear,
    ?int $now = null,
    ?string $context = null,
    int $ttlSeconds = PEPP_FEE_QUOTE_TTL_SECONDS
): array {
    $iat = $now ?? time();
    $exp = $iat + max(60, $ttlSeconds);
    $feePaise = pepp_rupees_to_paise($courseRow['total_fee'] ?? 0);
    $qid = bin2hex(random_bytes(16));
    $payload = [
        'v'   => 1,
        'qid' => $qid,
        'cid' => (int)($courseRow['id'] ?? 0),
        'cn'  => (string)($courseRow['course_name'] ?? ''),
        'ay'  => (string)$academicYear,
        'fp'  => $feePaise,
        'iat' => $iat,
        'exp' => $exp,
        'ctx' => pepp_fee_quote_context_hash($context),
    ];
    $signingKey = pepp_fee_quote_signing_key();
    if ($signingKey === null) {
        return [
            'token'          => '',
            'signed'         => false,
            'quote_id'       => '',
            'course_id'      => $payload['cid'],
            'course_name'    => $payload['cn'],
            'academic_year'  => $payload['ay'],
            'fee_paise'      => $feePaise,
            'fee_rupees'     => pepp_paise_to_rupees($feePaise),
            'issued_at'      => $iat,
            'expires_at'     => $exp,
            'ttl_seconds'    => $exp - $iat,
        ];
    }

    $encoded = pepp_b64url_encode(json_encode($payload, JSON_UNESCAPED_UNICODE));
    $sig = pepp_b64url_encode(hash_hmac('sha256', $encoded, $signingKey, true));

    return [
        'token'          => $encoded . '.' . $sig,
        'signed'         => true,
        'quote_id'       => $qid,
        'course_id'      => $payload['cid'],
        'course_name'    => $payload['cn'],
        'academic_year'  => $payload['ay'],
        'fee_paise'      => $feePaise,
        'fee_rupees'     => pepp_paise_to_rupees($feePaise),
        'issued_at'      => $iat,
        'expires_at'     => $exp,
        'ttl_seconds'    => $exp - $iat,
    ];
}

/**
 * Verify a server-signed registration quote token.
 * Returns status: 'valid' | 'expired' | 'mismatch' | 'invalid'.
 */
function pepp_verify_registration_fee_quote(
    string $token,
    int $expectedCourseId,
    string $expectedCourseName,
    string $expectedAcademicYear,
    ?int $now = null,
    ?string $context = null
): array {
    $fail = ['status' => 'invalid', 'payload' => null, 'reason' => 'Malformed or invalid fee quote signature.'];
    $token = trim($token);
    if ($token === '' || substr_count($token, '.') !== 1) {
        return $fail;
    }
    [$encoded, $sig] = explode('.', $token, 2);
    if ($encoded === '' || $sig === '') {
        return $fail;
    }
    $verifyKeys = pepp_fee_quote_verification_keys();
    if (empty($verifyKeys)) {
        return ['status' => 'invalid', 'payload' => null, 'reason' => 'Fee quote verification key unavailable.'];
    }
    $sigMatched = false;
    foreach ($verifyKeys as $vKey) {
        $expectedSig = pepp_b64url_encode(hash_hmac('sha256', $encoded, $vKey, true));
        if (hash_equals($expectedSig, $sig)) {
            $sigMatched = true;
            break;
        }
    }
    if (!$sigMatched) {
        return $fail;
    }
    $rawJson = pepp_b64url_decode($encoded);
    if ($rawJson === null) {
        return $fail;
    }
    $payload = json_decode($rawJson, true);
    if (!is_array($payload) || ($payload['v'] ?? 0) !== 1) {
        return $fail;
    }
    foreach (['qid', 'cid', 'cn', 'ay', 'fp', 'iat', 'exp', 'ctx'] as $reqKey) {
        if (!array_key_exists($reqKey, $payload)) {
            return $fail;
        }
    }
    if (!is_int($payload['fp']) || $payload['fp'] < 0 || !is_int($payload['iat']) || !is_int($payload['exp'])) {
        return $fail;
    }

    // Bind strictly to course identity, academic year, and registration context (prevents cross-course reuse)
    $expectedCtx = pepp_fee_quote_context_hash($context);
    if (
        (int)$payload['cid'] !== $expectedCourseId ||
        (string)$payload['cn'] !== $expectedCourseName ||
        (string)$payload['ay'] !== $expectedAcademicYear ||
        !hash_equals($expectedCtx, (string)$payload['ctx'])
    ) {
        return [
            'status'  => 'mismatch',
            'payload' => $payload,
            'reason'  => 'Quote does not match the selected course, academic year, or registration session.',
        ];
    }

    $ts = $now ?? time();
    if ($ts > (int)$payload['exp'] || $ts < ((int)$payload['iat'] - 60)) {
        return [
            'status'  => 'expired',
            'payload' => $payload,
            'reason'  => 'The 30-minute fee quote has expired.',
        ];
    }

    return [
        'status'  => 'valid',
        'payload' => $payload,
        'reason'  => '',
    ];
}

/* ============================================================================
 * 4. DETERMINISTIC COURSE & STUDENT FEE RESOLUTION
 * ============================================================================ */

/**
 * Resolve a single pepp_courses row deterministically.
 * Order:
 *   1. Exact course_id (when > 0)
 *   2. Exact (course_name, academic_year)
 *   3. Exact (course_name, 'All years')
 * Never crosses into an unrelated academic year.
 */
function pepp_resolve_course(
    PDO $pdo,
    ?int $courseId,
    string $courseName = '',
    string $academicYear = '',
    bool $activeOnly = false,
    string $lockMode = '' // '', 'FOR UPDATE', 'FOR SHARE'
): ?array {
    $lockSql = '';
    if ($lockMode === 'FOR UPDATE') {
        $lockSql = pepp_fee_for_update($pdo);
    } elseif ($lockMode === 'FOR SHARE') {
        $lockSql = pepp_fee_for_share($pdo);
    }
    $activeSql = $activeOnly ? " AND status = 'active'" : '';

    if ($courseId !== null && $courseId > 0) {
        $stmt = $pdo->prepare("SELECT * FROM pepp_courses WHERE id = ?{$activeSql} LIMIT 1{$lockSql}");
        $stmt->execute([$courseId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }

    $courseName = trim($courseName);
    $academicYear = trim($academicYear);
    if ($courseName === '') {
        return null;
    }

    if ($academicYear !== '') {
        $stmt = $pdo->prepare("SELECT * FROM pepp_courses WHERE course_name = ? AND academic_year = ?{$activeSql} LIMIT 1{$lockSql}");
        $stmt->execute([$courseName, $academicYear]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }

        $stmt = $pdo->prepare("SELECT * FROM pepp_courses WHERE course_name = ? AND academic_year = 'All years'{$activeSql} LIMIT 1{$lockSql}");
        $stmt->execute([$courseName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
        return null;
    }

    // Only when academic_year is explicitly empty: match uniquely or return null if ambiguous across years
    $stmt = $pdo->prepare("SELECT * FROM pepp_courses WHERE course_name = ?{$activeSql} ORDER BY CASE WHEN academic_year = 'All years' THEN 1 ELSE 0 END, id DESC LIMIT 2{$lockSql}");
    $stmt->execute([$courseName]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) === 1) {
        return $rows[0];
    }
    return null;
}

/**
 * Load student row together with canonical course resolution (no unscoped course_name JOIN!).
 */
function pepp_load_student_with_course(PDO $pdo, string $userId, bool $forUpdate = false): ?array {
    $lockSql = $forUpdate ? pepp_fee_for_update($pdo) : '';
    $stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1{$lockSql}");
    $stmt->execute([$userId]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$student) {
        return null;
    }

    $course = pepp_resolve_course(
        $pdo,
        isset($student['course_id']) && $student['course_id'] !== null ? (int)$student['course_id'] : null,
        (string)($student['pepp_course'] ?? ''),
        (string)($student['pepp_academic_year'] ?? ''),
        false,
        ''
    );

    $student['resolved_course_id']   = $course ? (int)$course['id'] : null;
    $student['catalogue_course_fee'] = $course ? (float)$course['total_fee'] : null;
    $student['course_fee']           = $student['catalogue_course_fee']; // backward-compat alias for catalogue reference only
    $student['course_type']          = $course['course_type'] ?? null;

    if (!empty($student['payment_account_id'])) {
        try {
            $paStmt = $pdo->prepare("SELECT account_name FROM payment_accounts WHERE id = ? LIMIT 1");
            $paStmt->execute([(int)$student['payment_account_id']]);
            $student['payment_account_name'] = $paStmt->fetchColumn() ?: null;
        } catch (Throwable $e) {
            $student['payment_account_name'] = null;
        }
    } else {
        $student['payment_account_name'] = null;
    }

    return $student;
}

/**
 * Authoritative single-source-of-truth financial snapshot for a student.
 * Strictly separates:
 *   1. catalogue_course_fee    (live pepp_courses.total_fee — informational only)
 *   2. enrolled_gross_fee      (users.course_fee_snapshot; NULL = unknown, 0.00 = valid free fee)
 *   3. approved_discount       (users.discount_amount for approved; coupon_discount preview for pending)
 *   4. net_payable             (users.total_fee for approved including 0.00; else snapshot - discount; NULL if unresolved)
 *   5. collected_amount        (users.paid_amount + SUM(COALESCE(paid_amount, amount) of approved/paid installments))
 *   6. outstanding_balance     (MAX(0, net_payable - collected_amount); NULL if net_payable unknown)
 *   7. overpaid_amount         (MAX(0, collected_amount - net_payable))
 *   8. scheduled_pending_amount(SUM(amount) of unpaid pending installments)
 */
function pepp_resolve_student_financials(PDO $pdo, array $student, ?array $installments = null): array {
    $userId = (string)($student['user_id'] ?? '');
    if ($installments === null && $userId !== '') {
        try {
            $stmt = $pdo->prepare("SELECT * FROM instalment_details WHERE user_id = ? ORDER BY instalment_number ASC");
            $stmt->execute([$userId]);
            $installments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $installments = [];
        }
    }
    $installments = $installments ?? [];

    // Resolve live catalogue fee purely as a separate informational value
    $cataloguePaise = null;
    $resolvedCourseId = isset($student['resolved_course_id']) ? $student['resolved_course_id'] : null;
    if (array_key_exists('catalogue_course_fee', $student) && $student['catalogue_course_fee'] !== null) {
        $cataloguePaise = pepp_rupees_to_paise($student['catalogue_course_fee']);
    } else {
        $courseRow = pepp_resolve_course(
            $pdo,
            isset($student['course_id']) && $student['course_id'] !== null ? (int)$student['course_id'] : null,
            (string)($student['pepp_course'] ?? ''),
            (string)($student['pepp_academic_year'] ?? ''),
            false,
            ''
        );
        if ($courseRow) {
            $cataloguePaise = pepp_rupees_to_paise($courseRow['total_fee']);
            $resolvedCourseId = (int)$courseRow['id'];
        }
    }

    // Locked enrolled gross course fee: NULL = unknown, 0 = valid ₹0.00 fee (NEVER NULLIF)
    $hasSnapshotCol = array_key_exists('course_fee_snapshot', $student);
    $enrolledGrossPaise = null;
    if ($hasSnapshotCol && $student['course_fee_snapshot'] !== null && $student['course_fee_snapshot'] !== '') {
        $enrolledGrossPaise = pepp_rupees_to_paise($student['course_fee_snapshot']);
    }

    $status = (string)($student['status'] ?? 'pending');
    $isApproved = ($status === 'approved');
    $feeReviewRequired = ((int)($student['fee_review_required'] ?? 0) === 1);
    $feeReviewReason   = (string)($student['fee_review_reason'] ?? '');
    $feeSource         = $student['course_fee_source'] ?? null;
    $feeLockedAt       = $student['course_fee_locked_at'] ?? null;

    // Approved discount vs registration coupon preview
    $discountPaise = $isApproved
        ? pepp_rupees_to_paise($student['discount_amount'] ?? 0)
        : pepp_rupees_to_paise($student['coupon_discount'] ?? 0);

    // Net payable: strictly honor stored users.total_fee for approved students (INCLUDING 0.00 scholarship!)
    $netPayablePaise = null;
    if ($isApproved && array_key_exists('total_fee', $student) && $student['total_fee'] !== null && $student['total_fee'] !== '') {
        $netPayablePaise = pepp_rupees_to_paise($student['total_fee']);
    } elseif ($enrolledGrossPaise !== null) {
        $netPayablePaise = max(0, $enrolledGrossPaise - $discountPaise);
    }

    // Installment aggregation in exact integer paise
    $regPaidPaise = pepp_rupees_to_paise($student['paid_amount'] ?? 0);
    $instPaidPaise = 0;
    $scheduledPendingPaise = 0;
    $paidInstCount = 0;
    $pendingInstCount = 0;
    $inflightInstNum = null;

    foreach ($installments as $inst) {
        $ist = (string)($inst['status'] ?? 'pending');
        if ($ist === 'approved' || $ist === 'paid') {
            $paidInstCount++;
            $effAmt = ($inst['paid_amount'] !== null && $inst['paid_amount'] !== '') ? $inst['paid_amount'] : $inst['amount'];
            $instPaidPaise += pepp_rupees_to_paise($effAmt);
        } elseif ($ist !== 'rejected') {
            $pendingInstCount++;
            $scheduledPendingPaise += pepp_rupees_to_paise($inst['amount']);
            if ($ist === 'pending' && !empty($inst['paid_date']) && $inflightInstNum === null) {
                $inflightInstNum = (int)$inst['instalment_number'];
            }
        }
    }

    $collectedPaise = $regPaidPaise + $instPaidPaise;
    $outstandingPaise = ($netPayablePaise !== null) ? max(0, $netPayablePaise - $collectedPaise) : null;
    $overpaidPaise    = ($netPayablePaise !== null) ? max(0, $collectedPaise - $netPayablePaise) : 0;
    $scheduleVariancePaise = ($netPayablePaise !== null)
        ? (($collectedPaise + $scheduledPendingPaise) - $netPayablePaise)
        : null;

    $feeUnresolved = ($enrolledGrossPaise === null) || $feeReviewRequired || ($feeSource === 'unresolved');
    $historicalProtected = ($enrolledGrossPaise !== null && $cataloguePaise !== null && $enrolledGrossPaise !== $cataloguePaise);

    return [
        'resolved_course_id'        => $resolvedCourseId,
        'catalogue_course_fee_paise'=> $cataloguePaise,
        'catalogue_course_fee'      => $cataloguePaise !== null ? pepp_paise_to_rupees($cataloguePaise) : null,
        'enrolled_gross_fee_paise'  => $enrolledGrossPaise,
        'enrolled_gross_fee'        => $enrolledGrossPaise !== null ? pepp_paise_to_rupees($enrolledGrossPaise) : null,
        'approved_discount_paise'   => $discountPaise,
        'approved_discount'         => pepp_paise_to_rupees($discountPaise),
        'net_payable_paise'         => $netPayablePaise,
        'net_payable'               => $netPayablePaise !== null ? pepp_paise_to_rupees($netPayablePaise) : null,
        'reg_paid_paise'            => $regPaidPaise,
        'reg_paid'                  => pepp_paise_to_rupees($regPaidPaise),
        'inst_paid_paise'           => $instPaidPaise,
        'inst_paid'                 => pepp_paise_to_rupees($instPaidPaise),
        'collected_paise'           => $collectedPaise,
        'collected_amount'          => pepp_paise_to_rupees($collectedPaise),
        'outstanding_paise'         => $outstandingPaise,
        'outstanding_balance'       => $outstandingPaise !== null ? pepp_paise_to_rupees($outstandingPaise) : null,
        'overpaid_paise'            => $overpaidPaise,
        'overpaid_amount'           => pepp_paise_to_rupees($overpaidPaise),
        'scheduled_pending_paise'   => $scheduledPendingPaise,
        'scheduled_pending_amount'  => pepp_paise_to_rupees($scheduledPendingPaise),
        'schedule_variance_paise'   => $scheduleVariancePaise,
        'schedule_variance'         => $scheduleVariancePaise !== null ? pepp_paise_to_rupees($scheduleVariancePaise) : null,
        'paid_installments_count'   => $paidInstCount,
        'pending_installments_count'=> $pendingInstCount,
        'has_paid_installments'     => ($paidInstCount > 0),
        'inflight_installment_num'  => $inflightInstNum,
        'is_fully_paid'             => ($netPayablePaise !== null && $outstandingPaise === 0),
        'fee_unresolved'            => $feeUnresolved,
        'fee_review_required'       => $feeReviewRequired,
        'fee_review_reason'         => $feeReviewReason,
        'course_fee_source'         => $feeSource,
        'course_fee_locked_at'      => $feeLockedAt,
        'historical_price_protected'=> $historicalProtected,
    ];
}

/* ============================================================================
 * 5. AUDIT RECORDING HELPER
 * ============================================================================ */

function pepp_insert_student_fee_revision(PDO $pdo, array $rec): void {
    if (!pepp_fee_table_exists($pdo, 'student_fee_revisions')) {
        return;
    }
    $nowSql = pepp_fee_now_sql($pdo);
    $stmt = $pdo->prepare("
        INSERT INTO student_fee_revisions (
            user_id, revision_type, old_course_id, new_course_id,
            old_course_fee_snapshot, new_course_fee_snapshot,
            old_discount_amount, new_discount_amount,
            old_total_fee, new_total_fee,
            reason, evidence_ref,
            authorized_by_admin_id, authorized_by_username, ip_address, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, {$nowSql})
    ");
    $stmt->execute([
        $rec['user_id'],
        $rec['revision_type'],
        $rec['old_course_id'] ?? null,
        $rec['new_course_id'] ?? null,
        array_key_exists('old_course_fee_snapshot', $rec) && $rec['old_course_fee_snapshot'] !== null ? pepp_paise_to_decimal_str((int)$rec['old_course_fee_snapshot']) : null,
        array_key_exists('new_course_fee_snapshot', $rec) && $rec['new_course_fee_snapshot'] !== null ? pepp_paise_to_decimal_str((int)$rec['new_course_fee_snapshot']) : null,
        array_key_exists('old_discount_amount', $rec) && $rec['old_discount_amount'] !== null ? pepp_paise_to_decimal_str((int)$rec['old_discount_amount']) : null,
        array_key_exists('new_discount_amount', $rec) && $rec['new_discount_amount'] !== null ? pepp_paise_to_decimal_str((int)$rec['new_discount_amount']) : null,
        array_key_exists('old_total_fee', $rec) && $rec['old_total_fee'] !== null ? pepp_paise_to_decimal_str((int)$rec['old_total_fee']) : null,
        array_key_exists('new_total_fee', $rec) && $rec['new_total_fee'] !== null ? pepp_paise_to_decimal_str((int)$rec['new_total_fee']) : null,
        trim((string)($rec['reason'] ?? '')),
        $rec['evidence_ref'] ?? null,
        $rec['admin_id'] ?? null,
        (string)($rec['admin_username'] ?? 'system'),
        $rec['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? null),
    ]);
}

function pepp_insert_course_price_history(PDO $pdo, array $rec): void {
    if (!pepp_fee_table_exists($pdo, 'pepp_course_price_history')) {
        return;
    }
    $nowSql = pepp_fee_now_sql($pdo);
    $stmt = $pdo->prepare("
        INSERT INTO pepp_course_price_history (
            course_id, course_name, academic_year,
            previous_fee, new_fee, change_type, effective_at,
            changed_by_admin_id, changed_by_username,
            reason, protected_students_count, ip_address, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, {$nowSql}, ?, ?, ?, ?, ?, {$nowSql})
    ");
    $stmt->execute([
        (int)$rec['course_id'],
        (string)$rec['course_name'],
        (string)$rec['academic_year'],
        array_key_exists('previous_fee_paise', $rec) && $rec['previous_fee_paise'] !== null ? pepp_paise_to_decimal_str((int)$rec['previous_fee_paise']) : null,
        pepp_paise_to_decimal_str((int)$rec['new_fee_paise']),
        (string)$rec['change_type'],
        $rec['admin_id'] ?? null,
        (string)($rec['admin_username'] ?? 'system'),
        trim((string)($rec['reason'] ?? '')),
        (int)($rec['protected_students_count'] ?? 0),
        $rec['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? null),
    ]);
}

/* ============================================================================
 * 6. TRANSACTIONAL CATALOGUE COURSE FEE UPDATE (OD-CF-6)
 * ============================================================================ */

/**
 * Atomically update a pepp_courses row.
 * Enforces dedicated fee-change authorization, mandatory reason, confirmation,
 * course_id-scoped rename cascade, price history logging, and zero mutation
 * of existing student fee snapshots/totals/installments/invoices.
 */
function pepp_update_catalogue_course_tx(PDO $pdo, array $input, array $actor): array {
    $courseId = (int)($input['course_id'] ?? 0);
    $newName  = trim((string)($input['course_name'] ?? ''));
    $newCode  = trim((string)($input['course_code'] ?? ''));
    $newYear  = trim((string)($input['academic_year'] ?? ''));
    $newType  = in_array($input['course_type'] ?? '', ['UG', 'PG', 'NCET', 'NET', 'KESA'], true) ? $input['course_type'] : 'UG';
    $canManageFee = !empty($actor['can_manage_course_fees']);
    $reason   = trim((string)($input['price_change_reason'] ?? ''));
    $confirmed = !empty($input['confirm_price_change']);

    if ($courseId <= 0 || $newName === '' || $newYear === '') {
        throw new InvalidArgumentException('Course ID, course name, and academic year are required.');
    }

    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }
    try {
        $lockSql = pepp_fee_for_update($pdo);
        $stmt = $pdo->prepare("SELECT * FROM pepp_courses WHERE id = ? LIMIT 1{$lockSql}");
        $stmt->execute([$courseId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            throw new RuntimeException('Course not found.');
        }

        // Duplicate (course_name, academic_year) check
        $dupStmt = $pdo->prepare("SELECT COUNT(*) FROM pepp_courses WHERE course_name = ? AND academic_year = ? AND id <> ?");
        $dupStmt->execute([$newName, $newYear, $courseId]);
        if ((int)$dupStmt->fetchColumn() > 0) {
            throw new RuntimeException('Another course with this name already exists for the selected academic year.');
        }

        $oldFeePaise = pepp_rupees_to_paise($existing['total_fee'] ?? 0);
        if (array_key_exists('total_fee', $input) && $input['total_fee'] !== '' && $input['total_fee'] !== null) {
            $requestedFeePaise = pepp_parse_non_negative_paise($input['total_fee'], 'Course fee');
        } else {
            $requestedFeePaise = $oldFeePaise;
        }

        $feeChanged = ($requestedFeePaise !== $oldFeePaise);
        if ($feeChanged) {
            if (!$canManageFee) {
                throw new RuntimeException('Access Denied: You do not have permission to change course catalogue fees.');
            }
            if (mb_strlen($reason) < 5) {
                throw new InvalidArgumentException('A reason (at least 5 characters) is mandatory when changing a course fee.');
            }
            if (mb_strlen($reason) > 500) {
                throw new InvalidArgumentException('Price change reason must not exceed 500 characters.');
            }
            if (!$confirmed) {
                throw new InvalidArgumentException('Explicit confirmation is required before saving a catalogue fee change.');
            }
        }
        $finalFeePaise = $feeChanged ? $requestedFeePaise : $oldFeePaise;

        // Count existing protected enrollments scoped to this course_id (or matching name+year)
        $hasCourseIdCol = pepp_fee_column_exists($pdo, 'users', 'course_id');
        if ($hasCourseIdCol) {
            $cntStmt = $pdo->prepare("
                SELECT COUNT(*) FROM users
                 WHERE course_id = ?
                    OR (course_id IS NULL AND pepp_course = ? AND (? = 'All years' OR pepp_academic_year = ?))
            ");
            $cntStmt->execute([$courseId, $existing['course_name'], $existing['academic_year'], $existing['academic_year']]);
        } else {
            $cntStmt = $pdo->prepare("
                SELECT COUNT(*) FROM users
                 WHERE pepp_course = ? AND (? = 'All years' OR pepp_academic_year = ?)
            ");
            $cntStmt->execute([$existing['course_name'], $existing['academic_year'], $existing['academic_year']]);
        }
        $protectedCount = (int)$cntStmt->fetchColumn();

        // Update ONLY pepp_courses (zero mutation to users.total_fee, course_fee_snapshot, installments, invoices)
        $upd = $pdo->prepare("UPDATE pepp_courses SET course_name = ?, course_code = ?, academic_year = ?, total_fee = ?, course_type = ? WHERE id = ?");
        $upd->execute([$newName, $newCode, $newYear, pepp_paise_to_decimal_str($finalFeePaise), $newType, $courseId]);

        // Course rename cascades ONLY to students belonging to THIS course_id (never cross-year)
        if ($existing['course_name'] !== $newName) {
            if ($hasCourseIdCol) {
                $pdo->prepare("
                    UPDATE users SET pepp_course = ?
                     WHERE course_id = ?
                        OR (course_id IS NULL AND pepp_course = ? AND (? = 'All years' OR pepp_academic_year = ?))
                ")->execute([$newName, $courseId, $existing['course_name'], $existing['academic_year'], $existing['academic_year']]);
            } else {
                $pdo->prepare("
                    UPDATE users SET pepp_course = ?
                     WHERE pepp_course = ? AND (? = 'All years' OR pepp_academic_year = ?)
                ")->execute([$newName, $existing['course_name'], $existing['academic_year'], $existing['academic_year']]);
            }
        }

        if ($feeChanged) {
            $changeType = ($finalFeePaise > $oldFeePaise) ? 'increase' : 'decrease';
            pepp_insert_course_price_history($pdo, [
                'course_id'                => $courseId,
                'course_name'              => $newName,
                'academic_year'            => $newYear,
                'previous_fee_paise'       => $oldFeePaise,
                'new_fee_paise'            => $finalFeePaise,
                'change_type'              => $changeType,
                'admin_id'                 => $actor['admin_id'] ?? null,
                'admin_username'           => $actor['admin_username'] ?? 'admin',
                'reason'                   => $reason,
                'protected_students_count' => $protectedCount,
                'ip_address'               => $actor['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? null),
            ]);
        }

        if ($startedTx) {
            $pdo->commit();
        }

        if (function_exists('log_admin_activity')) {
            $detail = $feeChanged
                ? sprintf(
                    'Updated catalogue fee for "%s" (%s, #%d): %s -> %s. Protected students: %d. Reason: %s',
                    $newName,
                    $newYear,
                    $courseId,
                    pepp_format_paise_inr($oldFeePaise, true),
                    pepp_format_paise_inr($finalFeePaise, true),
                    $protectedCount,
                    $reason
                )
                : sprintf('Updated course metadata for "%s" (%s, #%d) with no fee change.', $newName, $newYear, $courseId);
            log_admin_activity($pdo, (string)($actor['admin_username'] ?? 'admin'), $feeChanged ? 'course_fee_updated' : 'course_updated', $detail);
        }

        return [
            'ok'                       => true,
            'fee_changed'              => $feeChanged,
            'old_fee_paise'            => $oldFeePaise,
            'new_fee_paise'            => $finalFeePaise,
            'protected_students_count' => $protectedCount,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* ============================================================================
 * 7. TRANSACTIONAL DUE-DATE-ONLY EDIT (OD-CF-5 / INV-5)
 * ============================================================================ */

/**
 * Update ONLY due_date on unpaid pending installments.
 * Guarantees ZERO change to users.total_fee, discount_amount, or installment amounts,
 * and safely supports legacy schedules with ±₹1 rounding drift or overpayments.
 */
function pepp_edit_installment_due_dates_tx(PDO $pdo, string $userId, array $dueDatesByNum, string $reason, array $actor): array {
    $reason = trim($reason);
    if ($reason === '') {
        $reason = 'Installment due date(s) updated by admin';
    }
    $nowSql = pepp_fee_now_sql($pdo);
    $lockSql = pepp_fee_for_update($pdo);

    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }
    try {
        // Lock order: users -> instalment_details
        $stU = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1{$lockSql}");
        $stU->execute([$userId]);
        $user = $stU->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new RuntimeException('Student not found.');
        }

        $stI = $pdo->prepare("SELECT * FROM instalment_details WHERE user_id = ? ORDER BY instalment_number ASC{$lockSql}");
        $stI->execute([$userId]);
        $rows = $stI->fetchAll(PDO::FETCH_ASSOC);

        $changes = [];
        $prevDate = null;
        foreach ($rows as $row) {
            $num = (int)$row['instalment_number'];
            $isPaid = in_array((string)$row['status'], ['approved', 'paid'], true);
            $isInFlight = ((string)$row['status'] === 'pending' && !empty($row['paid_date']));

            if ($isPaid || $isInFlight) {
                $prevDate = (string)$row['due_date'];
                continue;
            }
            if (!array_key_exists($num, $dueDatesByNum)) {
                $prevDate = (string)$row['due_date'];
                continue;
            }
            $newDue = trim((string)$dueDatesByNum[$num]);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDue) || !checkdate((int)substr($newDue, 5, 2), (int)substr($newDue, 8, 2), (int)substr($newDue, 0, 4))) {
                throw new InvalidArgumentException("A valid due date (YYYY-MM-DD) is required for installment #{$num}.");
            }
            if ($prevDate !== null && $newDue < $prevDate) {
                throw new InvalidArgumentException("Due date for installment #{$num} ({$newDue}) cannot be earlier than the previous installment ({$prevDate}).");
            }
            $prevDate = $newDue;

            if ($newDue !== (string)$row['due_date']) {
                $upd = $pdo->prepare("UPDATE instalment_details SET due_date = ?, updated_at = {$nowSql} WHERE id = ? AND status = 'pending' AND paid_date IS NULL");
                $upd->execute([$newDue, (int)$row['id']]);
                $changes[] = "#{$num} ({$row['due_date']} -> {$newDue})";
            }
        }

        if (!empty($changes)) {
            $snapPaise = ($user['course_fee_snapshot'] ?? null) !== null ? pepp_rupees_to_paise($user['course_fee_snapshot']) : null;
            $discPaise = pepp_rupees_to_paise($user['discount_amount'] ?? 0);
            $tfPaise   = ($user['total_fee'] ?? null) !== null ? pepp_rupees_to_paise($user['total_fee']) : null;

            pepp_insert_student_fee_revision($pdo, [
                'user_id'                 => $userId,
                'revision_type'           => 'installment_due_date_edit',
                'old_course_id'           => $user['course_id'] ?? null,
                'new_course_id'           => $user['course_id'] ?? null,
                'old_course_fee_snapshot' => $snapPaise,
                'new_course_fee_snapshot' => $snapPaise,
                'old_discount_amount'     => $discPaise,
                'new_discount_amount'     => $discPaise,
                'old_total_fee'           => $tfPaise,
                'new_total_fee'           => $tfPaise,
                'reason'                  => $reason . ' [' . implode('; ', $changes) . ']',
                'admin_id'                => $actor['admin_id'] ?? null,
                'admin_username'          => $actor['admin_username'] ?? 'admin',
            ]);
        }

        if ($startedTx) {
            $pdo->commit();
        }

        $changeStr = empty($changes) ? 'No due dates changed' : implode('; ', $changes);
        if (function_exists('track_record')) {
            track_record($pdo, $userId, 'installment_due_dates_edited', "Due dates updated (amounts unchanged): {$changeStr}. Reason: {$reason}", (string)($actor['admin_username'] ?? 'admin'));
        }
        if (function_exists('log_admin_activity')) {
            log_admin_activity($pdo, (string)($actor['admin_username'] ?? 'admin'), 'installment_due_dates_edited', "Updated due dates for {$userId}: {$changeStr}");
        }

        return ['ok' => true, 'changes' => $changes];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* ============================================================================
 * 8. ATOMIC DISCOUNT & INSTALLMENT REDISTRIBUTION (OD-CF-9)
 * ============================================================================ */

/**
 * Atomically update discount_amount, total_fee, payment_plan, and unpaid
 * instalment_details strictly anchored to users.course_fee_snapshot (NEVER
 * live pepp_courses.total_fee!). Enforces stale-state check, paid-installment
 * immutability, exact integer-paise balance equality, and overpayment protection.
 */
function pepp_adjust_discount_and_schedule_tx(PDO $pdo, string $userId, array $input, array $actor): array {
    $allowedPlans = ['One Time', '2 Installments', '3 Installments', '4 Installments', '5 Installments'];
    $newPlan = trim((string)($input['payment_plan'] ?? 'One Time'));
    if (!in_array($newPlan, $allowedPlans, true)) {
        throw new InvalidArgumentException('Invalid payment plan selected.');
    }
    $newCount = ($newPlan === 'One Time') ? 1 : (int)explode(' ', $newPlan)[0];
    $newDiscountPaise = pepp_parse_non_negative_paise($input['discount_amount'] ?? 0, 'Discount amount');
    $reason = trim((string)($input['adjustment_reason'] ?? ''));
    if (mb_strlen($reason) < 3) {
        throw new InvalidArgumentException('An adjustment reason is required for discount or schedule changes.');
    }
    $expectedTotalFeeStr = isset($input['expected_total_fee']) && $input['expected_total_fee'] !== ''
        ? trim((string)$input['expected_total_fee']) : null;
    $expectedDiscountStr = isset($input['expected_discount']) && $input['expected_discount'] !== ''
        ? trim((string)$input['expected_discount']) : null;
    $expectedCollectedStr = isset($input['expected_collected_total']) && $input['expected_collected_total'] !== ''
        ? trim((string)$input['expected_collected_total']) : null;
    $allowOverpaymentReconcile = !empty($input['confirm_overpayment_reconciliation']) && !empty($actor['is_super_admin']);

    $nowSql = pepp_fee_now_sql($pdo);
    $lockSql = pepp_fee_for_update($pdo);

    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }
    try {
        // Lock order: users -> instalment_details
        $stU = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1{$lockSql}");
        $stU->execute([$userId]);
        $user = $stU->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new RuntimeException('Student not found.');
        }
        if (($user['status'] ?? '') !== 'approved') {
            throw new RuntimeException('Only approved students can have their installment schedule adjusted.');
        }

        // Fail closed when historical base fee is unresolved (OD-CF-3 / OD-CF-4)
        if (!array_key_exists('course_fee_snapshot', $user) || $user['course_fee_snapshot'] === null || $user['course_fee_snapshot'] === '' || (int)($user['fee_review_required'] ?? 0) === 1) {
            throw new RuntimeException('This student\'s historical course fee snapshot is unresolved or flagged for review. A Super Admin must reconcile and lock the historical fee first.');
        }

        // Stale-state detection (OD-CF-9)
        $oldTotalFeePaise = pepp_rupees_to_paise($user['total_fee'] ?? 0);
        $oldDiscountPaise = pepp_rupees_to_paise($user['discount_amount'] ?? 0);
        if ($expectedTotalFeeStr !== null && pepp_rupees_to_paise($expectedTotalFeeStr) !== $oldTotalFeePaise) {
            throw new RuntimeException('This student\'s financial record was modified in another session. Please refresh the page and retry.');
        }
        if ($expectedDiscountStr !== null && pepp_rupees_to_paise($expectedDiscountStr) !== $oldDiscountPaise) {
            throw new RuntimeException('This student\'s discount was modified in another session. Please refresh the page and retry.');
        }

        $stI = $pdo->prepare("SELECT * FROM instalment_details WHERE user_id = ? ORDER BY instalment_number ASC{$lockSql}");
        $stI->execute([$userId]);
        $existingRows = $stI->fetchAll(PDO::FETCH_ASSOC);

        foreach ($existingRows as $row) {
            if ((string)$row['status'] === 'submitted' || ((string)$row['status'] === 'pending' && !empty($row['paid_date']))) {
                $instNum = (int)$row['instalment_number'];
                throw new RuntimeException("Installment schedule cannot be adjusted while a payment is awaiting review for installment #{$instNum}. Approve or reject that payment first.");
            }
        }

        // Anchor strictly to LOCKED course_fee_snapshot (NEVER live pepp_courses.total_fee!)
        $lockedGrossPaise = pepp_rupees_to_paise($user['course_fee_snapshot']);
        if ($newDiscountPaise > $lockedGrossPaise) {
            throw new InvalidArgumentException(
                'Discount amount (' . pepp_format_paise_inr($newDiscountPaise, true) .
                ') cannot exceed the student\'s locked enrolled course fee (' . pepp_format_paise_inr($lockedGrossPaise, true) . ').'
            );
        }
        $newTotalFeePaise = max(0, $lockedGrossPaise - $newDiscountPaise);

        // Index existing installments & verify paid revenue immutability
        $existingByNum = [];
        $paidCount = 1; // Registration is #1
        $approvedInstPaidPaise = 0;
        foreach ($existingRows as $inst) {
            $num = (int)$inst['instalment_number'];
            $existingByNum[$num] = $inst;
            if (in_array((string)$inst['status'], ['approved', 'paid'], true)) {
                $paidCount++;
                $eff = ($inst['paid_amount'] !== null && $inst['paid_amount'] !== '') ? $inst['paid_amount'] : $inst['amount'];
                $approvedInstPaidPaise += pepp_rupees_to_paise($eff);
            }
        }

        if ($newCount < $paidCount) {
            throw new InvalidArgumentException("Payment plan cannot have fewer installments than already-paid count ({$paidCount}).");
        }

        $regPaidPaise = pepp_rupees_to_paise($user['paid_amount'] ?? 0);
        $totalCollectedPaise = $regPaidPaise + $approvedInstPaidPaise;
        if ($expectedCollectedStr !== null && pepp_rupees_to_paise($expectedCollectedStr) !== $totalCollectedPaise) {
            throw new RuntimeException('A payment was recorded or updated for this student in another session. Please refresh the page and retry.');
        }

        // OD-CF-9 Overpayment Guard: if revised net payable < actual collected, require separate Super Admin reconciliation
        if ($newTotalFeePaise < $totalCollectedPaise && !$allowOverpaymentReconcile) {
            $excess = $totalCollectedPaise - $newTotalFeePaise;
            throw new RuntimeException(
                'Revised net payable (' . pepp_format_paise_inr($newTotalFeePaise, true) .
                ') is below total payments already collected (' . pepp_format_paise_inr($totalCollectedPaise, true) .
                '; excess ' . pepp_format_paise_inr($excess, true) .
                '). Separate Super Admin overpayment/refund reconciliation is required — negative balances are not permitted.'
            );
        }

        $remainingBalancePaise = max(0, $newTotalFeePaise - $totalCollectedPaise);
        if ($newPlan === 'One Time' && $remainingBalancePaise > 0) {
            throw new InvalidArgumentException(
                'Remaining balance of ' . pepp_format_paise_inr($remainingBalancePaise, true) .
                ' exists. Select an installment plan to schedule the unpaid balance.'
            );
        }

        // Validate submitted schedule slots
        $scheduledPendingPaise = 0;
        $scheduleToApply = [];
        $prevDueDate = null;

        for ($i = 2; $i <= $newCount; $i++) {
            $existing = $existingByNum[$i] ?? null;
            $isPaid = $existing && in_array((string)$existing['status'], ['approved', 'paid'], true);

            if ($isPaid) {
                $scheduleToApply[$i] = [
                    'type'        => 'preserve_paid',
                    'existing_id' => (int)$existing['id'],
                    'paise'       => pepp_rupees_to_paise($existing['amount']),
                    'due_date'    => (string)$existing['due_date'],
                ];
                $prevDueDate = (string)$existing['due_date'];
            } else {
                if ($remainingBalancePaise === 0) {
                    throw new InvalidArgumentException("No remaining balance exists; reduce the payment plan to match already-paid installments ({$paidCount}).");
                }
                $amtRaw = trim((string)($input["inst_{$i}_amount"] ?? ''));
                $amtPaise = pepp_parse_non_negative_paise($amtRaw, "Installment #{$i} amount");
                if ($amtPaise < 100) {
                    throw new InvalidArgumentException("Installment #{$i} amount must be at least ₹1.00.");
                }
                $due = trim((string)($input["inst_{$i}_due_date"] ?? ''));
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || !checkdate((int)substr($due, 5, 2), (int)substr($due, 8, 2), (int)substr($due, 0, 4))) {
                    throw new InvalidArgumentException("A valid due date (YYYY-MM-DD) is required for installment #{$i}.");
                }
                if ($prevDueDate !== null && $due < $prevDueDate) {
                    throw new InvalidArgumentException("Due date for installment #{$i} ({$due}) cannot be earlier than installment #" . ($i - 1) . " ({$prevDueDate}).");
                }
                $prevDueDate = $due;

                $scheduledPendingPaise += $amtPaise;
                $scheduleToApply[$i] = [
                    'type'        => $existing ? 'update_pending' : 'insert_new',
                    'existing_id' => $existing ? (int)$existing['id'] : null,
                    'paise'       => $amtPaise,
                    'due_date'    => $due,
                ];
            }
        }

        // Exact integer-paise invariant: scheduled pending must equal remaining unpaid balance
        if ($remainingBalancePaise > 0 && $scheduledPendingPaise !== $remainingBalancePaise) {
            throw new InvalidArgumentException(
                'Total scheduled pending installments (' . pepp_format_paise_inr($scheduledPendingPaise, true) .
                ') must exactly equal the remaining unpaid balance (' . pepp_format_paise_inr($remainingBalancePaise, true) . ').'
            );
        }
        if ($remainingBalancePaise === 0 && $scheduledPendingPaise > 0) {
            throw new InvalidArgumentException('Cannot schedule pending installments when remaining balance is ₹0.00.');
        }

        // Apply atomic updates
        $discountRemark = array_key_exists('discount_remark', $input)
            ? trim((string)$input['discount_remark'])
            : (string)($user['discount_remark'] ?? '');
        $pdo->prepare("
            UPDATE users
               SET discount_amount = ?, discount_remark = ?, total_fee = ?, payment_plan = ?, updated_at = {$nowSql}
             WHERE user_id = ?
        ")->execute([
            pepp_paise_to_decimal_str($newDiscountPaise),
            $discountRemark,
            pepp_paise_to_decimal_str($newTotalFeePaise),
            $newPlan,
            $userId,
        ]);

        if ($newDiscountPaise !== $oldDiscountPaise && pepp_fee_table_exists($pdo, 'coupon_redemptions')) {
            $pdo->prepare("UPDATE coupon_redemptions SET discount_applied = ? WHERE user_id = ?")
                ->execute([pepp_paise_to_decimal_str($newDiscountPaise), $userId]);
        }

        // Delete removed future unpaid installments (> newCount)
        foreach ($existingRows as $r) {
            $n = (int)$r['instalment_number'];
            if ($n > $newCount) {
                if (in_array((string)$r['status'], ['approved', 'paid'], true) || !empty($r['paid_date'])) {
                    throw new RuntimeException("Cannot remove installment #{$n}: it has recorded payment history.");
                }
                $pdo->prepare("DELETE FROM instalment_details WHERE id = ?")->execute([(int)$r['id']]);
            }
        }

        // Apply pending updates / inserts; leave paid rows untouched
        foreach ($scheduleToApply as $num => $data) {
            if ($data['type'] === 'update_pending') {
                $pdo->prepare("UPDATE instalment_details SET amount = ?, due_date = ?, updated_at = {$nowSql} WHERE id = ?")
                    ->execute([pepp_paise_to_decimal_str($data['paise']), $data['due_date'], $data['existing_id']]);
            } elseif ($data['type'] === 'insert_new') {
                $pdo->prepare("INSERT INTO instalment_details (user_id, instalment_number, amount, due_date, status, created_at, updated_at) VALUES (?, ?, ?, ?, 'pending', {$nowSql}, {$nowSql})")
                    ->execute([$userId, $num, pepp_paise_to_decimal_str($data['paise']), $data['due_date']]);
            }
        }

        // Pre-commit invariant assertions (INV-4)
        $chkDup = $pdo->prepare("SELECT COUNT(*), COUNT(DISTINCT instalment_number) FROM instalment_details WHERE user_id = ?");
        $chkDup->execute([$userId]);
        [$totInsts, $distInsts] = $chkDup->fetch(PDO::FETCH_NUM);
        if ((int)$totInsts !== (int)$distInsts) {
            throw new RuntimeException('Integrity violation: Duplicate installment numbers detected.');
        }

        $chkPaid = $pdo->prepare("SELECT COALESCE(SUM(COALESCE(paid_amount, amount)), 0) FROM instalment_details WHERE user_id = ? AND status IN ('approved', 'paid')");
        $chkPaid->execute([$userId]);
        $postPaidPaise = pepp_rupees_to_paise($chkPaid->fetchColumn());
        if ($postPaidPaise !== $approvedInstPaidPaise) {
            throw new RuntimeException('Integrity violation: Historical approved installment revenue was altered.');
        }

        $revType = ($newTotalFeePaise < $totalCollectedPaise)
            ? 'overpayment_reconciliation'
            : (($newDiscountPaise !== $oldDiscountPaise) ? 'discount_adjustment' : 'installment_redistribution');

        pepp_insert_student_fee_revision($pdo, [
            'user_id'                 => $userId,
            'revision_type'           => $revType,
            'old_course_id'           => $user['course_id'] ?? null,
            'new_course_id'           => $user['course_id'] ?? null,
            'old_course_fee_snapshot' => $lockedGrossPaise,
            'new_course_fee_snapshot' => $lockedGrossPaise,
            'old_discount_amount'     => $oldDiscountPaise,
            'new_discount_amount'     => $newDiscountPaise,
            'old_total_fee'           => $oldTotalFeePaise,
            'new_total_fee'           => $newTotalFeePaise,
            'reason'                  => $reason,
            'admin_id'                => $actor['admin_id'] ?? null,
            'admin_username'          => $actor['admin_username'] ?? 'admin',
        ]);

        if ($startedTx) {
            $pdo->commit();
        }

        $summary = sprintf(
            'Locked gross %s; Discount %s -> %s; Net payable %s -> %s; Plan: %s. Reason: %s',
            pepp_format_paise_inr($lockedGrossPaise, true),
            pepp_format_paise_inr($oldDiscountPaise, true),
            pepp_format_paise_inr($newDiscountPaise, true),
            pepp_format_paise_inr($oldTotalFeePaise, true),
            pepp_format_paise_inr($newTotalFeePaise, true),
            $newPlan,
            $reason
        );
        if (function_exists('track_record')) {
            track_record($pdo, $userId, 'installments_edited', $summary, (string)($actor['admin_username'] ?? 'admin'));
        }
        if (function_exists('log_admin_activity')) {
            log_admin_activity($pdo, (string)($actor['admin_username'] ?? 'admin'), 'installments_edited', "Adjusted financials for {$userId}: {$summary}");
        }

        return [
            'ok'                => true,
            'new_total_fee'     => pepp_paise_to_rupees($newTotalFeePaise),
            'remaining_balance' => pepp_paise_to_rupees($remainingBalancePaise),
            'overpaid_amount'   => pepp_paise_to_rupees(max(0, $totalCollectedPaise - $newTotalFeePaise)),
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* ============================================================================
 * 9. SUPER ADMIN INDIVIDUAL BASE FEE OVERRIDE / SNAPSHOT RECONCILIATION (OD-CF-7)
 * ============================================================================ */

/**
 * Explicitly establish or override an individual student's locked gross course fee
 * (Super Admin ONLY). Supports both:
 *   - mode = 'reconcile'  : resolve NULL / fee_review_required = 1 historical records (OD-CF-3, OD-CF-4)
 *   - mode = 'override'   : explicitly revise an individual student's agreed gross fee (OD-CF-7)
 * Never modifies historical paid installments or issued invoices.
 */
function pepp_revise_student_base_fee_tx(PDO $pdo, string $userId, array $input, array $actor): array {
    if (empty($actor['is_super_admin'])) {
        throw new RuntimeException('Access Denied: Only the Super Admin may revise or reconcile a student\'s agreed base course fee.');
    }
    $mode = in_array($input['mode'] ?? '', ['reconcile', 'override'], true) ? $input['mode'] : 'override';
    $newGrossPaise = pepp_parse_non_negative_paise($input['proposed_gross_fee'] ?? null, 'Proposed gross course fee');
    $reason = trim((string)($input['revision_reason'] ?? ''));
    $evidenceRef = trim((string)($input['evidence_ref'] ?? '')) ?: null;
    $confirmed = !empty($input['confirm_fee_revision']);

    if (mb_strlen($reason) < 5) {
        throw new InvalidArgumentException('A mandatory reason (at least 5 characters) is required for a student fee revision.');
    }
    if (!$confirmed) {
        throw new InvalidArgumentException('Explicit confirmation is required before saving an individual student fee revision.');
    }

    $nowSql = pepp_fee_now_sql($pdo);
    $lockSql = pepp_fee_for_update($pdo);

    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }
    try {
        $stU = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1{$lockSql}");
        $stU->execute([$userId]);
        $user = $stU->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new RuntimeException('Student not found.');
        }

        $oldGrossPaise = ($user['course_fee_snapshot'] !== null && $user['course_fee_snapshot'] !== '')
            ? pepp_rupees_to_paise($user['course_fee_snapshot'])
            : null;
        $oldDiscountPaise = pepp_rupees_to_paise($user['discount_amount'] ?? 0);
        $oldTotalFeePaise = ($user['total_fee'] !== null && $user['total_fee'] !== '')
            ? pepp_rupees_to_paise($user['total_fee'])
            : null;

        $isApproved = ((string)($user['status'] ?? '') === 'approved');
        $newDiscountPaise = array_key_exists('revised_discount', $input) && $input['revised_discount'] !== ''
            ? pepp_parse_non_negative_paise($input['revised_discount'], 'Revised discount')
            : $oldDiscountPaise;

        if ($newDiscountPaise > $newGrossPaise) {
            throw new InvalidArgumentException('Revised discount cannot exceed the proposed gross course fee.');
        }

        $preserveExistingTotal = ($mode === 'reconcile' && $isApproved && !empty($input['preserve_existing_total_fee']));
        $newTotalFeePaise = $isApproved
            ? ($preserveExistingTotal && $oldTotalFeePaise !== null ? $oldTotalFeePaise : max(0, $newGrossPaise - $newDiscountPaise))
            : $oldTotalFeePaise;

        // Lock installments & check in-flight submissions if modifying approved net payable
        $stI = $pdo->prepare("SELECT * FROM instalment_details WHERE user_id = ? ORDER BY instalment_number ASC{$lockSql}");
        $stI->execute([$userId]);
        $instRows = $stI->fetchAll(PDO::FETCH_ASSOC);

        $approvedInstPaidPaise = 0;
        $pendingInstRows = [];
        foreach ($instRows as $row) {
            if (in_array((string)$row['status'], ['approved', 'paid'], true)) {
                $eff = ($row['paid_amount'] !== null && $row['paid_amount'] !== '') ? $row['paid_amount'] : $row['amount'];
                $approvedInstPaidPaise += pepp_rupees_to_paise($eff);
            } elseif ((string)$row['status'] === 'pending') {
                if (!empty($row['paid_date']) && $isApproved && !$preserveExistingTotal) {
                    throw new RuntimeException('Cannot revise net payable while an installment payment is awaiting review.');
                }
                $pendingInstRows[] = $row;
            }
        }

        $collectedPaise = pepp_rupees_to_paise($user['paid_amount'] ?? 0) + $approvedInstPaidPaise;
        if ($isApproved && !$preserveExistingTotal && $newTotalFeePaise !== null && $newTotalFeePaise < $collectedPaise && empty($input['confirm_overpayment_ack'])) {
            throw new RuntimeException(
                'Revised net payable (' . pepp_format_paise_inr($newTotalFeePaise, true) .
                ') is less than payments already collected (' . pepp_format_paise_inr($collectedPaise, true) .
                '). Acknowledge the overpayment/credit impact explicitly before proceeding.'
            );
        }

        // Resolve canonical course_id if still null
        $courseId = !empty($user['course_id']) ? (int)$user['course_id'] : null;
        if ($courseId === null) {
            $cRow = pepp_resolve_course($pdo, null, (string)($user['pepp_course'] ?? ''), (string)($user['pepp_academic_year'] ?? ''));
            $courseId = $cRow ? (int)$cRow['id'] : null;
        }

        $newSource = ($mode === 'reconcile') ? 'admin_revision' : 'admin_revision';
        if ($isApproved) {
            $pdo->prepare("
                UPDATE users
                   SET course_id = ?,
                       course_fee_snapshot = ?,
                       course_fee_locked_at = {$nowSql},
                       course_fee_source = ?,
                       fee_review_required = 0,
                       fee_review_reason = NULL,
                       discount_amount = ?,
                       total_fee = ?,
                       updated_at = {$nowSql}
                 WHERE user_id = ?
            ")->execute([
                $courseId,
                pepp_paise_to_decimal_str($newGrossPaise),
                $newSource,
                pepp_paise_to_decimal_str($newDiscountPaise),
                pepp_paise_to_decimal_str((int)$newTotalFeePaise),
                $userId,
            ]);

            // Optional atomic redistribution of existing unpaid installments when requested
            if (!$preserveExistingTotal && !empty($input['auto_redistribute_pending']) && !empty($pendingInstRows)) {
                $remainingPaise = max(0, (int)$newTotalFeePaise - $collectedPaise);
                if ($remainingPaise === 0) {
                    foreach ($pendingInstRows as $pr) {
                        $pdo->prepare("DELETE FROM instalment_details WHERE id = ? AND status = 'pending' AND paid_date IS NULL")
                            ->execute([(int)$pr['id']]);
                    }
                } else {
                    $splits = pepp_distribute_paise($remainingPaise, count($pendingInstRows));
                    foreach ($pendingInstRows as $idx => $pr) {
                        $pdo->prepare("UPDATE instalment_details SET amount = ?, updated_at = {$nowSql} WHERE id = ?")
                            ->execute([pepp_paise_to_decimal_str($splits[$idx]), (int)$pr['id']]);
                    }
                }
            }
        } else {
            // Pending registration: lock gross snapshot & clear review flag (approval will compute total_fee)
            $pdo->prepare("
                UPDATE users
                   SET course_id = ?,
                       course_fee_snapshot = ?,
                       course_fee_locked_at = {$nowSql},
                       course_fee_source = 'admin_revision',
                       fee_review_required = 0,
                       fee_review_reason = NULL,
                       updated_at = {$nowSql}
                 WHERE user_id = ?
            ")->execute([
                $courseId,
                pepp_paise_to_decimal_str($newGrossPaise),
                $userId,
            ]);
        }

        pepp_insert_student_fee_revision($pdo, [
            'user_id'                 => $userId,
            'revision_type'           => ($mode === 'reconcile') ? 'snapshot_reconciliation' : 'base_fee_override',
            'old_course_id'           => $user['course_id'] ?? null,
            'new_course_id'           => $courseId,
            'old_course_fee_snapshot' => $oldGrossPaise,
            'new_course_fee_snapshot' => $newGrossPaise,
            'old_discount_amount'     => $oldDiscountPaise,
            'new_discount_amount'     => $newDiscountPaise,
            'old_total_fee'           => $oldTotalFeePaise,
            'new_total_fee'           => $newTotalFeePaise,
            'reason'                  => $reason,
            'evidence_ref'            => $evidenceRef,
            'admin_id'                => $actor['admin_id'] ?? null,
            'admin_username'          => $actor['admin_username'] ?? 'superadmin',
        ]);

        if ($startedTx) {
            $pdo->commit();
        }

        $oldLabel = $oldGrossPaise !== null ? pepp_format_paise_inr($oldGrossPaise, true) : 'Unresolved (NULL)';
        $msg = sprintf(
            '%s: Gross fee %s -> %s; Net payable -> %s. Reason: %s',
            $mode === 'reconcile' ? 'Historical fee reconciled' : 'Individual base fee overridden',
            $oldLabel,
            pepp_format_paise_inr($newGrossPaise, true),
            $newTotalFeePaise !== null ? pepp_format_paise_inr($newTotalFeePaise, true) : 'Pending approval',
            $reason
        );
        if (function_exists('track_record')) {
            track_record($pdo, $userId, $mode === 'reconcile' ? 'fee_reconciled' : 'base_fee_overridden', $msg, (string)($actor['admin_username'] ?? 'superadmin'));
        }
        if (function_exists('log_admin_activity')) {
            log_admin_activity($pdo, (string)($actor['admin_username'] ?? 'superadmin'), $mode === 'reconcile' ? 'fee_reconciled' : 'base_fee_overridden', "Student {$userId}: {$msg}");
        }

        return [
            'ok'                 => true,
            'new_gross_fee'      => pepp_paise_to_rupees($newGrossPaise),
            'new_total_fee'      => $newTotalFeePaise !== null ? pepp_paise_to_rupees($newTotalFeePaise) : null,
            'collected_amount'   => pepp_paise_to_rupees($collectedPaise),
            'remaining_balance'  => $newTotalFeePaise !== null ? pepp_paise_to_rupees(max(0, $newTotalFeePaise - $collectedPaise)) : null,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* ============================================================================
 * 10. SAFE APPROVAL REVERSAL & IMMUTABLE INVOICE PROTECTION (OD-CF-8)
 * ============================================================================ */

/**
 * Safely revert an approved student back to pending (Super Admin ONLY):
 *   - BLOCKS completely if any installment has been paid/approved or submitted for review.
 *   - PRESERVES course_id, course_fee_snapshot, course_fee_locked_at, course_fee_source,
 *     paid_amount, paid_date, coupon/referral fields.
 *   - NEVER deletes or modifies rows in `invoices` and NEVER auto-voids GST invoices.
 *   - Retains existing active registration invoice so re-approval reuses it cleanly.
 */
function pepp_safe_revert_approval_tx(PDO $pdo, string $userId, string $reason, array $actor): array {
    if (empty($actor['is_super_admin'])) {
        throw new RuntimeException('Only the Super Admin can revert an approved student to pending.');
    }
    $reason = trim($reason);
    if (mb_strlen($reason) < 5) {
        throw new InvalidArgumentException('A mandatory reason (at least 5 characters) is required to revert approval.');
    }

    $nowSql = pepp_fee_now_sql($pdo);
    $lockSql = pepp_fee_for_update($pdo);

    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }
    try {
        $stU = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1{$lockSql}");
        $stU->execute([$userId]);
        $student = $stU->fetch(PDO::FETCH_ASSOC);
        if (!$student) {
            throw new RuntimeException('Student not found.');
        }
        if (($student['status'] ?? '') !== 'approved') {
            throw new RuntimeException('Only approved students can be reverted to pending.');
        }

        // Lock all installments and block if ANY installment payment exists or is awaiting review (OD-CF-8)
        $stI = $pdo->prepare("SELECT * FROM instalment_details WHERE user_id = ? ORDER BY instalment_number ASC{$lockSql}");
        $stI->execute([$userId]);
        $insts = $stI->fetchAll(PDO::FETCH_ASSOC);
        foreach ($insts as $inst) {
            $ist = (string)($inst['status'] ?? 'pending');
            if (in_array($ist, ['approved', 'paid', 'submitted'], true) || !empty($inst['paid_date'])) {
                throw new RuntimeException(
                    'Approval reversal blocked: Installment #' . (int)$inst['instalment_number'] .
                    ' already has a paid or submitted payment record. Use Course Migration, Discount Adjustment, or explicit Fee Revision instead.'
                );
            }
        }

        $oldGrossPaise = ($student['course_fee_snapshot'] ?? null) !== null ? pepp_rupees_to_paise($student['course_fee_snapshot']) : null;
        $oldDiscPaise  = pepp_rupees_to_paise($student['discount_amount'] ?? 0);
        $oldTotalPaise = ($student['total_fee'] ?? null) !== null ? pepp_rupees_to_paise($student['total_fee']) : null;

        // Revert approval state while PRESERVING course_id, course_fee_snapshot, course_fee_locked_at,
        // course_fee_source, paid_amount, paid_date, applied_coupon, referral_code, coupon_discount.
        $pdo->prepare("
            UPDATE users SET
                status = 'pending',
                student_status = NULL,
                onboarding_status = NULL,
                approved_by = NULL,
                approval_date = NULL,
                joined_date = NULL,
                course_duration_date = NULL,
                total_fee = 0.00,
                discount_amount = 0.00,
                payment_plan = NULL,
                payment_mode = NULL,
                payment_account_id = NULL,
                updated_at = {$nowSql}
            WHERE user_id = ?
        ")->execute([$userId]);

        // Delete ONLY unpaid pending installments (already verified zero paid/submitted above)
        $pdo->prepare("DELETE FROM instalment_details WHERE user_id = ? AND status = 'pending' AND paid_date IS NULL")->execute([$userId]);
        if (pepp_fee_table_exists($pdo, 'installment_configuration')) {
            $pdo->prepare("DELETE FROM installment_configuration WHERE user_id = ?")->execute([$userId]);
        }
        if (pepp_fee_table_exists($pdo, 'student_onboarding')) {
            $pdo->prepare("DELETE FROM student_onboarding WHERE user_id = ?")->execute([$userId]);
        }
        if (function_exists('reset_referral_earning_for_user')) {
            reset_referral_earning_for_user($pdo, $userId);
        }

        // CRITICAL OD-CF-8: NEVER delete rows from `invoices` and NEVER auto-void GST invoices!
        $preservedInvoices = 0;
        if (pepp_fee_table_exists($pdo, 'invoices')) {
            $invCntStmt = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE user_id = ?");
            $invCntStmt->execute([$userId]);
            $preservedInvoices = (int)$invCntStmt->fetchColumn();
        }

        if (pepp_fee_table_exists($pdo, 'student_approval_history')) {
            $pdo->prepare("
                INSERT INTO student_approval_history (user_id, action, approved_by, payment_mode, approval_date, notes)
                VALUES (?, 'reverted', ?, 'Online', {$nowSql}, ?)
            ")->execute([
                $userId,
                (string)($actor['admin_username'] ?? 'superadmin'),
                'Approval reverted safely (locked fee snapshot & ' . $preservedInvoices . ' invoice(s) preserved). Reason: ' . $reason,
            ]);
        }

        pepp_insert_student_fee_revision($pdo, [
            'user_id'                 => $userId,
            'revision_type'           => 'approval_reversal',
            'old_course_id'           => $student['course_id'] ?? null,
            'new_course_id'           => $student['course_id'] ?? null,
            'old_course_fee_snapshot' => $oldGrossPaise,
            'new_course_fee_snapshot' => $oldGrossPaise, // Preserved!
            'old_discount_amount'     => $oldDiscPaise,
            'new_discount_amount'     => 0,
            'old_total_fee'           => $oldTotalPaise,
            'new_total_fee'           => null,
            'reason'                  => $reason,
            'admin_id'                => $actor['admin_id'] ?? null,
            'admin_username'          => $actor['admin_username'] ?? 'superadmin',
        ]);

        if ($startedTx) {
            $pdo->commit();
        }

        if (function_exists('status_log')) {
            status_log($pdo, $userId, 'approved', 'pending', 'Reverted to pending safely: ' . $reason, (string)($actor['admin_username'] ?? 'superadmin'));
        }
        if (function_exists('track_record')) {
            track_record($pdo, $userId, 'approval_reverted', "Reverted to pending (locked fee snapshot and {$preservedInvoices} invoice(s) preserved). Reason: {$reason}", (string)($actor['admin_username'] ?? 'superadmin'));
        }
        if (function_exists('log_admin_activity')) {
            log_admin_activity($pdo, (string)($actor['admin_username'] ?? 'admin'), 'student_reverted', "Safely reverted {$userId} to pending (preserved {$preservedInvoices} invoice(s)). Reason: {$reason}");
        }

        return [
            'ok'                 => true,
            'preserved_invoices' => $preservedInvoices,
            'preserved_snapshot' => $oldGrossPaise !== null ? pepp_paise_to_rupees($oldGrossPaise) : null,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Separate Super Admin Accounting Cancellation / Statutory Credit-Note Adjustment
 * for an issued invoice (OD-CF-8). Never deletes rows or reuses invoice numbers.
 * GST invoices require a statutory credit-note reference and explicit compliance confirmation.
 */
function pepp_accounting_adjust_invoice_tx(PDO $pdo, int $invoiceId, array $input, array $actor): array {
    if (empty($actor['is_super_admin'])) {
        throw new RuntimeException('Access Denied: Only the Super Admin may record invoice cancellations or credit-note adjustments.');
    }
    if (!pepp_fee_column_exists($pdo, 'invoices', 'status')) {
        throw new RuntimeException('Invoice accounting status columns are not installed (Migration #74 required).');
    }

    $reason = trim((string)($input['void_reason'] ?? ''));
    $creditNoteRef = trim((string)($input['credit_note_ref'] ?? ''));
    $gstAck = !empty($input['confirm_gst_statutory']);
    if (mb_strlen($reason) < 5) {
        throw new InvalidArgumentException('A detailed accounting reason (at least 5 characters) is mandatory.');
    }

    $nowSql = pepp_fee_now_sql($pdo);
    $lockSql = pepp_fee_for_update($pdo);
    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? LIMIT 1{$lockSql}");
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            throw new RuntimeException('Invoice not found.');
        }
        if (($inv['status'] ?? 'active') !== 'active') {
            throw new RuntimeException('This invoice has already been marked as ' . $inv['status'] . '.');
        }

        $isGst = ((string)$inv['invoice_type'] === 'gst');
        $requestedStatus = trim((string)($input['target_status'] ?? ''));
        if ($isGst) {
            if ($requestedStatus === 'voided') {
                throw new InvalidArgumentException('GST invoices cannot be auto-voided or plain-voided. Record a statutory GST Credit-Note adjustment instead.');
            }
            if ($creditNoteRef === '') {
                throw new InvalidArgumentException('GST invoices cannot be simply voided. A statutory GST Credit-Note reference number is required.');
            }
            if (!$gstAck) {
                throw new InvalidArgumentException('You must confirm that statutory GST credit-note compliance/filing is handled separately.');
            }
            $newStatus = 'credit_note_adjusted';
        } else {
            $newStatus = 'voided';
        }

        $pdo->prepare("
            UPDATE invoices
               SET status = ?, voided_at = {$nowSql}, voided_by = ?, void_reason = ?, credit_note_ref = ?
             WHERE id = ?
        ")->execute([
            $newStatus,
            (string)($actor['admin_username'] ?? 'superadmin'),
            $reason,
            $creditNoteRef !== '' ? $creditNoteRef : null,
            $invoiceId,
        ]);

        if ($startedTx) {
            $pdo->commit();
        }

        $msg = $isGst
            ? "Recorded GST credit-note adjustment ({$creditNoteRef}) on invoice {$inv['invoice_no']}: {$reason}"
            : "Marked non-GST invoice {$inv['invoice_no']} as voided: {$reason}";
        if (function_exists('track_record')) {
            track_record($pdo, (string)$inv['user_id'], 'invoice_' . $newStatus, $msg, (string)($actor['admin_username'] ?? 'superadmin'));
        }
        if (function_exists('log_admin_activity')) {
            log_admin_activity($pdo, (string)($actor['admin_username'] ?? 'superadmin'), 'invoice_' . $newStatus, $msg);
        }

        return ['ok' => true, 'invoice_no' => $inv['invoice_no'], 'status' => $newStatus];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
