<?php
require_once '../includes/auth.php';
requireRole('worker');
require_once '../includes/db_connect.php';
require_once '../includes/company_helper.php';
require_once '../includes/customer_account_helper.php';
require_once '../includes/action_audit.php';
require_once '../includes/sales_payment_schema.php';
require_once '../includes/expense_schema.php';
ensureCustomerEmailIsOptional($pdo);
ensureSalesPaymentSchema($pdo);
ensureExpenseSchema($pdo);
$company = getCompanyInfo($pdo);

$pageTitle = ($company['company_name'] ?: 'Worker') . ' Dashboard';

$user = getCurrentUser();

// Get worker info
$worker = $pdo->prepare("SELECT w.* FROM workers w WHERE w.user_id = ?");
$worker->execute([$user['id']]);
$worker = $worker->fetch();

// Handle order payment approval
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_payment'])) {
    $order_id = intval($_POST['order_id']);

    if ($order_id) {
        $pdo->beginTransaction();
        try {
            // Get order details and items
            $stmt = $pdo->prepare("SELECT * FROM orders WHERE id = ?");
            $stmt->execute([$order_id]);
            $order = $stmt->fetch();

            if (!$order) {
                throw new Exception('Order not found.');
            }

            // Get order items
            $stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ?");
            $stmt->execute([$order_id]);
            $orderItems = $stmt->fetchAll();

            if (empty($orderItems)) {
                throw new Exception('No items found in order.');
            }

            // Create sales records for each order item
            $saleOrderId = null;
            foreach ($orderItems as $item) {
                $stmt = $pdo->prepare("INSERT INTO sales (customer_id, product_id, quantity, sale_price, sale_date, payment_status, amount_paid, delivery_status, due_date, created_by_name) VALUES (?, ?, ?, ?, CURDATE(), 'paid', ?, 'pending', DATE_ADD(CURDATE(), INTERVAL 30 DAY), ?)");
                $stmt->execute([
                    $order['customer_id'],
                    $item['product_id'],
                    $item['quantity'],
                    $item['price'],
                    $item['quantity'] * $item['price'], // amount_paid = full amount since payment is approved
                    $user['username']
                ]);

                $sale_id = $pdo->lastInsertId();
                if ($saleOrderId === null) {
                    $saleOrderId = (int) $sale_id;
                }
                $stmt = $pdo->prepare('UPDATE sales SET sale_order_id = ? WHERE id = ?');
                $stmt->execute([$saleOrderId, $sale_id]);

                // Note: Payment records are not created here as salary payments are managed separately
                // Only sales records are created for tracking and inventory purposes

                // Record delivery tracking
                $stmt = $pdo->prepare("INSERT INTO order_tracking (sale_id, status, quantity_delivered, delivery_date, worker_id, notes) VALUES (?, 'pending', 0, CURDATE(), ?, 'Payment approved, awaiting delivery')");
                $stmt->execute([$sale_id, $_SESSION['user_id']]);
            }

            // Update order status to processing (payment approved)
            $stmt = $pdo->prepare("UPDATE orders SET status = 'processing' WHERE id = ?");
            $stmt->execute([$order_id]);

            // Update debt management for the customer
            updateCustomerDebt($pdo, $order['customer_id']);

            $pdo->commit();
            $message = 'Payment approved successfully! Order items added to sales monitoring.';
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Failed to approve payment: ' . $e->getMessage();
        }
    } else {
        $error = 'Invalid order ID.';
    }
}

// Handle order delivery
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_delivered'])) {
    $order_id = intval($_POST['order_id']);

    if ($order_id) {
        $pdo->beginTransaction();
        try {
            // Get order items to update corresponding sales records
            $stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ?");
            $stmt->execute([$order_id]);
            $orderItems = $stmt->fetchAll();
            if (empty($orderItems)) {
                throw new Exception('No items found in order.');
            }

            // Update delivery status for all sales records related to this order
            foreach ($orderItems as $item) {
                // Find the sales record for this order item (most recent unpaid sale for this customer/product)
                $stmt = $pdo->prepare("
                    SELECT s.id FROM sales s
                    WHERE s.customer_id = (SELECT customer_id FROM orders WHERE id = ?)
                    AND s.product_id = ?
                    AND s.quantity = ?
                    AND s.sale_price = ?
                    AND s.delivery_status != 'delivered'
                    ORDER BY s.sale_date DESC
                    LIMIT 1
                ");
                $stmt->execute([$order_id, $item['product_id'], $item['quantity'], $item['price']]);
                $sale = $stmt->fetch();

                if (!$sale) {
                    throw new Exception('A sale record could not be found for every product in this order.');
                }

                // Update sale delivery status
                $stmt = $pdo->prepare("UPDATE sales SET delivery_status = 'delivered' WHERE id = ?");
                $stmt->execute([$sale['id']]);

                // Update delivery tracking
                $stmt = $pdo->prepare("INSERT INTO order_tracking (sale_id, status, quantity_delivered, delivery_date, worker_id, notes) VALUES (?, 'delivered', ?, NOW(), ?, 'Order delivery completed')");
                $stmt->execute([$sale['id'], $item['quantity'], $_SESSION['user_id']]);
            }

            // Update order status to delivered
            $stmt = $pdo->prepare("UPDATE orders SET status = 'delivered' WHERE id = ?");
            $stmt->execute([$order_id]);

            // Deduct products from inventory (only if not already deducted)
            $stmt = $pdo->prepare("
                UPDATE products p
                JOIN order_items oi ON p.id = oi.product_id
                SET p.stock_quantity = p.stock_quantity - oi.quantity
                WHERE oi.order_id = ?
            ");
            $stmt->execute([$order_id]);

            $pdo->commit();
            $message = 'Order marked as delivered! Sales records updated and inventory adjusted.';
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Failed to mark as delivered: ' . $e->getMessage();
        }
    } else {
        $error = 'Invalid order ID.';
    }
}

$message = '';
$error = '';

// Handle worker expense addition
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_worker_expense'])) {
    $description = trim($_POST['expense_description']);
    $paidTo = trim($_POST['expense_paid_to'] ?? '');
    $amount = floatval($_POST['expense_amount']);
    $category = trim($_POST['expense_category']);
    $expense_date = $_POST['expense_date'];

    if ($description && $paidTo && $amount > 0 && $category && $expense_date) {
        $stmt = $pdo->prepare("INSERT INTO expenses (description, amount, category, expense_date, created_by, paid_to) VALUES (?, ?, ?, ?, ?, ?)");
        if ($stmt->execute([$description, $amount, $category, $expense_date, $_SESSION['user_id'], $paidTo])) {
            $message = 'Expense added successfully!';
        } else {
            $error = 'Failed to add expense.';
        }
    } else {
        $error = 'Please fill in all fields with valid data, including the receiver name.';
    }
}

// Handle sale refund
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['refund_sale'])) {
    $sale_id = intval($_POST['sale_id']);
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
                $message = 'Sale refunded successfully! Stock has been restored.';
            } else {
                $error = 'Sale record not found.';
            }
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Failed to process refund: ' . $e->getMessage();
        }
    } else {
        $error = 'Invalid refund request.';
    }
}

// Handle sale editing
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_sale'])) {
    $sale_id = intval($_POST['sale_id']);
    $new_quantity = intval($_POST['new_quantity']);
    $new_price = floatval($_POST['new_price']);
    $new_qty_received = filter_var($_POST['new_qty_received'] ?? null, FILTER_VALIDATE_INT);
    $new_amount_paid = filter_var($_POST['new_amount_paid'] ?? null, FILTER_VALIDATE_FLOAT);
    
    if ($sale_id && $new_quantity > 0 && $new_price > 0 && $new_qty_received !== false &&
        $new_qty_received >= 0 && $new_amount_paid !== false && $new_amount_paid >= 0) {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM sales WHERE id = ? FOR UPDATE");
            $stmt->execute([$sale_id]);
            $currentSale = $stmt->fetch();
            
            if (!$currentSale) {
                throw new Exception('Sale record not found.');
            }

            $product_id = (int) $currentSale['product_id'];
            $quantityDifference = $new_quantity - (int) $currentSale['quantity'];
            $stmt = $pdo->prepare("SELECT stock_quantity FROM products WHERE id = ? FOR UPDATE");
            $stmt->execute([$product_id]);
            $product = $stmt->fetch();

            if (!$product) {
                throw new Exception('Product not found.');
            }
            if ($quantityDifference > (int) $product['stock_quantity']) {
                throw new Exception('Insufficient stock for the requested quantity change.');
            }

            if ($new_qty_received > $new_quantity) {
                throw new Exception('Quantity received cannot exceed the sale quantity.');
            }

            $newTotal = $new_quantity * $new_price;
            $amountPaid = (float) $new_amount_paid;
            $discount = (float) ($sale['discount'] ?? 0);
            $debts = (float) ($sale['debts'] ?? 0);
            if ($amountPaid + $discount > $newTotal + $debts) {
                throw new Exception('Amount paid plus Discount cannot exceed Debts plus the new sale total.');
            }

            $qtyReceived = (int) $new_qty_received;
            $qtyNotReceived = $new_quantity - $qtyReceived;
            $amountOwed = max(0, $newTotal + $debts - $amountPaid - $discount);
            $paymentStatus = $amountOwed <= 0.009 ? 'paid' : ($amountPaid > 0 ? 'partial' : 'pending');
            $deliveryStatus = $qtyNotReceived === 0 ? 'delivered' : 'pending';

            $stmt = $pdo->prepare("
                UPDATE sales
                SET quantity = ?, sale_price = ?, qty_received = ?, qty_not_received = ?,
                    amount_paid = ?, amount_owed = ?, payment_status = ?, delivery_status = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $new_quantity,
                $new_price,
                $qtyReceived,
                $qtyNotReceived,
                $amountPaid,
                $amountOwed,
                $paymentStatus,
                $deliveryStatus,
                $sale_id
            ]);

            $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?");
            $stmt->execute([$quantityDifference, $product_id]);

            updateCustomerDebt($pdo, (int) $currentSale['customer_id']);
            $pdo->commit();
            $message = 'Sale updated successfully!';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to update sale: ' . $e->getMessage();
        }
    } else {
        $error = 'Invalid edit request.';
    }
}

// Handle sale recording
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_sale'])) {
    $customer_name = trim($_POST['customer_name']);
    $sale_date = $_POST['sale_date'];
    $products = $_POST['products'] ?? [];
    $quantities = $_POST['quantities'] ?? [];
    $prices = $_POST['prices'] ?? [];
    $qty_received = $_POST['qty_received'] ?? [];
    $amount_paid = $_POST['amount_paid'] ?? [];
    $debts = $_POST['debts'] ?? [];

    if (empty($products) || empty($customer_name)) {
        $error = 'Please enter customer name and add at least one product.';
    } else {
        // Validate all products and quantities
        $validProducts = [];
        $totalAmount = 0;

        for ($i = 0; $i < count($products); $i++) {
            $product_id = intval($products[$i]);
            $quantity = intval($quantities[$i]);
            $price = floatval($prices[$i]);
            $qr = isset($qty_received[$i]) && $qty_received[$i] !== '' ? intval($qty_received[$i]) : 0;
            if ($qr < 0) $qr = 0;
            if ($qr > $quantity) $qr = $quantity;
            $ap = isset($amount_paid[$i]) && $amount_paid[$i] !== '' ? floatval($amount_paid[$i]) : 0;
            if ($ap < 0) $ap = 0;
            $debt = isset($debts[$i]) && $debts[$i] !== '' ? floatval($debts[$i]) : 0;
            if ($debt < 0) $debt = 0;

            if ($product_id > 0 && $quantity > 0 && $price > 0) {
                // Get product info
                $product = $pdo->prepare("SELECT * FROM products WHERE id = ?");
                $product->execute([$product_id]);
                $product = $product->fetch();

                if ($product && $quantity <= $product['stock_quantity']) {
                    $lineTotal = $quantity * $price;
                    if ($ap > $lineTotal + $debt + 0.01) {
                        $error = 'Amount paid must be between 0 and Debts plus the row total.';
                        break;
                    }
                    $qnr = $quantity - $qr;
                    if ($qnr < 0) $qnr = 0;
                    $ao = $debt + $lineTotal - $ap;
                    if ($ao < 0) $ao = 0;
                    $validProducts[] = [
                        'id' => $product_id,
                        'quantity' => $quantity,
                        'price' => $price,
                        'qty_received' => $qr,
                        'qty_not_received' => $qnr,
                        'amount_paid' => $ap,
                        'debts' => $debt,
                        'amount_owed' => $ao,
                        'stock' => $product['stock_quantity']
                    ];
                    $totalAmount += $lineTotal;
                } else {
                    $error = 'Invalid product or insufficient stock for: ' . ($product ? $product['name'] : 'Unknown product');
                    break;
                }
            }
        }

        if (empty($error) && !empty($validProducts)) {
            $pdo->beginTransaction();
            try {
                // Create or get customer user (simplified - using customer name as identifier)
                $stmt = $pdo->prepare("INSERT IGNORE INTO users (username, password, email, role) VALUES (?, ?, NULL, 'customer')");
                $hashedPass = password_hash('temp123', PASSWORD_DEFAULT); // Temporary password
                $stmt->execute([$customer_name, $hashedPass]);
                $customer_id = $pdo->lastInsertId();

                if ($customer_id == 0) {
                    // Customer already exists, get their ID
                    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
                    $stmt->execute([$customer_name]);
                    $customer_id = $stmt->fetch()['id'];
                }

                // Record each product sale with payment tracking
                $saleOrderId = null;
                foreach ($validProducts as $item) {
                    $total_amount = $item['quantity'] * $item['price'];
                    
                    // Insert sale with payment tracking fields
                    $stmt = $pdo->prepare("INSERT INTO sales (customer_id, product_id, quantity, sale_price, sale_date, qty_received, qty_not_received, amount_paid, debts, amount_owed, payment_status, delivery_status, due_date, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(?, INTERVAL 30 DAY), ?)");
                    $qr = isset($item['qty_received']) ? intval($item['qty_received']) : 0;
                    $qnr = isset($item['qty_not_received']) ? intval($item['qty_not_received']) : max(0, $item['quantity'] - $qr);
                    $ap = isset($item['amount_paid']) ? floatval($item['amount_paid']) : $total_amount;
                    $debt = isset($item['debts']) ? floatval($item['debts']) : 0;
                    $ao = isset($item['amount_owed']) ? floatval($item['amount_owed']) : max(0, $total_amount - $ap);
                    $ps = $ao <= 0.009 ? 'paid' : ($ap > 0 ? 'partial' : 'pending');
                    $ds = $qnr === 0 ? 'delivered' : 'pending';
                    $stmt->execute([$customer_id, $item['id'], $item['quantity'], $item['price'], $sale_date, $qr, $qnr, $ap, $debt, $ao, $ps, $ds, $sale_date, $user['username']]);
                    
                    $sale_id = $pdo->lastInsertId();
                    if ($saleOrderId === null) {
                        $saleOrderId = (int) $sale_id;
                    }
                    $stmt = $pdo->prepare('UPDATE sales SET sale_order_id = ? WHERE id = ?');
                    $stmt->execute([$saleOrderId, $sale_id]);
                    
                    // Record delivery tracking
                    $stmt = $pdo->prepare("INSERT INTO order_tracking (sale_id, status, quantity_delivered, delivery_date, worker_id, notes) VALUES (?, ?, ?, NOW(), ?, ?)");
                    $stmt->execute([$sale_id, $ds, $qr, $_SESSION['user_id'], ($ds === 'delivered') ? 'Immediate delivery - cash sale' : 'Pending delivery']);

                    // Update product stock
                    $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?");
                    $stmt->execute([$item['quantity'], $item['id']]);
                }

                $pdo->commit();
                recordAction($pdo, 'Recorded sale', 'sale_order', $saleOrderId ? (int) $saleOrderId : null, 'Customer: ' . $customer_name . ', total: ' . number_format($totalAmount, 2) . ' XAF');
                $message = 'Sale recorded successfully! Total: ' . number_format($totalAmount, 2) . ' XAF';
            } catch (Exception $e) {
                $pdo->rollBack();
                $error = 'Failed to record sale: ' . $e->getMessage();
            }
        }
    }
}

// Get available products
$products = $pdo->query("SELECT * FROM products WHERE stock_quantity > 0 ORDER BY name")->fetchAll();

// Get the latest sale orders, retaining all product rows for each order.
$recentSales = $pdo->query("
    SELECT s.*, p.name as product_name, p.stock_quantity, u.username as customer_name,
           COALESCE(s.sale_order_id, s.id) AS sale_order_key
    FROM sales s
    JOIN products p ON s.product_id = p.id
    JOIN users u ON s.customer_id = u.id
    JOIN (
        SELECT order_key, MAX(id) AS latest_id
        FROM (
            SELECT id, COALESCE(sale_order_id, id) AS order_key
            FROM sales
        ) sale_keys
        GROUP BY order_key
        ORDER BY latest_id DESC
        LIMIT 10
    ) recent_orders ON recent_orders.order_key = COALESCE(s.sale_order_id, s.id)
    ORDER BY recent_orders.latest_id DESC, s.id DESC
")->fetchAll();

$recentSaleOrders = [];
foreach ($recentSales as $sale) {
    $orderKey = (int) $sale['sale_order_key'];
    $lineTotal = (float) $sale['quantity'] * (float) $sale['sale_price'];
    $amountPaid = (float) ($sale['amount_paid'] ?? 0);
    $lineOwed = max(
        0,
        $lineTotal + (float) ($sale['debts'] ?? 0) - $amountPaid - (float) ($sale['discount'] ?? 0)
    );
    $qtyReceived = (int) ($sale['qty_received'] ?? 0);
    if ($qtyReceived === 0 && ($sale['delivery_status'] ?? '') === 'delivered') {
        $qtyReceived = (int) $sale['quantity'];
    }
    $qtyNotReceived = max(0, (int) $sale['quantity'] - min($qtyReceived, (int) $sale['quantity']));
    if (!isset($recentSaleOrders[$orderKey])) {
        $recentSaleOrders[$orderKey] = [
            'id' => $orderKey,
            'date' => $sale['sale_date'],
            'customer' => $sale['customer_name'],
            'createdBy' => $sale['created_by_name'] ?? null,
            'products' => [],
            'quantity' => 0,
            'total' => 0,
            'amountPaid' => 0,
            'amountOwed' => 0,
            'qtyNotReceived' => 0,
            'completed' => true
        ];
    }
    $recentSaleOrders[$orderKey]['products'][] = $sale['product_name'];
    $recentSaleOrders[$orderKey]['quantity'] += (int) $sale['quantity'];
    $recentSaleOrders[$orderKey]['total'] += $lineTotal;
    $recentSaleOrders[$orderKey]['amountPaid'] += $amountPaid;
    $recentSaleOrders[$orderKey]['amountOwed'] += $lineOwed;
    $recentSaleOrders[$orderKey]['qtyNotReceived'] += $qtyNotReceived;
    $recentSaleOrders[$orderKey]['completed'] = $recentSaleOrders[$orderKey]['completed'] && $lineOwed <= 0.009 && $qtyNotReceived === 0;
}
// Approved orders are also recorded in sales; count collected payments once.
$salesRevenue = $pdo->query("SELECT COALESCE(SUM(amount_paid), 0) FROM sales")->fetchColumn() ?? 0;
$totalRevenue = $salesRevenue;

// Calculate total transactions as sum of order count + sales count
$orderCount = $pdo->query("SELECT COUNT(*) FROM orders WHERE status IN ('processing', 'shipped', 'delivered')")->fetchColumn() ?? 0;
$salesCount = $pdo->query("SELECT COUNT(*) FROM sales")->fetchColumn() ?? 0;
$totalSales = $orderCount + $salesCount;

// Create workerSales array for compatibility
$workerSales = [
    'total_sales' => $totalSales,
    'total_revenue' => $totalRevenue
];

// Get pending customer orders for payment approval and delivery
$pendingOrders = $pdo->query("
    SELECT o.*, u.username as customer_name, u.email as customer_email
    FROM orders o
    JOIN users u ON o.customer_id = u.id
    WHERE o.status IN ('pending', 'processing', 'shipped')
    ORDER BY o.order_date DESC
    LIMIT 20
")->fetchAll();

// Get order items for each pending order
$orderItems = [];
foreach ($pendingOrders as $order) {
    $stmt = $pdo->prepare("
        SELECT oi.*, p.name as product_name, p.stock_quantity
        FROM order_items oi
        JOIN products p ON oi.product_id = p.id
        WHERE oi.order_id = ?
    ");
    $stmt->execute([$order['id']]);
    $orderItems[$order['id']] = $stmt->fetchAll();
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
?>

<?php include '../includes/header.php'; ?>

<h2>Welcome, <?php echo htmlspecialchars($worker['name']); ?>!</h2>
<p><strong>Position:</strong> <?php echo htmlspecialchars($worker['position']); ?></p>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="dashboard">
    <div class="card">
        <h3>Sales Summary</h3>
        <p><strong>Total Sales:</strong> <?php echo $workerSales['total_sales'] ?? 0; ?> transactions</p>
        <p><strong>Total Revenue:</strong> <?php echo number_format((float)($workerSales['total_revenue'] ?? 0), 2); ?> XAF</p>
        <?php
        // Recent income uses paid amounts recorded on sales.
        $recentSalesRevenue = $pdo->query("
            SELECT COALESCE(SUM(amount_paid), 0) as revenue, COUNT(*) as count
            FROM sales
            WHERE sale_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        ")->fetch();

        $recentRevenue = $recentSalesRevenue['revenue'] ?? 0;
        $recentCount = $recentSalesRevenue['count'] ?? 0;

        if ($recentRevenue > 0):
        ?>
        <p><strong>Last 30 Days:</strong> <?php echo number_format((float)$recentRevenue, 2); ?> XAF (<?php echo $recentCount; ?> transactions)</p>
        <?php endif; ?>
        <small style="color: #666; font-size: 12px;">* Total Transactions = Sum of Order Management transactions + Sum of Individual Sales transactions<br>* Total Revenue = Sum of Order Management totals + Sum of Individual Sales totals</small>
    </div>

    <div class="card">
        <h3>Quick Actions</h3>
        <a href="#record-sale" class="btn btn-primary">Record New Sale</a>
        <a href="#pending-orders" class="btn" style="background-color: #17a2b8; color: white;">Pending Orders</a>
        <a href="#inventory" class="btn" style="background-color: #28a745; color: white;">Check Inventory</a>
        <a href="#recent-sales" class="btn btn-secondary">View Recent Sales</a>
        <a href="#expenses" class="btn" style="background-color: #dc3545; color: white;">Manage Expenses</a>
    </div>
</div>

<!-- Order Management -->
<div id="pending-orders" class="card">
    <h3>Order Management</h3>
    <p>Manage customer orders, approve payments, and track deliveries</p>

    <?php
    // Get all orders for comprehensive management
    $allOrders = $pdo->query("
        SELECT o.*, u.username as customer_name, u.email as customer_email
        FROM orders o
        JOIN users u ON o.customer_id = u.id
        ORDER BY o.order_date DESC
        LIMIT 50
    ")->fetchAll();
    ?>

    <?php if (empty($allOrders)): ?>
        <p style="text-align: center; color: #666; padding: 20px;">No orders found.</p>
    <?php else: ?>
        <div class="form-group" style="margin-bottom: 20px;">
            <input type="text" id="ordersSearch" placeholder="Search orders by customer, status, or order ID..." style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">
        </div>

        <table class="table" id="ordersTable">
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
                <?php foreach ($allOrders as $order): ?>
                <tr>
                    <td><?php echo $order['id']; ?></td>
                    <td><?php echo htmlspecialchars($order['customer_name']); ?><br><small style="color: #666;"><?php echo htmlspecialchars($order['customer_email']); ?></small></td>
                    <td><?php echo number_format((float)($order['total_amount'] ?? 0), 2); ?> XAF</td>
                    <td><span class="status-badge status-<?php echo $order['status']; ?>"><?php echo ucfirst($order['status']); ?></span></td>
                    <td><?php echo date('Y-m-d', strtotime($order['order_date'])); ?></td>
                    <td>
                        <?php if ($order['status'] === 'pending'): ?>
                            <form method="POST" action="" style="display: inline;">
                                <input type="hidden" name="order_id" value="<?php echo $order['id']; ?>">
                                <button type="submit" name="approve_payment" class="btn btn-success" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;" onclick="return confirm('Approve payment for this order?')">Approve Payment</button>
                            </form>
                        <?php elseif ($order['status'] === 'processing'): ?>
                            <form method="POST" action="" style="display: inline;">
                                <input type="hidden" name="order_id" value="<?php echo $order['id']; ?>">
                                <button type="submit" name="mark_delivered" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;" onclick="return confirm('Mark this order as delivered? This will deduct items from inventory.')">Mark Delivered</button>
                            </form>
                        <?php elseif ($order['status'] === 'shipped'): ?>
                            <form method="POST" action="" style="display: inline;">
                                <input type="hidden" name="order_id" value="<?php echo $order['id']; ?>">
                                <button type="submit" name="mark_delivered" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;" onclick="return confirm('Confirm delivery completion?')">Confirm Delivered</button>
                            </form>
                        <?php endif; ?>

                        <button onclick="viewOrderDetails(<?php echo $order['id']; ?>)" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px;">View Details</button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<!-- Record Sale Form -->
<div id="record-sale" class="card">
    <h3>Record New Sale</h3>
    <form method="POST" action="" id="saleForm">
        <div class="sale-customer-grid" style="display: flex; gap: 15px;">
            <div class="form-group" style="flex: 1;">
                <label for="customer_name">Customer Name</label>
                <input type="text" id="customer_name" name="customer_name" required placeholder="Enter customer name">
            </div>
            <div class="form-group" style="flex: 1;">
                <label for="sale_date">Sale Date</label>
                <input type="date" id="sale_date" name="sale_date" value="<?php echo date('Y-m-d'); ?>" required>
            </div>
        </div>

        <div class="sale-products-heading" style="display: flex; justify-content: space-between; align-items: center; margin-top: 15px;">
            <h4 style="margin: 0;">Products</h4>
            <button type="button" onclick="addProductRow()" class="btn btn-secondary">Add Product</button>
        </div>

        <div id="productsContainer" class="sale-products-container">
            <div class="product-row sale-product-row" style="border: 1px solid #ddd; padding: 15px; margin-bottom: 10px; border-radius: 5px;">
                <div class="sale-product-fields">
                    <div class="sale-field sale-field-product" style="flex: 2; min-width: 200px;">
                        <label>Product</label>
                        <select name="products[]" required onchange="updateRowTotal(this)">
                            <option value="">Select Product</option>
                            <?php foreach ($products as $product): ?>
                                <option value="<?php echo $product['id']; ?>" data-price="<?php echo $product['price']; ?>" data-stock="<?php echo $product['stock_quantity']; ?>">
                                    <?php echo htmlspecialchars($product['name']); ?> - <?php echo number_format($product['price'], 2); ?> XAF (Stock: <?php echo $product['stock_quantity']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="sale-field" style="flex: 1; min-width: 100px;">
                        <label>Quantity</label>
                        <input type="number" name="quantities[]" min="1" required onchange="updateRowTotal(this); updateQtyNotReceived(this); updateAmountOwedRow(this);">
                    </div>
                    <div class="sale-field" style="flex: 1; min-width: 100px;">
                        <label>Qty Received</label>
                        <input type="number" name="qty_received[]" min="0" onchange="updateQtyNotReceived(this); updateAmountOwedRow(this);">
                    </div>
                    <div class="sale-field" style="flex: 1; min-width: 100px;">
                        <label>Qty Not Received</label>
                        <input type="number" name="qty_not_received[]" readonly placeholder="—">
                    </div>
                    <div class="sale-field" style="flex: 1; min-width: 100px;">
                        <label>Price per Unit</label>
                        <input type="number" name="prices[]" step="0.01" min="0" required readonly onchange="updateRowTotal(this); updateAmountOwedRow(this);">
                    </div>
                    <div class="sale-field" style="flex: 1; min-width: 100px;">
                        <label>Row Total</label>
                        <input type="text" class="row-total" readonly placeholder="0.00 XAF" style="background-color: #f8f9fa;">
                    </div>
                    <div class="sale-field" style="flex: 1; min-width: 100px;">
                        <label>Debts</label>
                        <input type="number" name="debts[]" min="0" step="0.01" value="0" oninput="updateAmountOwedRow(this)">
                    </div>
                    <div class="sale-field" style="flex: 1; min-width: 100px;">
                        <label>Amount Paid</label>
                        <input type="number" name="amount_paid[]" min="0" step="0.01" value="0" required oninput="updateAmountOwedRow(this)">
                    </div>
                    <div class="sale-field" style="flex: 1; min-width: 100px;">
                        <label>Amount Owed</label>
                        <input type="text" class="amount-owed" readonly placeholder="0.00 XAF" style="background-color: #f8f9fa;">
                    </div>
                    <div class="sale-row-action" style="flex: 0;">
                        <button type="button" onclick="removeProductRow(this)" class="btn btn-danger">Remove</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="sale-grand-total" style="border-top: 2px solid #007bff; padding-top: 15px; margin-top: 15px; text-align: right;">
            <span style="font-size: 18px; font-weight: bold;">Grand Total</span>
            <strong id="grandTotal" style="font-size: 18px; color: #007bff;">0.00 XAF</strong>
        </div>

        <button type="submit" name="record_sale" class="btn btn-primary">Record Sale</button>
        <button type="button" onclick="clearForm()" class="btn btn-secondary">Clear Form</button>
    </form>
</div>

<!-- Available Inventory -->
<div id="inventory" class="card">
    <h3>Available Inventory</h3>
    <div class="form-group" style="margin-bottom: 20px;">
        <input type="text" id="inventorySearch" placeholder="Search inventory by product name, stock level, price, or status..." style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">
    </div>
    <table class="table" id="inventoryTable">
        <thead>
            <tr>
                <th>Product</th>
                <th>Stock Level</th>
                <th>Unit Price</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $inventory = $pdo->query("SELECT p.*, i.quantity as inventory_qty FROM products p LEFT JOIN inventory i ON p.id = i.product_id WHERE p.stock_quantity > 0 ORDER BY p.stock_quantity DESC LIMIT 20")->fetchAll();
            foreach ($inventory as $item):
                $isLow = $item['stock_quantity'] <= 10;
                $color = $isLow ? 'red' : 'blue';
            ?>
            <tr>
                <td style="color: <?php echo $color; ?>;"><?php echo htmlspecialchars($item['name']); ?></td>
                <td style="color: <?php echo $color; ?>;"><?php echo $item['stock_quantity']; ?></td>
                <td><?php echo number_format((float)$item['price'], 2); ?> XAF</td>
                <td><?php echo $isLow ? '<span style="color: red;">Low Stock</span>' : '<span style="color: blue;">In Stock</span>'; ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <p style="margin-top: 10px; font-size: 14px; color: #666;">
        <strong>Note:</strong> Only products with available stock are shown. Low stock items (≤10 units) are highlighted.
    </p>
</div>

<!-- Other Expenses -->
<div id="expenses" class="card">
    <h3>Other Expenses</h3>
    <p>Record miscellaneous business expenses</p>

    <form method="POST" action="">
        <div class="form-group">
            <label for="expense_description">Description:</label>
            <input type="text" id="expense_description" name="expense_description" required placeholder="Enter expense description">
        </div>

        <div class="form-group">
            <label for="expense_amount">Amount (XAF):</label>
            <input type="number" id="expense_amount" name="expense_amount" step="0.01" min="0" required placeholder="Enter amount in XAF">
        </div>

        <div class="form-group">
            <label for="expense_paid_to">Paid To (Receiver):</label>
            <input type="text" id="expense_paid_to" name="expense_paid_to" required placeholder="Enter receiver name">
        </div>

        <div class="form-group">
            <label for="expense_category">Category:</label>
            <select id="expense_category" name="expense_category" required>
                <option value="">Select Category</option>
                <option value="utilities">Utilities</option>
                <option value="rent">Rent</option>
                <option value="supplies">Supplies</option>
                <option value="maintenance">Maintenance</option>
                <option value="transportation">Transportation</option>
                <option value="marketing">Marketing</option>
                <option value="other">Other</option>
            </select>
        </div>

        <div class="form-group">
            <label for="expense_date">Expense Date:</label>
            <input type="date" id="expense_date" name="expense_date" value="<?php echo date('Y-m-d'); ?>" required>
        </div>

        <button type="submit" name="add_worker_expense" class="btn btn-primary">Add Expense</button>
    </form>

    <h4>Recent Expenses</h4>
    <table class="table">
        <thead>
            <tr>
                <th>Description</th>
                <th>Category</th>
                <th>Amount</th>
                <th>Date</th>
                <th>Created By</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $recentExpenses = $pdo->query("SELECT e.*, u.username as created_by_name FROM expenses e LEFT JOIN users u ON e.created_by = u.id ORDER BY e.expense_date DESC LIMIT 10")->fetchAll();
            foreach ($recentExpenses as $expense):
            ?>
            <tr>
                <td><?php echo htmlspecialchars($expense['description']); ?></td>
                <td><?php echo ucfirst($expense['category']); ?></td>
                <td><?php echo number_format($expense['amount'], 2); ?> XAF</td>
                <td><?php echo date('Y-m-d', strtotime($expense['expense_date'])); ?></td>
                <td><?php echo htmlspecialchars($expense['created_by_name'] ?? 'Unknown'); ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Recent Sales -->
<div id="recent-sales" class="card">
    <h3>Recent Sales</h3>
    <div class="form-group" style="margin-bottom: 20px;">
        <input type="text" id="salesSearch" placeholder="Search sales by date, customer, product, or amount..." style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">
    </div>
    <table class="table" id="salesTable">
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
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($recentSaleOrders as $saleOrder): ?>
            <tr>
                <td><?php echo (int) $saleOrder['id']; ?></td>
                <td><?php echo date('Y-m-d', strtotime($saleOrder['date'])); ?></td>
                <td><?php echo htmlspecialchars($saleOrder['customer']); ?></td>
                <td><?php echo htmlspecialchars($saleOrder['createdBy'] ?? 'Unknown'); ?></td>
                <td><?php echo htmlspecialchars(implode(', ', $saleOrder['products'])); ?></td>
                <td><?php echo $saleOrder['quantity']; ?></td>
                <td><?php echo number_format($saleOrder['total'], 2); ?> XAF</td>
                <td><?php echo number_format($saleOrder['amountPaid'], 2); ?> XAF</td>
                <td><?php echo number_format($saleOrder['amountOwed'], 2); ?> XAF</td>
                <td><?php echo $saleOrder['completed'] ? 'Completed' : 'Pending'; ?></td>
                <td>
                    <a href="sales.php?edit_order=<?php echo $saleOrder['id']; ?>" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;"><?php echo $saleOrder['completed'] ? 'View' : 'Edit'; ?></a>
                    <a href="../generate_receipt.php?sale_id=<?php echo $saleOrder['id']; ?>&preview=1" target="_blank" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px;">Receipt</a>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($recentSaleOrders)): ?>
            <tr><td colspan="11" style="text-align:center;color:#666;">No sales recorded</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<script>
function addProductRow() {
    const container = document.getElementById('productsContainer');
    const firstRow = container.querySelector('.product-row');
    const newRow = firstRow.cloneNode(true);

    // Clear values in the new row
    const selects = newRow.querySelectorAll('select');
    const inputs = newRow.querySelectorAll('input');

    selects.forEach(select => {
        select.selectedIndex = 0;
        // Remove the converted class so it can be processed again
        select.classList.remove('searchable-converted');

        // Find and remove ALL existing wrappers before the select
        let sibling = select.previousElementSibling;
        while (sibling && sibling.classList.contains('searchable-dropdown-wrapper')) {
            const toRemove = sibling;
            sibling = sibling.previousElementSibling;
            toRemove.remove();
        }
        // Reset select styles to make it submittable
        select.style.visibility = '';
    });

    inputs.forEach(input => {
        if (input.type === 'number') {
            input.value = (input.name === 'amount_paid[]' || input.name === 'debts[]') ? '0' : '';
        } else if (input.classList.contains('row-total')) {
            input.value = '';
        } else if (input.classList.contains('amount-owed')) {
            input.value = '';
        }
    });

    container.appendChild(newRow);

    if (typeof refreshSearchableDropdowns === 'function') {
        refreshSearchableDropdowns();
    }

    updateAmountOwedRow(newRow.querySelector('input[name="amount_paid[]"]'));
    updateGrandTotal();
}

function removeProductRow(button) {
    const container = document.getElementById('productsContainer');
    const rows = container.querySelectorAll('.product-row');

    if (rows.length > 1) {
        button.closest('.product-row').remove();
        updateGrandTotal();
    } else {
        alert('You must have at least one product.');
    }
}

function updateQtyNotReceived(element) {
    const row = element.closest('.product-row');
    if (!row) return;
    const qtyInput = row.querySelector('input[name="quantities[]"]');
    const receivedInput = row.querySelector('input[name="qty_received[]"]');
    const notReceivedInput = row.querySelector('input[name="qty_not_received[]"]');

    const quantity = parseInt(qtyInput && qtyInput.value) || 0;
    const received = parseInt(receivedInput && receivedInput.value) || 0;
    let notRec = quantity - received;
    if (notRec < 0) notRec = 0;
    if (notReceivedInput) {
        notReceivedInput.value = notRec;
    }
    updateAmountOwedRow(element);
}

function updateAmountOwedRow(element) {
    const row = element.closest('.product-row');
    if (!row) return;
    const qtyInput = row.querySelector('input[name="quantities[]"]');
    const priceInput = row.querySelector('input[name="prices[]"]');
    const paidInput = row.querySelector('input[name="amount_paid[]"]');
    const debtsInput = row.querySelector('input[name="debts[]"]');
    const owedInput = row.querySelector('.amount-owed');
    const receivedInput = row.querySelector('input[name="qty_received[]"]');
    const notReceivedInput = row.querySelector('input[name="qty_not_received[]"]');
    const qty = parseFloat(qtyInput && qtyInput.value) || 0;
    const price = parseFloat(priceInput && priceInput.value) || 0;
    const paid = parseFloat(paidInput && paidInput.value) || 0;
    const debts = parseFloat(debtsInput && debtsInput.value) || 0;
    const received = parseFloat(receivedInput && receivedInput.value) || 0;
    const rowTotal = qty * price;
    let owed = debts + rowTotal - paid;
    if (owed < 0) owed = 0;
    if (owedInput) {
        owedInput.value = owed.toFixed(2) + ' XAF';
    }
    if (notReceivedInput) {
        let notRec = qty - received;
        if (notRec < 0) notRec = 0;
        notReceivedInput.value = notRec;
    }
}

function updateAmountOwed(element) {
    updateAmountOwedRow(element);
}

function updateGrandTotal() {
    const totalInputs = document.querySelectorAll('.row-total');
    let grandTotal = 0;

    totalInputs.forEach(input => {
        const value = parseFloat(input.value.replace(' XAF', '')) || 0;
        grandTotal += value;
    });

    document.getElementById('grandTotal').textContent = grandTotal.toFixed(2) + ' XAF';
}

function clearForm() {
    if (confirm('Are you sure you want to clear the form?')) {
        document.getElementById('saleForm').reset();
        // Reset to single row
        const container = document.getElementById('productsContainer');
        const rows = container.querySelectorAll('.product-row');
        for (let i = 1; i < rows.length; i++) {
            rows[i].remove();
        }
        // Clear the first row values
        const firstRow = rows[0];
        const selects = firstRow.querySelectorAll('select');
        const inputs = firstRow.querySelectorAll('input');
        selects.forEach(select => select.selectedIndex = 0);
        inputs.forEach(input => {
            if (input.type === 'number') {
                input.value = (input.name === 'amount_paid[]' || input.name === 'debts[]') ? '0' : '';
            } else if (input.classList.contains('row-total')) {
                input.value = '';
            } else if (input.classList.contains('amount-owed')) {
                input.value = '';
            }
        });
        updateAmountOwedRow(firstRow.querySelector('input[name="amount_paid[]"]'));
        updateGrandTotal();
    }
}

// Initialize grand total calculation and order search
document.addEventListener('DOMContentLoaded', function() {
    updateGrandTotal();
    document.querySelectorAll('.product-row').forEach(function(row) {
        var paid = row.querySelector('input[name="amount_paid[]"]');
        if (paid) updateAmountOwedRow(paid);
    });

    // Add search functionality for orders table
    const ordersSearch = document.getElementById('ordersSearch');
    const ordersTable = document.getElementById('ordersTable');

    if (ordersSearch && ordersTable) {
        ordersSearch.addEventListener('keyup', function() {
            const searchTerm = this.value.toLowerCase();
            const rows = ordersTable.getElementsByTagName('tbody')[0].getElementsByTagName('tr');

            for (let i = 0; i < rows.length; i++) {
                const row = rows[i];
                if (row.classList.contains('no-results-row')) continue;

                const cells = row.getElementsByTagName('td');
                let found = false;

                // Search in all columns (order ID, customer, amount, status, date)
                for (let j = 0; j < cells.length; j++) {
                    const cellText = cells[j].textContent.toLowerCase();
                    if (cellText.includes(searchTerm)) {
                        found = true;
                        break;
                    }
                }

                row.style.display = found ? '' : 'none';
            }

            // Show "No results found" message if no rows are visible
            updateNoResultsMessage(ordersTable, rows, 'No orders found matching your search.');
            updateOrdersCounter();
        });

        // Add initial counter
        addOrdersSearchCounter();
    }
});

// Function to add orders search counter
function addOrdersSearchCounter() {
    const counter = document.createElement('div');
    counter.style.cssText = 'margin-top: 10px; font-size: 14px; color: #666;';
    counter.id = 'ordersSearch_counter';
    const ordersSearch = document.getElementById('ordersSearch');
    if (ordersSearch) {
        ordersSearch.parentNode.appendChild(counter);
        updateOrdersCounter();
    }
}

// Function to update orders search counter
function updateOrdersCounter() {
    const counter = document.getElementById('ordersSearch_counter');
    if (!counter) return;

    const ordersTable = document.getElementById('ordersTable');
    if (!ordersTable) return;

    const rows = ordersTable.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
    let visibleCount = 0;
    let totalCount = 0;

    for (let i = 0; i < rows.length; i++) {
        if (!rows[i].classList.contains('no-results-row')) {
            totalCount++;
            if (rows[i].style.display !== 'none') {
                visibleCount++;
            }
        }
    }

    const ordersSearch = document.getElementById('ordersSearch');
    if (ordersSearch && ordersSearch.value.trim() === '') {
        counter.textContent = `Showing all ${totalCount} orders`;
    } else {
        counter.textContent = `Showing ${visibleCount} of ${totalCount} orders`;
    }
}

// Function to view order details
function viewOrderDetails(orderId) {
    // Find the order row to get details
    const ordersTable = document.getElementById('ordersTable');
    if (!ordersTable) return;

    const rows = ordersTable.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
    let orderDetails = null;

    for (let i = 0; i < rows.length; i++) {
        const row = rows[i];
        const viewButton = row.querySelector(`button[onclick*="viewOrderDetails(${orderId})"]`);
        if (viewButton) {
            const cells = row.getElementsByTagName('td');
            if (cells.length >= 5) {
                orderDetails = {
                    id: orderId,
                    customer: cells[1].textContent,
                    total: cells[2].textContent,
                    status: cells[3].textContent,
                    date: cells[4].textContent
                };
            }
            break;
        }
    }

    if (orderDetails) {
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

// Add search functionality for inventory and sales tables
document.addEventListener('DOMContentLoaded', function() {
    // Add search functionality for inventory table
    const inventorySearch = document.getElementById('inventorySearch');
    const inventoryTable = document.getElementById('inventoryTable');

    if (inventorySearch && inventoryTable) {
        inventorySearch.addEventListener('keyup', function() {
            const searchTerm = this.value.toLowerCase();
            const rows = inventoryTable.getElementsByTagName('tbody')[0].getElementsByTagName('tr');

            for (let i = 0; i < rows.length; i++) {
                const row = rows[i];
                if (row.classList.contains('no-results-row')) continue;

                const cells = row.getElementsByTagName('td');
                let found = false;

                // Search in all columns (product, stock, price, status)
                for (let j = 0; j < cells.length; j++) {
                    const cellText = cells[j].textContent.toLowerCase();
                    if (cellText.includes(searchTerm)) {
                        found = true;
                        break;
                    }
                }

                row.style.display = found ? '' : 'none';
            }

            // Show "No results found" message if no rows are visible
            updateNoResultsMessage(inventoryTable, rows, 'No inventory items found matching your search.');
            updateSearchCounter(inventorySearch, inventoryTable, 'inventory items');
        });

        // Add initial counter
        addSearchCounter(inventorySearch, inventoryTable, 'inventory items');
    }

    // Add search functionality for sales table
    const salesSearch = document.getElementById('salesSearch');
    const salesTable = document.getElementById('salesTable');

    if (salesSearch && salesTable) {
        salesSearch.addEventListener('keyup', function() {
            const searchTerm = this.value.toLowerCase();
            const rows = salesTable.getElementsByTagName('tbody')[0].getElementsByTagName('tr');

            for (let i = 0; i < rows.length; i++) {
                const row = rows[i];
                if (row.classList.contains('no-results-row')) continue;

                const cells = row.getElementsByTagName('td');
                let found = false;

                // Search in all columns (date, customer, product, quantity, price, total)
                for (let j = 0; j < cells.length; j++) {
                    const cellText = cells[j].textContent.toLowerCase();
                    if (cellText.includes(searchTerm)) {
                        found = true;
                        break;
                    }
                }

                row.style.display = found ? '' : 'none';
            }

            // Show "No results found" message if no rows are visible
            updateNoResultsMessage(salesTable, rows, 'No sales found matching your search.');
            updateSearchCounter(salesSearch, salesTable, 'sales records');
        });

        // Add initial counter
        addSearchCounter(salesSearch, salesTable, 'sales records');
    }
});

// Function to show/hide "No results found" message
function updateNoResultsMessage(table, rows, message) {
    let visibleRows = 0;
    for (let i = 0; i < rows.length; i++) {
        if (!rows[i].classList.contains('no-results-row') && rows[i].style.display !== 'none') {
            visibleRows++;
        }
    }
    
    // Remove existing "no results" row
    const existingNoResults = table.querySelector('.no-results-row');
    if (existingNoResults) {
        existingNoResults.remove();
    }
    
    // Add "no results" row if needed
    if (visibleRows === 0 && rows.length > 0) {
        const tbody = table.getElementsByTagName('tbody')[0];
        const noResultsRow = document.createElement('tr');
        noResultsRow.className = 'no-results-row';
        const colCount = table.getElementsByTagName('th').length;
        noResultsRow.innerHTML = `<td colspan="${colCount}" style="text-align: center; padding: 20px; color: #666; font-style: italic;">${message}</td>`;
        tbody.appendChild(noResultsRow);
    }
}

// Function to add search counter
function addSearchCounter(searchInput, table, itemName) {
    const counter = document.createElement('div');
    counter.style.cssText = 'margin-top: 10px; font-size: 14px; color: #666;';
    counter.id = searchInput.id + '_counter';
    searchInput.parentNode.appendChild(counter);
    updateSearchCounter(searchInput, table, itemName);
}

// Function to update search counter
function updateSearchCounter(searchInput, table, itemName) {
    const counter = document.getElementById(searchInput.id + '_counter');
    if (!counter) return;
    
    const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
    let visibleCount = 0;
    let totalCount = 0;
    
    for (let i = 0; i < rows.length; i++) {
        if (!rows[i].classList.contains('no-results-row')) {
            totalCount++;
            if (rows[i].style.display !== 'none') {
                visibleCount++;
            }
        }
    }
    
    if (searchInput.value.trim() === '') {
        counter.textContent = `Showing all ${totalCount} ${itemName}`;
    } else {
        counter.textContent = `Showing ${visibleCount} of ${totalCount} ${itemName}`;
    }
}

// Sale action functions
function createSaleDetailsDialog(data, editable) {
    const dialog = document.createElement('dialog');
    dialog.className = 'sale-detail-dialog';
    const content = document.createElement('div');
    content.className = 'sale-detail-content';
    const heading = document.createElement('h3');
    heading.textContent = editable ? `Edit Sale #${data.id}` : `Sale Details #${data.id}`;
    content.appendChild(heading);

    if (editable) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '';
        form.className = 'sale-edit-form';
        [
            ['new_quantity', 'Quantity', data.quantity, '1', '1'],
            ['new_price', 'Price per Unit (XAF)', data.price, '0.01', '0.01'],
            ['new_qty_received', 'Qty Received', data.qtyReceived, '0', '1'],
            ['new_amount_paid', 'Amount Paid (XAF)', data.amountPaid, '0', '0.01']
        ].forEach(([name, labelText, value, min, step]) => {
            const label = document.createElement('label');
            label.textContent = labelText;
            const input = document.createElement('input');
            input.name = name;
            input.type = 'number';
            input.required = true;
            input.min = min;
            input.step = step;
            input.value = value;
            label.appendChild(input);
            form.appendChild(label);
        });

        const totalSummary = document.createElement('p');
        totalSummary.className = 'sale-edit-total';
        const totalLabel = document.createElement('strong');
        totalLabel.textContent = 'Order Total: ';
        const totalValue = document.createElement('span');
        totalValue.textContent = Number(data.total).toFixed(2) + ' XAF';
        totalSummary.append(totalLabel, totalValue);
        form.appendChild(totalSummary);

        const updateTotal = () => {
            const quantity = Number(form.elements.new_quantity.value) || 0;
            const price = Number(form.elements.new_price.value) || 0;
            totalValue.textContent = (quantity * price).toFixed(2) + ' XAF';
        };
        form.elements.new_quantity.addEventListener('input', updateTotal);
        form.elements.new_price.addEventListener('input', updateTotal);

        const saleId = document.createElement('input');
        saleId.type = 'hidden';
        saleId.name = 'sale_id';
        saleId.value = data.id;
        form.appendChild(saleId);

        const action = document.createElement('input');
        action.type = 'hidden';
        action.name = 'edit_sale';
        action.value = '1';
        form.appendChild(action);

        const saveButton = document.createElement('button');
        saveButton.type = 'submit';
        saveButton.className = 'btn btn-primary';
        saveButton.textContent = 'Save Changes';
        form.appendChild(saveButton);
        content.appendChild(form);
    } else {
        [
            ['Date', data.date],
            ['Customer', data.customer],
            ['Product', data.product],
            ['Quantity', data.quantity],
            ['Unit Price', Number(data.price).toFixed(2) + ' XAF'],
            ['Order Total', Number(data.total).toFixed(2) + ' XAF'],
            ['Amount Paid', Number(data.amountPaid).toFixed(2) + ' XAF'],
            ['Amount Owed', Number(data.amountOwed).toFixed(2) + ' XAF'],
            ['Qty Received', data.qtyReceived],
            ['Qty not Received', data.qtyNotReceived]
        ].forEach(([label, value]) => {
            const line = document.createElement('p');
            const strong = document.createElement('strong');
            strong.textContent = label + ': ';
            line.append(strong, document.createTextNode(String(value)));
            content.appendChild(line);
        });
    }

    const closeButton = document.createElement('button');
    closeButton.type = 'button';
    closeButton.className = 'btn btn-secondary';
    closeButton.textContent = 'Close';
    closeButton.addEventListener('click', () => dialog.close());
    content.appendChild(closeButton);

    dialog.appendChild(content);
    dialog.addEventListener('close', () => dialog.remove());
    document.body.appendChild(dialog);
    dialog.showModal();
}

function viewSaleDetails(button) {
    createSaleDetailsDialog(JSON.parse(button.dataset.sale), false);
}

function editSale(button) {
    createSaleDetailsDialog(JSON.parse(button.dataset.sale), true);
}

function previewReceipt(saleId) {
    console.log('Previewing receipt for sale ID:', saleId);
    try {
        // Open receipt preview in new window
        const receiptWindow = window.open('../generate_receipt.php?sale_id=' + saleId + '&preview=1', '_blank', 'width=800,height=600,scrollbars=yes,resizable=yes');

        if (!receiptWindow) {
            alert('Please allow popups for this website to preview receipts. You can also right-click the button and select "Open link in new tab".');
            // Fallback: try to open in same window
            window.location.href = '../generate_receipt.php?sale_id=' + saleId + '&preview=1';
        } else if (receiptWindow) {
            // Focus the new window
            receiptWindow.focus();
        }
    } catch (error) {
        alert('Error opening receipt preview. Please check your popup blocker settings.');
        console.error('Receipt preview error:', error);
        // Fallback: navigate to receipt in same window
        window.location.href = '../generate_receipt.php?sale_id=' + saleId + '&preview=1';
    }
}

function downloadReceipt(saleId) {
    console.log('Downloading receipt PDF for sale ID:', saleId);
    try {
        // Open receipt PDF download in new window
        const receiptWindow = window.open('../generate_receipt.php?sale_id=' + saleId, '_blank', 'width=800,height=600,scrollbars=yes,resizable=yes');

        if (!receiptWindow) {
            alert('Please allow popups for this website to download receipts. You can also right-click the button and select "Open link in new tab".');
            // Fallback: try to open in same window
            window.location.href = '../generate_receipt.php?sale_id=' + saleId;
        } else if (receiptWindow) {
            // Focus the new window
            receiptWindow.focus();
        }
    } catch (error) {
        alert('Error downloading receipt. Please check your popup blocker settings.');
        console.error('Receipt download error:', error);
        // Fallback: navigate to receipt in same window
        window.location.href = '../generate_receipt.php?sale_id=' + saleId;
    }
}

function generateReceipt(saleId) {
    console.log('Generating receipt for sale ID:', saleId);
    try {
        // Open receipt in new window for printing/downloading
        const receiptWindow = window.open('../generate_receipt.php?sale_id=' + saleId, '_blank', 'width=800,height=600,scrollbars=yes,resizable=yes');

        if (!receiptWindow) {
            alert('Please allow popups for this website to generate receipts. You can also right-click the button and select "Open link in new tab".');
            // Fallback: try to open in same window
            window.location.href = '../generate_receipt.php?sale_id=' + saleId;
        } else if (receiptWindow) {
            // Focus the new window
            receiptWindow.focus();
        }
    } catch (error) {
        alert('Error opening receipt window. Please check your popup blocker settings.');
        console.error('Receipt generation error:', error);
        // Fallback: navigate to receipt in same window
        window.location.href = '../generate_receipt.php?sale_id=' + saleId;
    }
}

function refundSale(saleId, productId, quantity) {
    if (confirm(`Are you sure you want to refund this sale? This will:\n- Remove the sale record\n- Restore ${quantity} units to inventory\n\nThis action cannot be undone.`)) {
        // Create a hidden form to submit the refund request
        const form = document.createElement('form');
        form.method = 'POST';
        form.style.display = 'none';

        const saleIdInput = document.createElement('input');
        saleIdInput.type = 'hidden';
        saleIdInput.name = 'sale_id';
        saleIdInput.value = saleId;

        const productIdInput = document.createElement('input');
        productIdInput.type = 'hidden';
        productIdInput.name = 'product_id';
        productIdInput.value = productId;

        const quantityInput = document.createElement('input');
        quantityInput.type = 'hidden';
        quantityInput.name = 'quantity';
        quantityInput.value = quantity;

        const actionInput = document.createElement('input');
        actionInput.type = 'hidden';
        actionInput.name = 'refund_sale';
        actionInput.value = '1';

        form.appendChild(saleIdInput);
        form.appendChild(productIdInput);
        form.appendChild(quantityInput);
        form.appendChild(actionInput);

        document.body.appendChild(form);
        form.submit();
    }
}
</script>

<?php include '../includes/footer.php'; ?>