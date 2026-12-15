<?php
/**
 * PEPP Learning ERP — Idempotent Legacy Avatar Thumbnail Backfill CLI Utility
 *
 * Pre-Backfill Operational Capacity & Safety Summary:
 * - Estimated photo count:
 *     Local workspace: 14 master photos (1.59 MB).
 *     Production estimate: ~1,200 - 2,500 master portrait photos (~180 - 450 MB).
 * - Estimated disk space required:
 *     ~3 - 6 KB per 96x96 WebP thumbnail (~7.5 - 14 MB total for 2,500 photos; < 15 MB).
 * - Processing strategy & batch size:
 *     CLI-only, default --batch-size=100 with --sleep-ms=20 inter-batch yield.
 *     Scans <root>/uploads/photos/ top-level files (+ optional alumni/peppians),
 *     strictly skipping thumbs/ and guest_faculty/. Never modifies master files.
 * - Resume / retry behaviour:
 *     Deterministic filenames (<stem>_<hash8>.webp|.jpg) make re-runs naturally idempotent.
 *     Persists progress checkpoint to uploads/photos/thumbs/.backfill_state.json (--resume)
 *     and supports --retry-failed to re-attempt logged failures.
 * - Failure logging & recovery:
 *     Appends structured JSONL diagnostics to uploads/photos/thumbs/.backfill_failures.jsonl
 *     without aborting the batch.
 *
 * Usage (CLI ONLY — DO NOT RUN ON PRODUCTION WITHOUT EXPLICIT APPROVAL):
 *   php scripts/generate_avatar_thumbnails.php --dry-run
 *   php scripts/generate_avatar_thumbnails.php --batch-size=100 --sleep-ms=20
 *   php scripts/generate_avatar_thumbnails.php --resume
 *   php scripts/generate_avatar_thumbnails.php --retry-failed
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

require_once __DIR__ . '/../includes/avatar_helper.php';

$opts = getopt('', [
    'dry-run',
    'resume',
    'retry-failed',
    'force',
    'batch-size::',
    'sleep-ms::',
    'limit::',
    'offset::',
    'source-dir::',
    'thumbs-dir::',
]);

$dryRun      = array_key_exists('dry-run', $opts);
$resume      = array_key_exists('resume', $opts);
$retryFailed = array_key_exists('retry-failed', $opts);
$force       = array_key_exists('force', $opts);
$batchSize   = max(1, (int)($opts['batch-size'] ?? 100));
$sleepMs     = max(0, (int)($opts['sleep-ms'] ?? 20));
$limit       = isset($opts['limit']) ? max(1, (int)$opts['limit']) : 0;
$offset      = max(0, (int)($opts['offset'] ?? 0));

$rootDir = dirname(__DIR__, 2);
$thumbsDir = isset($opts['thumbs-dir']) && $opts['thumbs-dir'] !== ''
    ? rtrim((string)$opts['thumbs-dir'], '/\\')
    : pepp_thumbs_root_dir();

$scanTargets = [];
if (isset($opts['source-dir']) && $opts['source-dir'] !== '') {
    $scanTargets[] = ['dir' => rtrim((string)$opts['source-dir'], '/\\'), 'prefix' => 'uploads/photos'];
} else {
    $scanTargets[] = ['dir' => $rootDir . '/uploads/photos', 'prefix' => 'uploads/photos'];
    if (is_dir($rootDir . '/uploads/alumni')) {
        $scanTargets[] = ['dir' => $rootDir . '/uploads/alumni', 'prefix' => 'uploads/alumni'];
    }
    if (is_dir($rootDir . '/uploads/peppians')) {
        $scanTargets[] = ['dir' => $rootDir . '/uploads/peppians', 'prefix' => 'uploads/peppians'];
    }
}

$stateFile   = $thumbsDir . '/.backfill_state.json';
$failureFile = $thumbsDir . '/.backfill_failures.jsonl';

$candidates = [];
$skippedNonImage = 0;
$skippedGuestFaculty = 0;

if ($retryFailed && is_file($failureFile)) {
    $lines = file($failureFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $seen = [];
    foreach ($lines as $line) {
        $entry = json_decode($line, true);
        if (!is_array($entry) || empty($entry['abs_path']) || isset($seen[$entry['abs_path']])) {
            continue;
        }
        $seen[$entry['abs_path']] = true;
        if (pepp_is_guest_faculty_path((string)$entry['abs_path'])) {
            $skippedGuestFaculty++;
            continue;
        }
        if (is_file((string)$entry['abs_path'])) {
            $candidates[] = [
                'abs' => (string)$entry['abs_path'],
                'rel' => (string)($entry['logical_path'] ?? ('uploads/photos/' . basename((string)$entry['abs_path']))),
            ];
        }
    }
} else {
    $allowedImageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
    foreach ($scanTargets as $target) {
        $dir = $target['dir'];
        if (!is_dir($dir)) {
            continue;
        }
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            continue;
        }
        sort($entries, SORT_STRING);
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..' || $name[0] === '.') {
                continue;
            }
            $full = $dir . '/' . $name;
            if (is_dir($full)) {
                if (strtolower($name) === 'guest_faculty') {
                    $skippedGuestFaculty++;
                }
                // Never recurse into thumbs/ or guest_faculty/ or subdirectories
                continue;
            }
            if (pepp_is_guest_faculty_path($full)) {
                $skippedGuestFaculty++;
                continue;
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedImageExts, true)) {
                $skippedNonImage++;
                continue;
            }
            $candidates[] = [
                'abs' => $full,
                'rel' => $target['prefix'] . '/' . $name,
            ];
        }
    }
}

$totalDiscovered = count($candidates);

// Apply --resume checkpoint if requested
$resumeAfterRel = null;
if ($resume && is_file($stateFile)) {
    $st = json_decode((string)@file_get_contents($stateFile), true);
    if (is_array($st) && !empty($st['last_processed_rel'])) {
        $resumeAfterRel = (string)$st['last_processed_rel'];
    }
}

if ($resumeAfterRel !== null) {
    $filtered = [];
    $passed = false;
    foreach ($candidates as $c) {
        if ($passed) {
            $filtered[] = $c;
        } elseif ($c['rel'] === $resumeAfterRel) {
            $passed = true;
        }
    }
    $candidates = $filtered;
}

if ($offset > 0) {
    $candidates = array_slice($candidates, $offset);
}
if ($limit > 0) {
    $candidates = array_slice($candidates, 0, $limit);
}

$extTarget = pepp_avatar_supports_webp() ? 'webp' : 'jpg';
$alreadyThumbnailed = 0;
$pendingToGenerate = 0;
$masterTotalBytes = 0;

foreach ($candidates as $c) {
    $masterTotalBytes += (int)@filesize($c['abs']);
    $tf = pepp_thumb_filename_for($c['rel'], $extTarget);
    if (!$force && is_file($thumbsDir . '/' . $tf) && @filesize($thumbsDir . '/' . $tf) > 0) {
        $alreadyThumbnailed++;
    } else {
        $pendingToGenerate++;
    }
}

echo "=== PEPP Avatar Thumbnail Backfill (" . ($dryRun ? "DRY-RUN" : "EXECUTE") . ") ===\n";
echo "Target format       : 96x96 " . strtoupper($extTarget) . "\n";
echo "Thumbnails dir      : {$thumbsDir}\n";
echo "Discovered photos   : {$totalDiscovered} (selected slice: " . count($candidates) . ")\n";
echo "Master slice size   : " . round($masterTotalBytes / 1048576, 2) . " MB\n";
echo "Already thumbnailed : {$alreadyThumbnailed}\n";
echo "Pending generation  : {$pendingToGenerate}\n";
echo "Skipped non-images  : {$skippedNonImage}\n";
echo "Est. new disk usage : ~" . round(($pendingToGenerate * 4.5) / 1024, 2) . " MB (target ~3-6 KB/thumb)\n";
echo "Batch size          : {$batchSize} (inter-batch sleep: {$sleepMs} ms)\n\n";

if ($dryRun) {
    echo "Dry-run complete. Zero files written or modified.\n";
    exit(0);
}

if (!is_dir($thumbsDir)) {
    @mkdir($thumbsDir, 0755, true);
}

// Harden thumbs/ directory against script execution and internal state/lock/temp disclosure on Apache/LiteSpeed
$thumbsHtaccess = $thumbsDir . '/.htaccess';
if (!is_file($thumbsHtaccess)) {
    @file_put_contents($thumbsHtaccess, implode("\n", [
        "# Deny script execution and protect internal state/lock/temp files inside avatar thumbnails directory",
        "Options -Indexes",
        "",
        "# Block direct HTTP access to all dotfiles and dot-directories (e.g. .locks/, .backfill_state.json)",
        "<IfModule mod_rewrite.c>",
        "    RewriteEngine On",
        "    RewriteRule \"(^|/)\\.\" - [F,L]",
        "</IfModule>",
        "",
        "# Block script execution, HTML, dotfiles, and internal metadata/lock/temp extensions",
        "<FilesMatch \"(?i)(^\\.|\\.(php|php[0-9]|phtml|phar|pl|py|cgi|sh|html|htm|shtml|json|jsonl|lock|tmp)$)\">",
        "    <IfModule mod_authz_core.c>",
        "        Require all denied",
        "    </IfModule>",
        "    <IfModule !mod_authz_core.c>",
        "        Order allow,deny",
        "        Deny from all",
        "    </IfModule>",
        "</FilesMatch>",
        "",
        "<IfModule mod_headers.c>",
        "    Header set X-Content-Type-Options \"nosniff\"",
        "</IfModule>",
        "",
    ]));
}

$created = 0;
$skippedExisting = 0;
$failed = 0;
$generatedBytes = 0;
$processedInBatch = 0;
$t0 = microtime(true);

foreach ($candidates as $idx => $c) {
    $tf = pepp_thumb_filename_for($c['rel'], $extTarget);
    $existingPath = $thumbsDir . '/' . $tf;
    if (!$force && !$retryFailed && is_file($existingPath) && @filesize($existingPath) > 0) {
        $skippedExisting++;
        continue;
    }

    $err = null;
    $outPath = pepp_generate_photo_thumbnail(
        $c['abs'],
        $c['rel'],
        PEPP_AVATAR_THUMB_SIZE,
        $force || $retryFailed,
        $thumbsDir,
        $err
    );

    if ($outPath !== null && is_file($outPath)) {
        $created++;
        $generatedBytes += (int)@filesize($outPath);
    } else {
        $failed++;
        $logRow = [
            'timestamp' => date('c'),
            'logical_path' => $c['rel'],
            'abs_path' => $c['abs'],
            'size_bytes' => (int)@filesize($c['abs']),
            'reason' => $err ?: 'unknown_error',
        ];
        @file_put_contents($failureFile, json_encode($logRow) . "\n", FILE_APPEND | LOCK_EX);
    }

    $processedInBatch++;
    if ($processedInBatch >= $batchSize) {
        $processedInBatch = 0;
        @file_put_contents($stateFile, json_encode([
            'updated_at' => date('c'),
            'last_processed_rel' => $c['rel'],
            'created' => $created,
            'skipped_existing' => $skippedExisting,
            'failed' => $failed,
        ], JSON_PRETTY_PRINT));
        if ($sleepMs > 0) {
            usleep($sleepMs * 1000);
        }
    }
}

@file_put_contents($stateFile, json_encode([
    'updated_at' => date('c'),
    'completed' => true,
    'last_processed_rel' => !empty($candidates) ? end($candidates)['rel'] : $resumeAfterRel,
    'created' => $created,
    'skipped_existing' => $skippedExisting,
    'failed' => $failed,
    'generated_bytes' => $generatedBytes,
], JSON_PRETTY_PRINT));

$elapsed = round((microtime(true) - $t0) * 1000, 1);
echo "Backfill finished in {$elapsed} ms.\n";
echo "Created: {$created} (" . round($generatedBytes / 1024, 1) . " KB) | Skipped existing: {$skippedExisting} | Failed: {$failed}\n";
exit($failed > 0 ? 2 : 0);

