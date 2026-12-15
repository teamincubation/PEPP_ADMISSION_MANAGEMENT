<?php
require_once __DIR__ . '/CommunicationProviderInterface.php';
require_once dirname(__DIR__, 3) . '/config/mail.php';
require_once dirname(__DIR__, 2) . '/mailer.php';

class EmailMailerProvider implements CommunicationProviderInterface {
    public function sendMessage($to, $subject, $bodyHtml, $bodyText = '', array $attachments = [], array $templateData = []) {
        $attDecodeError = false;
        $decodedAttachments = pepp_decode_attachment_items($attachments, $attDecodeError);
        if ($attDecodeError) {
            return [
                'success' => false,
                'error'   => 'Malformed base64 attachment payload'
            ];
        }

        // Preserve filename, MIME type, disposition, and attachment metadata for SMTP dispatch
        $mappedAttachments = [];
        foreach ($decodedAttachments as $att) {
            if (array_key_exists('bytes', $att) && $att['bytes'] !== null) {
                $mappedItem = $att;
                $mappedItem['name']        = $att['name'] ?? 'file.pdf';
                $mappedItem['bytes']       = (string)$att['bytes'];
                $mappedItem['type']        = $att['type'] ?? 'application/pdf';
                $mappedItem['disposition'] = $att['disposition'] ?? 'attachment';
                $mappedAttachments[] = $mappedItem;
            }
        }

        $sent = pepp_mail_dispatch($to, $subject, $bodyHtml, $bodyText, $mappedAttachments);
        if ($sent) {
            return [
                'success' => true,
                'message_id' => 'mail_' . md5(uniqid('', true))
            ];
        }
        $err = function_exists('pepp_mailer_get_last_error') ? pepp_mailer_get_last_error() : 'Provider failed to dispatch message';
        return [
            'success' => false,
            'error' => $err
        ];
    }
}
