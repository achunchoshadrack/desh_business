<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../includes/mailer.php';

try { $pdo->exec("ALTER TABLE branch_users ADD COLUMN otp_code VARCHAR(6) NULL"); } catch (Throwable $e) {}
try { $pdo->exec("ALTER TABLE branch_users ADD COLUMN otp_expiry DATETIME NULL"); } catch (Throwable $e) {}

if (branch_is_central() && !empty($_SESSION['branch_id'])) { header('Location: dashboard.php'); exit; }
$error = '';
$success = '';
$showOtp = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resend_otp'])) {
    if (!branch_verify_csrf()) {
        $error = 'Session expired. Reload and try again.';
    } else {
        $branchUserId = (int)($_SESSION['branch_otp_user_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT email FROM branch_users WHERE id = ? AND status = 'active'");
        $stmt->execute([$branchUserId]);
        $email = trim((string)$stmt->fetchColumn());
        if ($email === '') {
            $error = 'No email address is configured for this branch account.';
        } else {
            $otp = (string)random_int(100000, 999999);
            $pdo->prepare("UPDATE branch_users SET otp_code = ?, otp_expiry = DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id = ?")
                ->execute([$otp, $branchUserId]);
            if (sendOTP($email, $otp)) {
                $success = 'A new OTP has been sent to your email.';
                $showOtp = true;
            } else {
                $error = 'Failed to send OTP. Please try again.';
                $showOtp = true;
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_otp'])) {
    if (!branch_verify_csrf()) {
        $error = 'Session expired. Reload and try again.';
    } else {
        $branchUserId = (int)($_SESSION['branch_otp_user_id'] ?? 0);
        $otp = trim((string)($_POST['otp'] ?? ''));
        $stmt = $pdo->prepare("
            SELECT b.id AS branch_id, b.branch_name, b.status AS branch_status,
                   u.id AS branch_user_id, u.username, u.role, u.status AS user_status
            FROM branches b
            JOIN branch_users u ON u.branch_id = b.id
            WHERE u.id = ? AND u.otp_code = ? AND u.otp_expiry > NOW()
            LIMIT 1
        ");
        $stmt->execute([$branchUserId, $otp]);
        $row = $stmt->fetch();
        if ($row && $row['branch_status'] === 'active' && $row['user_status'] === 'active') {
            $pdo->prepare("UPDATE branch_users SET otp_code = NULL, otp_expiry = NULL WHERE id = ?")
                ->execute([$branchUserId]);
            unset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['username']);
            $_SESSION['branch_id'] = (int)$row['branch_id'];
            $_SESSION['branch_user_id'] = (int)$row['branch_user_id'];
            $_SESSION['branch_role'] = $row['role'];
            $_SESSION['branch_username'] = $row['username'];
            $_SESSION['branch_name'] = $row['branch_name'];
            $_SESSION['branch_central_access'] = false;
            unset($_SESSION['branch_otp_user_id']);
            session_regenerate_id(true);
            $log = $pdo->prepare("INSERT INTO branch_access_log (branch_id, actor_type, actor_id, action) VALUES (?, 'branch', ?, 'branch_login')");
            $log->execute([(int)$row['branch_id'], (int)$row['branch_user_id']]);
            header('Location: dashboard.php'); exit;
        }
        $error = 'Invalid or expired OTP.';
        $showOtp = true;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['verify_otp']) && !isset($_POST['resend_otp'])) {
    if (!branch_verify_csrf()) {
        $error = 'Session expired. Reload and try again.';
    } else {
        $code = strtoupper(trim($_POST['branch_code'] ?? ''));
        $username = trim($_POST['username'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        $stmt = $pdo->prepare("SELECT b.id AS branch_id, b.branch_name, b.status AS branch_status, u.id AS branch_user_id, u.password_hash, u.email, u.role, u.status AS user_status FROM branches b JOIN branch_users u ON u.branch_id=b.id WHERE b.branch_code=? AND u.username=? LIMIT 1");
        $stmt->execute([$code, $username]); $row = $stmt->fetch();
        if ($row && $row['branch_status']==='active' && $row['user_status']==='active' && password_verify($password, $row['password_hash'])) {
            $email = trim((string)($row['email'] ?? ''));
            if ($email === '') {
                $error = 'No email address is configured for this branch account.';
            } else {
                $otp = (string)random_int(100000, 999999);
                $pdo->prepare("UPDATE branch_users SET otp_code = ?, otp_expiry = DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id = ?")
                    ->execute([$otp, (int)$row['branch_user_id']]);
                if (sendOTP($email, $otp)) {
                    $_SESSION['branch_otp_user_id'] = (int)$row['branch_user_id'];
                    $showOtp = true;
                    $success = 'OTP sent to your email. Please check your inbox.';
                } else {
                    $error = 'Failed to send OTP. Please try again.';
                }
            }
        } else {
            $error = 'Invalid branch code, username, or password.';
        }
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Branch Login</title><link rel="stylesheet" href="../css/style.css"></head><body><div class="container" style="max-width:460px;padding-top:50px"><div class="login-form"><h2>Branch Office Login</h2><?php if($error): ?><div class="error-message"><?=branch_h($error)?></div><?php endif; ?><?php if($success): ?><div class="success-message"><?=branch_h($success)?></div><?php endif; ?>
<?php if ($showOtp): ?>
<form method="post"><?=branch_csrf_field()?><div class="form-group"><label>Verification code</label><input type="text" name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required></div><button class="btn btn-primary" type="submit" name="verify_otp">Verify OTP</button></form>
<form method="post" style="margin-top:10px"><?=branch_csrf_field()?><button class="btn btn-secondary" type="submit" name="resend_otp">Resend OTP</button></form>
<?php else: ?>
<form method="post"><?=branch_csrf_field()?><div class="form-group"><label>Branch code</label><input name="branch_code" required></div><div class="form-group"><label>Username</label><input name="username" required></div><div class="form-group"><label>Password</label><div style="position:relative;"><input id="branch_password" type="password" name="password" required><button type="button" id="toggle_branch_password" aria-label="Show password" style="position:absolute;right:8px;top:50%;transform:translateY(-50%);border:0;background:none;cursor:pointer;">👁️</button></div></div><button class="btn btn-primary" type="submit" name="login">Sign In</button></form>
<?php endif; ?>
<p><a href="../login.php">Main Office login</a></p></div></div><script>
const passwordInput=document.getElementById('branch_password'), passwordToggle=document.getElementById('toggle_branch_password');
if(passwordInput&&passwordToggle){passwordToggle.addEventListener('click',()=>{const show=passwordInput.type==='password';passwordInput.type=show?'text':'password';passwordToggle.textContent=show?'🙈':'👁️';passwordToggle.setAttribute('aria-label',show?'Hide password':'Show password');});}
</script></body></html>
