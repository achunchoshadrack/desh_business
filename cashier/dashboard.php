<?php
require_once '../includes/auth.php';
requireRole('cashier');
require_once '../includes/db_connect.php';
require_once '../includes/company_helper.php';
require_once '../includes/sales_payment_schema.php';
ensureSalesPaymentSchema($pdo);
$company = getCompanyInfo($pdo);
$pageTitle = 'Cashier Dashboard';
$message = '';
$error = '';

$paymentColumns = $pdo->query('SHOW COLUMNS FROM payments')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('validation_status', $paymentColumns, true)) {
    $pdo->exec("ALTER TABLE payments ADD COLUMN validation_status ENUM('pending','received') NOT NULL DEFAULT 'received'");
}
if (!in_array('received_by', $paymentColumns, true)) {
    $pdo->exec('ALTER TABLE payments ADD COLUMN received_by INT NULL');
}
if (!in_array('received_at', $paymentColumns, true)) {
    $pdo->exec('ALTER TABLE payments ADD COLUMN received_at DATETIME NULL');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['validate_payment'])) {
    if (!isset($_POST['csrf_token'], $_SESSION['cashier_csrf']) || !hash_equals($_SESSION['cashier_csrf'], (string)$_POST['csrf_token'])) {
        $error = 'Invalid session. Reload and try again.';
    } else {
        $paymentId = filter_var($_POST['payment_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$paymentId) {
            $error = 'Invalid payment.';
        } else {
            try {
                $stmt = $pdo->prepare("UPDATE payments SET validation_status = 'received', received_by = ?, received_at = NOW() WHERE id = ? AND validation_status = 'pending'");
                $stmt->execute([$_SESSION['user_id'] ?? null, $paymentId]);
                if ($stmt->rowCount() === 0) throw new RuntimeException('Payment is no longer pending.');
                $message = 'Payment received and validated.';
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    }
}
if (empty($_SESSION['cashier_csrf'])) $_SESSION['cashier_csrf'] = bin2hex(random_bytes(32));
$outstanding = $pdo->query("SELECT COALESCE(SUM(GREATEST(quantity * sale_price + COALESCE(debts,0) - COALESCE(amount_paid,0) - COALESCE(discount,0),0)),0) FROM sales")->fetchColumn();
$todaySales = $pdo->query("SELECT COALESCE(SUM(amount_paid),0) FROM sales WHERE sale_date = CURDATE()")->fetchColumn();
$recentPayments = $pdo->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE validation_status = 'received' AND (received_at >= CURDATE() OR (received_at IS NULL AND payment_date >= CURDATE()))")->fetchColumn();
$pendingPayments = $pdo->query("
    SELECT p.*, 
           COALESCE(su.username, cu.username) AS customer_name,
           pr.name AS product_name,
           CASE
               WHEN p.description LIKE '%order%' THEN 'Order'
               WHEN p.sale_id IS NOT NULL OR p.description LIKE '%sale%' THEN 'Sale'
               WHEN p.customer_id IS NOT NULL OR p.description LIKE '%debt%' THEN 'Debt'
               ELSE 'Payment'
           END AS payment_type
    FROM payments p
    LEFT JOIN sales s ON s.id = p.sale_id
    LEFT JOIN users su ON su.id = s.customer_id
    LEFT JOIN users cu ON cu.id = p.customer_id
    LEFT JOIN products pr ON pr.id = s.product_id
    WHERE p.validation_status = 'pending'
    ORDER BY p.payment_date DESC, p.id DESC
")->fetchAll();
?>
<?php include '../includes/header.php'; ?>
<h2>Cashier Dashboard</h2>
<?php if ($message): ?><div class="success-message"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
<?php if ($error): ?><div class="error-message"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<div class="dashboard">
    <div class="card"><h3>Outstanding Sales Debt</h3><p style="font-size:1.5em;font-weight:bold;color:#dc3545;"><?php echo number_format((float)$outstanding,2); ?> XAF</p></div>
    <div class="card"><h3>Sales Payments Today</h3><p style="font-size:1.5em;font-weight:bold;color:#28a745;"><?php echo number_format((float)$todaySales,2); ?> XAF</p></div>
    <div class="card"><h3>Payments Recorded Today</h3><p style="font-size:1.5em;font-weight:bold;color:#007bff;"><?php echo number_format((float)$recentPayments,2); ?> XAF</p></div>
</div>
<div class="card">
    <h3>Pending Payments to Validate</h3>
    <table class="table"><thead><tr><th>Type</th><th>Reference</th><th>Date</th><th>Customer</th><th>Product</th><th>Amount</th><th>Method</th><th>Action</th></tr></thead><tbody>
    <?php foreach ($pendingPayments as $payment): ?>
        <tr>
            <td><?php echo htmlspecialchars($payment['payment_type']); ?></td>
            <td><?php echo $payment['sale_id'] ? '#S' . (int)$payment['sale_id'] : '#' . (int)$payment['id']; ?></td>
            <td><?php echo htmlspecialchars($payment['payment_date']); ?></td>
            <td><?php echo htmlspecialchars($payment['customer_name'] ?? 'N/A'); ?></td>
            <td><?php echo htmlspecialchars($payment['product_name'] ?? 'N/A'); ?></td>
            <td><?php echo number_format((float)$payment['amount'],2); ?> XAF</td>
            <td><?php echo htmlspecialchars($payment['payment_method'] ?? 'cash'); ?></td>
            <td>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['cashier_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="payment_id" value="<?php echo (int)$payment['id']; ?>">
                    <button type="submit" name="validate_payment" class="btn btn-success" onclick="return confirm('Confirm that this payment was received?')">Payment received</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$pendingPayments): ?><tr><td colspan="8" style="text-align:center;">No payments are waiting for validation.</td></tr><?php endif; ?>
    </tbody></table>
</div>
<?php include '../includes/footer.php'; ?>
