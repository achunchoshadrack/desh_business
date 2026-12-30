<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../includes/sales_payment_schema.php';
branch_require_roles(['central_admin','branch_boss','branch_admin','sales_agent','cashier']);
$db = branch_db();
ensureSalesPaymentSchema($db);

$salesCount = (int)$db->query("SELECT COUNT(*) FROM sales")->fetchColumn();
$totalRevenue = (float)$db->query("SELECT COALESCE(SUM(amount_paid),0) FROM sales")->fetchColumn();
$outstandingDebt = (float)$db->query("SELECT COALESCE(SUM(GREATEST(quantity * sale_price + COALESCE(debts,0) - COALESCE(amount_paid,0) - COALESCE(discount,0),0)),0) FROM sales")->fetchColumn();
$recentSalesRevenue = (float)$db->query("SELECT COALESCE(SUM(amount_paid),0) FROM sales WHERE sale_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();
$recentSalesCount = (int)$db->query("SELECT COUNT(*) FROM sales WHERE sale_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();
$paidSalesCount = (int)$db->query("SELECT COUNT(*) FROM sales WHERE GREATEST(quantity * sale_price + COALESCE(debts,0) - COALESCE(amount_paid,0) - COALESCE(discount,0),0) <= 0.009")->fetchColumn();
$partialSalesCount = (int)$db->query("SELECT COUNT(*) FROM sales WHERE COALESCE(amount_paid,0) > 0 AND GREATEST(quantity * sale_price + COALESCE(debts,0) - COALESCE(amount_paid,0) - COALESCE(discount,0),0) > 0.009")->fetchColumn();
$pendingSalesCount = (int)$db->query("SELECT COUNT(*) FROM sales WHERE COALESCE(amount_paid,0) <= 0 AND GREATEST(quantity * sale_price + COALESCE(debts,0) - COALESCE(discount,0),0) > 0.009")->fetchColumn();
$orders = $db->query("
    SELECT COALESCE(s.sale_order_id,s.id) AS order_id,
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
    ORDER BY order_id DESC
    LIMIT 100
")->fetchAll();

branch_page_header('Sales Management');
?>
<h2>Sales Management</h2>
<div class="dashboard">
    <div class="card">
        <h3>Sales Summary</h3>
        <p><strong>Total Sales:</strong> <?php echo number_format($salesCount); ?> transactions</p>
        <p><strong>Income Received:</strong> <?php echo number_format($totalRevenue,2); ?> XAF</p>
        <p><strong>Amount Owed:</strong> <?php echo number_format($outstandingDebt,2); ?> XAF (<a href="debts.php">View Debts</a>)</p>
        <p><strong>Last 30 Days:</strong> <?php echo number_format($recentSalesRevenue,2); ?> XAF (<?php echo $recentSalesCount; ?> sales)</p>
        <h4 style="margin-top:15px;margin-bottom:8px;font-size:14px;">Payment Breakdown</h4>
        <p style="margin:2px 0;font-size:13px;color:#666;"><strong>Paid:</strong> <?php echo $paidSalesCount; ?> transactions</p>
        <p style="margin:2px 0;font-size:13px;color:#666;"><strong>Partial:</strong> <?php echo $partialSalesCount; ?> transactions</p>
        <p style="margin:2px 0;font-size:13px;color:#666;"><strong>Pending:</strong> <?php echo $pendingSalesCount; ?> transactions</p>
        <small style="color:#666;display:block;margin-top:8px;">Income Received = Sum of amount paid on recorded sales; unpaid balances are listed under Debt Management.</small>
    </div>
</div>

<div class="card" style="margin-top:20px;">
    <h3>Sales History</h3>
    <p>Review recorded branch sales orders, balances and receipts.</p>
</div>

<div class="card" style="margin-top:20px;">
    <h3>Sales Orders</h3>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
        <a href="record_sales.php" class="btn btn-primary">Record New Sale</a>
        <a href="debts.php" class="btn btn-secondary">View Debts</a>
        <a href="payments.php" class="btn btn-secondary">Payments</a>
        <a href="monitoring.php" class="btn btn-secondary">Sales Monitoring</a>
    </div>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Order #</th><th>Date</th><th>Customer</th><th>Created By</th><th>Products</th><th>Quantity</th><th>Order Total</th><th>Amount Paid</th><th>Amount Owed</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($orders as $order): ?>
                <tr>
                    <td><?php echo (int)$order['order_id']; ?></td>
                    <td><?php echo branch_h($order['sale_date']); ?></td>
                    <td><?php echo branch_h($order['customer_name']); ?></td>
                    <td><?php echo branch_h($order['created_by_name'] ?? 'Unknown'); ?></td>
                    <td><?php echo branch_h($order['products']); ?></td>
                    <td><?php echo (int)$order['quantity']; ?></td>
                    <td><?php echo number_format((float)$order['total'],2); ?> XAF</td>
                    <td><?php echo number_format((float)$order['amount_paid'],2); ?> XAF</td>
                    <td><?php echo number_format((float)$order['amount_owed'],2); ?> XAF</td>
                    <td>
                        <a class="btn btn-primary" href="edit_sale.php?sale_id=<?php echo (int)$order['order_id']; ?>">Edit</a>
                        <a class="btn btn-secondary" href="sale_receipt.php?sale_id=<?php echo (int)$order['order_id']; ?>&preview=1" target="_blank">Print</a>
                        <a class="btn btn-secondary" href="sale_receipt.php?sale_id=<?php echo (int)$order['order_id']; ?>" target="_blank">Download PDF</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$orders): ?><tr><td colspan="10" style="text-align:center;color:#666;">No sales recorded.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php branch_page_footer(); ?>
