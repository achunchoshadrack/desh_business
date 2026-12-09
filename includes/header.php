<?php
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/company_helper.php';
if (!isset($pdo)) {
    require_once __DIR__ . '/db_connect.php';
}
$company = getCompanyInfo($pdo);
$companyLogoPath = getCompanyLogoPath($company);
$pageTitle = $pageTitle ?? ($company['company_name'] ?? 'Gods Firm Ltd');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($pageTitle); ?></title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo filemtime(__DIR__ . '/../css/style.css'); ?>">
</head>
<body>
    <nav class="nav">
        <div class="container">
            <div style="display:flex; align-items:center; gap:10px;">
                <img src="../<?php echo htmlspecialchars($companyLogoPath); ?>" alt="Company logo" style="height: 40px; max-width: 100px; object-fit: contain;">
                <h1><?php echo htmlspecialchars($company['company_name'] ?: 'Gods Firm Ltd'); ?></h1>
            </div>
            <button class="hamburger" aria-label="Toggle menu">
                <span></span>
                <span></span>
                <span></span>
            </button>
            <ul class="nav-links">
                <li><a href="../logout.php">Logout</a></li>
            </ul>
        </div>
        <?php if (hasRole('admin') || (isset($_SESSION["role"]) && in_array($_SESSION["role"], ["worker", "production_manager"], true))): ?>
            <button type="button" class="sidebar-toggle" aria-controls="app-sidebar" aria-expanded="false" aria-label="Show sidebar">&gt;</button>
        <?php endif; ?>
    </nav>
<?php if (hasRole('admin')): ?>
    <div class="layout">
        <aside class="sidebar" id="app-sidebar" aria-label="Admin navigation">
            <div class="sidebar-header">
                <h2>Admin Panel</h2>
            </div>
            <ul class="sidebar-menu">
                <li><a href="dashboard.php">📊 Dashboard</a></li>
                <li><a href="products.php">📦 Products</a></li>
                <li><a href="products.php#categories">🏷️ Categories</a></li>
                <li><a href="suppliers.php">🏭 Suppliers</a></li>
                <li><a href="purchases.php">🛒 Purchases</a></li>
                <li><a href="inventory.php">📋 Inventory</a></li>
                <li><a href="stock_correction.php">⚖️ Stocks Correction</a></li>
                <li><a href="workers.php">👥 Workers</a></li>
                <li><a href="production.php">🏭 Production</a></li>
                <li><a href="supplies.php">🔧 Supplies</a></li>
                <li><a href="sales.php">💰 Sales</a></li>
                <li><a href="record_sales.php">💰 Record Sales</a></li>
                <li><a href="payments.php">💳 Payments</a></li>
                <li><a href="monitoring.php">📈 Sales Monitoring</a></li>
                <li><a href="debts.php">💸 Debts</a></li>
                <li><a href="reports.php">📑 Financial Reports</a></li>
                <li><a href="assets.php">🏢 Assets</a></li>
                <li><a href="expenses.php">💸 Expenses</a></li>
                <li><a href="users.php">👤 Users</a></li>
                <li><a href="company_setup.php">🏢 Company Setup</a></li>
                <li><a href="license.php">🔑 Software Activation</a></li>
                <li><a href="profile.php">👤 Profile</a></li>
            </ul>
        </aside>
        <main class="main-content">
<?php elseif (isset($_SESSION["role"]) && $_SESSION["role"] === "worker"): ?>
    <div class="layout">
        <aside class="sidebar" id="app-sidebar" aria-label="Worker navigation">
            <div class="sidebar-header">
                <h2>Worker Panel</h2>
            </div>
            <ul class="sidebar-menu">
                <li><a href="../worker/dashboard.php">📊 Dashboard</a></li>
                <li><a href="../worker/sales.php">💰 Record Sales</a></li>
                <li><a href="../admin/monitoring.php">📈 Sales Monitoring</a></li>
                <li><a href="../worker/profile.php">👤 My Profile</a></li>
            </ul>
        </aside>
        <main class="main-content">
<?php elseif (isset($_SESSION["role"]) && $_SESSION["role"] === "production_manager"): ?>
    <div class="layout">
        <aside class="sidebar" id="app-sidebar" aria-label="Production manager navigation">
            <div class="sidebar-header">
                <h2>Production Manager Panel</h2>
            </div>
            <ul class="sidebar-menu">
                <li><a href="dashboard.php">🏭 Production Dashboard</a></li>
                <li><a href="profile.php">👤 My Profile</a></li>
            </ul>
        </aside>
        <main class="main-content">
<?php else: ?>
    <div class="container">
<?php endif; ?>
