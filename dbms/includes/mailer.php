<?php
// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// EMAIL SENDER (used by the Email button on the Documents page)
// ============================================================
//
// Uses the PHPMailer library in includes/phpmailer/ and the settings
// in includes/mail_config.php (copy mail_config.example.php to create it).
// ============================================================

use PHPMailer\PHPMailer\Exception as BmsMailException;
use PHPMailer\PHPMailer\PHPMailer;

if (!function_exists('bms_mail_config')) {

    /** Email settings, or an empty array when mail_config.php has not been created. */
    function bms_mail_config(): array
    {
        $file = __DIR__ . '/mail_config.php';
        if (!is_file($file)) {
            return [];
        }
        $config = require $file;
        return is_array($config) ? $config : [];
    }

    /** True when mail_config.php exists and has the minimum settings. */
    function bms_mail_is_configured(): bool
    {
        $config = bms_mail_config();
        $from = trim((string) ($config['from_email'] ?? '')) !== ''
            ? (string) $config['from_email']
            : (string) ($config['username'] ?? '');

        return trim((string) ($config['host'] ?? '')) !== ''
            && (int) ($config['port'] ?? 0) > 0
            && filter_var($from, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Send one email with one attached file.
     * Returns ['ok' => bool, 'message' => text that is safe to show to the user].
     */
    function bms_send_document_email(
        string $toEmail,
        string $toName,
        string $subject,
        string $body,
        string $attachmentPath,
        string $attachmentName
    ): array {
        if (!bms_mail_is_configured()) {
            return [
                'ok' => false,
                'message' => 'Email is not set up yet. Copy includes/mail_config.example.php to includes/mail_config.php and fill in the email settings first.',
            ];
        }

        $libraryFiles = ['Exception.php', 'PHPMailer.php', 'SMTP.php'];
        foreach ($libraryFiles as $libraryFile) {
            $path = __DIR__ . '/phpmailer/' . $libraryFile;
            if (!is_file($path)) {
                return ['ok' => false, 'message' => 'The email library is missing (includes/phpmailer).'];
            }
            require_once $path;
        }

        $config = bms_mail_config();
        $username = (string) ($config['username'] ?? '');
        $fromEmail = trim((string) ($config['from_email'] ?? '')) !== '' ? (string) $config['from_email'] : $username;
        $encryption = strtolower((string) ($config['encryption'] ?? ''));

        try {
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host = (string) $config['host'];
            $mail->Port = (int) $config['port'];
            $mail->CharSet = 'UTF-8';
            $mail->Timeout = 20;

            if ($encryption === 'ssl') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($encryption === 'tls') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }

            if ($username !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = $username;
                $mail->Password = (string) ($config['password'] ?? '');
            } else {
                $mail->SMTPAuth = false;
            }

            $mail->setFrom($fromEmail, (string) ($config['from_name'] ?? ''));
            $mail->addAddress($toEmail, $toName);
            $mail->Subject = $subject;
            $mail->isHTML(false);
            $mail->Body = $body;
            $mail->addAttachment($attachmentPath, $attachmentName);
            $mail->send();

            return ['ok' => true, 'message' => 'The email was sent to ' . $toEmail . '.'];
        } catch (BmsMailException $e) {
            // The detailed reason goes to the PHP error log only (it can contain server details).
            error_log('Document email failed: ' . $e->getMessage());
            return [
                'ok' => false,
                'message' => 'The email could not be sent. Check the email settings in includes/mail_config.php and the internet connection, then try again.',
            ];
        } catch (Throwable $e) {
            error_log('Document email failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The email could not be sent. Please try again later.'];
        }
    }
}
