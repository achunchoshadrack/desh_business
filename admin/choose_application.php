<?php
require_once '../includes/auth.php';
requireLogin();

$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['admin', 'boss_ceo'], true)) {
    header('Location: dashboard.php');
    exit();
}

unset($_SESSION['branch_id'], $_SESSION['branch_name'], $_SESSION['branch_db'], $_SESSION['branch_central_access']);

require_once '../includes/db_connect.php';
require_once '../includes/company_helper.php';
$company = getCompanyInfo($pdo);
$companyLogoPath = getCompanyLogoPath($company);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Choose Application</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo filemtime(__DIR__ . '/../css/style.css'); ?>">
</head>
<body>
    <div class="buildmart-utility-bar">
        <div>Delivery &amp; Building Services</div>
        <div class="buildmart-utility-links"><span>Secure Service</span><span>Support</span></div>
    </div>
    <main class="container" style="padding:48px 12px;">
        <section class="card" style="max-width:760px;margin:0 auto;text-align:center;">
            <img src="../<?php echo htmlspecialchars($companyLogoPath); ?>" alt="Company logo" style="width:auto;height:64px;max-width:180px;margin-bottom:16px;">
            <h2>Choose an Application</h2>
            <p>Select where you want to work for this session.</p>
            <div style="display:flex;gap:16px;justify-content:center;flex-wrap:wrap;margin-top:24px;">
                <a class="btn btn-primary" href="dashboard.php" style="min-width:220px;padding:16px;">Main Application</a>
                <a class="btn btn-secondary" href="../branch/portal.php" style="min-width:220px;padding:16px;">Branches</a>
            </div>
            <p style="margin-top:24px;"><a href="../logout.php">Logout</a></p>
        </section>
    </main>
</body>
</html>
