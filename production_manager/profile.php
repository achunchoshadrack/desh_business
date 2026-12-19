<?php
require_once '../includes/auth.php';
requireRole(['production_manager', 'production_sales_delivery_manager']);
require_once '../includes/db_connect.php';

$pageTitle = 'Production Profile';

$user = getCurrentUser();

$message = '';
$error = '';

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $email = trim($_POST['email']);
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if ($email !== $user['email']) {
        // Check if email is already taken
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $stmt->execute([$email, $user['id']]);
        if ($stmt->fetch()) {
            $error = 'Email address is already in use.';
        } else {
            $stmt = $pdo->prepare("UPDATE users SET email = ? WHERE id = ?");
            $stmt->execute([$email, $user['id']]);
            $message = 'Profile updated successfully!';
            $user['email'] = $email; // Update local variable
        }
    }

    // Handle password change
    if (!empty($new_password)) {
        if (empty($current_password)) {
            $error = 'Current password is required to change password.';
        } elseif (!password_verify($current_password, $user['password'])) {
            $error = 'Current password is incorrect.';
        } elseif ($new_password !== $confirm_password) {
            $error = 'New passwords do not match.';
        } elseif (strlen($new_password) < 6) {
            $error = 'New password must be at least 6 characters long.';
        } else {
            $hashedPassword = password_hash($new_password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt->execute([$hashedPassword, $user['id']]);
            $message = 'Password updated successfully!';
        }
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

<div class="dashboard">
    <div class="card">
        <h3>Profile Information</h3>
        <form method="POST" action="">
            <div class="form-group">
                <label for="username">Username:</label>
                <input type="text" id="username" value="<?php echo htmlspecialchars($user['username']); ?>" readonly style="background-color: #f8f9fa;">
            </div>

            <div class="form-group">
                <label for="email">Email:</label>
                <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($user['email']); ?>" required>
            </div>

            <div class="form-group">
                <label for="role">Role:</label>
                <input type="text" value="Production Manager" readonly style="background-color: #f8f9fa;">
            </div>

            <h4>Change Password (Optional)</h4>

            <div class="form-group">
                <label for="current_password">Current Password:</label>
                <input type="password" id="current_password" name="current_password">
            </div>

            <div class="form-group">
                <label for="new_password">New Password:</label>
                <input type="password" id="new_password" name="new_password" minlength="6">
            </div>

            <div class="form-group">
                <label for="confirm_password">Confirm New Password:</label>
                <input type="password" id="confirm_password" name="confirm_password" minlength="6">
            </div>

            <button type="submit" name="update_profile" class="btn btn-primary">Update Profile</button>
        </form>
    </div>

    <div class="card">
        <h3>Account Statistics</h3>
        <p><strong>Member Since:</strong> <?php echo date('F Y', strtotime($user['created_at'])); ?></p>
        <p><strong>Last Login:</strong> <?php echo date('F j, Y \a\t g:i A'); ?></p>
        <p><strong>Account Status:</strong> <span style="color: green;">Active</span></p>
    </div>
</div>

<?php include '../includes/footer.php'; ?>