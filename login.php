<?php
require_once 'includes/auth.php';
require_once 'includes/mailer.php';
require_once 'includes/db_connect.php';
require_once 'includes/company_helper.php';
$company = getCompanyInfo($pdo);
$companyLogoPath = getCompanyLogoPath($company);

if (isLoggedIn()) {
    $return_url = $_GET['return'] ?? '';
    if (!empty($return_url)) {
        header('Location: ' . $return_url);
        exit();
    }

    if (in_array($_SESSION['role'] ?? '', ['admin', 'boss_ceo'], true)) {
        header('Location: admin/choose_application.php');
    } elseif (hasRole('admin')) {
        header('Location: admin/dashboard.php');
    } elseif (hasRole('sales_agent')) {
        header('Location: worker/sales.php');
    } elseif (hasRole('worker')) {
        header('Location: worker/dashboard.php');
    } elseif (hasRole('production_manager')) {
        header('Location: production_manager/dashboard.php');
    } elseif (hasRole('production_sales_delivery_manager')) {
        header('Location: production_sales_delivery_manager/dashboard.php');
    } elseif (hasRole('cashier')) {
        header('Location: cashier/dashboard.php');
    } else {
        header('Location: customer/dashboard.php');
    }
    exit();
}

$loginError = '';
$loginSuccess = '';
$showOtp = false;
$otpUserId = $_SESSION['otp_user_id'] ?? null;
$otpCreatedAt = $_SESSION['otp_created_at'] ?? time();

// Handle OTP resend
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resend_otp'])) {
    $userId = $_SESSION['otp_user_id'] ?? 0;
    if ($userId > 0) {
        require_once 'includes/db_connect.php';
        $userStmt = $pdo->prepare("SELECT username, email FROM users WHERE id = ? AND status = 'active'");
        $userStmt->execute([$userId]);
        $user = $userStmt->fetch();
        if ($user) {
            $otp = rand(100000, 999999);
            $expiry = date('Y-m-d H:i:s', strtotime('+1 minute'));
            $otpCreatedAt = time();

            $stmt = $pdo->prepare("UPDATE users SET otp_code = ?, otp_expiry = ? WHERE id = ?");
            $stmt->execute([$otp, $expiry, $userId]);

            if (sendOTP($user['email'], $otp)) {
                $_SESSION['otp_created_at'] = $otpCreatedAt;
                $loginSuccess = 'A new OTP has been sent to your email.';
                $showOtp = true;
                $otpUserId = $userId;
            } else {
                $loginError = 'Failed to resend OTP. Please try again.';
            }
        } else {
            unset($_SESSION['otp_user_id'], $_SESSION['otp_created_at']);
            $loginError = 'Invalid username or password';
        }
    }
}

// Handle OTP verification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_otp'])) {
    $otp = trim($_POST['otp'] ?? '');
    $userId = $_SESSION['otp_user_id'] ?? 0;

    require_once 'includes/db_connect.php';
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND status = 'active' AND otp_code = ? AND otp_expiry > UTC_TIMESTAMP()");
    $stmt->execute([$userId, $otp]);
    $user = $stmt->fetch();

    if ($user) {
        $stmt = $pdo->prepare("UPDATE users SET otp_code = NULL, otp_expiry = NULL WHERE id = ?");
        $stmt->execute([$userId]);

        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['email'] = $user['email'];
        $_SESSION['login_time'] = time();
        unset($_SESSION['otp_user_id']);

        if (in_array($user['role'], ['admin', 'boss_ceo'], true)) {
            header('Location: admin/choose_application.php');
        } elseif (isAdminRole($user['role'])) {
            header('Location: admin/dashboard.php');
        } elseif ($user['role'] === 'sales_agent') {
            header('Location: worker/sales.php');
        } elseif ($user['role'] === 'worker') {
            header('Location: worker/dashboard.php');
        } elseif ($user['role'] === 'production_manager') {
            header('Location: production_manager/dashboard.php');
        } elseif ($user['role'] === 'production_sales_delivery_manager') {
            header('Location: production_sales_delivery_manager/dashboard.php');
        } elseif ($user['role'] === 'cashier') {
            header('Location: cashier/dashboard.php');
        } else {
            header('Location: customer/dashboard.php');
        }
        exit();
    } else {
        $loginError = 'Invalid or expired OTP';
        $showOtp = true;
        $otpUserId = $userId;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    require_once 'includes/db_connect.php';
    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? AND status = 'active'");
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password'])) {
        $otp = rand(100000, 999999);
        $expiry = date('Y-m-d H:i:s', strtotime('+1 minute'));
        $otpCreatedAt = time();

        $stmt = $pdo->prepare("UPDATE users SET otp_code = ?, otp_expiry = ? WHERE id = ?");
        $stmt->execute([$otp, $expiry, $user['id']]);

        // Send OTP via email
        if (sendOTP($user['email'], $otp)) {
            $_SESSION['otp_user_id'] = $user['id'];
            $_SESSION['otp_created_at'] = $otpCreatedAt;
            $showOtp = true;
            $loginSuccess = 'OTP sent to your email. Please check your inbox.';
        } else {
            $loginError = 'Failed to send OTP. Please try again.';
        }
    } else {
        $loginError = 'Invalid username or password';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Gods Firm Ltd</title>
    <link rel="stylesheet" href="css/style.css?v=<?php echo filemtime(__DIR__ . '/css/style.css'); ?>">
</head>
<body>
    <div class="buildmart-utility-bar">
        <div>Delivery &amp; Building Services</div>
        <div class="buildmart-utility-links"><span>Secure Service</span><span>Support</span></div>
    </div>
    <div class="container">
        <div class="login-form">
            <img src="<?php echo htmlspecialchars($companyLogoPath); ?>" alt="Company logo" style="display: block; width: auto; height: 64px; max-width: 180px; margin: 0 auto 16px;">
            <h2>Login to Gods Firm Ltd</h2>
            <?php if ($loginError): ?>
                <div class="error-message"><?php echo htmlspecialchars($loginError); ?></div>
            <?php endif; ?>
            <?php if ($loginSuccess): ?>
                <div class="success-message"><?php echo htmlspecialchars($loginSuccess); ?></div>
            <?php endif; ?>

            <?php if ($showOtp): ?>
            <form method="POST" action="" id="otpForm">
                <div class="form-group">
                    <label for="otp">Enter OTP:</label>
                    <input type="text" id="otp" name="otp" maxlength="6" required placeholder="Enter 6-digit code">
                </div>
                <div id="otpTimer">
                    <span id="countdown">01:00</span> remaining
                </div>
                <div class="otp-actions">
                    <button type="submit" name="verify_otp" class="btn btn-primary">Verify OTP</button>
                    <button type="submit" name="resend_otp" class="btn btn-secondary" id="resendBtn" disabled formnovalidate>Resend OTP</button>
                </div>
            </form>
            <?php else: ?>
            <form method="POST" action="">
                <div class="form-group">
                    <label for="username">Username:</label>
                    <input type="text" id="username" name="username" required>
                </div>

                <div class="form-group">
                    <label for="password">Password:</label>
                    <div style="position: relative;">
                        <input type="password" id="password" name="password" required style="width: 100%; padding-right: 40px;">
                        <span onclick="togglePassword('password', this)" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); cursor: pointer;">👁️</span>
                    </div>
                </div>

                <button type="submit" name="login" class="btn btn-primary">Login</button>
            </form>
            <?php endif; ?>

            <p>Contact administrator to create an account</p>
        </div>
    </div>
<script>
    function togglePassword(fieldId, eye) {
        const field = document.getElementById(fieldId);
        if (field.type === 'password') {
            field.type = 'text';
            eye.textContent = '🙈';
        } else {
            field.type = 'password';
            eye.textContent = '👁️';
        }
    }

    // OTP countdown timer
    const otpCreatedAt = <?php echo $otpCreatedAt; ?>;
    const otpExpirySeconds = 60;
    const countdownEl = document.getElementById('countdown');
    const resendBtn = document.getElementById('resendBtn');

    if (countdownEl && resendBtn) {
        let timeLeft = otpExpirySeconds;
        const timer = setInterval(() => {
            timeLeft--;
            if (timeLeft <= 0) {
                clearInterval(timer);
                countdownEl.textContent = '00:00';
                resendBtn.disabled = false;
                resendBtn.textContent = 'Resend OTP';
            } else {
                const m = Math.floor(timeLeft / 60);
                const s = timeLeft % 60;
                countdownEl.textContent = m.toString().padStart(2, '0') + ':' + s.toString().padStart(2, '0');
            }
        }, 1000);
    }
</script>
</body>
</html>
