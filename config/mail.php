<?php
/**
 * PEPP Learning ERP — Centralized Transactional Mail Configuration.
 *
 * Single authoritative source for SMTP transport, sender headers, and safe
 * binary-clean attachment serialization:
 *   - From:     PEPP Learning <admin@pepponline.in>
 *   - Reply-To: admin@pepponline.in
 *   - Provider: Google Workspace Gmail SMTP (smtp.gmail.com:587 STARTTLS)
 *
 * Secret loading priority (never hardcoded, never exposed):
 *   1. OS / Hostinger Environment Variables (getenv / $_ENV / $_SERVER)
 *   2. External .env file outside public_html (/home/u361910773/google-secrets/.env.mail)
 *   3. Local admissions/.env (gitignored and blocked via .htaccess)
 *   4. Gitignored config/secrets.php constants (e.g. PEPP_MAIL_PASSWORD)
 */

if (php_sapi_name() !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Forbidden');
}

if (!defined('PEPP_MAIL_PRODUCTION_SECRET_PATH')) {
    define('PEPP_MAIL_PRODUCTION_SECRET_PATH', '/home/u361910773/google-secrets/.env.mail');
}

/**
 * Safely check whether a file path is within PHP's open_basedir (if active)
 * and exists as a readable regular file without triggering PHP warnings.
 */
function pepp_mail_is_path_accessible(string $filePath): bool {
    if ($filePath === '' || strpos($filePath, "\0") !== false) {
        return false;
    }

    $openBasedir = trim((string)ini_get('open_basedir'));
    if ($openBasedir !== '') {
        $isWindows = (DIRECTORY_SEPARATOR === '\\');
        $normTarget = str_replace('\\', '/', $filePath);
        if ($isWindows) {
            $normTarget = strtolower($normTarget);
        }

        $allowed = false;
        foreach (explode(PATH_SEPARATOR, $openBasedir) as $rawPrefix) {
            $prefix = trim($rawPrefix);
            if ($prefix === '') {
                continue;
            }
            $normPrefix = rtrim(str_replace('\\', '/', $prefix), '/');
            if ($isWindows) {
                $normPrefix = strtolower($normPrefix);
            }
            if ($normTarget === $normPrefix || strpos($normTarget, $normPrefix . '/') === 0) {
                $allowed = true;
                break;
            }
        }

        if (!$allowed) {
            return false;
        }
    }

    return @is_file($filePath) && @is_readable($filePath);
}

$_pepp_mail_secrets_path = __DIR__ . '/secrets.php';
if (pepp_mail_is_path_accessible($_pepp_mail_secrets_path)) {
    require_once $_pepp_mail_secrets_path;
}

/**
 * Parse a .env file into an associative array without external dependencies.
 */
function pepp_parse_dotenv_file(string $filePath): array {
    if (!pepp_mail_is_path_accessible($filePath)) {
        return [];
    }

    $lines = @file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return [];
    }

    $parsed = [];
    foreach ($lines as $rawLine) {
        $line = trim($rawLine);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (strpos($line, 'export ') === 0) {
            $line = trim(substr($line, 7));
        }

        $eqPos = strpos($line, '=');
        if ($eqPos === false) {
            continue;
        }

        $key = trim(substr($line, 0, $eqPos));
        if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
            continue;
        }

        $val = trim(substr($line, $eqPos + 1));
        if ($val !== '') {
            $first = $val[0];
            $last  = substr($val, -1);
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $val = substr($val, 1, -1);
                if ($first === '"') {
                    $val = str_replace(['\"', '\\\\'], ['"', '\\'], $val);
                }
            } else {
                // Strip inline comment on unquoted value
                $commentPos = strpos($val, ' #');
                if ($commentPos !== false) {
                    $val = rtrim(substr($val, 0, $commentPos));
                }
            }
        }

        $parsed[$key] = $val;
    }

    return $parsed;
}

/**
 * Load mail environment variables from candidate .env files (outside webroot first).
 * Never overwrites real OS / Hostinger environment variables.
 */
function pepp_load_mail_env(bool $forceReload = false): array {
    static $loaded = false;
    static $dotenvValues = [];

    if ($loaded && !$forceReload) {
        return $dotenvValues;
    }

    $dotenvValues = [];
    $candidates = [];

    // 1. Explicit env file path override (environment or secrets.php constant)
    $explicitEnvFile = getenv('PEPP_MAIL_ENV_FILE') ?: ($_ENV['PEPP_MAIL_ENV_FILE'] ?? ($_SERVER['PEPP_MAIL_ENV_FILE'] ?? ''));
    if ($explicitEnvFile === '' && defined('PEPP_MAIL_ENV_FILE')) {
        $explicitEnvFile = (string)PEPP_MAIL_ENV_FILE;
    }
    if ($explicitEnvFile === '') {
        $explicitEnvFile = getenv('PEPP_ENV_FILE') ?: ($_ENV['PEPP_ENV_FILE'] ?? ($_SERVER['PEPP_ENV_FILE'] ?? ''));
    }
    if ($explicitEnvFile !== '') {
        $candidates[] = $explicitEnvFile;
    }

    // 2. Production paths outside public_html (Hostinger Linux layout)
    $candidates[] = PEPP_MAIL_PRODUCTION_SECRET_PATH;
    $candidates[] = '/home/u361910773/.env.pepp_mail';
    $candidates[] = dirname(__DIR__, 3) . '/.env.pepp_mail';
    $candidates[] = dirname(__DIR__, 2) . '/.env.pepp_mail';

    // 3. Application directory fallback (gitignored & blocked via .htaccess)
    $candidates[] = dirname(__DIR__) . '/.env';

    $seen = [];
    foreach ($candidates as $candidate) {
        if (!$candidate || isset($seen[$candidate])) {
            continue;
        }
        $seen[$candidate] = true;

        $fileVars = pepp_parse_dotenv_file($candidate);
        foreach ($fileVars as $k => $v) {
            if (!array_key_exists($k, $dotenvValues)) {
                $dotenvValues[$k] = $v;
            }
            // Populate process environment only if not already set in OS/server env
            if (getenv($k) === false && !array_key_exists($k, $_ENV) && !array_key_exists($k, $_SERVER)) {
                $_ENV[$k] = $v;
                @putenv($k . '=' . $v);
            }
        }
    }

    $loaded = true;
    return $dotenvValues;
}

/**
 * Retrieve a configuration variable from OS env, .env files, or secrets.php constants.
 */
function pepp_mail_env_raw(string $key, $default = null) {
    $dotenvValues = pepp_load_mail_env();

    $osVal = getenv($key);
    if ($osVal !== false) {
        return $osVal;
    }
    if (array_key_exists($key, $_ENV)) {
        return $_ENV[$key];
    }
    if (array_key_exists($key, $_SERVER)) {
        return $_SERVER[$key];
    }
    if (array_key_exists($key, $dotenvValues)) {
        return $dotenvValues[$key];
    }

    // Support PEPP_<KEY> or <KEY> constants in gitignored config/secrets.php
    $prefixedConst = 'PEPP_' . $key;
    if (defined($prefixedConst)) {
        return constant($prefixedConst);
    }
    if (defined($key)) {
        return constant($key);
    }

    return $default;
}

/**
 * Detect unconfigured or placeholder secret values so they are never used as SMTP credentials.
 */
function pepp_mail_is_placeholder_secret(string $value): bool {
    $trimmed = trim($value);
    if ($trimmed === '') {
        return true;
    }

    $upper = strtoupper($trimmed);
    $placeholders = [
        '<SECRET_FROM_HOSTINGER_ENVIRONMENT>',
        'SECRET_FROM_HOSTINGER_ENVIRONMENT',
        'YOUR_GOOGLE_WORKSPACE_APP_PASSWORD',
        'YOUR_APP_PASSWORD',
        'YOUR_APP_PASSWORD_HERE',
        'CHANGE_ME',
        '••••••••',
    ];

    return in_array($upper, $placeholders, true);
}

/**
 * Normalize SMTP password safely.
 * Supports Google's 16-character App Password whether pasted with spaces
 * (e.g. "abcd efgh ijkl mnop") or without spaces ("abcdefghijklmnop").
 */
function pepp_normalize_smtp_password(string $rawPassword, string $host = 'smtp.gmail.com'): string {
    $trimmed = trim($rawPassword);
    if (pepp_mail_is_placeholder_secret($trimmed)) {
        return '';
    }

    $lowerHost = strtolower(trim($host));
    $isGoogleSmtp = ($lowerHost === 'smtp.gmail.com'
        || substr($lowerHost, -10) === '.gmail.com'
        || substr($lowerHost, -15) === '.googlemail.com');

    if ($isGoogleSmtp || preg_match('/^[A-Za-z0-9]{4}(?:\s+[A-Za-z0-9]{4}){3}$/', $trimmed) === 1) {
        return (string)preg_replace('/\s+/', '', $trimmed);
    }

    return $trimmed;
}

/**
 * Return normalized centralized mail configuration.
 */
function pepp_mail_config(bool $refresh = false): array {
    static $cached = null;

    if ($refresh) {
        pepp_load_mail_env(true);
        $cached = null;
    }

    // Do not stickily cache in CLI tests when env variables may change dynamically via putenv()
    $useCache = (php_sapi_name() !== 'cli') && !$refresh;
    if ($useCache && $cached !== null) {
        return $cached;
    }

    $mailerRaw = strtolower(trim((string)pepp_mail_env_raw('MAIL_MAILER', 'smtp')));
    $mailer    = in_array($mailerRaw, ['smtp', 'mail'], true) ? $mailerRaw : 'smtp';

    $host = trim((string)pepp_mail_env_raw('MAIL_HOST', 'smtp.gmail.com'));
    if ($host === '') {
        $host = 'smtp.gmail.com';
    }

    $port = (int)pepp_mail_env_raw('MAIL_PORT', 587);
    if ($port <= 0 || $port > 65535) {
        $port = 587;
    }

    $encRaw = strtolower(trim((string)pepp_mail_env_raw('MAIL_ENCRYPTION', 'tls')));
    if ($encRaw === 'starttls') {
        $encRaw = 'tls';
    }
    $encryption = in_array($encRaw, ['tls', 'ssl', 'none', ''], true) ? ($encRaw ?: 'none') : 'tls';

    $username = trim((string)pepp_mail_env_raw('MAIL_USERNAME', 'admin@pepponline.in'));
    if ($username === '') {
        $username = 'admin@pepponline.in';
    }

    $rawPassword = (string)pepp_mail_env_raw('MAIL_PASSWORD', '');
    $password    = pepp_normalize_smtp_password($rawPassword, $host);

    $fromAddress = trim((string)pepp_mail_env_raw('MAIL_FROM_ADDRESS', 'admin@pepponline.in'));
    if ($fromAddress === '' || !filter_var($fromAddress, FILTER_VALIDATE_EMAIL)) {
        $fromAddress = 'admin@pepponline.in';
    }

    $fromName = trim((string)pepp_mail_env_raw('MAIL_FROM_NAME', 'PEPP Learning'));
    if ($fromName === '') {
        $fromName = 'PEPP Learning';
    }

    $replyTo = trim((string)pepp_mail_env_raw('MAIL_REPLY_TO', 'admin@pepponline.in'));
    if ($replyTo === '' || !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $replyTo = $fromAddress;
    }

    $timeout = (int)pepp_mail_env_raw('MAIL_TIMEOUT', 15);
    if ($timeout < 5) {
        $timeout = 5;
    } elseif ($timeout > 30) {
        $timeout = 30;
    }

    $connectTimeout = (int)pepp_mail_env_raw('MAIL_CONNECT_TIMEOUT', 10);
    if ($connectTimeout < 5) {
        $connectTimeout = 5;
    } elseif ($connectTimeout > 20) {
        $connectTimeout = 20;
    }

    $config = [
        'mailer'              => $mailer,
        'host'                => $host,
        'port'                => $port,
        'encryption'          => $encryption,
        'username'            => $username,
        'password'            => $password,
        'password_configured' => ($password !== ''),
        'from_address'        => $fromAddress,
        'from_name'           => $fromName,
        'reply_to'            => $replyTo,
        'timeout'             => $timeout,
        'connect_timeout'     => $connectTimeout,
    ];

    if ($useCache) {
        $cached = $config;
    }

    return $config;
}

function pepp_mail_from_address(): string {
    return pepp_mail_config()['from_address'];
}

function pepp_mail_from_name(): string {
    return pepp_mail_config()['from_name'];
}

function pepp_mail_reply_to(): string {
    return pepp_mail_config()['reply_to'];
}

/**
 * Prepare attachment items for safe JSON queue storage by Base64-encoding binary bytes
 * with an explicit 'content_encoding' => 'base64' marker.
 *
 * Preserves filename, MIME type, disposition, URL, and custom metadata keys,
 * and prevents double-encoding if an item already carries the Base64 marker.
 */
function pepp_encode_attachment_items(
    array $attachments,
    string $defaultName = 'file.pdf',
    string $defaultType = 'application/octet-stream'
): array {
    if (empty($attachments)) {
        return [];
    }

    $encoded = [];
    foreach ($attachments as $att) {
        if (!is_array($att)) {
            continue;
        }

        $item = $att;
        $item['name'] = (isset($att['name']) && (string)$att['name'] !== '')
            ? (string)$att['name']
            : $defaultName;
        $item['type'] = (isset($att['type']) && (string)$att['type'] !== '')
            ? (string)$att['type']
            : $defaultType;

        $dispRaw = strtolower(trim((string)($att['disposition'] ?? 'attachment')));
        $item['disposition'] = in_array($dispRaw, ['attachment', 'inline'], true) ? $dispRaw : 'attachment';

        if (array_key_exists('url', $att)) {
            $item['url'] = (string)$att['url'];
        }

        $existingEncoding = strtolower(trim((string)($att['content_encoding'] ?? '')));
        if ($existingEncoding === 'base64' && array_key_exists('bytes', $att) && is_string($att['bytes'])) {
            // Already Base64-encoded — preserve as-is to prevent double-encoding
            $item['bytes'] = $att['bytes'];
            $item['content_encoding'] = 'base64';
        } elseif (array_key_exists('bytes', $att) && $att['bytes'] !== null) {
            $item['bytes'] = base64_encode((string)$att['bytes']);
            $item['content_encoding'] = 'base64';
        } else {
            $item['bytes'] = null;
            unset($item['content_encoding']);
        }

        $encoded[] = $item;
    }

    return $encoded;
}

/**
 * Serialize attachment items into a UTF-8 JSON string safe for database queue columns.
 * Returns null when the attachment list is empty.
 */
function pepp_serialize_mail_attachments(
    array $attachments,
    string $defaultName = 'file.pdf',
    string $defaultType = 'application/octet-stream'
): ?string {
    $encodedItems = pepp_encode_attachment_items($attachments, $defaultName, $defaultType);
    if (empty($encodedItems)) {
        return null;
    }

    $json = json_encode($encodedItems, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        // Fallback for non-UTF-8 characters in non-binary metadata fields while keeping ASCII Base64 bytes intact
        $json = json_encode($encodedItems, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    if ($json === false) {
        error_log('PEPP Mailer: Failed to serialize attachment metadata to JSON');
        return null;
    }

    return $json;
}

/**
 * Decode attachment items read from the queue back into raw binary 'bytes'.
 *
 * - Items marked with content_encoding === 'base64' are strictly validated and decoded,
 *   then have 'content_encoding' removed so downstream consumers never double-decode.
 * - Legacy items without 'content_encoding' are returned unchanged for backward compatibility.
 * - Malformed Base64 sets $hadDecodeError = true and logs a sanitized error without
 *   exposing attachment contents.
 */
function pepp_decode_attachment_items($items, bool &$hadDecodeError = false): array {
    $hadDecodeError = false;
    if (empty($items)) {
        return [];
    }
    if (!is_array($items)) {
        $hadDecodeError = true;
        error_log('PEPP Mailer: Invalid attachment list structure in queue record');
        return [];
    }

    $decodedList = [];
    foreach ($items as $att) {
        if (!is_array($att)) {
            $hadDecodeError = true;
            error_log('PEPP Mailer: Invalid attachment entry in queue record');
            continue;
        }

        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($att['name'] ?? 'attachment'));
        if ($safeName === '' || $safeName === null) {
            $safeName = 'attachment';
        }

        $encoding = strtolower(trim((string)($att['content_encoding'] ?? '')));
        if ($encoding === 'base64') {
            if (!array_key_exists('bytes', $att) || !is_string($att['bytes'])) {
                $hadDecodeError = true;
                error_log("PEPP Mailer: Malformed base64 attachment rejected (file={$safeName}, reason=non_string_payload)");
                continue;
            }

            $cleanB64 = preg_replace('/[\r\n\t ]+/', '', $att['bytes']);
            if ($cleanB64 === '') {
                $rawBytes = '';
            } elseif (
                (strlen($cleanB64) % 4 !== 0)
                || (preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $cleanB64) !== 1)
            ) {
                $hadDecodeError = true;
                error_log("PEPP Mailer: Malformed base64 attachment rejected (file={$safeName}, reason=invalid_alphabet_or_padding)");
                continue;
            } else {
                $rawBytes = base64_decode($cleanB64, true);
                if ($rawBytes === false) {
                    $hadDecodeError = true;
                    error_log("PEPP Mailer: Malformed base64 attachment rejected (file={$safeName}, reason=decode_failed)");
                    continue;
                }
            }

            $out = $att;
            $out['bytes'] = $rawBytes;
            unset($out['content_encoding']);
            $decodedList[] = $out;
        } elseif ($encoding === '' || $encoding === 'raw' || $encoding === 'identity') {
            // Backward compatibility: legacy attachment records without base64 marker
            $out = $att;
            unset($out['content_encoding']);
            $decodedList[] = $out;
        } else {
            $hadDecodeError = true;
            $safeEnc = preg_replace('/[^A-Za-z0-9._-]/', '_', $encoding);
            error_log("PEPP Mailer: Unsupported attachment content_encoding '{$safeEnc}' rejected (file={$safeName})");
            continue;
        }
    }

    return $decodedList;
}

/**
 * Deserialize a JSON string (or already-decoded array) of queued attachments
 * into raw binary attachment records ready for MIME transmission.
 */
function pepp_deserialize_mail_attachments($serializedOrArray, bool &$hadDecodeError = false): array {
    $hadDecodeError = false;

    if ($serializedOrArray === null || $serializedOrArray === '' || $serializedOrArray === []) {
        return [];
    }

    if (is_array($serializedOrArray)) {
        return pepp_decode_attachment_items($serializedOrArray, $hadDecodeError);
    }

    if (!is_string($serializedOrArray)) {
        $hadDecodeError = true;
        error_log('PEPP Mailer: Malformed attachment metadata type in queue record');
        return [];
    }

    $trimmed = trim($serializedOrArray);
    if ($trimmed === '' || $trimmed === '[]' || $trimmed === 'null') {
        return [];
    }

    $parsed = json_decode($trimmed, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($parsed)) {
        $hadDecodeError = true;
        error_log('PEPP Mailer: Malformed attachment JSON metadata in queue record');
        return [];
    }

    return pepp_decode_attachment_items($parsed, $hadDecodeError);
}
