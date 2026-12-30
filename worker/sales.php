<?php
require_once '../includes/auth.php';
requireRole(['worker', 'admin', 'sales_agent']);
require_once '../includes/db_connect.php';
require_once '../includes/customer_account_helper.php';
require_once '../includes/sale_deletion_requests.php';
require_once '../includes/action_audit.php';
require_once '../includes/sales_payment_schema.php';
ensureCustomerEmailIsOptional($pdo);
ensureSaleDeletionRequestsTable($pdo);
ensureSalesPaymentSchema($pdo);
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

$pageTitle = 'Record Sales';

$user = getCurrentUser();

// Get worker info
$worker = $pdo->prepare("SELECT w.* FROM workers w WHERE w.user_id = ?");
$worker->execute([$user['id']]);
$worker = $worker->fetch();
if (!$worker) {
    $worker = ['name' => $user['username'] ?? 'Admin', 'position' => 'Admin'];
}

$message = '';
$error = '';
$isSalesAgent = hasRole('sales_agent');
$saleDeletionCsrfToken = $_SESSION['sale_deletion_csrf_token'] ?? bin2hex(random_bytes(32));
$_SESSION['sale_deletion_csrf_token'] = $saleDeletionCsrfToken;

if ($isSalesAgent && $_SERVER['REQUEST_METHOD'] === 'POST' &&
    (isset($_POST['update_sale_order']) || isset($_POST['update_sale']) || isset($_POST['delete_sale_order']))) {
    http_response_code(403);
    exit('Sales Agents may record and view sales, but cannot edit or request deletion of sales.');
}

// Handle sale recording
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_sale'])) {
    $customer_name = trim($_POST['customer_name']);
    $sale_date = $_POST['sale_date'];
    $products = $_POST['products'] ?? [];
    $quantities = $_POST['quantities'] ?? [];
    $prices = $_POST['prices'] ?? [];
    $qty_received = $_POST['qty_received'] ?? [];
    $amountsPaid = $_POST['amount_paid'] ?? [];
    $debts = $_POST['debts'] ?? [];
    $discounts = $_POST['discounts'] ?? [];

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
            $amountPaidInput = $amountsPaid[$i] ?? '0';
            $debtInput = $debts[$i] ?? '0';
            $discountInput = $discounts[$i] ?? '0';

            if ($product_id > 0 && $quantity > 0 && $price > 0) {
                // Get product info
                $product = $pdo->prepare("SELECT * FROM products WHERE id = ?");
                $product->execute([$product_id]);
                $product = $product->fetch();

                if ($product && $quantity <= $product['stock_quantity']) {
                    $lineTotal = $quantity * $price;
                    $debt = is_numeric($debtInput) ? (float) $debtInput : -1;
                    if ($debt < 0) {
                        $error = 'Debts must be zero or a positive amount.';
                        break;
                    }
                    $discount = $discountInput === ''
                        ? 0.0
                        : (is_numeric($discountInput) ? (float) $discountInput : -1);
                    if ($discount < 0) {
                        $error = 'Discount must be zero or a positive amount.';
                        break;
                    }
                    if (!is_numeric($amountPaidInput) || (float) $amountPaidInput < 0 ||
                        (float) $amountPaidInput + $discount > $lineTotal + $debt) {
                        $error = 'Amount paid plus Discount cannot exceed Debts plus the row total.';
                        break;
                    }

                    $amountPaid = (float) $amountPaidInput;
                    $qtyNotReceivedLine = $quantity - $qr;
                    if ($qtyNotReceivedLine < 0) $qtyNotReceivedLine = 0;
                    $amountOwedLine = $debt + $lineTotal - ($amountPaid + $discount);
                    if ($amountOwedLine < 0) $amountOwedLine = 0;
                    $validProducts[] = [
                        'id' => $product_id,
                        'quantity' => $quantity,
                        'price' => $price,
                        'amount_paid' => $amountPaid,
                        'debts' => $debt,
                        'discount' => $discount,
                        'qty_received' => $qr,
                        'qty_not_received' => $qtyNotReceivedLine,
                        'amount_owed' => $amountOwedLine,
                        'stock' => $product['stock_quantity'],
                        'name' => $product['name']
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

                // Record each product sale
                $saleOrderId = null;
                foreach ($validProducts as $item) {
                    $rowTotal = $item['quantity'] * $item['price'];
                    $deliveryStatus = (($item['qty_received'] ?? 0) >= $item['quantity']) ? 'delivered' : 'pending';
                    $qtyNotReceived = $item['qty_not_received'] ?? ($item['quantity'] - ($item['qty_received'] ?? 0));
                    if ($qtyNotReceived < 0) $qtyNotReceived = 0;
                    $amountOwed = $item['amount_owed'] ?? (
                        ($item['debts'] ?? 0) + $rowTotal - ($item['amount_paid'] ?? 0) - ($item['discount'] ?? 0)
                    );
                    if ($amountOwed < 0) $amountOwed = 0;
                    $paymentStatus = $amountOwed <= 0.009 ? 'paid' : (($item['amount_paid'] ?? 0) > 0 ? 'partial' : 'pending');
                    $stmt = $pdo->prepare("INSERT INTO sales (customer_id, product_id, quantity, sale_price, sale_date, qty_received, qty_not_received, amount_paid, discount, debts, amount_owed, payment_status, delivery_status, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$customer_id, $item['id'], $item['quantity'], $item['price'], $sale_date, $item['qty_received'] ?? 0, $qtyNotReceived, $item['amount_paid'] ?? 0, $item['discount'] ?? 0, $item['debts'] ?? 0, $amountOwed, $paymentStatus, $deliveryStatus, $user['username']]);
                    $saleId = (int) $pdo->lastInsertId();
                    if ($saleOrderId === null) {
                        $saleOrderId = $saleId;
                    }
                    $stmt = $pdo->prepare('UPDATE sales SET sale_order_id = ? WHERE id = ?');
                    $stmt->execute([$saleOrderId, $saleId]);
                    $amountPaid = (float) ($item['amount_paid'] ?? 0);
                    if ($amountPaid > 0) {
                        $paymentStmt = $pdo->prepare("
                            INSERT INTO payments
                                (sale_id, customer_id, amount, payment_method, payment_date, description, validation_status)
                            VALUES (?, ?, ?, 'cash', NOW(), 'Sale payment pending cashier validation', 'pending')
                        ");
                        $paymentStmt->execute([$saleId, $customer_id, $amountPaid]);
                    }

                    // Update product stock
                    $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?");
                    $stmt->execute([$item['quantity'], $item['id']]);
                }

                $pdo->commit();
                recordAction($pdo, 'Recorded sale', 'sale_order', $saleOrderId ? (int) $saleOrderId : null, 'Customer: ' . $customer_name . ', total: ' . number_format($totalAmount, 2) . ' XAF');
                $message = 'Sale recorded successfully! Total: ' . number_format($totalAmount, 2) . ' XAF';

                // Send notification to admin
                require_once '../includes/mailer.php';
                $productList = '';
                foreach ($validProducts as $item) {
                    $productList .= "- {$item['name']}: {$item['quantity']} x " . number_format($item['price'], 2) . " XAF = " . number_format($item['quantity'] * $item['price'], 2) . " XAF\n";
                }
                sendAdminNotification('New Sale Recorded',
                    "Sale recorded by " . $worker['name'] . "\n" .
                    "Customer: " . $customer_name . "\n" .
                    "Products:\n" . $productList .
                    "Grand Total: " . number_format($totalAmount, 2) . " XAF"
                );

            } catch (Exception $e) {
                $pdo->rollBack();
                $error = 'Failed to record sale: ' . $e->getMessage();
            }
        }
    }
}

// Update all product rows in a sale order together.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_sale_order'])) {
    $orderId = filter_var($_POST['sale_order_id'] ?? null, FILTER_VALIDATE_INT);
    $saleIds = array_map('intval', $_POST['sale_ids'] ?? []);
    $quantities = $_POST['quantities'] ?? [];
    $prices = $_POST['prices'] ?? [];
    $receivedQuantities = $_POST['qty_received'] ?? [];
    $payments = $_POST['amount_paid'] ?? [];
    $debts = $_POST['debts'] ?? [];
    $discounts = $_POST['discounts'] ?? [];

    if (!$orderId || empty($saleIds) || count($saleIds) !== count($quantities) ||
        count($saleIds) !== count($prices) || count($saleIds) !== count($receivedQuantities) ||
        count($saleIds) !== count($payments) || count($saleIds) !== count($debts) ||
        count($saleIds) !== count($discounts)) {
        $error = 'Invalid sale order update.';
    } else {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM sales WHERE COALESCE(sale_order_id, id) = ? FOR UPDATE');
            $stmt->execute([$orderId]);
            $orderSales = $stmt->fetchAll();
            $actualIds = array_map('intval', array_column($orderSales, 'id'));
            sort($actualIds);
            $submittedIds = $saleIds;
            sort($submittedIds);
            if ($actualIds !== $submittedIds) {
                throw new Exception('The sale order items changed. Reload the page and try again.');
            }

            foreach ($orderSales as $sale) {
                $index = array_search((int) $sale['id'], $saleIds, true);
                $quantity = filter_var($quantities[$index] ?? null, FILTER_VALIDATE_INT);
                $price = filter_var($prices[$index] ?? null, FILTER_VALIDATE_FLOAT);
                $qtyReceived = filter_var($receivedQuantities[$index] ?? null, FILTER_VALIDATE_INT);
                $amountPaid = filter_var($payments[$index] ?? null, FILTER_VALIDATE_FLOAT);
                $debtsAmount = filter_var($debts[$index] ?? null, FILTER_VALIDATE_FLOAT);
                $discount = filter_var($discounts[$index] ?? null, FILTER_VALIDATE_FLOAT);
                if ($quantity === false || $quantity < 1 || $price === false || $price <= 0 ||
                    $qtyReceived === false || $qtyReceived < 0 || $qtyReceived > $quantity ||
                    $amountPaid === false || $amountPaid < 0 || $debtsAmount === false || $debtsAmount < 0 ||
                    $discount === false || $discount < 0 ||
                    $amountPaid + $discount > ($quantity * $price + $debtsAmount)) {
                    throw new Exception('Enter valid quantity, price, received quantity, and payment for every product.');
                }

                $stmt = $pdo->prepare('SELECT stock_quantity FROM products WHERE id = ? FOR UPDATE');
                $stmt->execute([$sale['product_id']]);
                $product = $stmt->fetch();
                $quantityDifference = $quantity - (int) $sale['quantity'];
                if (!$product || $quantityDifference > (int) $product['stock_quantity']) {
                    throw new Exception('Insufficient stock for one of the requested quantity changes.');
                }

                $total = $quantity * $price;
                $amountOwed = max(0, $debtsAmount + $total - ($amountPaid + $discount));
                $qtyNotReceived = $quantity - $qtyReceived;
                $paymentStatus = $amountOwed <= 0.009 ? 'paid' : ($amountPaid > 0 ? 'partial' : 'pending');
                $deliveryStatus = $qtyNotReceived === 0 ? 'delivered' : 'pending';
                $stmt = $pdo->prepare('UPDATE sales SET quantity = ?, sale_price = ?, qty_received = ?, qty_not_received = ?, amount_paid = ?, discount = ?, debts = ?, amount_owed = ?, payment_status = ?, delivery_status = ? WHERE id = ?');
                $stmt->execute([$quantity, $price, $qtyReceived, $qtyNotReceived, $amountPaid, $discount, $debtsAmount, $amountOwed, $paymentStatus, $deliveryStatus, $sale['id']]);
                $stmt = $pdo->prepare('UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?');
                $stmt->execute([$quantityDifference, $sale['product_id']]);
            }

            $pdo->commit();
            $message = 'Sale order updated successfully.';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to update sale order: ' . $e->getMessage();
        }
    }
}

// Handle sale editing
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_sale'])) {
    $saleId = filter_var($_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);
    $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
    $qtyReceived = filter_var($_POST['qty_received'] ?? null, FILTER_VALIDATE_INT);
    $price = filter_var($_POST['price'] ?? null, FILTER_VALIDATE_FLOAT);
    $amountPaid = filter_var($_POST['amount_paid'] ?? null, FILTER_VALIDATE_FLOAT);
    $debtsAmount = filter_var($_POST['debts'] ?? 0, FILTER_VALIDATE_FLOAT);
    $discountInput = $_POST['discount'] ?? null;
    $discount = null;
    $invalidDiscount = false;
    if ($discountInput !== null) {
        if (!is_numeric($discountInput) || (float) $discountInput < 0) {
            $invalidDiscount = true;
        } else {
            $discount = (float) $discountInput;
        }
    }

    if (!$saleId || !$quantity || $quantity < 1 || $qtyReceived === false || $qtyReceived < 0 ||
        $price === false || $price <= 0 || $amountPaid === false || $amountPaid < 0 ||
        $debtsAmount === false || $debtsAmount < 0 || $invalidDiscount) {
        $error = 'Enter valid sale quantity, price, received quantity, and amount paid.';
    } else {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM sales WHERE id = ? FOR UPDATE");
            $stmt->execute([$saleId]);
            $sale = $stmt->fetch();
            if (!$sale) {
                throw new Exception('Sale not found.');
            }
            if ($discount === null) {
                $discount = (float) ($sale['discount'] ?? 0);
            }

            if ($qtyReceived > $quantity) {
                throw new Exception('Quantity received cannot exceed the sale quantity.');
            }

            $newTotal = $quantity * $price;
            if ($amountPaid + $discount > $newTotal + $debtsAmount) {
                throw new Exception('Amount paid plus Discount cannot exceed Debts plus the sale total.');
            }

            $stmt = $pdo->prepare("SELECT stock_quantity FROM products WHERE id = ? FOR UPDATE");
            $stmt->execute([$sale['product_id']]);
            $product = $stmt->fetch();
            if (!$product) {
                throw new Exception('Product not found.');
            }

            $quantityDifference = $quantity - (int) $sale['quantity'];
            if ($quantityDifference > (int) $product['stock_quantity']) {
                throw new Exception('Insufficient stock for the requested quantity.');
            }

            $amountOwed = max(0, $debtsAmount + $newTotal - ($amountPaid + $discount));
            $qtyNotReceived = $quantity - $qtyReceived;
            $paymentStatus = $amountOwed <= 0.009 ? 'paid' : ($amountPaid > 0 ? 'partial' : 'pending');
            $deliveryStatus = $qtyNotReceived === 0 ? 'delivered' : 'pending';

            $stmt = $pdo->prepare("
                UPDATE sales
                SET quantity = ?, sale_price = ?, qty_received = ?, qty_not_received = ?,
                    amount_paid = ?, discount = ?, debts = ?, amount_owed = ?, payment_status = ?, delivery_status = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $quantity,
                $price,
                $qtyReceived,
                $qtyNotReceived,
                $amountPaid,
                $discount,
                $debtsAmount,
                $amountOwed,
                $paymentStatus,
                $deliveryStatus,
                $saleId
            ]);

            $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?");
            $stmt->execute([$quantityDifference, $sale['product_id']]);

            $pdo->commit();
            $message = 'Sale updated successfully.';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to update sale: ' . $e->getMessage();
        }
    }
}

// Submit a complete sale order for admin approval before deletion.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_sale_order'])) {
    $orderId = filter_var($_POST['sale_order_id'] ?? null, FILTER_VALIDATE_INT);
    $postedCsrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($postedCsrfToken) || !hash_equals($saleDeletionCsrfToken, $postedCsrfToken)) {
        $error = 'Invalid sale deletion request token. Please try again.';
    } elseif (!$orderId) {
        $error = 'Invalid sale order.';
    } else {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id FROM sales WHERE COALESCE(sale_order_id, id) = ? FOR UPDATE');
            $stmt->execute([$orderId]);
            $orderSales = $stmt->fetchAll();
            if (!$orderSales) {
                throw new Exception('Sale order not found.');
            }

            $stmt = $pdo->prepare("SELECT id FROM sale_deletion_requests WHERE sale_order_id = ? AND status = 'pending' FOR UPDATE");
            $stmt->execute([$orderId]);
            if ($stmt->fetch()) {
                throw new Exception('A deletion request for this sale order is already pending.');
            }

            $stmt = $pdo->prepare("INSERT INTO sale_deletion_requests (sale_order_id, requested_by) VALUES (?, ?)");
            $stmt->execute([$orderId, $user['id']]);
            $pdo->commit();
            $message = 'Sale deletion request sent to the admin for approval.';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}
$products = $pdo->query("SELECT * FROM products WHERE stock_quantity > 0 ORDER BY name")->fetchAll();

// Get recent sales by all workers
$recentSales = $pdo->query("
    SELECT s.*, p.name as product_name, u.username as customer_name,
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
        LIMIT 20
    ) recent_orders ON recent_orders.order_key = COALESCE(s.sale_order_id, s.id)
    ORDER BY recent_orders.latest_id DESC, s.id DESC
")->fetchAll();

$saleDeletionRequests = $pdo->query("
    SELECT sale_order_id, status
    FROM sale_deletion_requests
    ORDER BY id DESC
")->fetchAll();
$saleDeletionStatusByOrder = [];
foreach ($saleDeletionRequests as $request) {
    if (!isset($saleDeletionStatusByOrder[$request['sale_order_id']])) {
        $saleDeletionStatusByOrder[$request['sale_order_id']] = $request['status'];
    }
}

$recentSaleOrders = [];
$recentOwedTotal = 0;
$recentQtyNotReceivedTotal = 0;
foreach ($recentSales as $sale) {
    $orderKey = (int) $sale['sale_order_key'];
    $saleTotal = (float) $sale['quantity'] * (float) $sale['sale_price'];
    $amountPaid = (float) ($sale['amount_paid'] ?? 0);
    $discount = (float) ($sale['discount'] ?? 0);
    $debts = (float) ($sale['debts'] ?? 0);
    $saleOwed = max(0, $debts + $saleTotal - ($amountPaid + $discount));
    $qtyReceived = (int) ($sale['qty_received'] ?? 0);
    if ($qtyReceived === 0 && ($sale['delivery_status'] ?? '') === 'delivered') {
        $qtyReceived = (int) $sale['quantity'];
    }
    $qtyReceived = min($qtyReceived, (int) $sale['quantity']);
    $qtyNotReceived = max(0, (int) $sale['quantity'] - $qtyReceived);

    if (!isset($recentSaleOrders[$orderKey])) {
        $recentSaleOrders[$orderKey] = [
            'id' => $orderKey,
            'date' => $sale['sale_date'],
            'customer' => $sale['customer_name'],
            'createdBy' => $sale['created_by_name'] ?? null,
            'items' => [],
            'products' => [],
            'quantity' => 0,
            'total' => 0,
            'amountPaid' => 0,
            'amountOwed' => 0,
            'qtyNotReceived' => 0,
            'completed' => true
        ];
    }
    $recentSaleOrders[$orderKey]['items'][] = [
        'id' => (int) $sale['id'],
        'product' => $sale['product_name'],
        'productId' => (int) $sale['product_id'],
        'quantity' => (int) $sale['quantity'],
        'price' => (float) $sale['sale_price'],
        'total' => $saleTotal,
        'amountPaid' => $amountPaid,
        'discount' => $discount,
        'debts' => $debts,
        'amountOwed' => $saleOwed,
        'qtyReceived' => $qtyReceived,
        'qtyNotReceived' => $qtyNotReceived
    ];
    $recentSaleOrders[$orderKey]['products'][] = $sale['product_name'];
    $recentSaleOrders[$orderKey]['quantity'] += (int) $sale['quantity'];
    $recentSaleOrders[$orderKey]['total'] += $saleTotal;
    $recentSaleOrders[$orderKey]['amountPaid'] += $amountPaid;
    $recentSaleOrders[$orderKey]['amountOwed'] += $saleOwed;
    $recentSaleOrders[$orderKey]['qtyNotReceived'] += $qtyNotReceived;
    $recentSaleOrders[$orderKey]['completed'] = $recentSaleOrders[$orderKey]['completed'] && $saleOwed <= 0.009 && $qtyNotReceived === 0;
}
foreach ($recentSaleOrders as $saleOrder) {
    $recentOwedTotal += $saleOrder['amountOwed'];
    $recentQtyNotReceivedTotal += $saleOrder['qtyNotReceived'];
}
?>

<?php include '../includes/header.php'; ?>

<h2>Record Sales</h2>
<p>Welcome, <?php echo htmlspecialchars($worker['name']); ?>! Use this form to record customer sales transactions.</p>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="card">
    <h3>Record New Sale</h3>
    <form method="POST" action="" id="saleForm">
        <div class="sale-customer-grid">
            <div class="form-group">
                <label for="customer_name">Customer Name</label>
                <input type="text" id="customer_name" name="customer_name" required placeholder="Enter customer name">
            </div>
            <div class="form-group">
                <label for="sale_date">Sale Date</label>
                <input type="date" id="sale_date" name="sale_date" value="<?php echo date('Y-m-d'); ?>" required>
            </div>
        </div>

        <div class="sale-products-heading">
            <h4>Products</h4>
            <button type="button" onclick="addProductRow()" class="btn btn-secondary">Add Product</button>
        </div>

        <div id="productsContainer" class="sale-products-container">
            <div class="product-row sale-product-row">
                    <div class="sale-field sale-field-product">
                        <label>Product</label>
                        <select name="products[]" required onchange="updateRowTotal(this)">
                            <option value="">Select Product</option>
                            <?php foreach ($products as $product): ?>
                                <option value="<?php echo $product['id']; ?>" data-price="<?php echo $product['minimum_selling_price']; ?>" data-stock="<?php echo $product['stock_quantity']; ?>">
                                    <?php echo htmlspecialchars($product['name']); ?> - Min: <?php echo number_format($product['minimum_selling_price'], 2); ?> XAF (Stock: <?php echo $product['stock_quantity']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="sale-field">
                        <label>Quantity</label>
                        <input type="number" name="quantities[]" min="1" required onchange="updateRowTotal(this); updateQtyNotReceived(this); updateAmountOwedRow(this);">
                    </div>
                    <div class="sale-field">
                        <label>Qty Received</label>
                        <input type="number" name="qty_received[]" min="0" onchange="updateQtyNotReceived(this); updateAmountOwedRow(this);">
                    </div>
                    <div class="sale-field">
                        <label>Qty not Received</label>
                        <input type="number" name="qty_not_received[]" readonly placeholder="—">
                    </div>
                    <div class="sale-field">
                        <label>Price per Unit</label>
                        <input type="number" name="prices[]" step="0.01" min="0" required onchange="updateRowTotal(this); updateAmountOwedRow(this);">
                    </div>
                    <div class="sale-field">
                        <label>Row Total</label>
                        <input type="text" class="row-total" readonly placeholder="0.00 XAF">
                    </div>
                    <div class="sale-field">
                        <label>Discount</label>
                        <input type="number" name="discounts[]" min="0" step="0.01" value="0" oninput="updateAmountOwedRow(this)">
                    </div>
                    <div class="sale-field">
                        <label>Debts</label>
                        <input type="number" name="debts[]" min="0" step="0.01" value="0" oninput="updateAmountOwedRow(this)">
                    </div>
                    <div class="sale-field">
                        <label>Amount Paid</label>
                        <input type="number" name="amount_paid[]" min="0" step="0.01" value="0" required oninput="updateAmountOwedRow(this)">
                    </div>
                    <div class="sale-field">
                        <label>Amount Owed</label>
                        <input type="text" class="amount-owed" readonly placeholder="0.00 XAF">
                    </div>
                    <div class="sale-row-action">
                        <button type="button" onclick="removeProductRow(this)" class="btn btn-danger">Remove</button>
                    </div>
            </div>
        </div>

        <div class="sale-grand-total">
            <div><span>Grand Total</span><strong id="grandTotal">0.00 XAF</strong></div>
            <div><span>Total Amount Owed</span><strong id="grandAmountOwed">0.00 XAF</strong></div>
            <div><span>Total Qty not Received</span><strong id="grandQtyNotReceived">0</strong></div>
        </div>

        <button type="submit" name="record_sale" class="btn btn-primary">Record Sale</button>
        <button type="button" onclick="clearForm()" class="btn btn-secondary">Clear Form</button>
    </form>
</div>

<dialog id="lowStockWarningDialog" class="low-stock-warning-dialog" aria-labelledby="lowStockWarningTitle" aria-describedby="lowStockWarningMessage">
    <div class="low-stock-warning-content">
        <div class="low-stock-warning-heading">
            <span class="low-stock-warning-icon" aria-hidden="true">⚠</span>
            <h3 id="lowStockWarningTitle">Low stock warning</h3>
        </div>
        <p id="lowStockWarningMessage"></p>
        <form method="dialog">
            <button type="submit" class="btn btn-danger">Close</button>
        </form>
    </div>
</dialog>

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
                <th>Total</th>
                <th>Amount Paid</th>
                <th>Amount Owed</th>
                <th>Qty not Received</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($recentSaleOrders as $saleOrder): ?>
            <?php
            $deletionStatus = $saleDeletionStatusByOrder[$saleOrder['id']] ?? null;
            $saleOrderAttribute = htmlspecialchars(
                json_encode($saleOrder, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP),
                ENT_QUOTES,
                'UTF-8'
            );
            ?>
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
                <td><?php echo $saleOrder['qtyNotReceived']; ?></td>
                <td><?php echo $saleOrder['completed'] ? 'Completed' : 'Pending'; ?></td>
                <td>
                    <?php if ($saleOrder['completed']): ?>
                        <button type="button" data-sale-order-id="<?php echo $saleOrder['id']; ?>" data-sale-order="<?php echo $saleOrderAttribute; ?>" onclick="viewSale(this)" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;">View</button>
                    <?php elseif (!$isSalesAgent): ?>
                        <button type="button" data-sale-order-id="<?php echo $saleOrder['id']; ?>" data-sale-order="<?php echo $saleOrderAttribute; ?>" onclick="editSale(this)" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;">Edit</button>
                    <?php endif; ?>
                    <a href="../generate_receipt.php?sale_id=<?php echo $saleOrder['id']; ?>&preview=1" target="_blank" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;">Print Receipt</a>
                    <a href="../generate_receipt.php?sale_id=<?php echo $saleOrder['id']; ?>" target="_blank" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;">Download PDF</a>
                    <?php if (!$isSalesAgent): ?><form method="POST" style="display:inline;">
                        <input type="hidden" name="sale_order_id" value="<?php echo $saleOrder['id']; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($saleDeletionCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php if ($deletionStatus === 'pending'): ?>
                            <button type="button" class="btn btn-secondary" disabled>Request Pending</button>
                        <?php else: ?>
                            <button type="submit" name="delete_sale_order" class="btn btn-danger" onclick="return confirm('Send a request to the admin to delete this entire sale order?')"><?php echo $deletionStatus === 'rejected' ? 'Request Delete Again' : 'Delete'; ?></button>
                            <?php if ($deletionStatus === 'rejected'): ?>
                                <span class="error-message">Request rejected</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </form><?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr>
                <th colspan="8">Recent Sales Totals (displayed)</th>
                <th><?php echo number_format($recentOwedTotal, 2); ?> XAF</th>
                <th><?php echo $recentQtyNotReceivedTotal; ?></th>
                <th colspan="2"></th>
            </tr>
        </tfoot>
    </table>
</div>

<script>
function createSaleDialog(data, editable) {
    const dialog = document.createElement('dialog');
    dialog.className = 'sale-detail-dialog';

    const content = document.createElement('div');
    content.className = 'sale-detail-content';
    const heading = document.createElement('h3');
    heading.textContent = editable ? `Edit Sale Order #${data.id}` : `Sale Order #${data.id}`;
    content.appendChild(heading);

    [['Date', data.date], ['Customer', data.customer], ['Created By', data.createdBy || 'Unknown'], ['Products', data.products]].forEach(([label, value]) => {
        const line = document.createElement('p');
        const strong = document.createElement('strong');
        strong.textContent = label + ': ';
        line.append(strong, document.createTextNode(String(value)));
        content.appendChild(line);
    });

    if (!editable) {
        data.items.forEach(item => {
            const line = document.createElement('p');
            line.textContent = `${item.product}: ${item.quantity} x ${Number(item.price).toFixed(2)} XAF; total ${Number(item.total).toFixed(2)} XAF; received ${item.qtyReceived}/${item.quantity}; discount ${Number(item.discount).toFixed(2)} XAF; paid ${Number(item.amountPaid).toFixed(2)} XAF; owed ${Number(item.amountOwed).toFixed(2)} XAF`;
            content.appendChild(line);
        });
        const total = document.createElement('p');
        total.innerHTML = `<strong>Order total:</strong> ${Number(data.total).toFixed(2)} XAF`;
        content.appendChild(total);
    } else {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '';
        form.className = 'sale-edit-form';
        const orderId = document.createElement('input');
        orderId.type = 'hidden';
        orderId.name = 'sale_order_id';
        orderId.value = data.id;
        form.appendChild(orderId);
        const updateMarker = document.createElement('input');
        updateMarker.type = 'hidden';
        updateMarker.name = 'update_sale_order';
        updateMarker.value = '1';
        form.appendChild(updateMarker);

        const totalSummary = document.createElement('p');
        totalSummary.className = 'sale-edit-total';
        const totalValue = document.createElement('strong');
        totalSummary.append('Order Total: ', totalValue);
        form.appendChild(totalSummary);

        const updateOrderTotal = () => {
            const total = Array.from(form.querySelectorAll('.sale-order-line')).reduce((sum, line) => {
                const quantity = Number(line.querySelector('[name="quantities[]"]').value) || 0;
                const price = Number(line.querySelector('[name="prices[]"]').value) || 0;
                return sum + quantity * price;
            }, 0);
            totalValue.textContent = total.toFixed(2) + ' XAF';
        };

        data.items.forEach(item => {
            const line = document.createElement('fieldset');
            line.className = 'sale-order-line';
            const legend = document.createElement('legend');
            legend.textContent = item.product;
            line.appendChild(legend);

            const saleId = document.createElement('input');
            saleId.type = 'hidden';
            saleId.name = 'sale_ids[]';
            saleId.value = item.id;
            line.appendChild(saleId);

            [
                ['quantities[]', 'Quantity', item.quantity, '1', '1'],
                ['prices[]', 'Price per Unit (XAF)', item.price, '0.01', '0.01'],
                ['qty_received[]', 'Qty Received', item.qtyReceived, '0', '1'],
                ['amount_paid[]', 'Amount Paid (XAF)', item.amountPaid, '0', '0.01'],
                ['discounts[]', 'Discount (XAF)', item.discount || 0, '0', '0.01'],
                ['debts[]', 'Debts (XAF)', item.debts || 0, '0', '0.01']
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
                line.appendChild(label);
                input.addEventListener('input', updateOrderTotal);
            });
            form.appendChild(line);
        });

        updateOrderTotal();

        const saveButton = document.createElement('button');
        saveButton.type = 'submit';
        saveButton.className = 'btn btn-primary';
        saveButton.textContent = 'Save Changes';
        form.appendChild(saveButton);
        content.appendChild(form);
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

function editSale(button) {
    const data = JSON.parse(button.dataset.saleOrder);
    createSaleDialog(data, true);
}

function viewSale(button) {
    createSaleDialog(JSON.parse(button.dataset.saleOrder), false);
}

const requestedOrderId = new URLSearchParams(window.location.search).get('edit_order');
if (requestedOrderId) {
    const requestedOrderButton = Array.from(document.querySelectorAll('[data-sale-order-id]'))
        .find(button => button.dataset.saleOrderId === requestedOrderId);
    if (requestedOrderButton) {
        requestedOrderButton.click();
    }
}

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
            input.value = (input.name === 'amount_paid[]' || input.name === 'discounts[]' || input.name === 'debts[]') ? '0' : '';
        } else if (input.classList.contains('row-total')) {
            input.value = '';
        } else if (input.classList.contains('amount-owed')) {
            input.value = '';
        }
    });

    container.appendChild(newRow);
    updateAmountOwedRow(newRow.querySelector('input[name="amount_paid[]"]'));
    if (typeof refreshSearchableDropdowns === 'function') {
        refreshSearchableDropdowns();
    }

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

function updateAmountOwedRow(element) {
    const row = element.closest('.product-row');
    if (!row) return;
    const qtyInput = row.querySelector('input[name="quantities[]"]');
    const priceInput = row.querySelector('input[name="prices[]"]');
    const paidInput = row.querySelector('input[name="amount_paid[]"]');
    const discountInput = row.querySelector('input[name="discounts[]"]');
    const debtsInput = row.querySelector('input[name="debts[]"]');
    const owedInput = row.querySelector('.amount-owed');
    const receivedInput = row.querySelector('input[name="qty_received[]"]');
    const notReceivedInput = row.querySelector('input[name="qty_not_received[]"]');
    const qty = parseFloat(qtyInput && qtyInput.value) || 0;
    const price = parseFloat(priceInput && priceInput.value) || 0;
    const paid = parseFloat(paidInput && paidInput.value) || 0;
    const discount = parseFloat(discountInput && discountInput.value) || 0;
    const debts = parseFloat(debtsInput && debtsInput.value) || 0;
    const received = parseFloat(receivedInput && receivedInput.value) || 0;
    const rowTotal = qty * price;
    let owed = debts + rowTotal - (paid + discount);
    if (owed < 0) owed = 0;
    if (owedInput) {
        owedInput.value = owed.toFixed(2) + ' XAF';
    }
    if (notReceivedInput) {
        let notRec = qty - received;
        if (notRec < 0) notRec = 0;
        notReceivedInput.value = notRec;
    }
    updateGrandTotal();
}

function updateRowTotal(element) {
    const row = element.closest('.product-row');
    const productSelect = row.querySelector('select[name="products[]"]');
    const quantityInput = row.querySelector('input[name="quantities[]"]');
    const priceInput = row.querySelector('input[name="prices[]"]');
    const totalInput = row.querySelector('.row-total');

    const selectedOption = productSelect.options[productSelect.selectedIndex];
    const defaultPrice = parseFloat(selectedOption.getAttribute('data-price')) || 0;
    const maxStock = parseInt(selectedOption.getAttribute('data-stock')) || 0;
    const quantity = parseInt(quantityInput.value) || 0;

    if (element === productSelect && selectedOption.value && maxStock < 10) {
        const warningDialog = document.getElementById('lowStockWarningDialog');
        const warningMessage = document.getElementById('lowStockWarningMessage');
        warningMessage.textContent = 'Warning: This stock is low. Current available quantity: ' +
            maxStock + '. It is advisable you restock or inform the boss or accountant.';
        if (!warningDialog.open) {
            warningDialog.showModal();
        }
    }

    if (element !== priceInput) {
        priceInput.value = defaultPrice;
    }
    const price = parseFloat(priceInput.value) || 0;
    quantityInput.max = maxStock;

    const rowTotal = price * quantity;
    totalInput.value = rowTotal.toFixed(2) + ' XAF';

    updateAmountOwedRow(element);
    updateGrandTotal();
}

function updateGrandTotal() {
    let grandTotal = 0;
    let grandAmountOwed = 0;
    let grandQtyNotReceived = 0;

    document.querySelectorAll('.product-row').forEach(row => {
        const totalInput = row.querySelector('.row-total');
        const owedInput = row.querySelector('.amount-owed');
        const notReceivedInput = row.querySelector('input[name="qty_not_received[]"]');
        const value = parseFloat(totalInput.value.replace(' XAF', '')) || 0;
        grandTotal += value;
        grandAmountOwed += parseFloat((owedInput.value || '0').replace(' XAF', '')) || 0;
        grandQtyNotReceived += parseInt(notReceivedInput.value, 10) || 0;
    });

    document.getElementById('grandTotal').textContent = grandTotal.toFixed(2) + ' XAF';
    document.getElementById('grandAmountOwed').textContent = grandAmountOwed.toFixed(2) + ' XAF';
    document.getElementById('grandQtyNotReceived').textContent = grandQtyNotReceived;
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
                input.value = (input.name === 'amount_paid[]' || input.name === 'discounts[]' || input.name === 'debts[]') ? '0' : '';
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

// Initialize grand total calculation
document.addEventListener('DOMContentLoaded', function() {
    updateGrandTotal();
    // Initialize owed for existing rows
    document.querySelectorAll('.product-row').forEach(function(row) {
        var paid = row.querySelector('input[name="amount_paid[]"]');
        if (paid) updateAmountOwedRow(paid);
    });
});
</script>

<?php include '../includes/footer.php'; ?>
