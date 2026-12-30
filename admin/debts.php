<?php
require_once '../includes/auth.php';
requireRole(['admin', 'sales_agent']);
require_once '../includes/db_connect.php';
require_once '../includes/sales_payment_schema.php';
ensureSalesPaymentSchema($pdo);
$isSalesAgent = hasRole('sales_agent');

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

if (!$isSalesAgent) {
    $purchaseColumns = $pdo->query('SHOW COLUMNS FROM purchases')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('purchase_order_id', $purchaseColumns, true)) {
        $pdo->exec('ALTER TABLE purchases ADD COLUMN purchase_order_id INT NULL AFTER id');
    }
    if (!in_array('qty_received', $purchaseColumns, true)) {
        $pdo->exec('ALTER TABLE purchases ADD COLUMN qty_received INT NOT NULL DEFAULT 0');
        $pdo->exec('UPDATE purchases SET qty_received = quantity');
    }
    if (!in_array('amount_paid', $purchaseColumns, true)) {
        $pdo->exec('ALTER TABLE purchases ADD COLUMN amount_paid DECIMAL(10,2) NOT NULL DEFAULT 0.00');
    }
}

$pageTitle = 'Debt Management';

$message = '';
$error = '';

// Handle payment recording
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_payment'])) {
    $sale_id = intval($_POST['sale_id']);
    $amount = floatval($_POST['amount']);
    $payment_method = $_POST['payment_method'];
    $notes = trim($_POST['notes']);
    
    if ($sale_id && $amount > 0) {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM sales WHERE id = ? FOR UPDATE");
            $stmt->execute([$sale_id]);
            $sale = $stmt->fetch();
            
            if ($sale) {
                $total_amount = $sale['quantity'] * $sale['sale_price'];
                $current_paid = $sale['amount_paid'] ?? 0;
                $discount = (float) ($sale['discount'] ?? 0);
                $debts = (float) ($sale['debts'] ?? 0);
                $balance_due = max(0, $total_amount + $debts - $current_paid - $discount);
                if ($amount > $balance_due) {
                    throw new Exception('Payment cannot exceed the remaining balance.');
                }
                $new_total_paid = $current_paid + $amount;
                $new_balance_due = max(0, $total_amount + $debts - $new_total_paid - $discount);
                
                $payment_status = $new_balance_due <= 0.009 ? 'paid' : ($new_total_paid > 0 ? 'partial' : 'pending');
                
                $stmt = $pdo->prepare("UPDATE sales SET amount_paid = ?, amount_owed = ?, payment_status = ? WHERE id = ?");
                $stmt->execute([$new_total_paid, $new_balance_due, $payment_status, $sale_id]);
                
                // Update debt management
                $stmt = $pdo->prepare("
                    SELECT 
                        SUM(GREATEST(quantity * sale_price + COALESCE(debts, 0) - COALESCE(amount_paid, 0) - COALESCE(discount, 0), 0)) as total_debt
                    FROM sales 
                    WHERE customer_id = ?
                ");
                $stmt->execute([$sale['customer_id']]);
                $debt_info = $stmt->fetch();
                $total_debt = $debt_info['total_debt'] ?? 0;
                
                $stmt = $pdo->prepare("
                    INSERT INTO debt_management (customer_id, total_debt, last_payment_date, status) 
                    VALUES (?, ?, CURDATE(), ?) 
                    ON DUPLICATE KEY UPDATE 
                    total_debt = VALUES(total_debt), 
                    last_payment_date = VALUES(last_payment_date),
                    status = VALUES(status),
                    updated_at = CURRENT_TIMESTAMP
                ");
                $status = $total_debt > 0 ? 'active' : 'settled';
                $stmt->execute([$sale['customer_id'], $total_debt, $status]);

                $stmt = $pdo->prepare("
                    INSERT INTO payments
                        (sale_id, customer_id, amount, payment_method, payment_date, description, validation_status)
                    VALUES (?, ?, ?, ?, NOW(), 'Debt payment pending cashier validation', 'pending')
                ");
                $stmt->execute([$sale_id, $sale['customer_id'], $amount, $payment_method]);
                
                $pdo->commit();
                $message = 'Payment recorded successfully and sent for cashier validation!';
            } else {
                $error = 'Sale not found.';
            }
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Failed to record payment: ' . $e->getMessage();
        }
    } else {
        $error = 'Please provide valid payment details.';
    }
}

// Get debt summary
$debtSummary = $pdo->query("
    SELECT 
        COUNT(*) as total_customers_with_debt,
        COALESCE(SUM(customer_debt), 0) as total_outstanding_debt,
        COALESCE(AVG(customer_debt), 0) as average_debt
    FROM (
        SELECT customer_id, SUM(GREATEST(quantity * sale_price + COALESCE(debts, 0) - COALESCE(amount_paid, 0) - COALESCE(discount, 0), 0)) as customer_debt
        FROM sales
        GROUP BY customer_id
        HAVING customer_debt > 0
    ) as debt_totals
")->fetch();

// Get customers with debts
$debts = $pdo->query("
    SELECT 
        debt_totals.customer_id,
        debt_totals.customer_debt as total_debt,
        dm.last_payment_date,
        'active' as status,
        u.username as customer_name,
        u.email as customer_email
    FROM (
        SELECT customer_id, SUM(GREATEST(quantity * sale_price + COALESCE(debts, 0) - COALESCE(amount_paid, 0) - COALESCE(discount, 0), 0)) as customer_debt
        FROM sales
        GROUP BY customer_id
        HAVING customer_debt > 0
    ) as debt_totals
    JOIN users u ON debt_totals.customer_id = u.id
    LEFT JOIN debt_management dm ON dm.customer_id = debt_totals.customer_id
    ORDER BY debt_totals.customer_debt DESC
")->fetchAll();

// Get unpaid sales for context
$unpaidSales = $pdo->query("
    SELECT 
        s.*,
        p.name as product_name,
        u.username as customer_name,
        (s.quantity * s.sale_price) as total_amount,
        COALESCE(s.amount_paid, 0) as amount_paid,
        GREATEST((s.quantity * s.sale_price) + COALESCE(s.debts, 0) - COALESCE(s.amount_paid, 0) - COALESCE(s.discount, 0), 0) as balance_due
    FROM sales s
    JOIN products p ON s.product_id = p.id
    JOIN users u ON s.customer_id = u.id
    WHERE GREATEST((s.quantity * s.sale_price) + COALESCE(s.debts, 0) - COALESCE(s.amount_paid, 0) - COALESCE(s.discount, 0), 0) > 0
    ORDER BY s.sale_date DESC
")->fetchAll();

$purchaseDebtSummary = $isSalesAgent ? null : $pdo->query("
    SELECT
        COUNT(*) AS unpaid_purchase_count,
        COALESCE(SUM(purchase_debt), 0) AS total_purchase_debt
    FROM (
        SELECT
            COALESCE(purchase_order_id, id) AS purchase_number,
            SUM(GREATEST(ROUND(quantity * purchase_price, 2) - COALESCE(amount_paid, 0), 0)) AS purchase_debt
        FROM purchases
        GROUP BY COALESCE(purchase_order_id, id)
        HAVING purchase_debt > 0
    ) AS purchase_debts
")->fetch();

$unpaidPurchases = $isSalesAgent ? [] : $pdo->query("
    SELECT
        unpaid.purchase_number,
        unpaid.purchase_date,
        unpaid.total_amount,
        unpaid.total_paid,
        unpaid.total_owed,
        unpaid.qty_not_received,
        s.name AS supplier_name
    FROM (
        SELECT
            COALESCE(p.purchase_order_id, p.id) AS purchase_number,
            p.supplier_id,
            MIN(p.purchase_date) AS purchase_date,
            SUM(ROUND(p.quantity * p.purchase_price, 2)) AS total_amount,
            SUM(COALESCE(p.amount_paid, 0)) AS total_paid,
            SUM(GREATEST(ROUND(p.quantity * p.purchase_price, 2) - COALESCE(p.amount_paid, 0), 0)) AS total_owed,
            SUM(GREATEST(p.quantity - COALESCE(p.qty_received, 0), 0)) AS qty_not_received
        FROM purchases p
        GROUP BY COALESCE(p.purchase_order_id, p.id), p.supplier_id
        HAVING total_owed > 0
    ) AS unpaid
    JOIN suppliers s ON s.id = unpaid.supplier_id
    ORDER BY unpaid.total_owed DESC
")->fetchAll();
?>

<?php include '../includes/header.php'; ?>

<h2>Debt Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<!-- Summary Dashboard -->
<div class="dashboard">
    <div class="card">
        <h3>Debt Overview</h3>
        <p><strong>Customers with Debt:</strong> <?php echo $debtSummary['total_customers_with_debt'] ?? 0; ?></p>
        <p><strong>Total Outstanding:</strong> <?php echo number_format((float)($debtSummary['total_outstanding_debt'] ?? 0), 2); ?> XAF</p>
        <p><strong>Average Debt:</strong> <?php echo number_format((float)($debtSummary['average_debt'] ?? 0), 2); ?> XAF</p>
    </div>
    <?php if (!$isSalesAgent): ?>
        <div class="card">
            <h3>Supplier Purchase Debt</h3>
            <p><strong>Unpaid Purchases:</strong> <?php echo (int) ($purchaseDebtSummary['unpaid_purchase_count'] ?? 0); ?></p>
            <p><strong>Total Owed to Suppliers:</strong> <?php echo number_format((float) ($purchaseDebtSummary['total_purchase_debt'] ?? 0), 2); ?> XAF</p>
            <a href="purchases.php" class="btn btn-primary">View Purchases</a>
        </div>
    <?php endif; ?>
</div>

<!-- Customer Debts -->
<div class="card">
    <h3>Customers with Outstanding Debts</h3>
    <table class="table">
        <thead>
            <tr>
                <th>Customer</th>
                <th>Email</th>
                <th>Total Debt</th>
                <th>Last Payment</th>
                <th>Status</th>
                <?php if (!$isSalesAgent): ?>
                <th>Actions</th>
                <?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($debts)): ?>
            <tr>
                <td colspan="<?php echo $isSalesAgent ? 5 : 6; ?>" style="text-align: center;">No outstanding debts</td>
            </tr>
            <?php else: ?>
            <?php foreach ($debts as $debtor): ?>
            <tr>
                <td><?php echo htmlspecialchars($debtor['customer_name']); ?></td>
                <td><?php echo htmlspecialchars($debtor['customer_email'] ?? ''); ?></td>
                <td><?php echo number_format($debtor['total_debt'], 2); ?> XAF</td>
                <td><?php echo $debtor['last_payment_date'] ? date('Y-m-d', strtotime($debtor['last_payment_date'])) : 'Never'; ?></td>
                <td>
                    <span class="status-badge status-<?php echo $debtor['status']; ?>">
                        <?php echo ucfirst($debtor['status']); ?>
                    </span>
                </td>
                <?php if (!$isSalesAgent): ?>
                <td>
                    <button onclick="viewCustomerSales(<?php echo $debtor['customer_id']; ?>)" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px;">View Sales</button>
                </td>
                <?php endif; ?>
            </tr>
            <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- Unpaid Purchases -->
<?php if (!$isSalesAgent): ?>
<div class="card">
    <h3>Unpaid Purchases (Company Owes Suppliers)</h3>
    <table class="table">
        <thead>
            <tr>
                <th>Purchase #</th>
                <th>Supplier</th>
                <th>Date</th>
                <th>Total Cost</th>
                <th>Amount Paid</th>
                <th>Amount Owed</th>
                <th>Qty not Received</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($unpaidPurchases)): ?>
                <tr>
                    <td colspan="7" style="text-align: center;">No unpaid purchases</td>
                </tr>
            <?php else: ?>
                <?php foreach ($unpaidPurchases as $purchase): ?>
                    <tr>
                        <td>#<?php echo str_pad((string) $purchase['purchase_number'], 6, '0', STR_PAD_LEFT); ?></td>
                        <td><?php echo htmlspecialchars($purchase['supplier_name']); ?></td>
                        <td><?php echo date('Y-m-d', strtotime($purchase['purchase_date'])); ?></td>
                        <td><?php echo number_format((float) $purchase['total_amount'], 2); ?> XAF</td>
                        <td><?php echo number_format((float) $purchase['total_paid'], 2); ?> XAF</td>
                        <td><?php echo number_format((float) $purchase['total_owed'], 2); ?> XAF</td>
                        <td><?php echo (int) $purchase['qty_not_received']; ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<!-- Unpaid Sales -->
<div class="card">
    <h3>Unpaid Sales</h3>
    <table class="table">
        <thead>
            <tr>
                <th>Date</th>
                <th>Customer</th>
                <th>Product</th>
                <th>Qty</th>
                <th>Total Amount</th>
                <th>Amount Paid</th>
                <th>Balance Due</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($unpaidSales)): ?>
            <tr>
                <td colspan="8" style="text-align: center;">No unpaid sales</td>
            </tr>
            <?php else: ?>
            <?php foreach ($unpaidSales as $sale): ?>
            <tr>
                <td><?php echo date('Y-m-d', strtotime($sale['sale_date'])); ?></td>
                <td><?php echo htmlspecialchars($sale['customer_name']); ?></td>
                <td><?php echo htmlspecialchars($sale['product_name']); ?></td>
                <td><?php echo $sale['quantity']; ?></td>
                <td><?php echo number_format($sale['total_amount'], 2); ?> XAF</td>
                <td><?php echo number_format($sale['amount_paid'], 2); ?> XAF</td>
                <td><?php echo number_format($sale['balance_due'], 2); ?> XAF</td>
                <td>
                    <button onclick="recordPayment(<?php echo $sale['id']; ?>, '<?php echo htmlspecialchars($sale['customer_name']); ?>', <?php echo $sale['balance_due']; ?>)" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px;">Record Payment</button>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<style>
.status-badge {
    padding: 4px 8px;
    border-radius: 4px;
    font-size: 12px;
    font-weight: bold;
    text-transform: uppercase;
}
.status-active { background-color: #dc3545; color: #fff; }
.status-settled { background-color: #28a745; color: #fff; }
</style>

<script>
function recordPayment(saleId, customerName, balanceDue) {
    const modal = document.createElement('div');
    modal.style.cssText = `
        position: fixed; top: 0; left: 0; width: 100%; height: 100%; 
        background: rgba(0,0,0,0.5); display: flex; justify-content: center; 
        align-items: center; z-index: 1000;
    `;
    
    const content = document.createElement('div');
    content.style.cssText = `
        background: white; padding: 20px; border-radius: 8px; 
        max-width: 500px; width: 90%;
    `;
    
    content.innerHTML = `
        <h3>Record Payment</h3>
        <form method="POST">
            <input type="hidden" name="sale_id" value="${saleId}">
            <div style="margin-bottom: 15px;">
                <label><strong>Customer:</strong> ${customerName}</label>
            </div>
            <div style="margin-bottom: 15px;">
                <label><strong>Balance Due:</strong> ${balanceDue.toFixed(2)} XAF</label>
            </div>
            <div style="margin-bottom: 15px;">
                <label for="amount">Payment Amount:</label>
                <input type="number" name="amount" step="0.01" max="${balanceDue}" required 
                       style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px;">
            </div>
            <div style="margin-bottom: 15px;">
                <label for="payment_method">Payment Method:</label>
                <select name="payment_method" required style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px;">
                    <option value="cash">Cash</option>
                    <option value="bank_transfer">Bank Transfer</option>
                    <option value="mobile_money">Mobile Money</option>
                    <option value="credit">Credit</option>
                </select>
            </div>
            <div style="margin-bottom: 15px;">
                <label for="notes">Notes (optional):</label>
                <textarea name="notes" rows="3" style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px;"></textarea>
            </div>
            <div style="display: flex; gap: 10px;">
                <button type="submit" name="record_payment" class="btn btn-primary">Record Payment</button>
                <button type="button" onclick="this.closest('.modal').remove()" class="btn btn-secondary">Cancel</button>
            </div>
        </form>
    `;
    
    modal.appendChild(content);
    document.body.appendChild(modal);
}

function viewCustomerSales(customerId) {
    window.location.href = 'monitoring.php';
}
</script>

<?php include '../includes/footer.php'; ?>
