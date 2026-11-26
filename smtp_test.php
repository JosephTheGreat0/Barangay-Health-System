
<?php
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/config/config.php';

use PHPMailer\PHPMailer\PHPMailer;

$mail = new PHPMailer(true);

try {
    $mail->isSMTP();

    // Temporary diagnostic: show only SMTP rejection codes.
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

    $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
    $mail->addAddress(SMTP_USERNAME);
    $mail->Subject = 'BHIMS SMTP Test';
    $mail->Body = 'Your BHIMS SMTP email configuration is working.';

    $mail->send();
    echo "SUCCESS: SMTP email delivered.";
} catch (Throwable $e) {
    echo "FAILED: SMTP email could not be sent.\n";
    echo "Error: " . $mail->ErrorInfo . "\n";
}
