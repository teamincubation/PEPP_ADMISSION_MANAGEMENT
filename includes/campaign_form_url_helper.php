<?php
/**
 * Centralized URL and Banner Image validation/resolution helpers for PEPP Custom Form Builder.
 * Shared across api/campaign-forms.php, f.php, and campaign-form-builder.php so save-time
 * validation and render-time sanitization use identical security rules.
 *
 * PHP 8.0+ compatible; zero external dependencies.
 */

if (!function_exists('campaign_form_is_valid_https_url')) {
    /**
     * Validate a strict https:// URL.
     *
     * @param string $url
     * @param bool   $allowSpacesInPath Allow literal spaces in path/query (percent-encoded before FILTER_VALIDATE_URL)
     *                                  for legacy banner URLs. Never allowed in scheme/host; control chars always rejected.
     */
    function campaign_form_is_valid_https_url(string $url, bool $allowSpacesInPath = false): bool {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return false;
        }
        if (
            strpos($url, '\\') !== false
            || strpos($url, '"') !== false
            || strpos($url, "'") !== false
            || strpos($url, '<') !== false
            || strpos($url, '>') !== false
            || strpos($url, '`') !== false
        ) {
            return false;
        }
        if ($allowSpacesInPath) {
            if (preg_match('/[^\S ]/', $url)) {
                return false;
            }
        } else {
            if (preg_match('/\s/', $url)) {
                return false;
            }
        }
        if (!preg_match('#^https://#i', $url)) {
            return false;
        }

        // Verify authority section before encoding spaces so spaces can never sneak into the host
        $afterScheme = substr($url, 8);
        $slashPos = strpos($afterScheme, '/');
        $queryPos = strpos($afterScheme, '?');
        $hashPos  = strpos($afterScheme, '#');
        $cutPositions = array_filter([$slashPos, $queryPos, $hashPos], static function ($p) {
            return $p !== false;
        });
        $authority = empty($cutPositions) ? $afterScheme : substr($afterScheme, 0, min($cutPositions));
        if ($authority === '' || preg_match('/\s/', $authority) || strpos($authority, '@') !== false) {
            return false;
        }

        $candidate = $allowSpacesInPath ? str_replace(' ', '%20', $url) : $url;
        $parts = parse_url($candidate);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host   = (string)($parts['host'] ?? '');
        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host) || strpos($host, '..') !== false) {
            return false;
        }
        return filter_var($candidate, FILTER_VALIDATE_URL) !== false;
    }
}

if (!function_exists('campaign_form_parse_safe_local_banner_path')) {
    /**
     * Validate a local PEPP ERP banner image path and return its canonical relative path under admissions/
     * (e.g. "uploads/banners/banner_123.png"), or null if invalid/unsafe.
     *
     * Supports current uploads and safe legacy ERP banner path formats while strictly rejecting:
     * - Dangerous URI schemes (javascript:, data:, vbscript:, file:, http:, etc.)
     * - Control characters, backslashes, quotes, angle brackets, protocol-relative //
     * - Raw or percent-encoded path traversal (.., %2e, %2f, %5c, %00)
     * - Arbitrary subdirectories outside the verified flat PEPP image directory allowlist
     * - Hidden filenames, non-raster extensions, or embedded executable/script extensions (.php, .svg, .html, etc.)
     */
    function campaign_form_parse_safe_local_banner_path(string $url): ?string {
        $raw = trim($url);
        if ($raw === '' || strlen($raw) > 255) {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $raw)) {
            return null;
        }
        if (
            strpos($raw, '\\') !== false
            || strpos($raw, '..') !== false
            || strpos($raw, '//') !== false
            || strpos($raw, ':') !== false
            || strpos($raw, ';') !== false
            || strpos($raw, '#') !== false
            || strpos($raw, '"') !== false
            || strpos($raw, "'") !== false
            || strpos($raw, '<') !== false
            || strpos($raw, '>') !== false
            || strpos($raw, '`') !== false
        ) {
            return null;
        }
        if (preg_match('/%(?:2e|2f|5c|00|0a|0d|3a|22|27|3c|3e)/i', $raw)) {
            return null;
        }

        // Optional strictly-alphanumeric cache-buster query string (e.g. ?v=2)
        $pathPart = $raw;
        $queryPart = '';
        $qPos = strpos($raw, '?');
        if ($qPos !== false) {
            $pathPart = substr($raw, 0, $qPos);
            $queryPart = substr($raw, $qPos + 1);
            if ($queryPart === '' || !preg_match('/^[A-Za-z0-9_=&.\-]+$/', $queryPart)) {
                return null;
            }
        }

        // Normalize known safe legacy local path prefixes relative to admissions/
        if (strpos($pathPart, './') === 0) {
            $pathPart = substr($pathPart, 2);
        } elseif (stripos($pathPart, '/admissions/') === 0) {
            $pathPart = substr($pathPart, 12);
        } elseif (stripos($pathPart, 'admissions/') === 0) {
            $pathPart = substr($pathPart, 11);
        } elseif (strpos($pathPart, '/') === 0) {
            $pathPart = substr($pathPart, 1);
        }

        $suffix = ($queryPart !== '') ? ('?' . $queryPart) : '';

        // Exact built-in admissions root logo
        if (strtolower($pathPart) === 'logo.png') {
            return 'logo.png' . $suffix;
        }

        // Exact allowlist of verified flat PEPP ERP local image directories (longest prefixes first)
        $allowedDirs = [
            'uploads/updates/banners/',
            'uploads/whatsapp_campaign_media/',
            'uploads/campaign_files/',
            'uploads/banners/',
            'uploads/',
            'assets/images/',
            'assets/img/',
            'images/',
        ];

        $matchedDir = null;
        $filename = '';
        foreach ($allowedDirs as $dir) {
            if (strpos($pathPart, $dir) === 0) {
                $matchedDir = $dir;
                $filename = substr($pathPart, strlen($dir));
                break;
            }
        }

        if ($matchedDir === null || $filename === '' || strpos($filename, '/') !== false || $filename[0] === '.') {
            return null;
        }

        // Reject executable, script, SVG, HTML, or htaccess extensions anywhere in the filename
        if (preg_match('/\.(php\d*|phtml|phar|cgi|pl|py|sh|exe|bat|cmd|js|mjs|svg|html?|xhtml|htaccess)(\.|$)/i', $filename)) {
            return null;
        }

        // Allow safe legacy raster filenames (letters, digits, dot, underscore, hyphen, parentheses, space, %20)
        if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._\-\(\) ]|%20)*\.(jpg|jpeg|png|webp|gif)$/i', $filename)) {
            return null;
        }

        return $matchedDir . $filename . $suffix;
    }
}

if (!function_exists('campaign_form_is_valid_banner_image')) {
    /**
     * Validate a banner_image path or URL for Custom Form save operations and rendering.
     */
    function campaign_form_is_valid_banner_image(string $url): bool {
        if (campaign_form_parse_safe_local_banner_path($url) !== null) {
            return true;
        }
        return campaign_form_is_valid_https_url($url, true);
    }
}

if (!function_exists('campaign_form_resolve_banner_for_render')) {
    /**
     * Sanitize and normalize a stored banner_image value for safe HTML <img src> and Open Graph rendering.
     * Returns empty string (fail-closed) for any unsafe or malformed value.
     */
    function campaign_form_resolve_banner_for_render(string $url): string {
        $local = campaign_form_parse_safe_local_banner_path($url);
        if ($local !== null) {
            return str_replace(' ', '%20', $local);
        }
        if (campaign_form_is_valid_https_url($url, true)) {
            return str_replace(' ', '%20', trim($url));
        }
        return '';
    }
}
