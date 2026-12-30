<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';
require_once '../includes/action_audit.php';

$pageTitle = 'Purchase Management';

// Group product lines from one purchase submission under its first purchase ID.
$purchaseOrderColumn = $pdo->query("
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'purchases'
      AND COLUMN_NAME = 'purchase_order_id'
")->fetchColumn();
if (!(int) $purchaseOrderColumn) {
    $pdo->exec('ALTER TABLE purchases ADD COLUMN purchase_order_id INT NULL AFTER id');
}

$supplierColumns = $pdo->query('SHOW COLUMNS FROM suppliers')->fetchAll(PDO::FETCH_COLUMN);
$supplierColumnDefinitions = [
    'payment_method' => "ENUM('cash', 'momo', 'bank', 'both') NOT NULL DEFAULT 'cash'",
    'momo_provider' => 'VARCHAR(32) NULL',
    'momo_account_number' => 'VARCHAR(100) NULL',
    'momo_account_name' => 'VARCHAR(100) NULL',
    'bank_name' => 'VARCHAR(100) NULL',
    'bank_account_number' => 'VARCHAR(100) NULL',
    'bank_account_name' => 'VARCHAR(100) NULL',
];
foreach ($supplierColumnDefinitions as $column => $definition) {
    if (!in_array($column, $supplierColumns, true)) {
        $pdo->exec("ALTER TABLE suppliers ADD COLUMN $column $definition");
    }
}

$purchaseColumns = $pdo->query('SHOW COLUMNS FROM purchases')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('payment_method', $purchaseColumns, true)) {
    $pdo->exec("ALTER TABLE purchases ADD COLUMN payment_method ENUM('cash', 'momo', 'bank') NOT NULL DEFAULT 'cash'");
}
if (!in_array('qty_received', $purchaseColumns, true)) {
    $pdo->exec('ALTER TABLE purchases ADD COLUMN qty_received INT NOT NULL DEFAULT 0');
    $pdo->exec('UPDATE purchases SET qty_received = quantity');
}
if (!in_array('qty_not_received', $purchaseColumns, true)) {
    $pdo->exec('ALTER TABLE purchases ADD COLUMN qty_not_received INT NOT NULL DEFAULT 0');
    $pdo->exec('UPDATE purchases SET qty_not_received = GREATEST(quantity - qty_received, 0)');
}
if (!in_array('amount_paid', $purchaseColumns, true)) {
    $pdo->exec('ALTER TABLE purchases ADD COLUMN amount_paid DECIMAL(10,2) NOT NULL DEFAULT 0.00');
}
if (!in_array('amount_owed', $purchaseColumns, true)) {
    $pdo->exec('ALTER TABLE purchases ADD COLUMN amount_owed DECIMAL(10,2) NOT NULL DEFAULT 0.00');
    $pdo->exec('UPDATE purchases SET amount_owed = GREATEST(ROUND(quantity * purchase_price, 2) - amount_paid, 0)');
}

$message = '';
$error = '';

// Get suppliers and products for dropdowns
$suppliers = $pdo->query("
    SELECT id, name, payment_method, momo_provider, momo_account_number, momo_account_name,
           bank_name, bank_account_number, bank_account_name
    FROM suppliers
    ORDER BY name
")->fetchAll();
$suppliersById = [];
foreach ($suppliers as $supplier) {
    $suppliersById[(int) $supplier['id']] = $supplier;
}
$availableProducts = $pdo->query("SELECT id, name, price FROM products ORDER BY name")->fetchAll();

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['complete_purchase'])) {
        $purchaseOrderId = filter_var($_POST['purchase_id'] ?? null, FILTER_VALIDATE_INT);
        if ($purchaseOrderId === false || $purchaseOrderId < 1) {
            $error = 'Invalid purchase selected.';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("
                    SELECT id, product_id, quantity, qty_received, purchase_price, amount_paid
                    FROM purchases
                    WHERE COALESCE(purchase_order_id, id) = ?
                    ORDER BY id
                    FOR UPDATE
                ");
                $stmt->execute([$purchaseOrderId]);
                $purchaseItemsToComplete = $stmt->fetchAll();
                if (!$purchaseItemsToComplete) {
                    throw new RuntimeException('Purchase not found.');
                }

                foreach ($purchaseItemsToComplete as $item) {
                    $quantity = (int) $item['quantity'];
                    $quantityReceived = (int) $item['qty_received'];
                    $remainingQuantity = max($quantity - $quantityReceived, 0);
                    $rowTotal = round($quantity * (float) $item['purchase_price'], 2);

                    if ($remainingQuantity > 0) {
                        $stmt = $pdo->prepare('UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?');
                        $stmt->execute([$remainingQuantity, $item['product_id']]);

                        $stmt = $pdo->prepare("
                            INSERT INTO inventory (product_id, quantity, location)
                            VALUES (?, ?, 'Main Warehouse')
                            ON DUPLICATE KEY UPDATE quantity = quantity + ?
                        ");
                        $stmt->execute([$item['product_id'], $remainingQuantity, $remainingQuantity]);
                    }

                    $stmt = $pdo->prepare("
                        UPDATE purchases
                        SET qty_received = quantity, qty_not_received = 0, amount_paid = ?, amount_owed = 0
                        WHERE id = ?
                    ");
                    $stmt->execute([$rowTotal, $item['id']]);
                }

                $pdo->commit();
                $message = 'Purchase fully paid and received successfully.';
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Failed to complete purchase: ' . $e->getMessage();
            }
        }
    } elseif (isset($_POST['add_purchase'])) {
        $supplier_id = intval($_POST['supplier_id']);
        $purchase_date = $_POST['purchase_date'];
        $payment_method = $_POST['payment_method'] ?? '';
        $products = $_POST['products'] ?? [];
        $quantities = $_POST['quantities'] ?? [];
        $quantities_received = $_POST['qty_received'] ?? [];
        $amounts_paid = $_POST['amount_paid'] ?? [];
        $prices = $_POST['prices'] ?? [];
        $selectedSupplier = $suppliersById[$supplier_id] ?? null;
        $availablePaymentMethods = [];
        if ($selectedSupplier) {
            $availablePaymentMethods = $selectedSupplier['payment_method'] === 'both'
                ? ['momo', 'bank']
                : [$selectedSupplier['payment_method']];
        }

        if (empty($supplier_id) || empty($products) || empty($purchase_date)) {
            $error = 'Please select a supplier, add at least one product, and enter a purchase date.';
        } elseif (!$selectedSupplier) {
            $error = 'Please select a valid supplier.';
        } elseif (!in_array($payment_method, $availablePaymentMethods, true)) {
            $error = 'Please select a payment method available for this supplier.';
        } else {
            // Validate all products and quantities
            $validProducts = [];
            $totalAmount = 0;

            for ($i = 0; $i < count($products); $i++) {
                $product_id = intval($products[$i]);
                $quantity = intval($quantities[$i]);
                $quantityReceived = filter_var($quantities_received[$i] ?? null, FILTER_VALIDATE_INT);
                $amountPaid = filter_var($amounts_paid[$i] ?? null, FILTER_VALIDATE_FLOAT);
                $price = floatval($prices[$i]);
                $rowTotal = round($quantity * $price, 2);

                if ($product_id > 0 && $quantity > 0 && $quantityReceived !== false
                    && $quantityReceived >= 0 && $quantityReceived <= $quantity
                    && $amountPaid !== false && $amountPaid >= 0 && $amountPaid <= $rowTotal && $price > 0) {
                    $validProducts[] = [
                        'id' => $product_id,
                        'quantity' => $quantity,
                        'qty_received' => $quantityReceived,
                        'qty_not_received' => $quantity - $quantityReceived,
                        'amount_paid' => round($amountPaid, 2),
                        'amount_owed' => round($rowTotal - $amountPaid, 2),
                        'price' => $price
                    ];
                    $totalAmount += $quantity * $price;
                } else {
                    $error = 'Invalid product data. Please check all fields.';
                    break;
                }
            }

            if (empty($error) && !empty($validProducts)) {
                // Start transaction
                $pdo->beginTransaction();

                try {
                    $purchaseOrderId = null;
                    foreach ($validProducts as $item) {
                        $stmt = $pdo->prepare("
                            INSERT INTO purchases (
                                purchase_order_id, supplier_id, product_id, quantity, qty_received, qty_not_received,
                                amount_paid, amount_owed, purchase_price, purchase_date, payment_method
                            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmt->execute([
                            $purchaseOrderId,
                            $supplier_id,
                            $item['id'],
                            $item['quantity'],
                            $item['qty_received'],
                            $item['qty_not_received'],
                            $item['amount_paid'],
                            $item['amount_owed'],
                            $item['price'],
                            $purchase_date,
                            $payment_method
                        ]);
                        if ($purchaseOrderId === null) {
                            $purchaseOrderId = (int) $pdo->lastInsertId();
                        }

                        if ($item['qty_received'] > 0) {
                            // Only goods received should be added to stock.
                            $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?");
                            $stmt->execute([$item['qty_received'], $item['id']]);

                            $stmt = $pdo->prepare("INSERT INTO inventory (product_id, quantity, location) VALUES (?, ?, 'Main Warehouse') ON DUPLICATE KEY UPDATE quantity = quantity + ?");
                            $stmt->execute([$item['id'], $item['qty_received'], $item['qty_received']]);
                        }
                    }

                    $pdo->commit();
                    recordAction($pdo, 'Recorded purchase', 'purchase_order', $purchaseOrderId ? (int) $purchaseOrderId : null, 'Total: ' . number_format($totalAmount, 2) . ' XAF');
                    $message = 'Purchase recorded successfully! Total: ' . number_format($totalAmount, 2) . ' XAF';
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = 'Failed to record purchase: ' . $e->getMessage();
                }
            }
        }
    }
}

// Fetch purchase lines and combine them into one history row per purchase order.
$purchaseLines = $pdo->query("
    SELECT p.*, COALESCE(p.purchase_order_id, p.id) AS purchase_number,
           s.name AS supplier_name, pr.name AS product_name
    FROM purchases p
    JOIN suppliers s ON p.supplier_id = s.id
    JOIN products pr ON p.product_id = pr.id
    ORDER BY p.id DESC
")->fetchAll();

$purchases = [];
foreach ($purchaseLines as $purchaseLine) {
    $purchaseNumber = (int) $purchaseLine['purchase_number'];
    if (!isset($purchases[$purchaseNumber])) {
        $purchases[$purchaseNumber] = [
            'id' => $purchaseNumber,
            'supplier_name' => $purchaseLine['supplier_name'],
            'payment_method' => $purchaseLine['payment_method'],
            'purchase_date' => $purchaseLine['purchase_date'],
            'products' => [],
            'total_quantity' => 0,
            'total_received' => 0,
            'total_not_received' => 0,
            'total_paid' => 0,
            'total_owed' => 0,
            'total_amount' => 0
        ];
    }

    $lineTotal = (float) $purchaseLine['quantity'] * (float) $purchaseLine['purchase_price'];
    $purchases[$purchaseNumber]['products'][] = $purchaseLine['product_name'];
    $purchases[$purchaseNumber]['total_quantity'] += (int) $purchaseLine['quantity'];
    $purchases[$purchaseNumber]['total_received'] += (int) $purchaseLine['qty_received'];
    $purchases[$purchaseNumber]['total_not_received'] += (int) $purchaseLine['qty_not_received'];
    $purchases[$purchaseNumber]['total_paid'] += (float) $purchaseLine['amount_paid'];
    $purchases[$purchaseNumber]['total_owed'] += (float) $purchaseLine['amount_owed'];
    $purchases[$purchaseNumber]['total_amount'] += $lineTotal;
}
$purchases = array_values($purchases);
$purchaseDebts = [];
$totalPurchaseDebt = 0;
foreach ($purchases as $purchase) {
    if ((float) $purchase['total_owed'] > 0) {
        $purchaseDebts[] = $purchase;
        $totalPurchaseDebt += (float) $purchase['total_owed'];
    }
}
?>

<?php include '../includes/header.php'; ?>

<h2>Purchase Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<!-- Add Purchase Form -->
<div class="card">
    <h3>Record New Purchase</h3>
    <form method="POST" action="" id="purchaseForm">
        <div class="form-group">
            <label for="supplier_id">Supplier:</label>
            <select id="supplier_id" name="supplier_id" required>
                <option value="">Select Supplier</option>
                <?php foreach ($suppliers as $supplier): ?>
                    <option
                        value="<?php echo (int) $supplier['id']; ?>"
                        data-payment-info="<?php echo htmlspecialchars(json_encode([
                            'payment_method' => $supplier['payment_method'],
                            'momo_provider' => $supplier['momo_provider'],
                            'momo_account_number' => $supplier['momo_account_number'],
                            'momo_account_name' => $supplier['momo_account_name'],
                            'bank_name' => $supplier['bank_name'],
                            'bank_account_number' => $supplier['bank_account_number'],
                            'bank_account_name' => $supplier['bank_account_name'],
                        ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars($supplier['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div id="purchasePaymentSection" style="display: none;">
            <div class="form-group">
                <label for="payment_method">Payment Method:</label>
                <select id="payment_method" name="payment_method" class="no-searchable" required>
                    <option value="">Select payment method</option>
                </select>
            </div>

            <div id="momoPaymentDetails" class="form-group" style="display: none;">
                <h4>Momo Payment Account</h4>
                <label for="purchase_momo_provider">Provider:</label>
                <input type="text" id="purchase_momo_provider" readonly>
                <label for="purchase_momo_account_name">Account Name:</label>
                <input type="text" id="purchase_momo_account_name" readonly>
                <label for="purchase_momo_account_number">Account Number:</label>
                <input type="text" id="purchase_momo_account_number" readonly>
            </div>

            <div id="bankPaymentDetails" class="form-group" style="display: none;">
                <h4>Bank Payment Account</h4>
                <label for="purchase_bank_name">Bank Name:</label>
                <input type="text" id="purchase_bank_name" readonly>
                <label for="purchase_bank_account_name">Account Name:</label>
                <input type="text" id="purchase_bank_account_name" readonly>
                <label for="purchase_bank_account_number">Account Number:</label>
                <input type="text" id="purchase_bank_account_number" readonly>
            </div>
        </div>

        <div class="form-group">
            <label for="purchase_date">Purchase Date:</label>
            <input type="date" id="purchase_date" name="purchase_date" value="<?php echo date('Y-m-d'); ?>" required>
        </div>

        <div class="sale-products-heading">
            <h4>Products</h4>
            <button type="button" onclick="addProductRow()" class="btn btn-secondary">Add Product</button>
        </div>

        <div id="productsContainer" class="sale-products-container">
            <div class="product-row sale-product-row">
                    <div class="sale-field sale-field-product">
                        <label>Product:</label>
                        <select name="products[]" required onchange="updateRowTotal(this)">
                            <option value="">Select Product</option>
                            <?php foreach ($availableProducts as $product): ?>
                                <option value="<?php echo $product['id']; ?>" data-price="<?php echo $product['price']; ?>">
                                    <?php echo htmlspecialchars($product['name']); ?> - <?php echo number_format((float)$product['price'], 2); ?> XAF
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="sale-field">
                        <label>Quantity:</label>
                        <input type="number" name="quantities[]" min="1" required oninput="updateRowReceivedAmounts(this); updateRowPaymentAmounts(this)" onchange="updateRowTotal(this)">
                    </div>
                    <div class="sale-field">
                        <label>Qty Received:</label>
                        <input type="number" name="qty_received[]" min="0" value="0" required oninput="updateRowReceivedAmounts(this)">
                    </div>
                    <div class="sale-field">
                        <label>Qty not Received:</label>
                        <input type="number" name="qty_not_received[]" readonly placeholder="—">
                    </div>
                    <div class="sale-field">
                        <label>Unit Price:</label>
                        <input type="number" name="prices[]" step="0.01" min="0" required oninput="updateRowTotal(this)">
                    </div>
                    <div class="sale-field">
                        <label>Row Total:</label>
                        <input type="text" class="row-total" readonly placeholder="0.00 XAF">
                    </div>
                    <div class="sale-field">
                        <label>Amount Paid:</label>
                        <input type="number" name="amount_paid[]" min="0" step="0.01" value="0" required oninput="updateRowPaymentAmounts(this)">
                    </div>
                    <div class="sale-field">
                        <label>Amount Owed:</label>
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

        <button type="submit" name="add_purchase" class="btn btn-primary">Record Purchase</button>
        <button type="button" onclick="clearForm()" class="btn btn-secondary">Clear Form</button>
    </form>
</div>

<!-- Purchase Receipt Generator -->
<div class="card">
    <h3>Generate Purchase Receipt</h3>
    <?php if (!empty($purchases)): ?>
        <form method="GET" action="../generate_purchase_receipt.php" target="_blank" style="display: flex; gap: 10px; align-items: end; flex-wrap: wrap;">
            <div class="form-group" style="flex: 1; min-width: 240px; margin-bottom: 0;">
                <label for="receipt_purchase_id">Recorded Purchase:</label>
                <select id="receipt_purchase_id" name="purchase_id" required>
                    <option value="">Select a recorded purchase</option>
                    <?php foreach ($purchases as $purchase): ?>
                        <option value="<?php echo (int) $purchase['id']; ?>">
                            #<?php echo str_pad((string) $purchase['id'], 6, '0', STR_PAD_LEFT); ?> -
                            <?php echo htmlspecialchars($purchase['supplier_name']); ?> -
                            <?php echo htmlspecialchars(implode(', ', array_unique($purchase['products']))); ?> -
                            <?php echo date('Y-m-d', strtotime($purchase['purchase_date'])); ?> -
                            <?php echo number_format((float) $purchase['total_amount'], 2); ?> XAF
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" name="preview" value="1" class="btn btn-secondary">Preview Receipt</button>
            <button type="submit" name="download" value="1" class="btn btn-primary">Download PDF</button>
        </form>
    <?php else: ?>
        <p>No recorded purchases are available for receipt generation.</p>
    <?php endif; ?>
</div>

<!-- Purchases List -->
<div class="card">
    <h3>Purchase History</h3>
    <div style="border: 1px solid #ddd; padding: 15px; margin-bottom: 20px; border-radius: 5px;">
        <h4>Supplier Debts (Unpaid Purchases)</h4>
        <p><strong>Total Outstanding Debt:</strong> <?php echo number_format($totalPurchaseDebt, 2); ?> XAF</p>
        <?php if (!empty($purchaseDebts)): ?>
            <table class="table">
                <thead>
                    <tr>
                        <th>Purchase #</th>
                        <th>Supplier</th>
                        <th>Payment Method</th>
                        <th>Date</th>
                        <th>Total Cost</th>
                        <th>Amount Paid</th>
                        <th>Amount Owed</th>
                        <th>Qty not Received</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($purchaseDebts as $debt): ?>
                        <tr>
                            <td>#<?php echo str_pad((string) $debt['id'], 6, '0', STR_PAD_LEFT); ?></td>
                            <td><?php echo htmlspecialchars($debt['supplier_name']); ?></td>
                            <td><?php echo htmlspecialchars(ucfirst($debt['payment_method'])); ?></td>
                            <td><?php echo date('Y-m-d', strtotime($debt['purchase_date'])); ?></td>
                            <td><?php echo number_format((float) $debt['total_amount'], 2); ?> XAF</td>
                            <td><?php echo number_format((float) $debt['total_paid'], 2); ?> XAF</td>
                            <td><?php echo number_format((float) $debt['total_owed'], 2); ?> XAF</td>
                            <td><?php echo (int) $debt['total_not_received']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p>There are no unpaid purchase debts.</p>
        <?php endif; ?>
    </div>
    <table class="table">
        <thead>
            <tr>
                <th>Purchase #</th>
                <th>Supplier</th>
                <th>Payment Method</th>
                <th>Products</th>
                <th>Total Quantity</th>
                <th>Qty Received</th>
                <th>Qty not Received</th>
                <th>Total Cost</th>
                <th>Amount Paid</th>
                <th>Amount Owed</th>
                <th>Date</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($purchases as $purchase): ?>
            <tr>
                <td>#<?php echo str_pad((string) $purchase['id'], 6, '0', STR_PAD_LEFT); ?></td>
                <td><?php echo htmlspecialchars($purchase['supplier_name']); ?></td>
                <td><?php echo htmlspecialchars(ucfirst($purchase['payment_method'])); ?></td>
                <td><?php echo htmlspecialchars(implode(', ', array_unique($purchase['products']))); ?></td>
                <td><?php echo (int) $purchase['total_quantity']; ?></td>
                <td><?php echo (int) $purchase['total_received']; ?></td>
                <td><?php echo (int) $purchase['total_not_received']; ?></td>
                <td><?php echo number_format((float) $purchase['total_amount'], 2); ?> XAF</td>
                <td><?php echo number_format((float) $purchase['total_paid'], 2); ?> XAF</td>
                <td><?php echo number_format((float) $purchase['total_owed'], 2); ?> XAF</td>
                <td><?php echo date('Y-m-d', strtotime($purchase['purchase_date'])); ?></td>
                <td>
                    <?php $hasOutstanding = (float) $purchase['total_owed'] > 0 || (int) $purchase['total_not_received'] > 0; ?>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="purchase_id" value="<?php echo (int) $purchase['id']; ?>">
                        <button
                            type="submit"
                            name="complete_purchase"
                            value="1"
                            class="btn btn-primary"
                            <?php echo $hasOutstanding ? '' : 'disabled'; ?>
                            onclick="return confirm('Mark this purchase fully paid and receive all remaining quantities?')"
                        >Complete Purchase</button>
                    </form>
                    <a href="../generate_purchase_receipt.php?purchase_id=<?php echo $purchase['id']; ?>&preview=1" target="_blank" class="btn print-purchase-receipt" style="font-size: 12px; padding: 4px 8px; margin-right: 5px; background-color: #17a2b8; color: white; text-decoration: none; display: inline-block;">Print</a>
                    <a href="../generate_purchase_receipt.php?purchase_id=<?php echo $purchase['id']; ?>" target="_blank" class="btn" style="font-size: 12px; padding: 4px 8px; background-color: #28a745; color: white; text-decoration: none; display: inline-block;">Download PDF</a>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<script>
function updatePurchasePaymentDetails() {
    const method = document.getElementById('payment_method').value;
    const showMomo = method === 'momo';
    const showBank = method === 'bank';
    document.getElementById('momoPaymentDetails').style.display = showMomo ? 'block' : 'none';
    document.getElementById('bankPaymentDetails').style.display = showBank ? 'block' : 'none';
}

function updateSupplierPaymentOptions() {
    const supplierSelect = document.getElementById('supplier_id');
    const selectedOption = supplierSelect.options[supplierSelect.selectedIndex];
    const paymentSection = document.getElementById('purchasePaymentSection');
    const paymentMethodSelect = document.getElementById('payment_method');
    paymentMethodSelect.innerHTML = '<option value="">Select payment method</option>';

    if (!selectedOption || !selectedOption.value) {
        paymentSection.style.display = 'none';
        updatePurchasePaymentDetails();
        return;
    }

    const paymentInfo = JSON.parse(selectedOption.dataset.paymentInfo);
    const methods = paymentInfo.payment_method === 'both'
        ? ['momo', 'bank']
        : [paymentInfo.payment_method];
    const labels = { cash: 'Cash', momo: 'Momo', bank: 'Bank' };
    methods.forEach(method => {
        const option = document.createElement('option');
        option.value = method;
        option.textContent = labels[method];
        paymentMethodSelect.appendChild(option);
    });

    paymentSection.style.display = 'block';
    paymentMethodSelect.value = methods.length === 1 ? methods[0] : '';

    const providerLabels = { mtn_momo: 'MTN Momo', orange_money: 'Orange Money' };
    document.getElementById('purchase_momo_provider').value =
        providerLabels[paymentInfo.momo_provider] || '';
    document.getElementById('purchase_momo_account_name').value = paymentInfo.momo_account_name || '';
    document.getElementById('purchase_momo_account_number').value = paymentInfo.momo_account_number || '';
    document.getElementById('purchase_bank_name').value = paymentInfo.bank_name || '';
    document.getElementById('purchase_bank_account_name').value = paymentInfo.bank_account_name || '';
    document.getElementById('purchase_bank_account_number').value = paymentInfo.bank_account_number || '';
    updatePurchasePaymentDetails();
}

document.getElementById('supplier_id').addEventListener('change', updateSupplierPaymentOptions);
document.getElementById('payment_method').addEventListener('change', updatePurchasePaymentDetails);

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
            input.value = '';
        } else if (input.classList.contains('row-total')) {
            input.value = '';
        }
    });
    newRow.querySelector('input[name="qty_received[]"]').value = '0';
    updateRowReceivedAmounts(newRow.querySelector('input[name="qty_received[]"]'));
    newRow.querySelector('input[name="amount_paid[]"]').value = '0';
    updateRowPaymentAmounts(newRow.querySelector('input[name="amount_paid[]"]'));

    container.appendChild(newRow);

    // Refresh searchable dropdowns for the new select elements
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

function updateRowTotal(element) {
    const row = element.closest('.product-row');
    const productSelect = row.querySelector('select[name="products[]"]');
    const quantityInput = row.querySelector('input[name="quantities[]"]');
    const priceInput = row.querySelector('input[name="prices[]"]');
    const totalInput = row.querySelector('.row-total');

    const selectedOption = productSelect.options[productSelect.selectedIndex];
    const price = element === productSelect
        ? parseFloat(selectedOption.getAttribute('data-price')) || 0
        : parseFloat(priceInput.value) || 0;
    const quantity = parseInt(quantityInput.value) || 0;

    priceInput.value = price;

    const rowTotal = price * quantity;
    totalInput.value = rowTotal.toFixed(2) + ' XAF';

    updateRowReceivedAmounts(quantityInput);
    updateRowPaymentAmounts(quantityInput);
    updateGrandTotal();
}

function updateRowPaymentAmounts(element) {
    const row = element.closest('.product-row');
    const quantity = parseInt(row.querySelector('input[name="quantities[]"]').value, 10) || 0;
    const price = parseFloat(row.querySelector('input[name="prices[]"]').value) || 0;
    const rowTotal = Math.round(quantity * price * 100) / 100;
    const paidInput = row.querySelector('input[name="amount_paid[]"]');
    const owedInput = row.querySelector('.amount-owed');
    let amountPaid = parseFloat(paidInput.value) || 0;

    paidInput.max = rowTotal.toFixed(2);
    if (amountPaid > rowTotal) {
        amountPaid = rowTotal;
        paidInput.value = rowTotal.toFixed(2);
    }
    owedInput.value = (rowTotal - amountPaid).toFixed(2) + ' XAF';
    updateGrandTotal();
}

function updateRowReceivedAmounts(element) {
    const row = element.closest('.product-row');
    const quantity = parseInt(row.querySelector('input[name="quantities[]"]').value, 10) || 0;
    const receivedInput = row.querySelector('input[name="qty_received[]"]');
    const notReceivedInput = row.querySelector('input[name="qty_not_received[]"]');
    let received = parseInt(receivedInput.value, 10) || 0;

    receivedInput.max = quantity;
    if (received > quantity) {
        received = quantity;
        receivedInput.value = String(received);
    }
    notReceivedInput.value = quantity - received;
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
        document.getElementById('purchaseForm').reset();
        // Reset to single row
        const container = document.getElementById('productsContainer');
        const rows = container.querySelectorAll('.product-row');
        for (let i = 1; i < rows.length; i++) {
            rows[i].remove();
        }
        updateSupplierPaymentOptions();
        // Clear the first row values
        const firstRow = rows[0];
        const selects = firstRow.querySelectorAll('select');
        const inputs = firstRow.querySelectorAll('input');
        selects.forEach(select => select.selectedIndex = 0);
        inputs.forEach(input => {
            if (input.type === 'number') {
                input.value = '';
            } else if (input.classList.contains('row-total')) {
                input.value = '';
            }
        });
        firstRow.querySelector('input[name="qty_received[]"]').value = '0';
        updateRowReceivedAmounts(firstRow.querySelector('input[name="qty_received[]"]'));
        firstRow.querySelector('input[name="amount_paid[]"]').value = '0';
        updateRowPaymentAmounts(firstRow.querySelector('input[name="amount_paid[]"]'));
        updateGrandTotal();
    }
}

// Initialize grand total calculation
document.addEventListener('DOMContentLoaded', function() {
    updateGrandTotal();
    updateSupplierPaymentOptions();
    document.querySelectorAll('.product-row').forEach(row => {
        updateRowReceivedAmounts(row.querySelector('input[name="qty_received[]"]'));
        updateRowPaymentAmounts(row.querySelector('input[name="amount_paid[]"]'));
    });
});
</script>

<?php include '../includes/footer.php'; ?>