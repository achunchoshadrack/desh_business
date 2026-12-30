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
    <div class="buildmart-utility-bar">
        <div>Delivery &amp; Building Services</div>
        <div class="buildmart-utility-links"><span>Secure Service</span><span>Support</span></div>
    </div>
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
                <?php if (in_array($_SESSION['role'] ?? '', ['admin', 'boss_ceo'], true)): ?>
                    <li><a href="application_upload.php">📱 Application Upload</a></li>
                <?php endif; ?>
                <li><a href="../logout.php">Logout</a></li>
            </ul>
        </div>
        <?php if (hasRole('admin') || (isset($_SESSION["role"]) && in_array($_SESSION["role"], ["worker", "sales_agent", "production_manager", "production_sales_delivery_manager", "cashier"], true))): ?>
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
                <li><a href="stock_transfers.php">↔️ Stock Transfers</a></li>
                <li><a href="workers.php">👥 Workers</a></li>
                <li><a href="production.php">🏭 Production</a></li>
                <li><a href="supplies.php">🔧 Supplies</a></li>
                <li><a href="sales.php">💰 Sales</a></li>
                <li><a href="record_sales.php">💰 Record Sales</a></li>
                <li><a href="payments.php">💳 Payments</a></li>
                <li><a href="monitoring.php">📈 Sales Monitoring</a></li>
                <li><a href="debts.php">💸 Debts</a></li>
                <li><a href="reports.php">📑 Financial Reports</a></li>
                <li><a href="action_log.php">🕘 System Action Log</a></li>
                <li><a href="assets.php">🏢 Assets</a></li>
                <li><a href="expenses.php">💸 Expenses</a></li>
                <li><a href="users.php">👤 Users</a></li>
                <li><a href="branches.php">🏢 Branch Management</a></li>
                <li><a href="../branch/portal.php">↔ Branch Application</a></li>
                <li><a href="company_setup.php">🏢 Company Setup</a></li>
                <?php if (in_array($_SESSION['role'] ?? '', ['admin', 'boss_ceo'], true)): ?>
                    <li><a href="application_upload.php">📱 Application Upload</a></li>
                <?php endif; ?>
                <li><a href="license.php">🔑 Software Activation</a></li>
                <li><a href="profile.php">👤 Profile</a></li>
                <li><a href="../logout.php">🚪 Logout</a></li>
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
                <li><a href="../logout.php">🚪 Logout</a></li>
            </ul>
        </aside>
        <main class="main-content">
<?php elseif (isset($_SESSION["role"]) && $_SESSION["role"] === "sales_agent"): ?>
    <div class="layout">
        <aside class="sidebar" id="app-sidebar" aria-label="Sales agent navigation">
            <div class="sidebar-header">
                <h2>Sales Agent</h2>
            </div>
            <ul class="sidebar-menu">
                <li><a href="../worker/sales.php">💰 Record &amp; View Sales</a></li>
                <li><a href="../admin/inventory.php">📋 Inventory &amp; Low Stock</a></li>
                <li><a href="../admin/debts.php">💸 Debt Management</a></li>
                <li><a href="../logout.php">🚪 Logout</a></li>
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
                <li><a href="../logout.php">🚪 Logout</a></li>
            </ul>
        </aside>
        <main class="main-content">
<?php elseif (isset($_SESSION["role"]) && $_SESSION["role"] === "production_sales_delivery_manager"): ?>
    <div class="layout">
        <aside class="sidebar" id="app-sidebar" aria-label="Production and sales delivery navigation">
            <div class="sidebar-header">
                <h2>Production &amp; Delivery</h2>
            </div>
            <ul class="sidebar-menu">
                <li><a href="../production_sales_delivery_manager/dashboard.php">🚚 Sales &amp; Delivery</a></li>
                <li><a href="../production_manager/dashboard.php">🏭 Production</a></li>
                <li><a href="../production_manager/profile.php">👤 My Profile</a></li>
                <li><a href="../logout.php">🚪 Logout</a></li>
            </ul>
        </aside>
        <main class="main-content">
<?php elseif (isset($_SESSION["role"]) && $_SESSION["role"] === "cashier"): ?>
    <div class="layout">
        <aside class="sidebar" id="app-sidebar" aria-label="Cashier navigation">
            <div class="sidebar-header">
                <h2>Cashier Panel</h2>
            </div>
            <ul class="sidebar-menu">
                <li><a href="../cashier/dashboard.php">💳 Cashier Dashboard</a></li>
                <li><a href="../admin/sales.php">💰 Sales</a></li>
                <li><a href="../admin/debts.php">💸 Debts</a></li>
                <li><a href="../admin/expenses.php">💸 Expenses</a></li>
                <li><a href="../logout.php">🚪 Logout</a></li>
            </ul>
        </aside>
        <main class="main-content">
<?php else: ?>
    <div class="container">
        <nav aria-label="Account menu">
            <ul class="nav-links">
                <li><a href="../logout.php">🚪 Logout</a></li>
            </ul>
        </nav>
<?php endif; ?>
