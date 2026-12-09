<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $pageTitle ?? 'Gods Firm Ltd'; ?></title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <nav class="nav">
        <div class="container">
            <h1>Gods Firm Ltd</h1>
            <button class="hamburger" aria-label="Toggle menu">
                <span></span>
                <span></span>
                <span></span>
            </button>
            <ul class="nav-links">
                <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'boss_ceo', 'secretary'], true)): ?>
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="products.php">Products</a></li>
                    <li><a href="suppliers.php">Suppliers</a></li>
                    <li><a href="purchases.php">Purchases</a></li>
                    <li><a href="inventory.php">Inventory</a></li>
                    <li><a href="workers.php">Workers</a></li>
                    <li><a href="production.php">Production</a></li>
                    <li><a href="supplies.php">Supplies</a></li>
                    <li><a href="sales.php">Sales</a></li>
                    <li><a href="payments.php">Payments</a></li>
                    <li><a href="monitoring.php">Sales Monitoring</a></li>
                    <li><a href="reports.php">Reports</a></li>
                    <li><a href="assets.php">Assets</a></li>
                    <li><a href="expenses.php">Expenses</a></li>
                    <li><a href="users.php">Users</a></li>
                <?php elseif (isset($_SESSION['role']) && $_SESSION['role'] === 'production_manager'): ?>
                    <li><a href="../production_manager/dashboard.php">Dashboard</a></li>
                    <li><a href="../admin/production.php">Production Records</a></li>
                    <li><a href="../admin/inventory.php">Materials Inventory</a></li>
                    <li><a href="../production_manager/profile.php">My Profile</a></li>
                <?php elseif (isset($_SESSION['role']) && $_SESSION['role'] === 'worker'): ?>
                    <li><a href="../worker/dashboard.php">Dashboard</a></li>
                    <li><a href="../worker/sales.php">Record Sales</a></li>
                    <li><a href="../admin/monitoring.php">Sales Monitoring</a></li>
                    <li><a href="../worker/dashboard.php#expenses">Expenses</a></li>
                    <li><a href="../worker/profile.php">My Profile</a></li>
                <?php elseif (isset($_SESSION['role']) && $_SESSION['role'] === 'customer'): ?>
                    <li><a href="../customer/dashboard.php">Dashboard</a></li>
                    <li><a href="../customer/products.php">Products</a></li>
                    <li><a href="../customer/orders.php">Orders</a></li>
                    <li><a href="../customer/profile.php">Profile</a></li>
                <?php endif; ?>
                <li><a href="../logout.php">Logout</a></li>
            </ul>
        </div>
    </nav>
    <div class="container">
