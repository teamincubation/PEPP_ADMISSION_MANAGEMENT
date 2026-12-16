<?php
/**
 * PEPP ERP — HRMS Auto-Checkout Server Cron Script (Phase 3)
 *
 * Strictly CLI-only. Blocked from HTTP access both by PHP_SAPI guard and cron/.htaccess.
 * Supports:
 *   --dry-run                Evaluate candidates without modifying the database
 *   --now="YYYY-MM-DD HH:MM:SS"  Simulated UTC clock (testing/staging verification only)
 *
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
        header('Content-Type: text/plain; charset=UTF-8');
    }
    http_response_code(403);
    echo "403 Forbidden: This script can only be executed from CLI.\n";
    exit(1);
}

$dryRun = false;
$nowOverrideUtc = null;
foreach ($argv ?? [] as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (strpos($arg, '--now=') === 0) {
        $rawNow = trim(substr($arg, 6), "\"' ");
        if ($rawNow !== '') {
            try {
                $nowOverrideUtc = new DateTimeImmutable($rawNow, new DateTimeZone('UTC'));
            } catch (Throwable $e) {
                fwrite(STDERR, "[HRMS Auto-Checkout] Invalid --now UTC timestamp format.\n");
                exit(2);
            }
        }
    }
}

$rootDir = dirname(__DIR__);
$cronDsn = getenv('HRMS_CRON_DSN');
if ($cronDsn !== false && $cronDsn !== '') {
    try {
        $pdo = new PDO(
            $cronDsn,
            getenv('HRMS_CRON_DB_USER') ?: null,
            getenv('HRMS_CRON_DB_PASS') ?: null,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        $GLOBALS['pdo'] = $pdo;
    } catch (Throwable $e) {
        error_log('HRMS auto-checkout cron DB init error.');
        fwrite(STDERR, "[HRMS Auto-Checkout] Database connection unavailable.\n");
        exit(1);
    }
} else {
    // Standalone DB bootstrap via config/secrets.php inside try/catch (never triggers web ensure_pepp_database_schema or raw PDO exceptions)
    try {
        $secretsPath = $rootDir . '/config/secrets.php';
        if (is_file($secretsPath)) {
            require_once $secretsPath;
        }
        $dbHost = defined('PEPP_DB_HOST') ? PEPP_DB_HOST : (getenv('PEPP_DB_HOST') ?: 'localhost');
        $dbName = defined('PEPP_DB_NAME') ? PEPP_DB_NAME : (getenv('PEPP_DB_NAME') ?: 'u361910773_peppadmin');
        $dbUser = defined('PEPP_DB_USER') ? PEPP_DB_USER : (getenv('PEPP_DB_USER') ?: 'root');
        $dbPass = defined('PEPP_DB_PASS') ? PEPP_DB_PASS : (getenv('PEPP_DB_PASS') ?: '');
        $pdo = new PDO(
            "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
            $dbUser,
            $dbPass,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        $pdo->exec("SET time_zone = '+05:30'");
        $GLOBALS['pdo'] = $pdo;
    } catch (Throwable $e) {
        error_log('HRMS auto-checkout cron default DB connection error: ' . $e->getMessage());
        fwrite(STDERR, "[HRMS Auto-Checkout] Database connection unavailable.\n");
        exit(1);
    }
}

require_once $rootDir . '/includes/hrms/hrms_auth.php';
require_once $rootDir . '/includes/hrms/hrms_attendance_service.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    fwrite(STDERR, "[HRMS Auto-Checkout] PDO connection not initialized.\n");
    exit(1);
}

if (!hrms_phase3_schema_ready($pdo)) {
    fwrite(STDOUT, "[HRMS Auto-Checkout] Skipped: Migration #71 schema not installed.\n");
    exit(0);
}

try {
    $res = hrms_run_auto_checkout_batch($pdo, $nowOverrideUtc, $dryRun);
    $effectiveNowUtc = $nowOverrideUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $prunedRateLimits = 0;
    if (!$dryRun) {
        $cutoffUtc = gmdate('Y-m-d H:i:s', $effectiveNowUtc->getTimestamp() - 7200);
        $pruneSt = $pdo->prepare("DELETE FROM hrms_api_rate_limits WHERE last_hit_utc < ?");
        $pruneSt->execute([$cutoffUtc]);
        $prunedRateLimits = (int)$pruneSt->rowCount();
    }
    $ts = $effectiveNowUtc->format('Y-m-d H:i:s');
    fwrite(
        STDOUT,
        sprintf(
            "[HRMS Auto-Checkout %s UTC] dry_run=%s evaluated=%d processed=%d skipped_wait=%d pruned_rate_limits=%d errors=%d\n",
            $ts,
            $res['dry_run'] ? 'true' : 'false',
            (int)$res['evaluated'],
            (int)$res['processed'],
            (int)$res['skipped_wait'],
            $prunedRateLimits,
            (int)$res['errors']
        )
    );
    exit(((int)$res['errors'] > 0) ? 1 : 0);
} catch (Throwable $e) {
    error_log('HRMS auto-checkout batch failure: ' . $e->getMessage());
    fwrite(STDERR, "[HRMS Auto-Checkout] Batch failed safely. Check server error logs.\n");
    exit(1);
}
