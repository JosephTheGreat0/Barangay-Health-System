<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

/**
 * Send a BHIMS email using the SMTP values supplied through Docker environment.
 * SMTP protocol debugging is intentionally disabled in browser responses.
 * Failure details are written to the PHP/Apache error log instead.
 */
function sendBhimsMail(string $to, string $name, string $subject, string $html, string $text): bool {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        error_log('BHIMS mailer: recipient address is invalid.');
        return false;
    }

    if (SMTP_HOST === '' || SMTP_USERNAME === '' || SMTP_APP_PASSWORD === '' || SMTP_FROM_EMAIL === '') {
        error_log('BHIMS mailer: SMTP configuration is incomplete (check SMTP_HOST, SMTP_USERNAME, SMTP_APP_PASSWORD, SMTP_FROM_EMAIL).');
        return false;
    }

    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USERNAME;
        $mail->Password = SMTP_APP_PASSWORD;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = SMTP_PORT;
        $mail->Timeout = 15;
        $mail->SMTPKeepAlive = false;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($to, $name);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html;
        $mail->AltBody = $text;

        return $mail->send();
    } catch (Exception $e) {
        // Do not print SMTP details or credentials into the public page.
        error_log('BHIMS email delivery failed: ' . $mail->ErrorInfo);
        return false;
    } catch (\Throwable $e) {
        error_log('BHIMS mailer unexpected error: ' . $e->getMessage());
        return false;
    }
}
