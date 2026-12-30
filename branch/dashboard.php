<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../includes/sales_payment_schema.php';
branch_require_roles(['central_admin','branch_boss','branch_admin','sales_agent','cashier']);
$db = branch_db();

function branchTableExistsDashboard(PDO $db, string $table): bool
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

if (branchTableExistsDashboard($db, 'sales') && branchTableExistsDashboard($db, 'payments')) {
    ensureSalesPaymentSchema($db);
}

function branchPeriodTotals(PDO $db, string $start, string $end): array
{
    $endExclusive = date('Y-m-d', strtotime($end . ' +1 day'));
    $revenue = 0.0;
    $purchaseCosts = 0.0;
    $payments = 0.0;
    $expenses = 0.0;

    if (branchTableExistsDashboard($db, 'sales')) {
        $stmt = $db->prepare("SELECT COALESCE(SUM(amount_paid),0) FROM sales WHERE sale_date >= ? AND sale_date < ?");
        $stmt->execute([$start, $endExclusive]);
        $revenue = (float) $stmt->fetchColumn();
    }
    if (branchTableExistsDashboard($db, 'purchases')) {
        $stmt = $db->prepare("SELECT COALESCE(SUM(quantity * purchase_price),0) FROM purchases WHERE purchase_date >= ? AND purchase_date < ?");
        $stmt->execute([$start, $endExclusive]);
        $purchaseCosts = (float) $stmt->fetchColumn();
    }
    if (branchTableExistsDashboard($db, 'payments')) {
        $stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_date >= ? AND payment_date < ?");
        $stmt->execute([$start . ' 00:00:00', date('Y-m-d H:i:s', strtotime($endExclusive))]);
        $payments = (float) $stmt->fetchColumn();
    }
    if (branchTableExistsDashboard($db, 'expenses')) {
        $stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date >= ? AND expense_date < ?");
        $stmt->execute([$start, $endExclusive]);
        $expenses = (float) $stmt->fetchColumn();
    }

    $totalExpenses = $purchaseCosts + $payments + $expenses;
    return [$revenue, $purchaseCosts, $payments, $expenses, $totalExpenses, $revenue - $totalExpenses];
}

$salesCount = branchTableExistsDashboard($db, 'sales') ? (int) $db->query("SELECT COUNT(*) FROM sales")->fetchColumn() : 0;
$stock = branchTableExistsDashboard($db, 'products') ? (int) $db->query("SELECT COALESCE(SUM(stock_quantity),0) FROM products")->fetchColumn() : 0;
$products = branchTableExistsDashboard($db, 'products') ? (int) $db->query("SELECT COUNT(*) FROM products")->fetchColumn() : 0;
$todaySales = 0;
if (branchTableExistsDashboard($db, 'sales')) {
    $todaySales = (int) $db->query("SELECT COUNT(*) FROM sales WHERE sale_date = CURDATE()")->fetchColumn();
}

$weekStart = date('Y-m-d', strtotime('monday this week'));
$weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days'));
$monthlyStart = date('Y-m-01');
$monthlyEnd = date('Y-m-t');
$yearlyStart = date('Y-01-01');
$yearlyEnd = date('Y-12-31');

$weekly = branchPeriodTotals($db, $weekStart, $weekEnd);
$monthly = branchPeriodTotals($db, $monthlyStart, $monthlyEnd);
$yearly = branchPeriodTotals($db, $yearlyStart, $yearlyEnd);
$outstandingDebt = branchTableExistsDashboard($db, 'sales')
    ? (float) $db->query("SELECT COALESCE(SUM(GREATEST(quantity * sale_price + COALESCE(debts,0) - COALESCE(amount_paid,0) - COALESCE(discount,0),0)),0) FROM sales")->fetchColumn()
    : 0.0;
$totalSuppliers = branchTableExistsDashboard($db, 'suppliers') ? (int)$db->query("SELECT COUNT(*) FROM suppliers")->fetchColumn() : 0;
$totalWorkers = branchTableExistsDashboard($db, 'workers') ? (int)$db->query("SELECT COUNT(*) FROM workers")->fetchColumn() : 0;
$recentSales = [];
if (branchTableExistsDashboard($db, 'sales')) {
    $recentSales = $db->query("
        SELECT COALESCE(s.sale_order_id,s.id) AS sale_order_id,
               MAX(s.sale_date) AS sale_date,
               COALESCE(u.username,'Walk-in customer') AS customer_name,
               MAX(s.created_by_name) AS created_by_name,
               GROUP_CONCAT(p.name ORDER BY s.id SEPARATOR ', ') AS products,
               SUM(s.quantity) AS quantity,
               SUM(s.quantity*s.sale_price) AS total,
               SUM(COALESCE(s.amount_paid,0)) AS amount_paid,
               SUM(GREATEST(s.quantity*s.sale_price+COALESCE(s.debts,0)-COALESCE(s.amount_paid,0)-COALESCE(s.discount,0),0)) AS amount_owed
        FROM sales s
        LEFT JOIN products p ON p.id=s.product_id
        LEFT JOIN users u ON u.id=s.customer_id
        GROUP BY COALESCE(s.sale_order_id,s.id),u.username
        ORDER BY MAX(s.id) DESC LIMIT 10
    ")->fetchAll();
}
$lowStockProducts = branchTableExistsDashboard($db, 'products')
    ? $db->query("SELECT name,stock_quantity FROM products WHERE COALESCE(stock_quantity,0)<10 ORDER BY stock_quantity ASC,name LIMIT 5")->fetchAll()
    : [];
$availableStock = branchTableExistsDashboard($db, 'products')
    ? $db->query("SELECT name,stock_quantity FROM products WHERE COALESCE(stock_quantity,0)>0 ORDER BY name")->fetchAll()
    : [];

branch_page_header('Dashboard');
?>
<h2>Branch Dashboard</h2>
<p>Signed in as <?php echo branch_h(branch_is_central() ? 'Main Office Supervisor' : ($_SESSION['branch_username'] ?? '')); ?> · Role: <?php echo branch_h(branch_role()); ?></p>

<h3>Weekly Summary</h3>
<p><small><?php echo date('M j, Y', strtotime($weekStart)); ?> - <?php echo date('M j, Y', strtotime($weekEnd)); ?></small></p>
<div class="dashboard">
    <div class="card" style="border-left:4px solid #28a745;"><h3>Income Received (This Week)</h3><p style="font-size:1.5em;font-weight:bold;color:#28a745;"><?php echo number_format($weekly[0],2); ?> XAF</p><small>Sales payments received</small></div>
    <div class="card" style="border-left:4px solid #dc3545;"><h3>Expenses (This Week)</h3><p style="font-size:1.5em;font-weight:bold;color:#dc3545;"><?php echo number_format($weekly[4],2); ?> XAF</p><small>Purchases: <?php echo number_format($weekly[1],2); ?> | Payments: <?php echo number_format($weekly[2],2); ?> | Other: <?php echo number_format($weekly[3],2); ?> XAF</small></div>
    <div class="card" style="border-left:4px solid <?php echo $weekly[5] >= 0 ? '#007bff' : '#dc3545'; ?>;"><h3>Net Profit (This Week)</h3><p style="font-size:1.5em;font-weight:bold;color:<?php echo $weekly[5] >= 0 ? '#007bff' : '#dc3545'; ?>;"><?php echo number_format($weekly[5],2); ?> XAF</p><small>Income received less this week's expenses</small></div>
</div>

<h3>Monthly Summary</h3>
<div class="dashboard">
    <div class="card" style="border-left:4px solid #28a745;"><h3>Income Received (This Month)</h3><p style="font-size:1.5em;font-weight:bold;color:#28a745;"><?php echo number_format($monthly[0],2); ?> XAF</p><small>Sales payments received</small></div>
    <div class="card" style="border-left:4px solid #dc3545;"><h3>Expenses (This Month)</h3><p style="font-size:1.5em;font-weight:bold;color:#dc3545;"><?php echo number_format($monthly[4],2); ?> XAF</p><small>Purchases: <?php echo number_format($monthly[1],2); ?> | Payments: <?php echo number_format($monthly[2],2); ?> | Other: <?php echo number_format($monthly[3],2); ?> XAF</small></div>
    <div class="card" style="border-left:4px solid <?php echo $monthly[5] >= 0 ? '#007bff' : '#dc3545'; ?>;"><h3>Net Profit (This Month)</h3><p style="font-size:1.5em;font-weight:bold;color:<?php echo $monthly[5] >= 0 ? '#007bff' : '#dc3545'; ?>;"><?php echo number_format($monthly[5],2); ?> XAF</p><small>Income received less this month's expenses</small></div>
</div>

<h3>Yearly Summary</h3>
<div class="dashboard">
    <div class="card" style="border-left:4px solid #28a745;"><h3>Income Received (This Year)</h3><p style="font-size:1.5em;font-weight:bold;color:#28a745;"><?php echo number_format($yearly[0],2); ?> XAF</p><small>Sales payments received in <?php echo date('Y'); ?></small></div>
    <div class="card" style="border-left:4px solid #dc3545;"><h3>Expenses (This Year)</h3><p style="font-size:1.5em;font-weight:bold;color:#dc3545;"><?php echo number_format($yearly[4],2); ?> XAF</p><small>Purchases: <?php echo number_format($yearly[1],2); ?> | Payments: <?php echo number_format($yearly[2],2); ?> | Other: <?php echo number_format($yearly[3],2); ?> XAF</small></div>
    <div class="card" style="border-left:4px solid <?php echo $yearly[5] >= 0 ? '#007bff' : '#dc3545'; ?>;"><h3>Net Profit (This Year)</h3><p style="font-size:1.5em;font-weight:bold;color:<?php echo $yearly[5] >= 0 ? '#007bff' : '#dc3545'; ?>;"><?php echo number_format($yearly[5],2); ?> XAF</p><small>Income received less this year's expenses</small></div>
</div>

<div class="dashboard">
    <div class="card"><h3>Quick Stats</h3><p>Products: <?php echo number_format($products); ?> | Sales: <?php echo number_format($salesCount); ?> | Stock Units: <?php echo number_format($stock); ?></p><p><strong>Sales Debt:</strong> <?php echo number_format($outstandingDebt,2); ?> XAF</p><p><strong>Sales Today:</strong> <?php echo number_format($todaySales); ?></p><a href="debts.php" class="btn btn-secondary">View Debts</a> <a href="financial_statements.php" class="btn btn-primary">View Financial Statements</a></div>
    <div class="card"><h3>Suppliers</h3><p>Total: <?php echo number_format($totalSuppliers); ?></p><a href="suppliers.php" class="btn btn-primary">Manage Suppliers</a></div>
    <div class="card"><h3>Workers</h3><p>Total: <?php echo number_format($totalWorkers); ?></p><a href="workers.php" class="btn btn-primary">Manage Workers</a></div>
    <?php if (in_array(branch_role(), ['central_admin','branch_boss','branch_admin'], true)): ?>
    <div class="card"><h3>Products</h3><p>Total: <?php echo number_format($products); ?></p><a href="products.php" class="btn btn-primary">Manage Products</a></div>
    <?php endif; ?>
    <div class="card"><h3>Sales</h3><p>Total Transactions: <?php echo number_format($salesCount); ?></p><a href="sales.php" class="btn btn-primary">View Sales</a></div>
    <div class="card"><h3>Purchases</h3><p>Supplier Orders</p><a href="purchases.php" class="btn btn-primary">Manage Purchases</a></div>
    <div class="card"><h3>Inventory</h3><p>Stock Management</p><a href="inventory.php" class="btn btn-primary">View Inventory</a></div>
    <div class="card"><h3>Payments</h3><p>Worker Compensation</p><a href="worker_payments.php" class="btn btn-primary">Manage Payments</a></div>
    <div class="card"><h3>Financial Reports</h3><p>Branch Statements</p><a href="reports.php" class="btn btn-primary">View Reports</a></div>
    <div class="card"><h3>Expenses</h3><p>Manage branch expenses</p><a href="expenses.php" class="btn btn-primary">Manage Expenses</a></div>
    <div class="card"><h3>Assets</h3><p>Branch assets</p><a href="assets.php" class="btn btn-primary">Manage Assets</a></div>
    <div class="card"><h3>Branch Users</h3><p>Branch account management</p><a href="users.php" class="btn btn-primary">Manage Users</a></div>
</div>

<div class="dashboard">
    <div class="card">
        <h3>Available Stock</h3>
        <div style="overflow-x:auto;">
            <table class="table">
                <thead><tr><th>Product</th><th>Stock</th></tr></thead>
                <tbody>
                <?php foreach ($availableStock as $product): ?>
                    <?php $stockColor = (int)$product['stock_quantity'] <= 10 ? 'red' : 'blue'; ?>
                    <tr><td style="color:<?php echo $stockColor; ?>;"><?php echo branch_h($product['name']); ?></td><td style="color:<?php echo $stockColor; ?>;"><?php echo (int)$product['stock_quantity']; ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$availableStock): ?><tr><td colspan="2" style="text-align:center;color:#666;">No stock available</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card">
        <h3>Low Stock Alert</h3>
        <?php if ($lowStockProducts): ?>
            <div style="overflow-x:auto;">
                <table class="table"><thead><tr><th>Product</th><th>Stock</th></tr></thead><tbody>
                <?php foreach ($lowStockProducts as $product): ?><tr><td style="color:red;"><?php echo branch_h($product['name']); ?></td><td style="color:red;"><?php echo (int)$product['stock_quantity']; ?></td></tr><?php endforeach; ?>
                </tbody></table>
            </div>
        <?php else: ?><p style="color:#666;">No low stock alerts.</p><?php endif; ?>
        <a href="inventory.php" class="btn btn-secondary" style="margin-top:10px;">View Inventory</a>
    </div>
</div>

<div class="dashboard">
    <div class="card" style="grid-column:span 2;">
        <h3>Recent Sales</h3>
        <div style="overflow-x:auto;">
            <table class="table"><thead><tr><th>Order #</th><th>Date</th><th>Customer</th><th>Created By</th><th>Products</th><th>Qty</th><th>Order Total</th><th>Amount Paid</th><th>Amount Owed</th><th>Actions</th></tr></thead><tbody>
            <?php foreach ($recentSales as $sale): ?>
                <tr>
                    <td><?php echo (int)$sale['sale_order_id']; ?></td>
                    <td><?php echo branch_h($sale['sale_date']); ?></td>
                    <td><?php echo branch_h($sale['customer_name']); ?></td>
                    <td><?php echo branch_h($sale['created_by_name'] ?? 'Unknown'); ?></td>
                    <td><?php echo branch_h($sale['products']); ?></td>
                    <td><?php echo (int)$sale['quantity']; ?></td>
                    <td><?php echo number_format((float)$sale['total'],2); ?> XAF</td>
                    <td><?php echo number_format((float)$sale['amount_paid'],2); ?> XAF</td>
                    <td><?php echo number_format((float)$sale['amount_owed'],2); ?> XAF</td>
                    <td><a href="sale_receipt.php?sale_id=<?php echo (int)$sale['sale_order_id']; ?>&preview=1" target="_blank" class="btn btn-secondary">Print Receipt</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$recentSales): ?><tr><td colspan="10" style="text-align:center;color:#666;">No sales recorded</td></tr><?php endif; ?>
            </tbody></table>
        </div>
        <a href="sales.php" class="btn btn-primary" style="margin-top:10px;">View All Sales</a>
    </div>
</div>
<?php
if (branch_is_central()) echo '<p><a href="../admin/branches.php">Branch Management</a> · <a href="../admin/dashboard.php">Return to Main Office</a></p>';
branch_page_footer();
