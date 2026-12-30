<?php
require_once '../includes/auth.php';
requireRole(['admin', 'production_manager', 'worker']);
require_once '../includes/db_connect.php';
require_once '../includes/sales_payment_schema.php';
ensureSalesPaymentSchema($pdo);

$pageTitle = 'Sales & Debt Monitoring System';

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
            // Get sale details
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
                updateCustomerDebt($pdo, $sale['customer_id']);
                
                $pdo->commit();
                $message = 'Payment recorded successfully! Payment tracked in sales record.';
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

// Handle delivery status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_delivery'])) {
    $sale_id = intval($_POST['sale_id']);
    $delivery_status = $_POST['delivery_status'];
    $quantity_delivered = intval($_POST['quantity_delivered']);
    $notes = trim($_POST['notes']);
    
    if ($sale_id) {
        try {
            $stmt = $pdo->prepare("UPDATE sales SET delivery_status = ? WHERE id = ?");
            $stmt->execute([$delivery_status, $sale_id]);
            
            // Record in order tracking
            $stmt = $pdo->prepare("INSERT INTO order_tracking (sale_id, status, quantity_delivered, delivery_date, worker_id, notes) VALUES (?, ?, ?, NOW(), ?, ?)");
            $stmt->execute([$sale_id, $delivery_status, $quantity_delivered, $_SESSION['user_id'], $notes]);
            
            $message = 'Delivery status updated successfully!';
        } catch (Exception $e) {
            $error = 'Failed to update delivery status: ' . $e->getMessage();
        }
    }
}

// Function to update customer debt
function updateCustomerDebt($pdo, $customer_id) {
    // Calculate total debt for customer
    $stmt = $pdo->prepare("
        SELECT 
            SUM(GREATEST(quantity * sale_price + COALESCE(debts, 0) - COALESCE(amount_paid, 0) - COALESCE(discount, 0), 0)) as total_debt,
            MAX(sale_date) as last_sale_date
        FROM sales
        WHERE customer_id = ?
    ");
    $stmt->execute([$customer_id]);
    $debt_info = $stmt->fetch();
    
    $total_debt = $debt_info['total_debt'] ?? 0;
    
    // Update or insert debt management record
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
    $stmt->execute([$customer_id, $total_debt, $status]);
}

// Get sales with payment and delivery status
$salesQuery = "
    SELECT 
        s.*,
        p.name as product_name,
        u.username as customer_name,
        u.email as customer_email,
        (s.quantity * s.sale_price) as total_amount,
        COALESCE(s.amount_paid, 0) as amount_paid,
        GREATEST((s.quantity * s.sale_price) + COALESCE(s.debts, 0) - COALESCE(s.amount_paid, 0) - COALESCE(s.discount, 0), 0) as balance_due,
        CASE 
            WHEN s.payment_status = 'pending' AND DATEDIFF(CURDATE(), s.sale_date) > 30 THEN 'overdue'
            ELSE s.payment_status 
        END as current_payment_status
    FROM sales s
    JOIN products p ON s.product_id = p.id
    JOIN users u ON s.customer_id = u.id
    ORDER BY s.sale_date DESC
    LIMIT 50
";
$salesData = $pdo->query($salesQuery)->fetchAll();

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

// Get customers with highest debt
$topDebtors = $pdo->query("
    SELECT 
        debt_totals.customer_id,
        debt_totals.customer_debt as total_debt,
        dm.last_payment_date,
        COALESCE(dm.status, 'active') as status,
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
    LIMIT 10
")->fetchAll();

// Get recent payments (using existing payments table structure)
$recentPayments = $pdo->query("
    SELECT
        pay.*,
        w.name as worker_name
    FROM payments pay
    LEFT JOIN workers w ON pay.worker_id = w.id
    ORDER BY pay.payment_date DESC
    LIMIT 20
")->fetchAll();
?>

<?php include '../includes/header.php'; ?>

<h2>Sales & Debt Monitoring System</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<!-- Summary Dashboard -->
<div class="dashboard">
    <div class="card">
        <h3>Payment Overview</h3>
        <p><strong>Customers with Debt:</strong> <?php echo $debtSummary['total_customers_with_debt'] ?? 0; ?></p>
        <p><strong>Total Outstanding:</strong> <?php echo number_format((float)($debtSummary['total_outstanding_debt'] ?? 0), 2); ?> XAF</p>
        <p><strong>Average Debt:</strong> <?php echo number_format((float)($debtSummary['average_debt'] ?? 0), 2); ?> XAF</p>
    </div>
    
    <div class="card">
        <h3>Quick Actions</h3>
        <a href="#sales-monitoring" class="btn btn-primary">Sales Monitoring</a>
        <a href="#debt-management" class="btn btn-secondary">Debt Management</a>
        <a href="#payment-history" class="btn" style="background-color: #28a745; color: white;">Payment History</a>
    </div>
</div>

<!-- Sales Monitoring Section -->
<div id="sales-monitoring" class="card">
    <h3>Sales Order Monitoring</h3>
    <div class="form-group" style="margin-bottom: 20px;">
        <input type="text" id="salesSearch" placeholder="Search by customer, product, payment status, or delivery status..." style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">
    </div>
    <table class="table" id="salesTable">
        <thead>
            <tr>
                <th>Date</th>
                <th>Customer</th>
                <th>Product</th>
                <th>Qty</th>
                <th>Total Amount</th>
                <th>Amount Paid</th>
                <th>Balance Due</th>
                <th>Payment Status</th>
                <th>Delivery Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($salesData as $sale): ?>
            <tr class="<?php echo $sale['current_payment_status'] == 'overdue' ? 'overdue-row' : ''; ?>">
                <td><?php echo date('Y-m-d', strtotime($sale['sale_date'])); ?></td>
                <td><?php echo htmlspecialchars($sale['customer_name']); ?></td>
                <td><?php echo htmlspecialchars($sale['product_name']); ?></td>
                <td><?php echo $sale['quantity']; ?></td>
                <td><?php echo number_format($sale['total_amount'], 2); ?> XAF</td>
                <td><?php echo number_format($sale['amount_paid'], 2); ?> XAF</td>
                <td><?php echo number_format($sale['balance_due'], 2); ?> XAF</td>
                <td>
                    <span class="status-badge status-<?php echo $sale['current_payment_status']; ?>">
                        <?php echo ucfirst($sale['current_payment_status']); ?>
                    </span>
                </td>
                <td>
                    <span class="status-badge status-<?php echo $sale['delivery_status']; ?>">
                        <?php echo ucfirst($sale['delivery_status']); ?>
                    </span>
                </td>
                <td>
                    <?php if ($sale['balance_due'] > 0): ?>
                        <button onclick="recordPayment(<?php echo $sale['id']; ?>, '<?php echo htmlspecialchars($sale['customer_name']); ?>', <?php echo $sale['balance_due']; ?>)" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;">Pay</button>
                    <?php endif; ?>
                    <button onclick="updateDelivery(<?php echo $sale['id']; ?>, '<?php echo $sale['delivery_status']; ?>', <?php echo $sale['quantity']; ?>)" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px;">Delivery</button>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Debt Management Section -->
<div id="debt-management" class="card">
    <h3>Debt Management</h3>
    <div class="form-group" style="margin-bottom: 20px;">
        <input type="text" id="debtSearch" placeholder="Search customers by name or email..." style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">
    </div>
    <table class="table" id="debtTable">
        <thead>
            <tr>
                <th>Customer</th>
                <th>Email</th>
                <th>Total Debt</th>
                <th>Last Payment</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($topDebtors as $debtor): ?>
            <tr>
                <td><?php echo htmlspecialchars($debtor['customer_name']); ?></td>
                <td><?php echo htmlspecialchars($debtor['customer_email']); ?></td>
                <td><?php echo number_format($debtor['total_debt'], 2); ?> XAF</td>
                <td><?php echo $debtor['last_payment_date'] ? date('Y-m-d', strtotime($debtor['last_payment_date'])) : 'Never'; ?></td>
                <td>
                    <?php $debtStatus = (string) ($debtor['status'] ?? 'active'); ?>
                    <span class="status-badge status-<?php echo htmlspecialchars($debtStatus, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars(ucfirst($debtStatus), ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                </td>
                <td>
                    <button onclick="viewCustomerDebt(<?php echo $debtor['customer_id']; ?>, '<?php echo htmlspecialchars($debtor['customer_name']); ?>')" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px;">View Details</button>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Payment History Section -->
<div id="payment-history" class="card">
    <h3>Recent Payment History</h3>
    <div class="form-group" style="margin-bottom: 20px;">
        <input type="text" id="paymentSearch" placeholder="Search payments by customer, amount, or method..." style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">
    </div>
    <table class="table" id="paymentTable">
        <thead>
            <tr>
                <th>Date</th>
                <th>Amount</th>
                <th>Received By</th>
                <th>Description</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($recentPayments as $payment): ?>
            <tr>
                <td><?php echo date('Y-m-d', strtotime($payment['payment_date'])); ?></td>
                <td><?php echo number_format($payment['amount'], 2); ?> XAF</td>
                <td><?php echo htmlspecialchars($payment['worker_name'] ?? 'System'); ?></td>
                <td><?php echo htmlspecialchars($payment['description'] ?? ''); ?></td>
            </tr>
            <?php endforeach; ?>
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

.status-pending { background-color: #ffc107; color: #000; }
.status-partial { background-color: #fd7e14; color: #fff; }
.status-paid { background-color: #28a745; color: #fff; }
.status-overdue { background-color: #dc3545; color: #fff; }
.status-delivered { background-color: #28a745; color: #fff; }
.status-cancelled { background-color: #6c757d; color: #fff; }
.status-active { background-color: #dc3545; color: #fff; }
.status-settled { background-color: #28a745; color: #fff; }

.overdue-row {
    background-color: #fff5f5;
    border-left: 4px solid #dc3545;
}
</style>

<script>
// Search functionality
document.addEventListener('DOMContentLoaded', function() {
    // Sales search
    const salesSearch = document.getElementById('salesSearch');
    const salesTable = document.getElementById('salesTable');
    
    if (salesSearch && salesTable) {
        salesSearch.addEventListener('keyup', function() {
            searchTable(this.value, salesTable);
        });
    }
    
    // Debt search
    const debtSearch = document.getElementById('debtSearch');
    const debtTable = document.getElementById('debtTable');
    
    if (debtSearch && debtTable) {
        debtSearch.addEventListener('keyup', function() {
            searchTable(this.value, debtTable);
        });
    }
    
    // Payment search
    const paymentSearch = document.getElementById('paymentSearch');
    const paymentTable = document.getElementById('paymentTable');
    
    if (paymentSearch && paymentTable) {
        paymentSearch.addEventListener('keyup', function() {
            searchTable(this.value, paymentTable);
        });
    }
});

function searchTable(searchTerm, table) {
    const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
    searchTerm = searchTerm.toLowerCase();
    
    for (let i = 0; i < rows.length; i++) {
        const row = rows[i];
        const cells = row.getElementsByTagName('td');
        let found = false;
        
        for (let j = 0; j < cells.length; j++) {
            const cellText = cells[j].textContent.toLowerCase();
            if (cellText.includes(searchTerm)) {
                found = true;
                break;
            }
        }
        
        row.style.display = found ? '' : 'none';
    }
}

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
    
    modal.className = 'modal';
    modal.appendChild(content);
    document.body.appendChild(modal);
}

function updateDelivery(saleId, currentStatus, quantity) {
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
        <h3>Update Delivery Status</h3>
        <form method="POST">
            <input type="hidden" name="sale_id" value="${saleId}">
            <div style="margin-bottom: 15px;">
                <label><strong>Current Status:</strong> ${currentStatus}</label>
            </div>
            <div style="margin-bottom: 15px;">
                <label for="delivery_status">New Status:</label>
                <select name="delivery_status" required style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px;">
                    <option value="pending">Pending</option>
                    <option value="delivered">Delivered</option>
                    <option value="cancelled">Cancelled</option>
                </select>
            </div>
            <div style="margin-bottom: 15px;">
                <label for="quantity_delivered">Quantity Delivered:</label>
                <input type="number" name="quantity_delivered" max="${quantity}" value="${quantity}" required 
                       style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px;">
            </div>
            <div style="margin-bottom: 15px;">
                <label for="notes">Notes:</label>
                <textarea name="notes" rows="3" style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px;"></textarea>
            </div>
            <div style="display: flex; gap: 10px;">
                <button type="submit" name="update_delivery" class="btn btn-primary">Update Status</button>
                <button type="button" onclick="this.closest('.modal').remove()" class="btn btn-secondary">Cancel</button>
            </div>
        </form>
    `;
    
    modal.className = 'modal';
    modal.appendChild(content);
    document.body.appendChild(modal);
}

function viewCustomerDebt(customerId, customerName) {
    // This would typically fetch detailed debt information via AJAX
    alert(`Detailed debt information for ${customerName} would be displayed here. This could include:\n- All unpaid orders\n- Payment history\n- Payment plan options\n- Contact information`);
}
</script>

<?php include '../includes/footer.php'; ?>