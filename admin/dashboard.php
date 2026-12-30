<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';
require_once '../includes/sales_payment_schema.php';
ensureSalesPaymentSchema($pdo);
require_once '../includes/production_schema.php';
ensureProductionCreatorColumn($pdo);
require_once '../includes/company_helper.php';
$company = getCompanyInfo($pdo);

$pageTitle = ($company['company_name'] ?: 'Admin') . ' - Admin Dashboard';
$totalProducts = $pdo->query("SELECT COUNT(*) FROM products")->fetchColumn();
$totalSuppliers = $pdo->query("SELECT COUNT(*) FROM suppliers")->fetchColumn();
$totalWorkers = $pdo->query("SELECT COUNT(*) FROM workers")->fetchColumn();
$totalSales = $pdo->query("SELECT COUNT(*) FROM sales")->fetchColumn();
$totalOrders = $pdo->query("SELECT COUNT(*) FROM orders WHERE status != \"cancelled\"")->fetchColumn();
$currentMonth = date("Y-m");
$ds = $pdo->prepare("SELECT COALESCE(SUM(amount_paid),0) r FROM sales WHERE DATE_FORMAT(sale_date,\"%Y-%m\")=?");
$ds->execute([$currentMonth]); $directSalesRevenue = $ds->fetch()["r"] ?? 0;
$totalRevenue = $directSalesRevenue;
$outstandingSalesDebt = $pdo->query("SELECT COALESCE(SUM(GREATEST(quantity*sale_price+COALESCE(debts,0)-COALESCE(amount_paid,0)-COALESCE(discount,0),0)),0) FROM sales")->fetchColumn();
$ps = $pdo->prepare("SELECT COALESCE(SUM(quantity*purchase_price),0) c FROM purchases WHERE DATE_FORMAT(purchase_date,\"%Y-%m\")=?");
$ps->execute([$currentMonth]); $purchaseCosts = $ps->fetch()["c"] ?? 0;
$pm = $pdo->prepare("SELECT COALESCE(SUM(amount),0) p FROM payments WHERE DATE_FORMAT(payment_date,\"%Y-%m\")=? AND (description IS NULL OR description NOT LIKE \"Payment approved%\")");
$pm->execute([$currentMonth]); $workerPayments = $pm->fetch()["p"] ?? 0;
$totalExpenses = 0;
$hasExpensesTable = $pdo->query("SHOW TABLES LIKE \"expenses\"")->rowCount() > 0;
if ($hasExpensesTable) {
  $es = $pdo->prepare("SELECT COALESCE(SUM(amount),0) t FROM expenses WHERE DATE_FORMAT(expense_date,\"%Y-%m\")=?");
  $es->execute([$currentMonth]); $totalExpenses = $es->fetch()["t"] ?? 0;
}
$grossProfit = $totalRevenue - $purchaseCosts; $operatingIncome = $grossProfit - $workerPayments; $netProfit = $operatingIncome - $totalExpenses;
$currentYear = date('Y');
$yearStart = $currentYear . '-01-01';
$nextYearStart = ((int) $currentYear + 1) . '-01-01';
$yearlyRevenueStmt = $pdo->prepare("SELECT COALESCE(SUM(amount_paid), 0) FROM sales WHERE sale_date >= ? AND sale_date < ?");
$yearlyRevenueStmt->execute([$yearStart, $nextYearStart]);
$yearlyRevenue = (float) $yearlyRevenueStmt->fetchColumn();
$yearlyPurchaseStmt = $pdo->prepare("SELECT COALESCE(SUM(quantity * purchase_price), 0) FROM purchases WHERE purchase_date >= ? AND purchase_date < ?");
$yearlyPurchaseStmt->execute([$yearStart, $nextYearStart]);
$yearlyPurchaseCosts = (float) $yearlyPurchaseStmt->fetchColumn();
$yearlyPaymentsStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_date >= ? AND payment_date < ? AND (description IS NULL OR description NOT LIKE 'Payment approved%')");
$yearlyPaymentsStmt->execute([$yearStart, $nextYearStart]);
$yearlyWorkerPayments = (float) $yearlyPaymentsStmt->fetchColumn();
$yearlyOtherExpenses = 0;
if ($hasExpensesTable) {
  $yearlyExpensesStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE expense_date >= ? AND expense_date < ?");
  $yearlyExpensesStmt->execute([$yearStart, $nextYearStart]);
  $yearlyOtherExpenses = (float) $yearlyExpensesStmt->fetchColumn();
}
$yearlyExpenses = $yearlyPurchaseCosts + $yearlyWorkerPayments + $yearlyOtherExpenses;
$yearlyNetProfit = $yearlyRevenue - $yearlyExpenses;
$weekStartDate = date('Y-m-d', strtotime('monday this week'));
$weekEndDate = date('Y-m-d', strtotime($weekStartDate . ' +7 days'));
$weeklyRevenueStmt = $pdo->prepare("SELECT COALESCE(SUM(amount_paid), 0) FROM sales WHERE sale_date >= ? AND sale_date < ?");
$weeklyRevenueStmt->execute([$weekStartDate, $weekEndDate]);
$weeklyRevenue = (float) $weeklyRevenueStmt->fetchColumn();
$weeklyPurchaseStmt = $pdo->prepare("SELECT COALESCE(SUM(quantity * purchase_price), 0) FROM purchases WHERE purchase_date >= ? AND purchase_date < ?");
$weeklyPurchaseStmt->execute([$weekStartDate, $weekEndDate]);
$weeklyPurchaseCosts = (float) $weeklyPurchaseStmt->fetchColumn();
$weeklyPaymentsStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_date >= ? AND payment_date < ? AND (description IS NULL OR description NOT LIKE 'Payment approved%')");
$weeklyPaymentsStmt->execute([$weekStartDate, $weekEndDate]);
$weeklyWorkerPayments = (float) $weeklyPaymentsStmt->fetchColumn();
$weeklyOtherExpenses = 0;
if ($hasExpensesTable) {
  $weeklyExpensesStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE expense_date >= ? AND expense_date < ?");
  $weeklyExpensesStmt->execute([$weekStartDate, $weekEndDate]);
  $weeklyOtherExpenses = (float) $weeklyExpensesStmt->fetchColumn();
}
$weeklyExpenses = $weeklyPurchaseCosts + $weeklyWorkerPayments + $weeklyOtherExpenses;
$weeklyNetProfit = $weeklyRevenue - $weeklyExpenses;
$monthlyRevenue = array();
for ($i=5;$i>=0;$i--) {
  $month = date("Y-m", strtotime("-$i months")); $label = date("M Y", strtotime("-$i months"));
  $t2=$pdo->prepare("SELECT COALESCE(SUM(amount_paid),0) r FROM sales WHERE DATE_FORMAT(sale_date,\"%Y-%m\")=?"); $t2->execute([$month]); $r2=$t2->fetch()["r"]??0;
  $monthlyRevenue[] = array("label"=>$label,"revenue"=>$r2);
}
$expBreak = array();
if ($pdo->query("SHOW TABLES LIKE \"expenses\"")->rowCount()>0) {
  $eb=$pdo->prepare("SELECT category, COALESCE(SUM(amount),0) total FROM expenses WHERE DATE_FORMAT(expense_date,\"%Y-%m\")=? GROUP BY category ORDER BY total DESC"); $eb->execute([$currentMonth]); $expBreak=$eb->fetchAll();
}
$recentSales = $pdo->query("
  SELECT COALESCE(s.sale_order_id, s.id) AS sale_order_id,
       MAX(s.sale_date) AS sale_date,
       u.username AS customer_name,
       MAX(s.created_by_name) AS created_by_name,
       GROUP_CONCAT(p.name ORDER BY s.id SEPARATOR ', ') AS products,
       SUM(s.quantity) AS quantity,
       SUM(s.quantity * s.sale_price) AS total,
       SUM(COALESCE(s.amount_paid, 0)) AS amount_paid,
       SUM(GREATEST(s.quantity * s.sale_price + COALESCE(s.debts, 0) - COALESCE(s.amount_paid, 0) - COALESCE(s.discount, 0), 0)) AS amount_owed,
       MAX(s.id) AS latest_sale_id
    FROM sales s
    JOIN products p ON s.product_id = p.id
    JOIN users u ON s.customer_id = u.id
  GROUP BY COALESCE(s.sale_order_id, s.id), u.username
  ORDER BY latest_sale_id DESC
    LIMIT 10
")->fetchAll();
$recentOrders=$pdo->query("SELECT o.id,u.username,o.total_amount,o.status,o.order_date FROM orders o JOIN users u ON o.customer_id=u.id ORDER BY o.order_date DESC LIMIT 5")->fetchAll();
$lowStockProducts=$pdo->query("SELECT name,stock_quantity FROM products WHERE stock_quantity<10 ORDER BY stock_quantity ASC LIMIT 5")->fetchAll();
$finishedProductsReady=$pdo->query("
  SELECT p.name,p.stock_quantity,p.price,pr.production_date AS last_produced,pr.created_by_name
  FROM products p
  JOIN production pr ON pr.product_id=p.id
  WHERE p.stock_quantity>0
    AND NOT EXISTS (
      SELECT 1 FROM production newer
      WHERE newer.product_id=pr.product_id
        AND (newer.production_date>pr.production_date
          OR (newer.production_date=pr.production_date AND newer.id>pr.id))
    )
  ORDER BY pr.production_date DESC,pr.id DESC
  LIMIT 5
")->fetchAll();
?>
<?php include "../includes/header.php"; ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<h2><?php echo htmlspecialchars($company['company_name'] ?: 'Admin'); ?> Dashboard</h2>
<h3>Weekly Summary</h3>
<p><small><?php echo date('M j, Y', strtotime($weekStartDate)); ?> - <?php echo date('M j, Y', strtotime($weekEndDate . ' -1 day')); ?></small></p>
<div class="dashboard">
  <div class="card" style="border-left:4px solid #28a745;"><h3>Income Received (This Week)</h3><p style="font-size:1.5em;font-weight:bold;color:#28a745;"><?php echo number_format($weeklyRevenue, 2); ?> XAF</p><small>Sales payments received</small></div>
  <div class="card" style="border-left:4px solid #dc3545;"><h3>Expenses (This Week)</h3><p style="font-size:1.5em;font-weight:bold;color:#dc3545;"><?php echo number_format($weeklyExpenses, 2); ?> XAF</p><small>Purchases: <?php echo number_format($weeklyPurchaseCosts, 2); ?> | Payments: <?php echo number_format($weeklyWorkerPayments, 2); ?> | Other: <?php echo number_format($weeklyOtherExpenses, 2); ?> XAF</small></div>
  <div class="card" style="border-left:4px solid <?php echo $weeklyNetProfit >= 0 ? "#007bff" : "#dc3545"; ?>;"><h3>Net Profit (This Week)</h3><p style="font-size:1.5em;font-weight:bold;color:<?php echo $weeklyNetProfit >= 0 ? "#007bff" : "#dc3545"; ?>;"><?php echo number_format($weeklyNetProfit, 2); ?> XAF</p><small>Income received less this week's expenses</small></div>
</div>
<h3>Monthly Summary</h3>
<div class="dashboard">
  <div class="card" style="border-left:4px solid #28a745;"><h3>Income Received (This Month)</h3><p style="font-size:1.5em;font-weight:bold;color:#28a745;"><?php echo number_format((float)$totalRevenue,2); ?> XAF</p><small>Sales payments received</small></div>
  <div class="card" style="border-left:4px solid #dc3545;"><h3>Expenses (This Month)</h3><p style="font-size:1.5em;font-weight:bold;color:#dc3545;"><?php echo number_format((float)($purchaseCosts+$workerPayments+$totalExpenses),2); ?> XAF</p><small>Purchases: <?php echo number_format((float)$purchaseCosts,2); ?> | Payments: <?php echo number_format((float)$workerPayments,2); ?> | Other: <?php echo number_format((float)$totalExpenses,2); ?></small></div>
  <div class="card" style="border-left:4px solid <?php echo $netProfit>=0?"#007bff":"#dc3545"; ?>;"><h3>Net Profit (This Month)</h3><p style="font-size:1.5em;font-weight:bold;color:<?php echo $netProfit>=0?"#007bff":"#dc3545"; ?>;"><?php echo number_format((float)$netProfit,2); ?> XAF</p><small>Gross: <?php echo number_format((float)$grossProfit,2); ?> | Operating: <?php echo number_format((float)$operatingIncome,2); ?></small></div>
</div>
<h3>Yearly Summary</h3>
<div class="dashboard">
  <div class="card" style="border-left:4px solid #28a745;"><h3>Income Received (This Year)</h3><p style="font-size:1.5em;font-weight:bold;color:#28a745;"><?php echo number_format($yearlyRevenue, 2); ?> XAF</p><small>Sales payments received in <?php echo htmlspecialchars($currentYear); ?></small></div>
  <div class="card" style="border-left:4px solid #dc3545;"><h3>Expenses (This Year)</h3><p style="font-size:1.5em;font-weight:bold;color:#dc3545;"><?php echo number_format($yearlyExpenses, 2); ?> XAF</p><small>Purchases: <?php echo number_format($yearlyPurchaseCosts, 2); ?> | Payments: <?php echo number_format($yearlyWorkerPayments, 2); ?> | Other: <?php echo number_format($yearlyOtherExpenses, 2); ?></small></div>
  <div class="card" style="border-left:4px solid <?php echo $yearlyNetProfit >= 0 ? "#007bff" : "#dc3545"; ?>;"><h3>Net Profit (This Year)</h3><p style="font-size:1.5em;font-weight:bold;color:<?php echo $yearlyNetProfit >= 0 ? "#007bff" : "#dc3545"; ?>;"><?php echo number_format($yearlyNetProfit, 2); ?> XAF</p><small>Income received less all recorded expenses</small></div>
</div>
<div class="dashboard">
  <div class="card"><h3>Quick Stats</h3><p>Products: <?php echo $totalProducts; ?> | Suppliers: <?php echo $totalSuppliers; ?> | Workers: <?php echo $totalWorkers; ?></p><p>Sales: <?php echo $totalSales; ?> | Orders: <?php echo $totalOrders; ?></p><p><strong>Sales Debt:</strong> <?php echo number_format((float)$outstandingSalesDebt, 2); ?> XAF</p><a href="debts.php" class="btn btn-secondary">View Debts</a> <a href="reports.php" class="btn btn-primary">View Financial Reports</a></div>
</div>
<div class="dashboard">
  <div class="card" style="grid-column:span 2;"><h3>Income Received Trend (Last 6 Months)</h3><canvas id="revenueChart" height="100"></canvas></div>
  <div class="card"><h3>Expense Breakdown (This Month)</h3><?php if(!empty($expBreak)): ?><canvas id="expenseChart"></canvas><?php else: ?><p style="text-align:center;color:#666;padding:20px;">No expenses recorded this month</p><?php endif; ?></div>
</div>
<div class="dashboard">
  <div class="card"><h3>Products</h3><p>Total: <?php echo $totalProducts; ?></p><a href="products.php" class="btn btn-primary">Manage Products</a></div>
  <div class="card"><h3>Suppliers</h3><p>Total: <?php echo $totalSuppliers; ?></p><a href="suppliers.php" class="btn btn-primary">Manage Suppliers</a></div>
  <div class="card"><h3>Workers</h3><p>Total: <?php echo $totalWorkers; ?></p><a href="workers.php" class="btn btn-primary">Manage Workers</a></div>
  <div class="card"><h3>Sales</h3><p>Total Transactions: <?php echo $totalSales; ?></p><a href="sales.php" class="btn btn-primary">View Sales</a></div>
  <div class="card"><h3>Purchases</h3><p>Supplier Orders</p><a href="purchases.php" class="btn btn-primary">Manage Purchases</a></div>
  <div class="card"><h3>Inventory</h3><p>Stock Management</p><a href="inventory.php" class="btn btn-primary">View Inventory</a></div>
  <div class="card"><h3>Orders</h3><p>Active Orders: <?php echo $totalOrders; ?></p><a href="sales.php" class="btn btn-primary">Manage Orders</a></div>
  <div class="card"><h3>Production</h3><p>Manufacturing Records</p><a href="production.php" class="btn btn-primary">Manage Production</a></div>
  <div class="card"><h3>Payments</h3><p>Worker Compensation</p><a href="payments.php" class="btn btn-primary">Manage Payments</a></div>
  <div class="card"><h3>Reports</h3><p>Financial Reports</p><a href="reports.php" class="btn btn-primary">View Reports</a></div>
  <div class="card"><h3>Users</h3><p>Account Management</p><a href="users.php" class="btn btn-primary">Manage Users</a></div>
  <div class="card"><h3>Other Expenses</h3><p>Manage miscellaneous expenses</p><a href="expenses.php" class="btn btn-primary">Manage Expenses</a></div>
  <div class="card"><h3>Branches</h3><p>Manage branch offices and staff</p><a href="branches.php" class="btn btn-primary">Manage Branches</a> <a href="../branch/portal.php" class="btn btn-secondary">Open Branch Portal</a></div>
  <div class="card"><h3>Application</h3><p>Upload Windows and Android installers</p><a href="application_upload.php" class="btn btn-primary">Upload Application</a></div>
</div>
<div class="dashboard">
  <div class="card"><h3>Recent Orders</h3><div class="table-responsive"><table class="table"><thead><tr><th>Order ID</th><th>Customer</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead><tbody>
<?php foreach($recentOrders as $o): ?><tr><td><?php echo $o["id"]; ?></td><td><?php echo htmlspecialchars($o["username"]); ?></td><td><?php echo number_format((float)($o["total_amount"]??0),2); ?> XAF</td><td><?php echo ucfirst($o["status"]); ?></td><td><?php echo date("Y-m-d",strtotime($o["order_date"])); ?></td></tr><?php endforeach; ?>
</tbody></table></div><a href="sales.php" class="btn btn-secondary" style="margin-top:10px;">View All</a></div>
  <div class="card" style="grid-column:span 2;"><h3>Recent Sales</h3><div class="table-responsive"><table class="table"><thead><tr><th>Order #</th><th>Date</th><th>Customer</th><th>Created By</th><th>Products</th><th>Qty</th><th>Order Total</th><th>Amount Paid</th><th>Amount Owed</th></tr></thead><tbody>
<?php foreach($recentSales as $s): ?><tr><td><?php echo (int)$s["sale_order_id"]; ?></td><td><?php echo date("Y-m-d",strtotime($s["sale_date"])); ?></td><td><?php echo htmlspecialchars($s["customer_name"]); ?></td><td><?php echo htmlspecialchars($s["created_by_name"] ?? "Unknown"); ?></td><td><?php echo htmlspecialchars($s["products"]); ?></td><td><?php echo $s["quantity"]; ?></td><td><?php echo number_format((float)$s["total"],2); ?> XAF</td><td><?php echo number_format((float)$s["amount_paid"],2); ?> XAF</td><td><?php echo number_format((float)$s["amount_owed"],2); ?> XAF</td></tr><?php endforeach; ?>
<?php if(empty($recentSales)): ?><tr><td colspan="9" style="text-align:center;color:#666;">No sales recorded</td></tr><?php endif; ?>
</tbody></table></div><a href="sales.php" class="btn btn-primary" style="margin-top:10px;">View All Sales</a></div>
<div class="card"><h3>Available Stock</h3><div class="table-responsive"><table class="table"><thead><tr><th>Product</th><th>Stock</th></tr></thead><tbody>
<?php $allStock=$pdo->query("SELECT name,stock_quantity FROM products WHERE stock_quantity>0 ORDER BY name")->fetchAll(); foreach($allStock as $p): $c=$p['stock_quantity']<=10?'red':'blue'; ?><tr><td style="color:<?php echo $c; ?>;"><?php echo htmlspecialchars($p["name"]); ?></td><td style="color:<?php echo $c; ?>;"><?php echo $p["stock_quantity"]; ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<div class="card"><h3>Low Stock Alert</h3><div class="table-responsive"><table class="table"><thead><tr><th>Product</th><th>Stock</th></tr></thead><tbody>
<?php foreach($lowStockProducts as $p): ?><tr><td style="color:red;"><?php echo htmlspecialchars($p["name"]); ?></td><td style="color:red;"><?php echo $p["stock_quantity"]; ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>
  <div class="card"><h3>Finished Products Ready</h3><p>Recently produced items available for transfer</p><div class="table-responsive"><table class="table"><thead><tr><th>Product</th><th>Stock</th><th>Price</th><th>Last Produced</th><th>Produced By</th></tr></thead><tbody>
<?php foreach($finishedProductsReady as $fp): ?><tr><td><?php echo htmlspecialchars($fp["name"]); ?></td><td><?php echo $fp["stock_quantity"]; ?></td><td><?php echo number_format((float)($fp["price"]??0),2); ?> XAF</td><td><?php echo date("Y-m-d",strtotime($fp["last_produced"])); ?></td><td><?php echo htmlspecialchars($fp["created_by_name"] ?? "Unknown"); ?></td></tr><?php endforeach; ?>
<?php if(empty($finishedProductsReady)): ?><tr><td colspan="5" style="text-align:center;color:#666;">No finished products ready yet</td></tr><?php endif; ?>
</tbody></table></div></div>
</div>
<script>
const revenueCtx=document.getElementById("revenueChart").getContext("2d");
new Chart(revenueCtx,{type:"line",data:{labels:<?php echo json_encode(array_map(function($x){return $x["label"];},$monthlyRevenue)); ?>,datasets:[{label:"Income Received (XAF)",data:<?php echo json_encode(array_map(function($x){return $x["revenue"];},$monthlyRevenue)); ?>,borderColor:"#007bff",backgroundColor:"rgba(0,123,255,0.1)",tension:0.4,fill:true}]},options:{responsive:true,plugins:{legend:{display:false}},scales:{y:{beginAtZero:true,ticks:{callback:function(v){return v.toLocaleString()+" XAF";}}}}}});
<?php if(!empty($expBreak)): ?>
const expenseCtx=document.getElementById("expenseChart").getContext("2d");
new Chart(expenseCtx,{type:"doughnut",data:{labels:<?php echo json_encode(array_map(function($x){return $x["category"];},$expBreak)); ?>,datasets:[{data:<?php echo json_encode(array_map(function($x){return $x["total"];},$expBreak)); ?>,backgroundColor:["#dc3545","#ffc107","#28a745","#17a2b8","#6f42c1","#fd7e14","#20c997"]}]},options:{responsive:true,plugins:{legend:{position:"bottom"}}}});
<?php endif; ?>
</script>
<?php include "../includes/footer.php"; ?>
