<?php
require_once '../includes/auth.php';
requireRole('customer');
require_once '../includes/db_connect.php';
require_once '../includes/company_helper.php';
$company = getCompanyInfo($pdo);

$pageTitle = $company['company_name'] . ' - Customer Portal';

$user = getCurrentUser();

// Get user's orders
$userOrders = $pdo->prepare("SELECT id, total_amount, status, order_date FROM orders WHERE customer_id = ? ORDER BY order_date DESC LIMIT 5");
$userOrders->execute([$user['id']]);
$orders = $userOrders->fetchAll();

// Get available products
$products = $pdo->query("SELECT id, name, price, stock_quantity FROM products WHERE stock_quantity > 0 LIMIT 10")->fetchAll();
?>

<?php include '../includes/header.php'; ?>

<h2>Welcome, <?php echo htmlspecialchars($user['username']); ?>!</h2>

<div class="dashboard">
    <div class="card">
        <h3>My Orders</h3>
        <p>View and track your orders</p>
        <a href="orders.php" class="btn btn-primary">View Orders</a>
    </div>

    <div class="card">
        <h3>Browse Products</h3>
        <p>Shop our available products</p>
        <a href="products.php" class="btn btn-primary">Browse Products</a>
    </div>

    <div class="card">
        <h3>Profile</h3>
        <p>Manage your account</p>
        <a href="profile.php" class="btn btn-primary">View Profile</a>
    </div>
</div>

<div class="dashboard">
    <div class="card">
        <h3>Recent Orders</h3>
        <table class="table">
            <thead>
                <tr>
                    <th>Order ID</th>
                    <th>Amount</th>
                    <th>Status</th>
                    <th>Date</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($orders as $order): ?>
                <tr>
                    <td><?php echo $order['id']; ?></td>
                    <td>$<?php echo number_format((float)($order['total_amount'] ?? 0), 2); ?></td>
                    <td><?php echo ucfirst($order['status']); ?></td>
                    <td><?php echo date('Y-m-d', strtotime($order['order_date'])); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="card">
        <h3>Featured Products</h3>
        <table class="table">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Price</th>
                    <th>Stock</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($products as $product): ?>
                <tr>
                    <td><?php echo htmlspecialchars($product['name']); ?></td>
                    <td>$<?php echo number_format($product['price'], 2); ?></td>
                    <td><?php echo $product['stock_quantity']; ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include '../includes/footer.php'; ?>