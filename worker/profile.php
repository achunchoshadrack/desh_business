<?php
require_once '../includes/auth.php';
requireRole('worker');
require_once '../includes/db_connect.php';
require_once '../includes/mailer.php';

$pageTitle = 'My Profile';

$user = getCurrentUser();

// Refresh user data
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user['id']]);
$user = $stmt->fetch();

// Get worker info
$worker = $pdo->prepare("SELECT w.* FROM workers w WHERE w.user_id = ?");
$worker->execute([$user['id']]);
$worker = $worker->fetch();

$message = '';
$error = '';
$showEmailOtp = false;

// Handle email change with OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_email_change'])) {
    $new_email = trim($_POST['new_email'] ?? '');
    $current_password = $_POST['current_password_email'] ?? '';

    if (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Invalid email address.';
    } elseif (password_verify($current_password, $user['password'])) {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $stmt->execute([$new_email, $user['id']]);
        if ($stmt->fetch()) {
            $error = 'Email already exists.';
        } else {
            $otp = rand(100000, 999999);
            $expiry = date('Y-m-d H:i:s', strtotime('+10 minutes'));
            $stmt = $pdo->prepare("UPDATE users SET otp_code = ?, otp_expiry = ? WHERE id = ?");
            $stmt->execute([$otp, $expiry, $user['id']]);
            $_SESSION['pending_email'] = $new_email;
            if (sendOTP($new_email, $otp)) {
                $message = 'OTP sent to new email address. Please verify.';
                $showEmailOtp = true;
            } else {
                $error = 'Failed to send OTP.';
            }
        }
    } else {
        $error = 'Current password is incorrect.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_email_otp'])) {
    $otp = trim($_POST['email_otp'] ?? '');
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND otp_code = ? AND otp_expiry > NOW()");
    $stmt->execute([$user['id'], $otp]);
    if ($stmt->fetch() && isset($_SESSION['pending_email'])) {
        $stmt = $pdo->prepare("UPDATE users SET email = ?, otp_code = NULL, otp_expiry = NULL WHERE id = ?");
        if ($stmt->execute([$_SESSION['pending_email'], $user['id']])) {
            $message = 'Email updated successfully!';
            unset($_SESSION['pending_email']);
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $user = $stmt->fetch();
        } else {
            $error = 'Failed to update email.';
        }
    } else {
        $error = 'Invalid or expired OTP.';
        $showEmailOtp = true;
    }
}

// Handle password update with OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_password_change'])) {
    $current_password = $_POST['current_password_req'] ?? '';

    if (password_verify($current_password, $user['password'])) {
        $otp = rand(100000, 999999);
        $expiry = date('Y-m-d H:i:s', strtotime('+10 minutes'));
        $stmt = $pdo->prepare("UPDATE users SET otp_code = ?, otp_expiry = ? WHERE id = ?");
        $stmt->execute([$otp, $expiry, $user['id']]);
        $_SESSION['pending_password_change'] = true;
        if (sendOTP($user['email'], $otp)) {
            $message = 'OTP sent to your email for password change verification.';
        } else {
            $error = 'Failed to send OTP.';
        }
    } else {
        $error = 'Current password is incorrect.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_password_otp'])) {
    $otp = trim($_POST['password_otp'] ?? '');
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND otp_code = ? AND otp_expiry > NOW()");
    $stmt->execute([$user['id'], $otp]);
    if ($stmt->fetch() && isset($_SESSION['pending_password_change'])) {
        if ($new_password !== $confirm_password) {
            $error = 'New passwords do not match.';
        } elseif (strlen($new_password) < 6) {
            $error = 'New password must be at least 6 characters long.';
        } else {
            $hashedPassword = password_hash($new_password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET password = ?, otp_code = NULL, otp_expiry = NULL WHERE id = ?");
            if ($stmt->execute([$hashedPassword, $user['id']])) {
                $message = 'Password updated successfully!';
                unset($_SESSION['pending_password_change']);
                $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
                $stmt->execute([$user['id']]);
                $user = $stmt->fetch();
            } else {
                $error = 'Failed to update password.';
            }
        }
    } else {
        $error = 'Invalid or expired OTP.';
    }
}

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_personal'])) {
    $full_name = trim($_POST['full_name'] ?? '');
    $id_number = trim($_POST['id_number'] ?? '');
    $date_of_birth = $_POST['date_of_birth'] ?? null;
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');

    $photo_path = $worker['photo'] ?? null;

    if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = '../uploads/workers/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }
        $file_ext = pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION);
        $file_name = 'worker_' . $worker['id'] . '_' . time() . '.' . $file_ext;
        $target_path = $upload_dir . $file_name;
        if (move_uploaded_file($_FILES['photo']['tmp_name'], $target_path)) {
            $photo_path = 'uploads/workers/' . $file_name;
        }
    }

    $stmt = $pdo->prepare("UPDATE workers SET full_name = ?, id_number = ?, date_of_birth = ?, phone = ?, address = ?, photo = ? WHERE id = ?");
    if ($stmt->execute([$full_name, $id_number, $date_of_birth ?: null, $phone, $address, $photo_path, $worker['id']])) {
        $message = 'Personal information updated successfully!';
        $worker = $pdo->prepare("SELECT w.* FROM workers w WHERE w.user_id = ?");
        $worker->execute([$user['id']]);
        $worker = $worker->fetch();
    } else {
        $error = 'Failed to update personal information.';
    }
}
?>
<?php include '../includes/header.php'; ?>

<h2>My Profile</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="card">
    <h3>Change Email</h3>
    <?php if ($showEmailOtp || isset($_SESSION['pending_email'])): ?>
        <form method="POST" action="">
            <div class="form-group">
                <label for="email_otp">Enter OTP sent to new email:</label>
                <input type="text" id="email_otp" name="email_otp" maxlength="6" required>
            </div>
            <button type="submit" name="verify_email_otp" class="btn btn-primary">Verify & Update Email</button>
        </form>
    <?php else: ?>
        <form method="POST" action="">
            <div class="form-group">
                <label for="new_email">New Email:</label>
                <input type="email" id="new_email" name="new_email" required>
            </div>
            <div class="form-group">
                <label for="current_password_email">Current Password:</label>
                <div style="position: relative;">
                    <input type="password" id="current_password_email" name="current_password_email" required style="width: 100%; padding-right: 40px;">
                    <span onclick="togglePassword('current_password_email', this)" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); cursor: pointer;">👁️</span>
                </div>
            </div>
            <button type="submit" name="request_email_change" class="btn btn-primary">Send OTP</button>
        </form>
    <?php endif; ?>
</div>

<div class="card">
    <h3>Edit Personal Information</h3>
    <form method="POST" action="" enctype="multipart/form-data">
        <div class="form-group">
            <label for="full_name">Full Names:</label>
            <input type="text" id="full_name" name="full_name" value="<?php echo htmlspecialchars($worker['full_name'] ?? $worker['name'] ?? ''); ?>" required>
        </div>

        <div class="form-group">
            <label for="id_number">ID Number:</label>
            <input type="text" id="id_number" name="id_number" value="<?php echo htmlspecialchars($worker['id_number'] ?? ''); ?>">
        </div>

        <div class="form-group">
            <label for="date_of_birth">Date of Birth:</label>
            <input type="date" id="date_of_birth" name="date_of_birth" value="<?php echo $worker['date_of_birth'] ?? ''; ?>">
        </div>

        <div class="form-group">
            <label for="phone">Phone Number:</label>
            <input type="text" id="phone" name="phone" value="<?php echo htmlspecialchars($worker['phone'] ?? ''); ?>">
        </div>

        <div class="form-group">
            <label for="address">Address:</label>
            <textarea id="address" name="address"><?php echo htmlspecialchars($worker['address'] ?? ''); ?></textarea>
        </div>

        <div class="form-group">
            <label for="photo">Photo:</label>
            <?php if (!empty($worker['photo'])): ?>
                <div style="margin-bottom: 10px;">
                    <img src="../<?php echo htmlspecialchars($worker['photo']); ?>" alt="Profile Photo" style="width: 100px; height: 100px; object-fit: cover; border-radius: 50%;">
                </div>
            <?php endif; ?>
            <input type="file" id="photo" name="photo" accept="image/*">
        </div>

        <button type="submit" name="update_personal" class="btn btn-primary">Update Personal Information</button>
    </form>
</div>

<div class="dashboard">
    <div class="card">
        <h3>Employee Information</h3>
        <table class="table">
            <tr>
                <td><strong>Full Name:</strong></td>
                <td><?php echo htmlspecialchars($worker['full_name'] ?? $worker['name']); ?></td>
            </tr>
            <tr>
                <td><strong>ID Number:</strong></td>
                <td><?php echo htmlspecialchars($worker['id_number'] ?? 'N/A'); ?></td>
            </tr>
            <tr>
                <td><strong>Date of Birth:</strong></td>
                <td><?php echo $worker['date_of_birth'] ? date('F j, Y', strtotime($worker['date_of_birth'])) : 'N/A'; ?></td>
            </tr>
            <tr>
                <td><strong>Phone:</strong></td>
                <td><?php echo htmlspecialchars($worker['phone'] ?? 'N/A'); ?></td>
            </tr>
            <tr>
                <td><strong>Address:</strong></td>
                <td><?php echo htmlspecialchars($worker['address'] ?? 'N/A'); ?></td>
            </tr>
            <tr>
                <td><strong>Position:</strong></td>
                <td><?php echo htmlspecialchars($worker['position']); ?></td>
            </tr>
            <tr>
                <td><strong>Salary:</strong></td>
                <td><?php echo number_format($worker['salary'], 2); ?> XAF</td>
            </tr>
            <tr>
                <td><strong>Hire Date:</strong></td>
                <td><?php echo date('F j, Y', strtotime($worker['hire_date'])); ?></td>
            </tr>
            <tr>
                <td><strong>Username:</strong></td>
                <td><?php echo htmlspecialchars($user['username']); ?></td>
            </tr>
            <tr>
                <td><strong>Email:</strong></td>
                <td><?php echo htmlspecialchars($user['email']); ?></td>
            </tr>
        </table>
    </div>

    <div class="card">
        <h3>Change Password</h3>
        <?php if (isset($_SESSION['pending_password_change'])): ?>
            <form method="POST" action="">
                <div class="form-group">
                    <label for="password_otp">Enter OTP sent to your email:</label>
                    <input type="text" id="password_otp" name="password_otp" maxlength="6" required>
                </div>
                <div class="form-group">
                    <label for="new_password">New Password:</label>
                    <div style="position: relative;">
                        <input type="password" id="new_password" name="new_password" required minlength="6" style="width: 100%; padding-right: 40px;">
                        <span onclick="togglePassword('new_password', this)" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); cursor: pointer;">👁️</span>
                    </div>
                </div>
                <div class="form-group">
                    <label for="confirm_password">Confirm New Password:</label>
                    <div style="position: relative;">
                        <input type="password" id="confirm_password" name="confirm_password" required minlength="6" style="width: 100%; padding-right: 40px;">
                        <span onclick="togglePassword('confirm_password', this)" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); cursor: pointer;">👁️</span>
                    </div>
                </div>
                <button type="submit" name="verify_password_otp" class="btn btn-primary">Verify & Update Password</button>
            </form>
        <?php else: ?>
            <form method="POST" action="">
                <div class="form-group">
                    <label for="current_password_req">Current Password:</label>
                    <div style="position: relative;">
                        <input type="password" id="current_password_req" name="current_password_req" required style="width: 100%; padding-right: 40px;">
                        <span onclick="togglePassword('current_password_req', this)" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); cursor: pointer;">👁️</span>
                    </div>
                </div>
                <button type="submit" name="request_password_change" class="btn btn-primary">Send OTP</button>
            </form>
        <?php endif; ?>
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
</script>

<?php include '../includes/footer.php'; ?>
