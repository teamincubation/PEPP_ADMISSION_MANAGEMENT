<?php
/**
 * PEPP Learning ERP — Student & Staff Avatar Thumbnail Helper
 *
 * Implements safe, non-destructive 96x96 WebP (with JPEG fallback) thumbnail
 * generation and URL resolution:
 * - Never modifies, overwrites, or deletes original master photographs.
 * - Strictly excludes uploads/photos/guest_faculty/.
 * - Uses flock() double-checked locking + temp file + atomic rename().
 * -Pure-PHP JPEG APP1 EXIF orientation reader fallback when ext-exif is disabled.
 * - Gracefully handles missing, corrupt, zero-byte, PDF, HEIC, or oversized images.
 */

if (!defined('PEPP_AVATAR_THUMB_SIZE')) {
    define('PEPP_AVATAR_THUMB_SIZE', 96);
}
if (!defined('PEPP_PORTRAIT_MAX_DIM')) {
    define('PEPP_PORTRAIT_MAX_DIM', 1600);
}
if (!defined('PEPP_AVATAR_MAX_PIXELS')) {
    define('PEPP_AVATAR_MAX_PIXELS', 36000000); // 36 MP decompression-bomb guard
}

if (!function_exists('pepp_is_guest_faculty_path')) {
    function pepp_is_guest_faculty_path(string $path): bool {
        $norm = str_replace('\\', '/', strtolower($path));
        return strpos($norm, 'guest_faculty/') !== false || strpos($norm, '/guest_faculty') !== false;
    }
}

if (!function_exists('pepp_read_jpeg_orientation')) {
    /**
     * Reads EXIF Orientation (1..8) from a JPEG file using ext-exif if available,
     * falling back to a lightweight pure-PHP binary APP1 (0xFFE1) parser.
     */
    function pepp_read_jpeg_orientation(string $filePath): int {
        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($filePath);
            if (is_array($exif) && !empty($exif['Orientation'])) {
                $o = (int)$exif['Orientation'];
                return ($o >= 1 && $o <= 8) ? $o : 1;
            }
        }

        $fp = @fopen($filePath, 'rb');
        if (!$fp) {
            return 1;
        }
        try {
            $soi = @fread($fp, 2);
            if ($soi !== "\xFF\xD8") {
                return 1;
            }
            $maxScan = 64; // Inspect at most 64 JPEG markers
            for ($m = 0; $m < $maxScan; $m++) {
                $b = @fread($fp, 1);
                while ($b === "\xFF" && !feof($fp)) {
                    $marker = @fread($fp, 1);
                    if ($marker !== "\xFF") {
                        break 1;
                    }
                }
                if (!isset($marker) || $marker === false || $marker === '') {
                    return 1;
                }
                $ord = ord($marker);
                unset($marker);
                if ($ord === 0xDA || $ord === 0xD9) { // SOS or EOI
                    return 1;
                }
                $lenBytes = @fread($fp, 2);
                if ($lenBytes === false || strlen($lenBytes) < 2) {
                    return 1;
                }
                $segLen = unpack('n', $lenBytes)[1];
                if ($segLen < 2) {
                    return 1;
                }
                if ($ord === 0xE1 && $segLen >= 16) {
                    $data = @fread($fp, min($segLen - 2, 65535));
                    if ($data !== false && substr($data, 0, 6) === "Exif\x00\x00") {
                        $tiff = substr($data, 6);
                        $tiffLen = strlen($tiff);
                        if ($tiffLen >= 12) {
                            $endian = substr($tiff, 0, 2);
                            $isLE = ($endian === 'II');
                            if ($isLE || $endian === 'MM') {
                                $u16 = $isLE ? 'v' : 'n';
                                $u32 = $isLE ? 'V' : 'N';
                                $ifdOffset = unpack($u32, substr($tiff, 4, 4))[1];
                                if ($ifdOffset >= 8 && ($ifdOffset + 2) <= $tiffLen) {
                                    $numEntries = unpack($u16, substr($tiff, $ifdOffset, 2))[1];
                                    $pos = $ifdOffset + 2;
                                    for ($i = 0; $i < $numEntries && ($pos + 12) <= $tiffLen; $i++, $pos += 12) {
                                        $tag = unpack($u16, substr($tiff, $pos, 2))[1];
                                        if ($tag === 0x0112) {
                                            $orient = unpack($u16, substr($tiff, $pos + 8, 2))[1];
                                            return ($orient >= 1 && $orient <= 8) ? $orient : 1;
                                        }
                                    }
                                }
                            }
                        }
                    }
                    return 1;
                }
                if (@fseek($fp, $segLen - 2, SEEK_CUR) !== 0) {
                    return 1;
                }
            }
        } finally {
            @fclose($fp);
        }
        return 1;
    }
}

if (!function_exists('pepp_apply_gd_orientation')) {
    function pepp_apply_gd_orientation($image, int $orientation) {
        if (!$image || $orientation <= 1) {
            return $image;
        }
        switch ($orientation) {
            case 2:
                if (function_exists('imageflip')) @imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 3:
                $rot = @imagerotate($image, 180, 0);
                if ($rot) { @imagedestroy($image); $image = $rot; }
                break;
            case 4:
                if (function_exists('imageflip')) @imageflip($image, IMG_FLIP_VERTICAL);
                break;
            case 5:
                if (function_exists('imageflip')) @imageflip($image, IMG_FLIP_HORIZONTAL);
                $rot = @imagerotate($image, 270, 0);
                if ($rot) { @imagedestroy($image); $image = $rot; }
                break;
            case 6:
                $rot = @imagerotate($image, -90, 0);
                if ($rot) { @imagedestroy($image); $image = $rot; }
                break;
            case 7:
                if (function_exists('imageflip')) @imageflip($image, IMG_FLIP_HORIZONTAL);
                $rot = @imagerotate($image, 90, 0);
                if ($rot) { @imagedestroy($image); $image = $rot; }
                break;
            case 8:
                $rot = @imagerotate($image, 90, 0);
                if ($rot) { @imagedestroy($image); $image = $rot; }
                break;
        }
        return $image;
    }
}

if (!function_exists('pepp_load_gd_image')) {
    /**
     * Loads a supported raster image into a GD resource based on actual MIME header.
     * Returns [GdImage $img, string $mime, string|null $errorReason].
     */
    function pepp_load_gd_image(string $filePath): array {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return [null, '', 'missing_or_unreadable'];
        }
        $fileSize = @filesize($filePath);
        if ($fileSize === false || $fileSize <= 0) {
            return [null, '', 'empty_file'];
        }
        if ($fileSize > 25 * 1024 * 1024) {
            return [null, '', 'file_exceeds_25mb_guard'];
        }

        // Reject PDF / HEIC / HEIF magic headers immediately without invoking GD
        $fp = @fopen($filePath, 'rb');
        if ($fp) {
            $hdr = (string)@fread($fp, 16);
            @fclose($fp);
            if (strncmp($hdr, '%PDF-', 5) === 0) {
                return [null, 'application/pdf', 'pdf_not_image'];
            }
            if (strlen($hdr) >= 12 && substr($hdr, 4, 4) === 'ftyp') {
                $brand = strtolower(substr($hdr, 8, 4));
                if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1'], true)) {
                    return [null, 'image/heic', 'unsupported_heic_format'];
                }
            }
        }

        $info = @getimagesize($filePath);
        if ($info === false || empty($info[0]) || empty($info[1]) || empty($info['mime'])) {
            return [null, '', 'invalid_or_corrupt_image_header'];
        }

        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w <= 0 || $h <= 0 || ($w * $h) > PEPP_AVATAR_MAX_PIXELS) {
            return [null, (string)$info['mime'], 'dimensions_out_of_bounds'];
        }

        $mime = strtolower((string)$info['mime']);
        $img = null;
        switch ($mime) {
            case 'image/jpeg':
            case 'image/jpg':
                if (function_exists('imagecreatefromjpeg')) {
                    $img = @imagecreatefromjpeg($filePath);
                    if ($img) {
                        $img = pepp_apply_gd_orientation($img, pepp_read_jpeg_orientation($filePath));
                    }
                }
                break;
            case 'image/png':
                if (function_exists('imagecreatefrompng')) {
                    $img = @imagecreatefrompng($filePath);
                }
                break;
            case 'image/webp':
                if (function_exists('imagecreatefromwebp')) {
                    $img = @imagecreatefromwebp($filePath);
                }
                break;
            case 'image/gif':
                if (function_exists('imagecreatefromgif')) {
                    $img = @imagecreatefromgif($filePath);
                }
                break;
            case 'image/bmp':
            case 'image/x-ms-bmp':
                if (function_exists('imagecreatefrombmp')) {
                    $img = @imagecreatefrombmp($filePath);
                }
                break;
            default:
                return [null, $mime, 'unsupported_mime_' . $mime];
        }

        if (!$img) {
            return [null, $mime, 'gd_decode_failed'];
        }

        return [$img, $mime, null];
    }
}

if (!function_exists('pepp_thumbs_root_dir')) {
    function pepp_thumbs_root_dir(): string {
        return dirname(__DIR__, 2) . '/uploads/photos/thumbs';
    }
}

if (!function_exists('pepp_avatar_supports_webp')) {
    function pepp_avatar_supports_webp(): bool {
        return function_exists('imagewebp');
    }
}

if (!function_exists('pepp_thumb_filename_for')) {
    /**
     * Deterministic, collision-free, URL-safe thumbnail filename for a given photo path.
     * Example: "uploads/photos/68c840_john 300x300.jpg" -> "68c840_john_300x300_a1b2c3d4.webp"
     */
    function pepp_thumb_filename_for(string $photoPath, ?string $forceExt = null): string {
        $norm = str_replace('\\', '/', trim($photoPath));
        $base = basename($norm);
        $stem = pathinfo($base, PATHINFO_FILENAME);
        $safeStem = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$stem);
        $safeStem = trim((string)$safeStem, '_');
        if ($safeStem === '') {
            $safeStem = 'avatar';
        }
        if (strlen($safeStem) > 64) {
            $safeStem = substr($safeStem, 0, 64);
        }
        // Key hash by canonical sub-folder + basename so photos/, alumni/, peppians/ never collide
        $relKey = strtolower($norm);
        if (preg_match('#(?:^|/)(uploads/[a-z0-9_-]+/[^/]+)$#i', $norm, $m)) {
            $relKey = strtolower($m[1]);
        } else {
            $relKey = strtolower($base);
        }
        $hash8 = substr(sha1($relKey), 0, 8);
        $ext = $forceExt ?: (pepp_avatar_supports_webp() ? 'webp' : 'jpg');
        return $safeStem . '_' . $hash8 . '.' . $ext;
    }
}

if (!function_exists('pepp_unreadable_photo_cache_has')) {
    function pepp_unreadable_photo_cache_has(string $thumbDir, string $cacheKey): bool {
        static $mem = null;
        if ($mem === null) {
            $mem = [];
            $f = $thumbDir . '/.unreadable_cache.json';
            if (is_file($f)) {
                $raw = @file_get_contents($f);
                $dec = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($dec)) {
                    $mem = $dec;
                }
            }
        }
        return isset($mem[$cacheKey]);
    }
}

if (!function_exists('pepp_unreadable_photo_cache_mark')) {
    function pepp_unreadable_photo_cache_mark(string $thumbDir, string $cacheKey, string $reason): void {
        $f = $thumbDir . '/.unreadable_cache.json';
        $map = [];
        if (is_file($f)) {
            $raw = @file_get_contents($f);
            $dec = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($dec)) {
                $map = $dec;
            }
        }
        if (count($map) > 5000) {
            $map = array_slice($map, -2500, null, true);
        }
        $map[$cacheKey] = ['reason' => $reason, 'ts' => time()];
        $tmp = $thumbDir . '/.tmp_unreadable_' . getmypid() . '_' . mt_rand(1000, 9999) . '.json';
        if (@file_put_contents($tmp, json_encode($map)) !== false) {
            if (!@rename($tmp, $f)) {
                @unlink($tmp);
            }
        }
    }
}

if (!function_exists('pepp_generate_photo_thumbnail')) {
    /**
     * Generates a 96x96 center-cropped WebP (or JPEG fallback) thumbnail in <targetThumbsDir>
     * without ever modifying $masterAbsPath.
     *
     * @param string      $masterAbsPath   Absolute path to original master image
     * @param string|null $logicalDbPath   Canonical DB path (e.g. "uploads/photos/foo.jpg") for deterministic naming
     * @param int         $size            Square dimension in px (default 96)
     * @param bool        $force           Regenerate even if thumbnail already exists
     * @param string|null $customThumbsDir Optional override directory (used by isolated unit tests)
     * @param string|null $errorOut        Populated with failure reason when returning null
     * @return string|null Absolute path of generated/existing thumbnail, or null on skip/failure
     */
    function pepp_generate_photo_thumbnail(
        string $masterAbsPath,
        ?string $logicalDbPath = null,
        int $size = PEPP_AVATAR_THUMB_SIZE,
        bool $force = false,
        ?string $customThumbsDir = null,
        ?string &$errorOut = null
    ): ?string {
        $errorOut = null;
        if (pepp_is_guest_faculty_path($masterAbsPath) || ($logicalDbPath !== null && pepp_is_guest_faculty_path($logicalDbPath))) {
            $errorOut = 'skipped_guest_faculty';
            return null;
        }
        if (!is_file($masterAbsPath) || !is_readable($masterAbsPath)) {
            $errorOut = 'missing_or_unreadable';
            return null;
        }

        $thumbsDir = $customThumbsDir ? rtrim($customThumbsDir, '/\\') : pepp_thumbs_root_dir();
        if (!is_dir($thumbsDir)) {
            @mkdir($thumbsDir, 0755, true);
        }
        if (!is_dir($thumbsDir) || !is_writable($thumbsDir)) {
            $errorOut = 'thumbs_dir_not_writable';
            return null;
        }

        $keyPath = $logicalDbPath ?: ('uploads/photos/' . basename($masterAbsPath));
        $useWebp = pepp_avatar_supports_webp();
        $ext = $useWebp ? 'webp' : 'jpg';
        $thumbFilename = pepp_thumb_filename_for($keyPath, $ext);
        $destPath = $thumbsDir . '/' . $thumbFilename;

        if (!$force && is_file($destPath) && @filesize($destPath) > 0) {
            return $destPath;
        }

        $badKey = sha1($masterAbsPath . '|' . (int)@filesize($masterAbsPath));
        if (!$force && pepp_unreadable_photo_cache_has($thumbsDir, $badKey)) {
            $errorOut = 'cached_unreadable_source';
            return null;
        }

        $locksDir = $thumbsDir . '/.locks';
        if (!is_dir($locksDir)) {
            @mkdir($locksDir, 0755, true);
        }
        $lockFile = $locksDir . '/' . sha1($thumbFilename) . '.lock';
        $lockFp = @fopen($lockFile, 'c+');
        $locked = false;
        if ($lockFp) {
            $locked = @flock($lockFp, LOCK_EX);
        }

        $tmpFile = null;
        try {
            // Double-checked lock: another worker may have completed generation while we waited
            if (!$force && is_file($destPath) && @filesize($destPath) > 0) {
                return $destPath;
            }

            [$srcImg, $mime, $loadErr] = pepp_load_gd_image($masterAbsPath);
            if (!$srcImg) {
                $errorOut = $loadErr ?: 'decode_failed';
                pepp_unreadable_photo_cache_mark($thumbsDir, $badKey, $errorOut);
                return null;
            }

            $srcW = imagesx($srcImg);
            $srcH = imagesy($srcImg);
            if ($srcW <= 0 || $srcH <= 0) {
                @imagedestroy($srcImg);
                $errorOut = 'invalid_source_dimensions';
                return null;
            }

            // Center-crop square (CSS object-fit: cover equivalent, slightly upper-biased for portraits)
            $cropSide = min($srcW, $srcH);
            $srcX = (int)floor(($srcW - $cropSide) / 2);
            $srcY = ($srcH > $srcW)
                ? (int)floor(($srcH - $cropSide) * 0.25) // keep head/face centered on tall portraits
                : (int)floor(($srcH - $cropSide) / 2);

            $dstImg = imagecreatetruecolor($size, $size);
            if (!$dstImg) {
                @imagedestroy($srcImg);
                $errorOut = 'gd_alloc_failed';
                return null;
            }

            if ($useWebp) {
                if (function_exists('imagepalettetotruecolor')) {
                    @imagepalettetotruecolor($dstImg);
                }
                @imagealphablending($dstImg, false);
                @imagesavealpha($dstImg, true);
                $transparent = imagecolorallocatealpha($dstImg, 255, 255, 255, 127);
                imagefilledrectangle($dstImg, 0, 0, $size, $size, $transparent);
                @imagealphablending($dstImg, true);
            } else {
                // JPEG does not support alpha; composite onto clean light neutral background
                $white = imagecolorallocate($dstImg, 248, 250, 252);
                imagefilledrectangle($dstImg, 0, 0, $size, $size, $white);
            }

            $resampled = @imagecopyresampled(
                $dstImg,
                $srcImg,
                0,
                0,
                $srcX,
                $srcY,
                $size,
                $size,
                $cropSide,
                $cropSide
            );
            @imagedestroy($srcImg);

            if (!$resampled) {
                @imagedestroy($dstImg);
                $errorOut = 'resample_failed';
                return null;
            }

            $randSuffix = bin2hex(random_bytes(5));
            $tmpFile = $thumbsDir . '/.tmp_' . getmypid() . '_' . $randSuffix . '.' . $ext;

            if ($useWebp) {
                @imagesavealpha($dstImg, true);
                $encoded = @imagewebp($dstImg, $tmpFile, 78); // ~2.5-5.5 KB crisp 96x96 WebP
                // Fallback to JPEG if WebP write failed at runtime
                if (!$encoded || !is_file($tmpFile) || @filesize($tmpFile) <= 0) {
                    @unlink($tmpFile);
                    $ext = 'jpg';
                    $thumbFilename = pepp_thumb_filename_for($keyPath, 'jpg');
                    $destPath = $thumbsDir . '/' . $thumbFilename;
                    $tmpFile = $thumbsDir . '/.tmp_' . getmypid() . '_' . $randSuffix . '.jpg';
                    $encoded = @imagejpeg($dstImg, $tmpFile, 82);
                }
            } else {
                $encoded = @imagejpeg($dstImg, $tmpFile, 82);
            }
            @imagedestroy($dstImg);

            if (!$encoded || !is_file($tmpFile) || (int)@filesize($tmpFile) <= 0) {
                $errorOut = 'encode_write_failed';
                return null;
            }

            // Atomic replace via rename()
            if (!@rename($tmpFile, $destPath)) {
                // Windows fallback if destination existed concurrently
                if ($force && is_file($destPath)) {
                    @unlink($destPath);
                }
                if (!@rename($tmpFile, $destPath)) {
                    if (!is_file($destPath) || @filesize($destPath) <= 0) {
                        $errorOut = 'atomic_rename_failed';
                        return null;
                    }
                }
            }

            return $destPath;
        } finally {
            if ($tmpFile !== null && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
            if ($lockFp) {
                if ($locked) {
                    @flock($lockFp, LOCK_UN);
                }
                @fclose($lockFp);
            }
        }
    }
}

if (!function_exists('pepp_delete_photo_thumbnail')) {
    /**
     * Safely removes stale 96x96 thumbnail(s) when a portrait photo is replaced.
     * Never touches any master file or guest_faculty/.
     */
    function pepp_delete_photo_thumbnail(?string $dbPhotoPath, ?string $customThumbsDir = null): void {
        if ($dbPhotoPath === null || trim($dbPhotoPath) === '') {
            return;
        }
        if (pepp_is_guest_faculty_path($dbPhotoPath)) {
            return;
        }
        $thumbsDir = $customThumbsDir ? rtrim($customThumbsDir, '/\\') : pepp_thumbs_root_dir();
        if (!is_dir($thumbsDir)) {
            return;
        }
        foreach (['webp', 'jpg'] as $ext) {
            $f = $thumbsDir . '/' . pepp_thumb_filename_for($dbPhotoPath, $ext);
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }
}

if (!function_exists('pepp_resize_new_portrait_upload')) {
    /**
     * Applies proportional 1600x1600 max bound ONLY to newly uploaded portrait files.
     * Never called on existing master files or guest_faculty/.
     */
    function pepp_resize_new_portrait_upload(string $uploadedFilePath, int $maxDim = PEPP_PORTRAIT_MAX_DIM): bool {
        if (pepp_is_guest_faculty_path($uploadedFilePath) || !is_file($uploadedFilePath)) {
            return false;
        }
        $info = @getimagesize($uploadedFilePath);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            return false;
        }
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w <= $maxDim && $h <= $maxDim) {
            return true; // Already within 1600x1600; no resize needed
        }

        [$srcImg, $mime, $err] = pepp_load_gd_image($uploadedFilePath);
        if (!$srcImg) {
            return false;
        }
        $srcW = imagesx($srcImg);
        $srcH = imagesy($srcImg);
        if ($srcW <= $maxDim && $srcH <= $maxDim) {
            @imagedestroy($srcImg);
            return true;
        }

        $scale = min($maxDim / $srcW, $maxDim / $srcH);
        $newW = max(1, (int)round($srcW * $scale));
        $newH = max(1, (int)round($srcH * $scale));

        $dstImg = imagecreatetruecolor($newW, $newH);
        if (!$dstImg) {
            @imagedestroy($srcImg);
            return false;
        }

        if ($mime === 'image/png' || $mime === 'image/webp') {
            @imagealphablending($dstImg, false);
            @imagesavealpha($dstImg, true);
            $transparent = imagecolorallocatealpha($dstImg, 255, 255, 255, 127);
            imagefilledrectangle($dstImg, 0, 0, $newW, $newH, $transparent);
        } else {
            $white = imagecolorallocate($dstImg, 255, 255, 255);
            imagefilledrectangle($dstImg, 0, 0, $newW, $newH, $white);
        }

        $ok = @imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $newW, $newH, $srcW, $srcH);
        @imagedestroy($srcImg);
        if (!$ok) {
            @imagedestroy($dstImg);
            return false;
        }

        $tmp = $uploadedFilePath . '.tmp_' . getmypid() . '_' . mt_rand(1000, 9999);
        $saved = false;
        if ($mime === 'image/png') {
            $saved = @imagepng($dstImg, $tmp, 7);
        } elseif ($mime === 'image/webp' && function_exists('imagewebp')) {
            $saved = @imagewebp($dstImg, $tmp, 82);
        } else {
            $saved = @imagejpeg($dstImg, $tmp, 84);
        }
        @imagedestroy($dstImg);

        if ($saved && is_file($tmp) && @filesize($tmp) > 0) {
            if (@rename($tmp, $uploadedFilePath)) {
                return true;
            }
            @unlink($uploadedFilePath);
            if (@rename($tmp, $uploadedFilePath)) {
                return true;
            }
        }
        if (is_file($tmp)) {
            @unlink($tmp);
        }
        return false;
    }
}

if (!function_exists('pepp_resolve_master_photo_disk_and_url')) {
    /**
     * Resolves a stored DB photo path (e.g. "uploads/photos/foo.jpg", "photos/foo.jpg",
     * "../uploads/photos/foo.jpg", "uploads/alumni/bar.jpg", "uploads/peppians/baz.jpg")
     * to [string|null $diskAbsPath, string|null $browserRelUrl, string $canonicalRelPath].
     */
    function pepp_resolve_master_photo_disk_and_url(?string $rawPath, string $urlPrefixToRoot = '../'): array {
        if ($rawPath === null) {
            return [null, null, ''];
        }
        $clean = trim(str_replace('\\', '/', $rawPath));
        if ($clean === '') {
            return [null, null, ''];
        }
        // Reject traversal, null bytes, or external schemes
        if (strpos($clean, "\0") !== false || strpos($clean, '..') !== false && !preg_match('#^(\.\./)+uploads/#i', $clean)) {
            return [null, null, ''];
        }
        if (preg_match('#^(https?:|data:|javascript:)#i', $clean)) {
            return [null, null, ''];
        }

        // Strip leading ../ or /
        $rel = ltrim((string)preg_replace('#^(\.\./)+#', '', $clean), '/');
        if (strpos($rel, 'photos/') === 0) {
            $rel = 'uploads/' . $rel;
        } elseif (strpos($rel, 'uploads/') !== 0 && strpos($rel, 'assets/') !== 0) {
            // Bare filename fallback -> canonical uploads/photos/<filename>
            if (strpos($rel, '/') === false) {
                $rel = 'uploads/photos/' . $rel;
            } else {
                return [null, null, ''];
            }
        }

        if (strpos($rel, 'assets/') === 0) {
            $admFile = dirname(__DIR__) . '/' . $rel;
            return is_file($admFile) ? [$admFile, $rel, $rel] : [null, null, $rel];
        }

        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        $nonImageExts = ['pdf', 'doc', 'docx', 'txt', 'zip', 'rar', 'csv', 'xlsx', 'xls', 'php', 'phtml', 'phar', 'sh', 'exe', 'heic', 'heif'];
        if ($ext !== '' && in_array($ext, $nonImageExts, true)) {
            return [null, null, $rel];
        }

        $rootDir = dirname(__DIR__, 2);
        $admDir = dirname(__DIR__);

        // Primary canonical location: <project_root>/uploads/...
        $rootCandidate = $rootDir . '/' . $rel;
        if (is_file($rootCandidate)) {
            return [$rootCandidate, $urlPrefixToRoot . $rel, $rel];
        }

        // Legacy fallback location: <project_root>/admissions/uploads/...
        $admCandidate = $admDir . '/' . $rel;
        if (is_file($admCandidate)) {
            $admUrlPrefix = ($urlPrefixToRoot === '../') ? '' : $urlPrefixToRoot . 'admissions/';
            return [$admCandidate, $admUrlPrefix . $rel, $rel];
        }

        return [null, null, $rel];
    }
}

if (!function_exists('avatar_thumb_url')) {
    /**
     * Resolves a student/employee/alumni photo DB path to its lightweight 96x96 WebP/JPEG
     * thumbnail URL (from admissions/ context by default), falling back gracefully to
     * default-avatar.svg when missing, corrupt, or unsupported.
     *
     * Never alters guest_faculty/ photos (returns their resolved original URL).
     * Caps on-demand generation per HTTP request so un-backfilled directories never stall a page.
     */
    function avatar_thumb_url(
        ?string $dbPhotoPath,
        string $urlPrefixToRoot = '../',
        string $fallbackUrl = 'assets/img/default-avatar.svg'
    ): string {
        static $onDemandGeneratedThisRequest = 0;
        $maxOnDemandPerRequest = 12;

        if ($dbPhotoPath === null || trim($dbPhotoPath) === '') {
            return $fallbackUrl;
        }

        [$masterDisk, $masterUrl, $canonicalRel] = pepp_resolve_master_photo_disk_and_url($dbPhotoPath, $urlPrefixToRoot);
        if ($canonicalRel === '') {
            return $fallbackUrl;
        }

        // Mandatory Condition 12: Leave uploads/photos/guest_faculty/ completely untouched
        if (pepp_is_guest_faculty_path($canonicalRel)) {
            return $masterUrl ?: $fallbackUrl;
        }

        // Fast O(1) check for already-generated WebP or JPEG thumbnail
        $thumbsDir = pepp_thumbs_root_dir();
        foreach (['webp', 'jpg'] as $ext) {
            $tf = pepp_thumb_filename_for($canonicalRel, $ext);
            if (is_file($thumbsDir . '/' . $tf) && @filesize($thumbsDir . '/' . $tf) > 0) {
                return $urlPrefixToRoot . 'uploads/photos/thumbs/' . $tf;
            }
        }

        if ($masterDisk === null || $masterUrl === null) {
            return $fallbackUrl;
        }

        // SVG avatars are already vector-lightweight and do not need GD rasterization
        if (strtolower(pathinfo($masterDisk, PATHINFO_EXTENSION)) === 'svg') {
            return $masterUrl;
        }

        // Safe one-time on-demand generation if thumbnail does not exist yet (capped per request)
        if ($onDemandGeneratedThisRequest < $maxOnDemandPerRequest) {
            $err = null;
            $generatedAbs = pepp_generate_photo_thumbnail($masterDisk, $canonicalRel, PEPP_AVATAR_THUMB_SIZE, false, null, $err);
            if ($generatedAbs !== null && is_file($generatedAbs)) {
                $onDemandGeneratedThisRequest++;
                return $urlPrefixToRoot . 'uploads/photos/thumbs/' . basename($generatedAbs);
            }
            // Source exists on disk, so if decode failed (e.g. corrupt/PDF/HEIC), return clean fallback avatar
            if ($err !== null && $err !== 'thumbs_dir_not_writable') {
                return $fallbackUrl;
            }
        }

        return $masterUrl;
    }
}

