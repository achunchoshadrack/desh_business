<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$downloads = [
    'windows' => [
        'path' => __DIR__ . '/release/Gods-Firm-Ltd-Setup-1.0.0.exe',
        'filename' => 'Gods-Firm-Ltd-Setup-1.0.0.exe',
    ],
    'android' => [
        'path' => __DIR__ . '/release/Gods-Firm-Ltd-Setup.apk',
        'filename' => 'Gods-Firm-Ltd-Setup.apk',
    ],
];

$downloadKey = $_GET['download'] ?? '';
if ($downloadKey !== '') {
    if (!isset($downloads[$downloadKey])) {
        http_response_code(404);
        exit('Download not found.');
    }

    $download = $downloads[$downloadKey];
    if (!is_file($download['path']) || !is_readable($download['path'])) {
        http_response_code(404);
        exit('This installer is not available yet.');
    }

    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $download['filename'] . '"');
    header('Content-Length: ' . filesize($download['path']));
    header('X-Content-Type-Options: nosniff');
    readfile($download['path']);
    exit;
}

$windowsAvailable = is_file($downloads['windows']['path']) && is_readable($downloads['windows']['path']);
$androidAvailable = is_file($downloads['android']['path']) && is_readable($downloads['android']['path']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Download Gods Firm Ltd</title>
    <link rel="stylesheet" href="css/style.css?v=<?php echo filemtime(__DIR__ . '/css/style.css'); ?>">
</head>
<body>
    <nav class="nav">
        <div class="container">
            <h1>Gods Firm Ltd</h1>
            <ul class="nav-links">
                <li><a href="index.php">Home</a></li>
                <li><a href="login.php">Login</a></li>
                <?php if (in_array($_SESSION['role'] ?? '', ['admin', 'boss_ceo'], true)): ?>
                    <li><a href="admin/application_upload.php">Application Upload</a></li>
                <?php endif; ?>
            </ul>
        </div>
    </nav>

    <div class="buildmart-utility-bar">
        <div>Delivery &amp; Building Services</div>
        <div class="buildmart-utility-links"><span>Secure Service</span><span>Support</span></div>
    </div>
    <main class="container">
        <h2>Download the App</h2>
        <p>Choose the installer for your device.</p>

        <div class="card">
            <h3>Windows</h3>
            <?php if ($windowsAvailable): ?>
                <a class="btn btn-primary" href="?download=windows">Download for Windows</a>
            <?php else: ?>
                <p>The Windows installer is not available yet.</p>
            <?php endif; ?>
        </div>

        <div class="card">
            <h3>Android</h3>
            <?php if ($androidAvailable): ?>
                <a class="btn btn-primary" href="?download=android">Download for Android</a>
            <?php else: ?>
                <p>The Android installer is not available yet.</p>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
