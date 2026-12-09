<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../PHPMailer/src/Exception.php';
require_once __DIR__ . '/../PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/../PHPMailer/src/SMTP.php';

function sendEmail($to, $subject, $body, $isHtml = true) {
    $mail = new PHPMailer(true);

    try {
        // Server settings
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com'; // Configure for your SMTP server
        $mail->SMTPAuth = true;
        $mail->Username = 'ltdgodsfirm@gmail.com'; // Replace with your email
        $mail->Password = 'rqbhkygylmuvrqxj'; // Replace with app password
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;

        // Recipients
        $mail->setFrom($mail->Username, 'Gods Firm Ltd');
        $mail->addAddress($to);

        // Content
        $mail->isHTML($isHtml);
        $mail->Subject = $subject;
        $mail->Body = $body;

        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Email sending failed: " . $mail->ErrorInfo);
        return false;
    }
}

function sendOrderConfirmation($customerEmail, $customerName, $orderId, $orderDetails) {
    $subject = "Order Confirmation - Order #$orderId";

    $body = "
    <html>
    <head>
        <title>Order Confirmation</title>
    </head>
    <body>
        <h2>Thank you for your order, $customerName!</h2>
        <p>Your order #$orderId has been successfully placed.</p>
        <h3>Order Details:</h3>
        <table border='1' style='border-collapse: collapse; width: 100%;'>
            <tr>
                <th>Product</th>
                <th>Quantity</th>
                <th>Price</th>
                <th>Total</th>
            </tr>
            $orderDetails
        </table>
        <p>You can view your order details and receipt by logging into your account.</p>
        <p>Thank you for choosing Gods Firm Ltd!</p>
    </body>
    </html>
    ";

    return sendEmail($customerEmail, $subject, $body);
}

function sendAdminNotification($subject, $body) {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT email FROM users WHERE role IN ('admin', 'boss_ceo', 'secretary') LIMIT 1");
        $adminEmail = $stmt ? $stmt->fetchColumn() : null;
        if ($adminEmail) {
            return sendEmail($adminEmail, $subject, nl2br(htmlspecialchars($body)));
        }
    } catch (Exception $e) {
        error_log("Admin notification failed: " . $e->getMessage());
    }
    return false;
}
function sendOTP($to, $otp) {
    $subject = "Login OTP - Gods Firm Ltd";
    $body = "
    <html>
    <head><title>Login OTP</title></head>
    <body>
        <h2>Your Login OTP</h2>
        <p>Your One-Time Password for login is:</p>
        <h1 style='color: #007bff; font-size: 32px; letter-spacing: 5px;'>$otp</h1>
        <p>This OTP is valid for 1 minute.</p>
        <p>If you did not request this, please ignore this email.</p>
    </body>
    </html>
    ";
    return sendEmail($to, $subject, $body);
}

function sendUserVerificationOTP($to, $username, $otp) {
    $subject = "Account Verification - Gods Firm Ltd";
    $body = "
    <html>
    <head><title>Account Verification</title></head>
    <body>
        <h2>Welcome to Gods Firm Ltd, $username!</h2>
        <p>Your account has been created by the administrator.</p>
        <p>Your verification One-Time Password (OTP) is:</p>
        <h1 style='color: #007bff; font-size: 32px; letter-spacing: 5px;'>$otp</h1>
        <p>This OTP is valid for 1 minute.</p>
        <p>Please use this OTP to verify your account and complete the login process.</p>
        <p>If you did not expect this, please contact the administrator.</p>
    </body>
    </html>
    ";
    return sendEmail($to, $subject, $body);
}
