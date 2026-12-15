<?php
/**
 * PEPP Learning — Unified Mail Dispatcher & SMTP Client.
 * Routes all transactional system emails through centralized Google Workspace
 * Gmail SMTP configuration (config/mail.php) with enforced sender headers:
 *   From:     PEPP Learning <admin@pepponline.in>
 *   Reply-To: admin@pepponline.in
 */

require_once dirname(__DIR__) . '/config/mail.php';

class PEPPSMTPClient {
    private $host;
    private $port;
    private $secure;
    private $username;
    private $password;
    private $connectTimeout = 10;
    private $timeout = 15;
    private $socket;
    private $error = '';

    public function __construct($host, $port, $secure, $username, $password, $timeout = 15, $connectTimeout = 10) {
        $this->host = trim((string)$host);
        $this->port = (int)$port;
        $sec = strtolower(trim((string)$secure));
        $this->secure = ($sec === 'starttls') ? 'tls' : $sec;
        $this->username = trim((string)$username);
        $this->password = (string)$password;
        $this->timeout = max(5, min(30, (int)$timeout));
        $this->connectTimeout = max(5, min(20, (int)$connectTimeout));
    }

    private function sanitizeHeaderValue($val): string {
        return str_replace(["\r", "\n", "\0"], '', trim((string)$val));
    }

    private function read() {
        $data = '';
        while (($str = fgets($this->socket, 515)) !== false) {
            $data .= $str;
            if (isset($str[3]) && $str[3] === ' ') {
                break;
            }
            $meta = stream_get_meta_data($this->socket);
            if (!empty($meta['timed_out'])) {
                throw new Exception("SMTP connection timeout");
            }
        }
        $meta = stream_get_meta_data($this->socket);
        if (!empty($meta['timed_out'])) {
            throw new Exception("SMTP connection timeout");
        }
        if ($data === '') {
            throw new Exception("Connection to SMTP server failed");
        }
        return $data;
    }

    private function command($cmd, $expectedCode, $isSensitive = false) {
        $written = @fwrite($this->socket, $cmd . "\r\n");
        if ($written === false) {
            throw new Exception("Connection to SMTP server failed");
        }
        $resp = $this->read();
        $code = (int)substr($resp, 0, 3);
        if ($code !== $expectedCode) {
            $displayCmd = $isSensitive ? '***[SENSITIVE]***' : $cmd;
            $safeCode = $code > 0 ? (string)$code : 'unknown';
            throw new Exception("SMTP command failed: '$displayCmd' (code $safeCode)");
        }
        return $resp;
    }

    public function send($fromEmail, $fromName, $toEmail, $subject, $bodyHtml, $bodyText = '', array $attachments = [], $replyTo = '') {
        $this->error = '';
        $this->socket = null;

        try {
            $cleanFromEmail = $this->sanitizeHeaderValue($fromEmail);
            $cleanFromName  = $this->sanitizeHeaderValue($fromName);
            $cleanToEmail   = $this->sanitizeHeaderValue($toEmail);
            $cleanReplyTo   = $this->sanitizeHeaderValue($replyTo ?: $cleanFromEmail);

            if (!filter_var($cleanFromEmail, FILTER_VALIDATE_EMAIL)) {
                throw new Exception("Invalid sender email configuration");
            }
            if (!filter_var($cleanToEmail, FILTER_VALIDATE_EMAIL)) {
                throw new Exception("Recipient rejected");
            }
            if (!filter_var($cleanReplyTo, FILTER_VALIDATE_EMAIL)) {
                $cleanReplyTo = $cleanFromEmail;
            }

            $server = $this->host;
            if ($this->secure === 'ssl') {
                $server = 'ssl://' . $this->host;
            }

            $this->socket = @fsockopen($server, $this->port, $errno, $errstr, $this->connectTimeout);
            if (!$this->socket) {
                if (stripos((string)$errstr, 'timeout') !== false || stripos((string)$errstr, 'timed out') !== false) {
                    throw new Exception("SMTP connection timeout");
                } elseif (stripos((string)$errstr, 'refused') !== false || $errno === 10061 || $errno === 111) {
                    throw new Exception("Connection refused");
                } else {
                    throw new Exception("Connection to SMTP server failed");
                }
            }

            stream_set_timeout($this->socket, $this->timeout);

            $greeting = $this->read();
            if ((int)substr($greeting, 0, 3) !== 220) {
                throw new Exception("Connection to SMTP server failed");
            }

            $ehloHost = !empty($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : (!empty($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : (defined('PEPP_DOMAIN') ? PEPP_DOMAIN : 'pepplearning.in'));
            $ehloHost = preg_replace('/:\d+$/', '', $ehloHost);
            $ehloHost = $this->sanitizeHeaderValue($ehloHost) ?: 'pepplearning.in';

            $this->command('EHLO ' . $ehloHost, 250);

            if ($this->secure === 'tls') {
                $this->command('STARTTLS', 220);

                $cryptoMethod = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                    $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                    if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                        $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                    }
                }

                if (!@stream_socket_enable_crypto($this->socket, true, $cryptoMethod)) {
                    throw new Exception("TLS handshake failed");
                }
                $this->command('EHLO ' . $ehloHost, 250);
            }

            try {
                if ($this->username !== '') {
                    $this->command('AUTH LOGIN', 334);
                    $this->command(base64_encode($this->username), 334, true);
                    $this->command(base64_encode($this->password), 235, true);
                }
            } catch (Exception $authEx) {
                throw new Exception("SMTP authentication failed");
            }

            try {
                $this->command('MAIL FROM:<' . $cleanFromEmail . '>', 250);
            } catch (Exception $mailEx) {
                throw new Exception("SMTP server rejected sender");
            }

            try {
                $this->command('RCPT TO:<' . $cleanToEmail . '>', 250);
            } catch (Exception $rcptEx) {
                throw new Exception("Recipient rejected");
            }

            try {
                $this->command('DATA', 354);
            } catch (Exception $dataEx) {
                throw new Exception("SMTP server rejected message");
            }

            // Construct RFC 5322 & MIME headers and body
            $bMix = 'mix_' . md5(uniqid('', true));
            $bAlt = 'alt_' . md5(uniqid('', true));

            $atPos = strrpos($cleanFromEmail, '@');
            $msgIdDomain = ($atPos !== false) ? substr($cleanFromEmail, $atPos + 1) : $ehloHost;
            $msgId = '<' . bin2hex(random_bytes(12)) . '@' . $msgIdDomain . '>';

            $subjectStr = (string)$subject;
            $encodedSubject = (stripos($subjectStr, '=?UTF-8?') === 0)
                ? $this->sanitizeHeaderValue($subjectStr)
                : ('=?UTF-8?B?' . base64_encode($subjectStr) . '?=');

            $headers  = "MIME-Version: 1.0\r\n";
            $headers .= "Date: " . date('r') . "\r\n";
            $headers .= "Message-ID: " . $msgId . "\r\n";
            $headers .= "Subject: " . $encodedSubject . "\r\n";
            $headers .= "From: " . '=?UTF-8?B?' . base64_encode($cleanFromName) . '?=' . " <$cleanFromEmail>\r\n";
            $headers .= "Reply-To: $cleanReplyTo\r\n";
            $headers .= "To: <$cleanToEmail>\r\n";

            $plainBody = ($bodyText ?: strip_tags((string)$bodyHtml));
            $htmlBodyStr = (string)$bodyHtml;

            if (!empty($attachments)) {
                $headers .= "Content-Type: multipart/mixed; boundary=\"$bMix\"\r\n";
                $headers .= "X-Mailer: PEPP-SMTP\r\n";

                $body  = "--$bMix\r\n";
                $body .= "Content-Type: multipart/alternative; boundary=\"$bAlt\"\r\n\r\n";

                $body .= "--$bAlt\r\n";
                $body .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n";
                $body .= $plainBody . "\r\n\r\n";

                $body .= "--$bAlt\r\n";
                $body .= "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n";
                $body .= $htmlBodyStr . "\r\n\r\n";
                $body .= "--$bAlt--\r\n\r\n";

                foreach ($attachments as $att) {
                    $attName = str_replace(['"', "\r", "\n", "\0"], '', (string)($att['name'] ?? 'file'));
                    $attType = $this->sanitizeHeaderValue($att['type'] ?? 'application/octet-stream') ?: 'application/octet-stream';
                    $attDispRaw = strtolower(trim((string)($att['disposition'] ?? 'attachment')));
                    $attDisp = in_array($attDispRaw, ['attachment', 'inline'], true) ? $attDispRaw : 'attachment';
                    $body .= "--$bMix\r\n";
                    $body .= "Content-Type: {$attType}; name=\"{$attName}\"\r\n";
                    $body .= "Content-Transfer-Encoding: base64\r\n";
                    $body .= "Content-Disposition: {$attDisp}; filename=\"{$attName}\"\r\n\r\n";
                    $body .= chunk_split(base64_encode((string)($att['bytes'] ?? ''))) . "\r\n";
                }
                $body .= "--$bMix--";
            } else {
                $headers .= "Content-Type: multipart/alternative; boundary=\"$bAlt\"\r\n";
                $headers .= "X-Mailer: PEPP-SMTP\r\n";

                $body  = "--$bAlt\r\n";
                $body .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n";
                $body .= $plainBody . "\r\n\r\n";

                $body .= "--$bAlt\r\n";
                $body .= "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n";
                $body .= $htmlBodyStr . "\r\n\r\n";
                $body .= "--$bAlt--";
            }

            $bodySMTP = preg_replace('/^\./m', '..', $body);

            $dataWritten = @fwrite($this->socket, $headers . "\r\n" . $bodySMTP . "\r\n.\r\n");
            if ($dataWritten === false) {
                throw new Exception("DATA transmission failed");
            }
            $resp = $this->read();
            $respCode = (int)substr($resp, 0, 3);
            if ($respCode !== 250) {
                throw new Exception("DATA transmission failed (code {$respCode})");
            }

            // Message accepted by SMTP server (250 OK). Best-effort QUIT must never
            // throw after acceptance, preventing duplicate retry sends.
            @fwrite($this->socket, "QUIT\r\n");
            @fclose($this->socket);
            $this->socket = null;
            return true;
        } catch (Exception $e) {
            $errMsg = $e->getMessage();
            if ($this->password !== '' && strpos($errMsg, $this->password) !== false) {
                $errMsg = str_replace($this->password, '[REDACTED]', $errMsg);
            }
            $this->error = $errMsg;
            if ($this->socket) {
                @fclose($this->socket);
                $this->socket = null;
            }
            error_log('SMTP Mail Error: ' . $this->error);
            return false;
        }
    }

    public function getLastError() {
        return $this->error;
    }
}

/**
 * Enqueue an email for delivery via the unified mail queue.
 * Enforces centralized From & Reply-To headers across all transactional workflows.
 *
 * Falls back to synchronous dispatch only when the queue is unavailable.
 */
function pepp_mail($to, $subject, $bodyHtml, $bodyText = '', array $attachments = [], $fromEmail = '', $fromName = '', $eventName = null, $studentUid = null, $invoiceId = null) {
    $cfg = pepp_mail_config();
    // Enforce centralized From address & display name so no module silently overrides them
    $finalFromEmail = $cfg['from_address'];
    $finalFromName  = $cfg['from_name'];

    $queueFile = __DIR__ . '/mail_queue.php';
    if (file_exists($queueFile)) {
        require_once $queueFile;
        $queueId = pepp_enqueue_mail($to, $subject, $bodyHtml, $bodyText, $attachments, $finalFromEmail, $finalFromName, 5, $eventName, 'system', $studentUid, $invoiceId);
        if ($queueId !== false) {
            return true;
        }
        $safeTo = str_replace(["\r", "\n"], '', (string)$to);
        error_log("pepp_mail: Queue unavailable for {$safeTo}, falling back to synchronous dispatch");
    }

    return pepp_mail_dispatch($to, $subject, $bodyHtml, $bodyText, $attachments, $finalFromEmail, $finalFromName);
}

/**
 * Direct synchronous email dispatch via centralized SMTP configuration.
 * Called by QueueProcessor (via EmailMailerProvider) and as a last-resort
 * fallback when the database queue is unavailable.
 *
 * DO NOT call this directly from business logic — use pepp_mail() instead.
 */
function pepp_mail_dispatch($to, $subject, $bodyHtml, $bodyText = '', array $attachments = [], $fromEmail = '', $fromName = '') {
    global $pepp_mailer_last_error;
    $pepp_mailer_last_error = '';

    $safeTo = trim(str_replace(["\r", "\n", "\0"], '', (string)$to));
    if ($safeTo === '' || !filter_var($safeTo, FILTER_VALIDATE_EMAIL)) {
        $pepp_mailer_last_error = 'Invalid recipient email address';
        error_log("PEPP Mailer [FAILED]: invalid recipient address");
        return false;
    }

    $cfg = pepp_mail_config();

    // Centralized sender headers — never allow modules or legacy DB rows to override
    $finalFromEmail = $cfg['from_address'];
    $finalFromName  = $cfg['from_name'];
    $finalReplyTo   = $cfg['reply_to'];

    if (!empty($attachments)) {
        $attDecodeError = false;
        $attachments = pepp_decode_attachment_items($attachments, $attDecodeError);
        if ($attDecodeError) {
            $pepp_mailer_last_error = 'Malformed base64 attachment payload';
            error_log("PEPP Mailer [FAILED]: to={$safeTo} | reason=Malformed base64 attachment payload");
            return false;
        }
    }

    if ($cfg['mailer'] === 'smtp') {
        if (empty($cfg['host']) || $cfg['port'] <= 0 || empty($cfg['username']) || !$cfg['password_configured']) {
            $pepp_mailer_last_error = 'SMTP credentials are not configured';
            error_log("PEPP Mailer [FAILED]: to={$safeTo} | via=smtp | reason=SMTP credentials are not configured");
            return false;
        }

        $client = new PEPPSMTPClient(
            $cfg['host'],
            $cfg['port'],
            $cfg['encryption'],
            $cfg['username'],
            $cfg['password'],
            $cfg['timeout'],
            $cfg['connect_timeout']
        );

        $res = $client->send(
            $finalFromEmail,
            $finalFromName,
            $safeTo,
            $subject,
            $bodyHtml,
            $bodyText,
            $attachments,
            $finalReplyTo
        );

        if ($res) {
            error_log("PEPP Mailer [SENT]: to={$safeTo} | via=smtp | from={$finalFromEmail}");
            return true;
        }

        $pepp_mailer_last_error = $client->getLastError() ?: 'SMTP delivery failed';
        error_log("PEPP Mailer [FAILED]: to={$safeTo} | via=smtp | reason={$pepp_mailer_last_error}");
        return false;
    }

    // Explicit MAIL_MAILER=mail mode only
    $fallbackRes = pepp_mail_fallback($safeTo, $subject, $bodyHtml, $bodyText, $attachments, $finalFromEmail, $finalFromName, $finalReplyTo);
    if ($fallbackRes) {
        error_log("PEPP Mailer [SENT]: to={$safeTo} | via=mail | from={$finalFromEmail}");
        return true;
    }

    $pepp_mailer_last_error = 'PHP mail() transport failed';
    error_log("PEPP Mailer [FAILED]: to={$safeTo} | via=mail | reason={$pepp_mailer_last_error}");
    return false;
}

function pepp_mail_fallback($to, $subject, $bodyHtml, $bodyText = '', array $attachments = [], $fromEmail = '', $fromName = '', $replyTo = '') {
    $cfg = pepp_mail_config();
    $cleanFromEmail = str_replace(["\r", "\n", "\0"], '', $cfg['from_address']);
    $cleanFromName  = str_replace(["\r", "\n", "\0"], '', $cfg['from_name']);
    $cleanReplyTo   = str_replace(["\r", "\n", "\0"], '', $cfg['reply_to']);

    $bMix = 'mix_' . md5(uniqid('', true));
    $bAlt = 'alt_' . md5(uniqid('', true));

    $headers  = "From: " . '=?UTF-8?B?' . base64_encode($cleanFromName) . '?=' . " <$cleanFromEmail>\r\n";
    $headers .= "Reply-To: $cleanReplyTo\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "X-Mailer: PEPP-Fallback\r\n";

    if (!empty($attachments)) {
        $headers .= "Content-Type: multipart/mixed; boundary=\"$bMix\"";

        $body  = "--$bMix\r\n";
        $body .= "Content-Type: multipart/alternative; boundary=\"$bAlt\"\r\n\r\n";

        $body .= "--$bAlt\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= ($bodyText ?: strip_tags((string)$bodyHtml)) . "\r\n\r\n";

        $body .= "--$bAlt\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= ((string)$bodyHtml) . "\r\n\r\n";
        $body .= "--$bAlt--\r\n\r\n";

        foreach ($attachments as $att) {
            $attName = str_replace(['"', "\r", "\n", "\0"], '', (string)($att['name'] ?? 'file'));
            $attType = str_replace(["\r", "\n", "\0"], '', (string)($att['type'] ?? 'application/octet-stream'));
            $attDispRaw = strtolower(trim((string)($att['disposition'] ?? 'attachment')));
            $attDisp = in_array($attDispRaw, ['attachment', 'inline'], true) ? $attDispRaw : 'attachment';
            $body .= "--$bMix\r\n";
            $body .= "Content-Type: {$attType}; name=\"{$attName}\"\r\n";
            $body .= "Content-Transfer-Encoding: base64\r\n";
            $body .= "Content-Disposition: {$attDisp}; filename=\"{$attName}\"\r\n\r\n";
            $body .= chunk_split(base64_encode((string)($att['bytes'] ?? ''))) . "\r\n";
        }
        $body .= "--$bMix--";
    } else {
        $headers .= "Content-Type: multipart/alternative; boundary=\"$bAlt\"";

        $body  = "--$bAlt\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= ($bodyText ?: strip_tags((string)$bodyHtml)) . "\r\n\r\n";

        $body .= "--$bAlt\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= ((string)$bodyHtml) . "\r\n\r\n";
        $body .= "--$bAlt--";
    }

    $subjectStr = (string)$subject;
    $subjectEnc = (stripos($subjectStr, '=?UTF-8?') === 0)
        ? str_replace(["\r", "\n", "\0"], '', $subjectStr)
        : ('=?UTF-8?B?' . base64_encode($subjectStr) . '?=');

    try {
        return @mail($to, $subjectEnc, $body, $headers);
    } catch (Exception $e) {
        error_log('Fallback mail error: ' . $e->getMessage());
        return false;
    }
}

$pepp_mailer_last_error = '';

function pepp_mailer_get_last_error() {
    global $pepp_mailer_last_error;
    return !empty($pepp_mailer_last_error) ? $pepp_mailer_last_error : 'Provider failed to dispatch message';
}
