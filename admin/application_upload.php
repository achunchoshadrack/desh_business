<?php
require_once '../includes/auth.php';
requireLogin();
if (!in_array($_SESSION['role'] ?? '', ['admin', 'boss_ceo'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

$pageTitle = 'Application Upload';
$message = '';
$error = '';
$releaseDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'release';
$allowed = [
    'windows' => [
        'extensions' => ['exe'],
        'target' => 'Gods-Firm-Ltd-Setup-1.0.0.exe',
    ],
    'android' => [
        'extensions' => ['apk'],
        'target' => 'Gods-Firm-Ltd-Setup.apk',
    ],
];

if (empty($_SESSION['application_upload_csrf'])) {
    $_SESSION['application_upload_csrf'] = bin2hex(random_bytes(32));
}

if (!is_dir($releaseDir)) {
    mkdir($releaseDir, 0755, true);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    $platform = $_POST['platform'] ?? '';
    if (!is_string($csrf) || !hash_equals($_SESSION['application_upload_csrf'], $csrf)) {
        $error = 'Invalid upload session. Reload the page and try again.';
    } elseif (!isset($allowed[$platform])) {
        $error = 'Select a valid application platform.';
    } elseif (!isset($_FILES['application']) || $_FILES['application']['error'] !== UPLOAD_ERR_OK) {
        $error = 'Choose an application file and try again.';
    } else {
        $file = $_FILES['application'];
        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, $allowed[$platform]['extensions'], true)) {
            $error = 'Invalid file type. Upload a .' . implode(' or .', $allowed[$platform]['extensions']) . ' file.';
        } elseif ($file['size'] <= 0) {
            $error = 'The uploaded file is empty.';
        } elseif ($file['size'] > 300 * 1024 * 1024) {
            $error = 'The uploaded file exceeds the 300 MB limit.';
        } else {
            $target = $releaseDir . DIRECTORY_SEPARATOR . $allowed[$platform]['target'];
            $temporary = $file['tmp_name'];
            if (!is_uploaded_file($temporary) || !move_uploaded_file($temporary, $target)) {
                $error = 'The application could not be uploaded.';
            } else {
                chmod($target, 0644);
                $message = ucfirst($platform) . ' application uploaded successfully.';
            }
        }
    }
}

$windowsPath = $releaseDir . DIRECTORY_SEPARATOR . $allowed['windows']['target'];
$androidPath = $releaseDir . DIRECTORY_SEPARATOR . $allowed['android']['target'];
$windowsAvailable = is_file($windowsPath);
$androidAvailable = is_file($androidPath);
?>
<?php include '../includes/header.php'; ?>
<nav aria-label="Application upload breadcrumb" style="margin-bottom:12px;">
    <a href="dashboard.php" class="btn btn-secondary">Dashboard</a>
    <a href="application_upload.php" class="btn btn-primary" aria-current="page">Application Upload</a>
</nav>
<h2>Application Upload</h2>
<p>Upload Windows or Android installers used by the public download page.</p>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="dashboard">
    <div class="card">
        <h3>Upload Application</h3>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['application_upload_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
            <div class="form-group">
                <label for="platform">Platform</label>
                <select id="platform" name="platform" required>
                    <option value="">Select platform</option>
                    <option value="windows">Windows (.exe)</option>
                    <option value="android">Android (.apk)</option>
                </select>
            </div>
            <div class="form-group">
                <label for="application">Application File</label>
                <input id="application" type="file" name="application" accept=".exe,.apk" required>
            </div>
            <button type="submit" class="btn btn-primary">Upload Application</button>
        </form>
    </div>
</div>

<div class="dashboard" style="margin-top:20px;">
    <div class="card">
        <h3>Current Installers</h3>
        <p><strong>Windows:</strong> <?php echo $windowsAvailable ? 'Available (' . number_format(filesize($windowsPath) / 1048576, 2) . ' MB)' : 'Not uploaded'; ?></p>
        <p><strong>Android:</strong> <?php echo $androidAvailable ? 'Available (' . number_format(filesize($androidPath) / 1048576, 2) . ' MB)' : 'Not uploaded'; ?></p>
        <a class="btn btn-secondary" href="../setup_download.php" target="_blank">Open Public Download Page</a>
    </div>
</div>
<?php include '../includes/footer.php'; ?>
