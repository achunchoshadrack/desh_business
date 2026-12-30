<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';
require_once '../includes/sales_payment_schema.php';
ensureSalesPaymentSchema($pdo);
require_once '../includes/sale_deletion_requests.php';
require_once '../includes/sales_payment_schema.php';
ensureSalesPaymentSchema($pdo);
ensureSaleDeletionRequestsTable($pdo);

$pageTitle = 'Sales Management';

$message = '';
$error = '';
$saleDeletionCsrfToken = $_SESSION['sale_deletion_csrf_token'] ?? bin2hex(random_bytes(32));
$_SESSION['sale_deletion_csrf_token'] = $saleDeletionCsrfToken;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['approve_sale_deletion']) || isset($_POST['reject_sale_deletion']))) {
    $requestId = filter_var($_POST['sale_deletion_request_id'] ?? null, FILTER_VALIDATE_INT);
    $postedCsrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($postedCsrfToken) || !hash_equals($saleDeletionCsrfToken, $postedCsrfToken)) {
        $error = 'Invalid sale deletion review token. Please try again.';
    } elseif (!$requestId) {
        $error = 'Invalid sale deletion request.';
    } else {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT sale_order_id FROM sale_deletion_requests WHERE id = ?');
            $stmt->execute([$requestId]);
            $deletionRequest = $stmt->fetch();
            if (!$deletionRequest) {
                throw new Exception('Sale deletion request not found.');
            }

            $orderSales = [];
            if (isset($_POST['approve_sale_deletion'])) {
                $stmt = $pdo->prepare('SELECT id, product_id, quantity FROM sales WHERE COALESCE(sale_order_id, id) = ? FOR UPDATE');
                $stmt->execute([$deletionRequest['sale_order_id']]);
                $orderSales = $stmt->fetchAll();
                if (!$orderSales) {
                    throw new Exception('Sale order no longer exists.');
                }
            }

            $stmt = $pdo->prepare("SELECT status FROM sale_deletion_requests WHERE id = ? FOR UPDATE");
            $stmt->execute([$requestId]);
            $currentRequest = $stmt->fetch();
            if (!$currentRequest || $currentRequest['status'] !== 'pending') {
                throw new Exception('This sale deletion request has already been reviewed.');
            }

            if (isset($_POST['approve_sale_deletion'])) {
                foreach ($orderSales as $sale) {
                    $stmt = $pdo->prepare('UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?');
                    $stmt->execute([$sale['quantity'], $sale['product_id']]);
                    $stmt = $pdo->prepare('DELETE FROM sales WHERE id = ?');
                    $stmt->execute([$sale['id']]);
                }
                $newStatus = 'approved';
            } else {
                $newStatus = 'rejected';
            }

            $stmt = $pdo->prepare('UPDATE sale_deletion_requests SET status = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP WHERE id = ?');
            $stmt->execute([$newStatus, $_SESSION['user_id'], $requestId]);
            $pdo->commit();
            $message = $newStatus === 'approved'
                ? 'Sale order deleted and stock restored.'
                : 'Sale deletion request rejected. The sale order was not deleted.';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to review sale deletion request: ' . $e->getMessage();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_sale_order'])) {
    $saleOrderId = filter_var($_POST['sale_order_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$saleOrderId) {
        $error = 'Invalid sale order.';
    } else {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id, product_id, quantity FROM sales WHERE COALESCE(sale_order_id, id) = ? FOR UPDATE');
            $stmt->execute([$saleOrderId]);
            $orderSales = $stmt->fetchAll();
            if (!$orderSales) {
                throw new Exception('Sale order not found.');
            }

            foreach ($orderSales as $sale) {
                $stmt = $pdo->prepare('UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?');
                $stmt->execute([$sale['quantity'], $sale['product_id']]);
                $stmt = $pdo->prepare('DELETE FROM sales WHERE id = ?');
                $stmt->execute([$sale['id']]);
            }

            $pdo->commit();
            $message = 'Sale order deleted and stock restored.';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to delete sale order: ' . $e->getMessage();
        }
    }
}

// Pending sale deletion requests are handled before the Recent Sales table.
$pendingSaleDeletionRequests = $pdo->query("
    SELECT r.id, r.sale_order_id, r.requested_at, u.username AS requester,
           COUNT(s.id) AS item_count, COALESCE(SUM(s.quantity), 0) AS quantity
    FROM sale_deletion_requests r
    JOIN users u ON u.id = r.requested_by
    LEFT JOIN sales s ON COALESCE(s.sale_order_id, s.id) = r.sale_order_id
    WHERE r.status = 'pending'
    GROUP BY r.id, r.sale_order_id, r.requested_at, u.username
    ORDER BY r.requested_at ASC
")->fetchAll();

// Get all sales
$sales = $pdo->query("
    SELECT s.*, u.username as customer_name, p.name as product_name
    FROM sales s
    JOIN users u ON s.customer_id = u.id
    JOIN products p ON s.product_id = p.id
    ORDER BY s.id DESC
")->fetchAll();

$saleOrders = [];
foreach ($sales as $sale) {
    $orderId = (int) ($sale['sale_order_id'] ?: $sale['id']);
    $lineTotal = (float) $sale['quantity'] * (float) $sale['sale_price'];
    $amountPaid = (float) ($sale['amount_paid'] ?? 0);
    $qtyReceived = (int) ($sale['qty_received'] ?? 0);
    if ($qtyReceived === 0 && ($sale['delivery_status'] ?? '') === 'delivered') {
        $qtyReceived = (int) $sale['quantity'];
    }
    $qtyReceived = min(max($qtyReceived, 0), (int) $sale['quantity']);
    $amountOwed = max(0, $lineTotal + (float) ($sale['debts'] ?? 0) - $amountPaid - (float) ($sale['discount'] ?? 0));
    $qtyNotReceived = max(0, (int) $sale['quantity'] - $qtyReceived);

    if (!isset($saleOrders[$orderId])) {
        $saleOrders[$orderId] = [
            'id' => $orderId,
            'date' => $sale['sale_date'],
            'customer' => $sale['customer_name'],
            'createdBy' => $sale['created_by_name'] ?? null,
            'products' => [],
            'quantity' => 0,
            'total' => 0,
            'amountPaid' => 0,
            'amountOwed' => 0,
            'completed' => true
        ];
    }

    $saleOrders[$orderId]['products'][] = $sale['product_name'];
    $saleOrders[$orderId]['quantity'] += (int) $sale['quantity'];
    $saleOrders[$orderId]['total'] += $lineTotal;
    $saleOrders[$orderId]['amountPaid'] += $amountPaid;
    $saleOrders[$orderId]['amountOwed'] += $amountOwed;
    $saleOrders[$orderId]['completed'] = $saleOrders[$orderId]['completed']
        && $amountOwed <= 0.009
        && $qtyNotReceived === 0;
}

// Approved orders are also recorded in sales; use paid sales as the income source.
$salesRevenue = $pdo->query("SELECT COALESCE(SUM(amount_paid), 0) FROM sales")->fetchColumn() ?? 0;
$totalRevenue = $salesRevenue;
$outstandingSalesDebt = $pdo->query("SELECT COALESCE(SUM(GREATEST(quantity * sale_price + COALESCE(debts, 0) - COALESCE(amount_paid, 0) - COALESCE(discount, 0), 0)), 0) FROM sales")->fetchColumn() ?? 0;

// Calculate total transactions as sum of order count + sales count
$orderCount = $pdo->query("SELECT COUNT(*) FROM orders WHERE status IN ('processing', 'shipped', 'delivered')")->fetchColumn() ?? 0;
$salesCount = $pdo->query("SELECT COUNT(*) FROM sales")->fetchColumn() ?? 0;
$totalSales = $orderCount + $salesCount;

// Show collected income from recorded sales.
$salesBreakdown = [];

$salesStats = $pdo->query("
    SELECT
        COUNT(*) as sales_count,
        COALESCE(SUM(amount_paid), 0) as total_revenue
    FROM sales
")->fetch();

if ($salesStats && $salesStats['total_revenue'] > 0) {
    $salesBreakdown[] = [
        'source' => 'Sales Payments Received',
        'transaction_count' => $salesStats['sales_count'],
        'revenue' => $salesStats['total_revenue']
    ];
}

// Recent collected sales income (last 30 days).
// cspell:ignore CURDATE
$recentSalesRevenue = $pdo->query("
    SELECT COALESCE(SUM(amount_paid), 0) as revenue, COUNT(*) as count
    FROM sales
    WHERE sale_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
")->fetch();

$recentSales = [
    'revenue' => $recentSalesRevenue['revenue'] ?? 0,
    'count' => $recentSalesRevenue['count'] ?? 0
];

// Get orders
$orders = $pdo->query("
    SELECT o.*, u.username as customer_name
    FROM orders o
    JOIN users u ON o.customer_id = u.id
    ORDER BY o.order_date DESC
    LIMIT 50
")->fetchAll();
?>

<?php include '../includes/header.php'; ?>

<h2>Sales Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="dashboard">
    <div class="card">
        <h3>Sales Summary</h3>
        <p><strong>Total Sales:</strong> <?php echo $totalSales; ?> transactions</p>
        <p><strong>Income Received:</strong> <?php echo number_format($totalRevenue, 2); ?> XAF</p>
        <p><strong>Amount Owed:</strong> <?php echo number_format((float) $outstandingSalesDebt, 2); ?> XAF (<a href="debts.php">View Debts</a>)</p>
        <?php if ($recentSales && $recentSales['revenue'] !== null): ?>
        <p><strong>Last 30 Days:</strong> <?php echo number_format((float)$recentSales['revenue'], 2); ?> XAF (<?php echo $recentSales['count'] ?? 0; ?> sales)</p>
        <?php endif; ?>

        <h4 style="margin-top: 15px; margin-bottom: 8px; font-size: 14px;">Transaction Breakdown:</h4>
        <?php foreach ($salesBreakdown as $breakdown): ?>
        <p style="margin: 2px 0; font-size: 13px; color: #666;">
            <strong><?php echo htmlspecialchars($breakdown['source']); ?>:</strong>
            <?php echo $breakdown['transaction_count']; ?> transactions,
            <?php echo number_format($breakdown['revenue'], 2); ?> XAF
        </p>
        <?php endforeach; ?>

        <small style="color: #666; font-size: 12px; margin-top: 8px; display: block;">
            * Total Transactions = Sum of Order Management transactions + Sum of Individual Sales transactions<br>
            * Income Received = Sum of amount paid on recorded sales; unpaid balances are listed under Debt Management.<br>
            * Last 30 Days = Payments received on sales recorded in the last 30 days.
        </small>
    </div>
</div>

<div class="card">
    <h3>Sale Deletion Requests</h3>
    <table class="table">
        <thead>
            <tr>
                <th>Order #</th>
                <th>Requested By</th>
                <th>Requested At</th>
                <th>Items</th>
                <th>Quantity</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($pendingSaleDeletionRequests as $request): ?>
            <tr>
                <td><?php echo (int) $request['sale_order_id']; ?></td>
                <td><?php echo htmlspecialchars($request['requester']); ?></td>
                <td><?php echo htmlspecialchars($request['requested_at']); ?></td>
                <td><?php echo (int) $request['item_count']; ?></td>
                <td><?php echo (int) $request['quantity']; ?></td>
                <td>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="sale_deletion_request_id" value="<?php echo (int) $request['id']; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($saleDeletionCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                        <button type="submit" name="approve_sale_deletion" class="btn btn-success" onclick="return confirm('Approve deletion of this sale order and restore its stock?')">Approve</button>
                        <button type="submit" name="reject_sale_deletion" class="btn btn-danger" onclick="return confirm('Reject this sale deletion request? The sale will remain.')">Reject</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($pendingSaleDeletionRequests)): ?>
            <tr><td colspan="6" style="text-align: center; color: #666;">No pending sale deletion requests</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- Orders Management -->
<div class="card">
    <h3>Order Management</h3>
    <table class="table">
        <thead>
            <tr>
                <th>Order ID</th>
                <th>Customer</th>
                <th>Total Amount</th>
                <th>Status</th>
                <th>Date</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($orders as $order): ?>
            <tr>
                <td><?php echo $order['id']; ?></td>
                <td><?php echo htmlspecialchars($order['customer_name']); ?></td>
                <td><?php echo number_format((float)($order['total_amount'] ?? 0), 2); ?> XAF</td>
                <td><?php echo ucfirst($order['status']); ?></td>
                <td><?php echo date('Y-m-d', strtotime($order['order_date'])); ?></td>
                <td>
                    <button onclick="viewOrderDetails(<?php echo $order['id']; ?>)" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;">View</button>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="delete_order_id" value="<?php echo $order['id']; ?>">
                        <button type="submit" name="delete_order" class="btn btn-danger" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;" onclick="return confirm('Are you sure you want to delete this order? This will restore product stock.')">Delete</button>
                    </form>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="order_id" value="<?php echo $order['id']; ?>">
                        <select name="new_status" onchange="this.form.submit()" style="font-size: 12px; padding: 2px;">
                            <option value="">Change Status</option>
                            <option value="pending">Pending</option>
                            <option value="processing">Processing</option>
                            <option value="shipped">Shipped</option>
                            <option value="delivered">Delivered</option>
                            <option value="cancelled">Cancelled</option>
                        </select>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Recent Sales -->
<div class="card">
    <h3>Recent Sales</h3>
    <table class="table">
        <thead>
            <tr>
                <th>Order #</th>
                <th>Date</th>
                <th>Customer</th>
                <th>Created By</th>
                <th>Products</th>
                <th>Qty</th>
                <th>Order Total</th>
                <th>Amount Paid</th>
                <th>Amount Owed</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($saleOrders as $saleOrder): ?>
            <tr>
                <td><?php echo $saleOrder['id']; ?></td>
                <td><?php echo date('Y-m-d', strtotime($saleOrder['date'])); ?></td>
                <td><?php echo htmlspecialchars($saleOrder['customer']); ?></td>
                <td><?php echo htmlspecialchars($saleOrder['createdBy'] ?? 'Unknown'); ?></td>
                <td><?php echo htmlspecialchars(implode(', ', $saleOrder['products'])); ?></td>
                <td><?php echo $saleOrder['quantity']; ?></td>
                <td><?php echo number_format($saleOrder['total'], 2); ?> XAF</td>
                <td><?php echo number_format($saleOrder['amountPaid'], 2); ?> XAF</td>
                <td><?php echo number_format($saleOrder['amountOwed'], 2); ?> XAF</td>
                <td>
                    <a href="record_sales.php?edit_order=<?php echo $saleOrder['id']; ?>" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;"><?php echo $saleOrder['completed'] ? 'View' : 'Edit'; ?></a>
                    <a href="../generate_receipt.php?sale_id=<?php echo $saleOrder['id']; ?>&preview=1" target="_blank" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;">Receipt</a>
                    <a href="../generate_receipt.php?sale_id=<?php echo $saleOrder['id']; ?>" target="_blank" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;">Download PDF</a>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="sale_order_id" value="<?php echo $saleOrder['id']; ?>">
                        <button type="submit" name="delete_sale_order" class="btn btn-danger" style="font-size: 12px; padding: 4px 8px;" onclick="return confirm('Delete this entire sale order? This will restore stock for every product.')">Delete</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($saleOrders)): ?>
            <tr><td colspan="10" style="text-align: center; color: #666;">No sales recorded</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php
// Handle sale deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_sale'])) {
    $sale_id = intval($_POST['delete_sale_id']);
    $product_id = intval($_POST['product_id']);
    $quantity = intval($_POST['quantity']);

    if ($sale_id && $product_id && $quantity > 0) {
        $pdo->beginTransaction();
        try {
            // Check if sale exists
            $stmt = $pdo->prepare("SELECT * FROM sales WHERE id = ?");
            $stmt->execute([$sale_id]);
            $sale = $stmt->fetch();

            if ($sale) {
                // Delete the sale record
                $stmt = $pdo->prepare("DELETE FROM sales WHERE id = ?");
                $stmt->execute([$sale_id]);

                // Restore product stock
                $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?");
                $stmt->execute([$quantity, $product_id]);

                $pdo->commit();
                $message = 'Sale record deleted successfully! Product stock has been restored.';
            } else {
                $error = 'Sale record not found.';
            }
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Failed to delete sale record: ' . $e->getMessage();
        }
    } else {
        $error = 'Invalid sale deletion request.';
    }
}

// Handle order deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_order'])) {
    $order_id = intval($_POST['delete_order_id']);

    if ($order_id) {
        $pdo->beginTransaction();
        try {
            // Get order items to restore stock
            $stmt = $pdo->prepare("SELECT product_id, quantity FROM order_items WHERE order_id = ?");
            $stmt->execute([$order_id]);
            $orderItems = $stmt->fetchAll();

            // Restore product stock
            foreach ($orderItems as $item) {
                $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?");
                $stmt->execute([$item['quantity'], $item['product_id']]);
            }

            // Delete order items
            $stmt = $pdo->prepare("DELETE FROM order_items WHERE order_id = ?");
            $stmt->execute([$order_id]);

            // Delete the order
            $stmt = $pdo->prepare("DELETE FROM orders WHERE id = ?");
            $stmt->execute([$order_id]);

            $pdo->commit();
            $message = 'Order deleted successfully! Product stock has been restored.';
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Failed to delete order: ' . $e->getMessage();
        }
    } else {
        $error = 'Invalid order ID.';
    }
}

// Handle order status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['order_id']) && isset($_POST['new_status'])) {
    $order_id = intval($_POST['order_id']);
    $new_status = $_POST['new_status'];

    $valid_statuses = ['pending', 'processing', 'shipped', 'delivered', 'cancelled'];
    if (in_array($new_status, $valid_statuses)) {
        $stmt = $pdo->prepare("UPDATE orders SET status = ? WHERE id = ?");
        $stmt->execute([$new_status, $order_id]);
        $message = 'Order status updated successfully!';
    }
}
?>

<script>
function viewOrderDetails(orderId) {
    // Get order details from the table
    const table = document.querySelector('.table');
    const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
    let orderDetails = null;

    for (let i = 0; i < rows.length; i++) {
        const row = rows[i];
        const viewButton = row.querySelector(`button[onclick*="viewOrderDetails(${orderId})"]`);
        if (viewButton) {
            const cells = row.getElementsByTagName('td');
            orderDetails = {
                id: cells[0].textContent,
                customer: cells[1].textContent,
                total: cells[2].textContent,
                status: cells[3].textContent,
                date: cells[4].textContent
            };
            break;
        }
    }

    if (orderDetails) {
        // Fetch order items via AJAX or use PHP to get them
        // For simplicity, we'll create a basic modal and note that items would be fetched
        const modal = document.createElement('div');
        modal.style.cssText = `
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0,0,0,0.5); display: flex; justify-content: center;
            align-items: center; z-index: 1000;
        `;

        const content = document.createElement('div');
        content.style.cssText = `
            background: white; padding: 20px; border-radius: 8px;
            max-width: 600px; width: 90%; max-height: 80%; overflow-y: auto;
        `;

        content.innerHTML = `
            <h3>Order Details</h3>
            <p><strong>Order ID:</strong> ${orderDetails.id}</p>
            <p><strong>Customer:</strong> ${orderDetails.customer}</p>
            <p><strong>Total Amount:</strong> ${orderDetails.total}</p>
            <p><strong>Status:</strong> ${orderDetails.status}</p>
            <p><strong>Order Date:</strong> ${orderDetails.date}</p>
            <p><em>Note: Order items details would be displayed here (requires additional implementation)</em></p>
            <button onclick="this.closest('.modal').remove()" class="btn btn-primary" style="margin-top: 15px;">Close</button>
        `;

        modal.className = 'modal';
        modal.appendChild(content);
        document.body.appendChild(modal);

        // Close modal when clicking outside
        modal.addEventListener('click', function(e) {
            if (e.target === modal) {
                modal.remove();
            }
        });
    } else {
        alert('Order details not found.');
    }
}

function viewSaleDetails(saleId) {
    // Find the sale row to get details
    const table = document.querySelector('.table');
    const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
    let saleDetails = null;

    for (let i = 0; i < rows.length; i++) {
        const row = rows[i];
        const viewButton = row.querySelector(`button[onclick*="viewSaleDetails(${saleId})"]`);
        if (viewButton) {
            const cells = row.getElementsByTagName('td');
            saleDetails = {
                id: cells[0].textContent,
                customer: cells[1].textContent,
                product: cells[2].textContent,
                quantity: cells[3].textContent,
                price: cells[4].textContent,
                total: cells[5].textContent,
                date: cells[6].textContent
            };
            break;
        }
    }

    if (saleDetails) {
        const modal = document.createElement('div');
        modal.style.cssText = `
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0,0,0,0.5); display: flex; justify-content: center;
            align-items: center; z-index: 1000;
        `;

        const content = document.createElement('div');
        content.style.cssText = `
            background: white; padding: 20px; border-radius: 8px;
            max-width: 500px; width: 90%; max-height: 80%; overflow-y: auto;
        `;

        content.innerHTML = `
            <h3>Sale Details</h3>
            <p><strong>Sale ID:</strong> ${saleDetails.id}</p>
            <p><strong>Customer:</strong> ${saleDetails.customer}</p>
            <p><strong>Product:</strong> ${saleDetails.product}</p>
            <p><strong>Quantity:</strong> ${saleDetails.quantity}</p>
            <p><strong>Unit Price:</strong> ${saleDetails.price}</p>
            <p><strong>Total Amount:</strong> ${saleDetails.total}</p>
            <p><strong>Sale Date:</strong> ${saleDetails.date}</p>
            <button onclick="this.closest('.modal').remove()" class="btn btn-primary" style="margin-top: 15px;">Close</button>
        `;

        modal.className = 'modal';
        modal.appendChild(content);
        document.body.appendChild(modal);

        // Close modal when clicking outside
        modal.addEventListener('click', function(e) {
            if (e.target === modal) {
                modal.remove();
            }
        });
    } else {
        alert('Sale details not found.');
    }
}
</script>

<?php include '../includes/footer.php'; ?>