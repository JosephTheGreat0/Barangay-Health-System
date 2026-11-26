<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function sendBhimsMail(string $to, string $name, string $subject, string $html, string $text): bool {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $mail = new PHPMailer(true);
    try {

      $mail->isSMTP();

        $mail->SMTPDebug = 2;
        $mail->Debugoutput = function ($str, $level) {
            if (preg_match('/\b(535|534|454|530)\b/', trim($str))) {
                echo "SMTP STATUS: " . trim($str) . PHP_EOL;
            }
        };
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USERNAME;
        $mail->Password = SMTP_APP_PASSWORD;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = SMTP_PORT;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($to, $name);$mail->isSMTP();
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html;
        $mail->AltBody = $text;
        return $mail->send();
    } catch (Exception $e) {
        error_log('BHIMS email delivery failed: ' . $mail->ErrorInfo);
        return false;
    }
}
