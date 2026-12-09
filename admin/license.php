<?php
require_once '../includes/auth.php';
requireLogin();
require_once '../includes/license.php';

if (!hasRole('admin')) {
    http_response_code(403);
    $pageTitle = 'Software Activation';
    include '../includes/header.php';
    echo '<div class="card"><h2>Software activation required</h2><p>Please contact your administrator to renew access.</p></div>';
    include '../includes/footer.php';
    exit;
}

ensureSoftwareLicenseStorage($pdo);
$message = '';
$error = '';

if (!isset($_SESSION['license_csrf_token'])) {
    $_SESSION['license_csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['activate_license'])) {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfToken) || !hash_equals($_SESSION['license_csrf_token'], $csrfToken)) {
        $error = 'The activation form expired. Reload the page and try again.';
    } else {
        $submittedKey = $_POST['activation_key'] ?? '';
        $activationKey = is_string($submittedKey) ? trim($submittedKey) : '';
        if ($activationKey === '' || strlen($activationKey) > 16000) {
            $error = 'Enter a valid activation key.';
        } else {
            $verification = verifySoftwareActivationKey($activationKey);
            if (!$verification['valid']) {
                $error = $verification['error'];
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO software_license (id, activation_key, activated_at)
                    VALUES (1, ?, CURRENT_TIMESTAMP)
                    ON DUPLICATE KEY UPDATE
                        activation_key = VALUES(activation_key),
                        activated_at = CURRENT_TIMESTAMP
                ");
                $stmt->execute([$activationKey]);
                $message = 'Software activated through ' . $verification['payload']['expires_at'] . '.';
            }
        }
    }
}

$licenseStatus = getSoftwareLicenseStatus($pdo);
$pageTitle = 'Software Activation';
include '../includes/header.php';
?>

<h2>Software Activation</h2>
<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="card">
    <p>Activation keys are signed and contain their own expiry date. Keep the private signing key secure.</p>
    <?php if ($licenseStatus['active']): ?>
        <p><strong>Status:</strong> Active</p>
        <?php if ($licenseStatus['licensed_to'] !== ''): ?>
            <p><strong>Licensed to:</strong> <?php echo htmlspecialchars($licenseStatus['licensed_to']); ?></p>
        <?php endif; ?>
        <p><strong>Valid through:</strong> <?php echo htmlspecialchars($licenseStatus['expires_at']); ?></p>
    <?php else: ?>
        <p><strong>Status:</strong> Not activated or expired. Enter a signed activation key to enable access.</p>
    <?php endif; ?>

    <form method="POST" action="">
        <div class="form-group">
            <label for="activation_key">Signed Activation Key</label>
            <textarea id="activation_key" name="activation_key" rows="5" required autocomplete="off"></textarea>
        </div>
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['license_csrf_token']); ?>">
        <button type="submit" name="activate_license" class="btn btn-primary">Activate / Renew</button>
    </form>
</div>

<?php include '../includes/footer.php'; ?>
